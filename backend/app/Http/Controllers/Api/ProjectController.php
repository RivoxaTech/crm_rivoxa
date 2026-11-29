<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Models\Project;
use App\Models\ProjectShare;
use App\Services\ItemWriter;
use App\Services\ProfitSplitter;
use App\Services\ProjectFinance;
use App\Services\RecurringBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectController extends Controller
{
    private function rules(): array
    {
        return [
            'client_id' => 'required|exists:clients,id',
            'title' => 'required|string|max:160',
            'description' => 'nullable|string|max:255',
            'type' => 'required|in:one_time,monthly',
            'currency' => 'nullable|in:PKR,USD',
            'split_mode' => 'required|in:half,equal',
            'start_date' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
            'auto_generate' => 'boolean',
            'billing_day' => 'nullable|integer|min:1|max:28',
            'recurring' => 'nullable|array',
            'recurring.*.name' => 'required|string|max:160',
            'recurring.*.description' => 'nullable|string|max:300',
            'recurring.*.unit_price' => 'required|numeric|min:0',
            'recurring.*.cost' => 'nullable|numeric|min:0',
        ];
    }

    public function index(Request $request)
    {
        return Project::with('client:id,name')
            ->withSum('items as billed', 'amount')->withSum('payments as paid', 'amount')->withSum('payments as paid_pkr', 'pkr_amount')->withSum('expenses as expenses_total', 'amount')
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->when($request->client_id, fn ($q, $c) => $q->where('client_id', $c))
            ->when($request->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('title', 'like', "%$s%")->orWhereHas('client', fn ($c) => $c->where('name', 'like', "%$s%"))))
            ->latest('id')->get()
            ->map(fn ($p) => $p->toArray() + ['balance' => round((float) $p->billed - (float) $p->paid, 2)]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules() + ['items' => 'nullable|array'] + ItemWriter::rules('items.*.'));
        $data['currency'] = $data['currency'] ?? 'PKR';

        $project = DB::transaction(function () use ($data) {
            $project = Project::create(
                collect($data)->except('items')->all() + ['start_date' => $data['start_date'] ?? now()->toDateString()],
            );
            foreach ($data['items'] ?? [] as $item) {
                ItemWriter::save($project, $item);
            }

            return $project;
        });

        return $this->show($project);
    }

    public function show(Project $project)
    {
        $summary = ProjectFinance::summary($project);
        $partners = Partner::orderBy('id')->pluck('name', 'id')->all();

        return [
            'project' => $project->load('client'),
            'items' => $project->items()->with('service')->get(),
            'payments' => $project->payments,
            'expenses' => $project->expenses()->with('partner:id,name')->get(),
            'invoices' => $project->invoices,
            'shares' => $project->shares()->with('partner:id,name')->get(),
            'summary' => $summary,
            'split_preview' => ProfitSplitter::split($summary['profit'], $project->split_mode, $partners),
            'advances' => $project->advances()->with('partner:id,name')->get(),
            'advance_room' => $project->isClosed() ? [] : self::advanceRoom($project, $summary, $partners),
            // the company's part of the profit made so far
            'company_so_far' => $project->isClosed() ? null : collect(ProfitSplitter::split(max($summary['realized'], 0), $project->split_mode, $partners))->firstWhere('party', 'company')['amount'],
        ];
    }

    /**
     * What each partner could draw before the project closes: their share of the profit made so far (rupees received
     * minus expenses), less advances already taken. [partnerId => ['name', 'earned', 'taken', 'available']]
     */
    public static function advanceRoom(Project $project, array $summary, array $partners): array
    {
        $rows = collect(ProfitSplitter::split(max($summary['realized'], 0), $project->split_mode, $partners))->where('party', 'partner')->keyBy('partner_id');
        $taken = $project->advances()->reorder()->selectRaw('partner_id, SUM(amount) as total')->groupBy('partner_id')->pluck('total', 'partner_id');

        $out = [];
        foreach ($partners as $id => $name) {
            $earned = (float) ($rows[$id]['amount'] ?? 0);
            $took = round((float) ($taken[$id] ?? 0), 2);
            $out[] = ['partner_id' => $id, 'name' => $name, 'earned' => $earned, 'taken' => $took, 'available' => round(max($earned - $took, 0), 2)];
        }

        return $out;
    }

    public function update(Request $request, Project $project)
    {
        abort_if($project->isClosed(), 422, 'This project is closed. Reopen it to make changes.');
        // the currency is fixed when the project is created: items, invoices and payments are already in it
        $project->update(collect($request->validate($this->rules()))->except('currency')->all());

        return $this->show($project);
    }

    public function destroy(Project $project)
    {
        abort_if($project->isClosed(), 422, 'Closed projects with payouts cannot be deleted. Reopen it first.');
        $project->delete();

        return response()->noContent();
    }

    public function close(Project $project)
    {
        $summary = ProjectFinance::summary($project);
        if (! $summary['can_close']) {
            return response()->json(['message' => 'This project cannot be closed yet.', 'errors' => ['project' => $summary['blockers']]], 422);
        }

        // shares are always rupees: for a USD project that is the rupees received minus the expenses at the project's rate
        $pkr = ProjectFinance::rupeeFigures($summary);

        DB::transaction(function () use ($project, $pkr) {
            $rows = ProfitSplitter::split($pkr['profit'], $project->split_mode, Partner::orderBy('id')->pluck('name', 'id')->all());
            $taken = $project->advances()->reorder()->selectRaw('partner_id, SUM(amount) as total')->groupBy('partner_id')->pluck('total', 'partner_id');
            foreach ($rows as $row) {
                ProjectShare::create([
                    'project_id' => $project->id, 'partner_id' => $row['partner_id'], 'party' => $row['party'],
                    'percent' => $row['percent'], 'amount' => $row['amount'],
                    // an advance already paid out counts towards the share: only the rest is left to pay
                    'paid_amount' => $row['partner_id'] ? round((float) ($taken[$row['partner_id']] ?? 0), 2) : 0,
                ]);
            }
            $project->update([
                'status' => 'closed', 'closed_at' => now(),
                'final_revenue' => $pkr['revenue'], 'final_expenses' => $pkr['expenses'], 'final_profit' => $pkr['profit'], 'final_rate' => $pkr['rate'],
            ]);
        });

        return $this->show($project);
    }

    public function reopen(Project $project)
    {
        abort_unless($project->isClosed(), 422, 'This project is not closed.');
        abort_if($project->shares()->whereHas('payouts')->exists(), 422, 'Partner payouts were already made for this project, so it cannot be reopened.');

        DB::transaction(function () use ($project) {
            $project->shares()->delete();
            $project->update(['status' => 'active', 'closed_at' => null, 'final_revenue' => null, 'final_expenses' => null, 'final_profit' => null, 'final_rate' => null]);
        });

        return $this->show($project);
    }

    /** Bill one month of a monthly project (also used by the daily scheduler). */
    public function billPeriod(Request $request, Project $project)
    {
        $data = $request->validate(['period' => 'required|date_format:Y-m']);
        RecurringBilling::generate($project, $data['period']);

        return $this->show($project);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClientService;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Project;
use App\Models\ProjectItem;
use App\Models\ProjectShare;
use App\Services\Ledger;
use App\Services\ProjectFinance;
use App\Services\ServiceKinds;

/**
 * Everything is in rupees: revenue is the rupees that reached the bank, and a dollar project counts once its
 * rupees are entered. The dollars themselves are only shown in the separate `usd` block, for information.
 * Outstanding balance and expected profit are left to rupee projects, since a dollar balance has no rupee value yet.
 */
class DashboardController extends Controller
{
    public function index()
    {
        $monthStart = now()->startOfMonth();
        $from = $monthStart->copy()->subMonths(11);
        $usdIds = Project::where('currency', 'USD')->pluck('id')->all();

        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $from->copy()->addMonths($i);
            $months[$m->format('Y-m')] = ['label' => $m->format('M'), 'income' => 0.0, 'expenses' => 0.0, 'profit' => 0.0];
        }
        foreach (Payment::with('project:id,currency')->where('paid_at', '>=', $from->toDateString())->get(['project_id', 'amount', 'pkr_amount', 'paid_at']) as $p) {
            if (isset($months[$k = $p->paid_at->format('Y-m')])) {
                $months[$k]['income'] += $p->project->currency === 'USD' ? (float) $p->pkr_amount : $p->amount;
            }
        }
        foreach (Expense::where('spent_on', '>=', $from->toDateString())->get(['amount', 'spent_on']) as $e) {
            if (isset($months[$k = $e->spent_on->format('Y-m')])) {
                $months[$k]['expenses'] += $e->amount;
            }
        }
        foreach (Project::where('status', 'closed')->where('closed_at', '>=', $from)->get(['final_profit', 'closed_at']) as $p) {
            if (isset($months[$k = $p->closed_at->format('Y-m')])) {
                $months[$k]['profit'] += $p->final_profit;
            }
        }

        $active = Project::where('status', 'active')
            ->withSum('items as billed', 'amount')->withSum('payments as paid', 'amount')->withSum('expenses as expenses_total', 'amount')
            ->with('client:id,name')->get();
        $activeRupee = $active->filter(fn ($p) => $p->currency !== 'USD');
        $activeUsd = $active->filter(fn ($p) => $p->currency === 'USD');

        $received = fn ($start, $end) => ProjectFinance::receivedRupees($start->toDateString(), $end->toDateString());

        $balanceRow = fn ($p) => [
            'id' => $p->id, 'title' => $p->title, 'client' => $p->client->name, 'currency' => $p->currency,
            'billed' => (float) $p->billed, 'paid' => (float) $p->paid, 'balance' => round($p->billed - $p->paid, 2),
        ];
        $owing = fn ($set) => $set->filter(fn ($p) => $p->billed - $p->paid > 0)->sortByDesc(fn ($p) => $p->billed - $p->paid);

        return [
            'kpi' => [
                // company revenue: the company's own share of profit (counted once a project is closed), less the expenses
                // that belong to no project
                'company_revenue' => round((float) ProjectShare::where('party', 'company')->sum('amount') - ProjectFinance::generalExpenses(), 2),
                'company_share' => round((float) ProjectShare::where('party', 'company')->sum('amount'), 2),
                'general_expenses' => ProjectFinance::generalExpenses(),
                'partners_profit' => round((float) ProjectShare::where('party', 'partner')->sum('amount'), 2),
                // every rupee received from clients so far
                'revenue_total' => ProjectFinance::receivedRupees(),
                'received_month' => $received($monthStart, now()),
                'received_prev' => $received($monthStart->copy()->subMonth(), $monthStart->copy()->subDay()),
                'outstanding' => round($activeRupee->sum(fn ($p) => max($p->billed - $p->paid, 0)), 2),
                'profit_realized' => round((float) Project::where('status', 'closed')->sum('final_profit'), 2),
                'profit_expected' => round($activeRupee->sum(fn ($p) => $p->billed - $p->expenses_total), 2),
                'company_balance' => Ledger::balance(),
                'owed_partners' => ProjectFinance::owedToPartners(),
                'active_projects' => $activeRupee->count(),
                'closed_projects' => Project::where('status', 'closed')->count(),
            ],
            'usd' => $this->usd($usdIds, $activeUsd, $monthStart),
            'months' => array_values(array_map(fn ($m) => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $m), $months)),
            // all money spent, by category (ads, subscriptions, tools, project costs…)
            'expense_kinds' => Expense::get(['category', 'amount'])->groupBy(fn ($e) => ServiceKinds::category($e->category))
                ->map(fn ($g, $k) => ['category' => $k, 'total' => round((float) $g->sum('amount'), 2)])->sortByDesc('total')->values(),
            'renewals' => ClientService::with('client:id,name')->whereNotNull('expires_on')->orderBy('expires_on')->get()->filter(fn ($s) => in_array($s->state, ['expired', 'soon']))->values(),
            // rupee projects first, then dollar ones: the two are never ranked against each other
            'top_balances' => $owing($activeRupee)->take(6)->map($balanceRow)->values()->concat($owing($activeUsd)->take(4)->map($balanceRow)->values())->values(),
            'recent_payments' => Payment::with('project.client')->latest('paid_at')->latest('id')->limit(7)->get()->map(fn ($p) => [
                'id' => $p->id, 'project_id' => $p->project_id, 'client' => $p->project->client->name, 'project' => $p->project->title,
                'amount' => $p->amount, 'pkr_amount' => $p->pkr_amount, 'currency' => $p->project->currency,
                'paid_at' => $p->paid_at->toDateString(), 'method' => $p->method,
            ]),
        ];
    }

    /** Dollar projects, for information: dollars billed and received, and the rupees that came in for them. */
    private function usd(array $usdIds, $activeUsd, $monthStart): array
    {
        $all = Payment::whereIn('project_id', $usdIds);
        $received = round((float) (clone $all)->sum('pkr_amount'), 2);
        $settled = round((float) (clone $all)->whereNotNull('pkr_amount')->sum('amount'), 2);

        return [
            'has' => $usdIds !== [],
            'billed' => round((float) ProjectItem::whereIn('project_id', $usdIds)->sum('amount'), 2),
            'received_usd' => round((float) (clone $all)->sum('amount'), 2),
            'received_pkr' => $received,
            'outstanding' => round($activeUsd->sum(fn ($p) => max($p->billed - $p->paid, 0)), 2),
            'rate' => $settled > 0 ? round($received / $settled, 2) : null,
            'active_projects' => $activeUsd->count(),
            'awaiting_pkr' => (clone $all)->whereNull('pkr_amount')->count(),
        ];
    }
}

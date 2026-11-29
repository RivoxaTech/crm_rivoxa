<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ClientController extends Controller
{
    private function rules(): array
    {
        return [
            'name' => 'required|string|max:160', 'contact_person' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:40', 'whatsapp' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:160', 'address' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:2000',
        ];
    }

    /**
     * Rupee projects add up in rupees; dollar projects stay in dollars, next to the rupees that actually arrived for them.
     * Projects need billed / paid / paid_pkr sums loaded.
     */
    private function totals(Collection $projects): array
    {
        $sum = fn (Collection $c, string $key) => round((float) $c->sum($key), 2);
        $open = fn (Collection $c) => round((float) $c->where('status', 'active')->sum(fn ($p) => $p->billed - $p->paid), 2);
        $pkr = $projects->filter(fn ($p) => $p->currency !== 'USD');
        $usd = $projects->filter(fn ($p) => $p->currency === 'USD');

        return [
            'billed' => $sum($pkr, 'billed'), 'paid' => $sum($pkr, 'paid'), 'balance' => $open($pkr),
            'usd' => [
                'projects' => $usd->count(), 'billed' => $sum($usd, 'billed'), 'paid' => $sum($usd, 'paid'),
                'balance' => $open($usd), 'received_pkr' => $sum($usd, 'paid_pkr'),
            ],
        ];
    }

    public function index(Request $request)
    {
        $clients = Client::query()
            ->when($request->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('phone', 'like', "%$s%")->orWhere('contact_person', 'like', "%$s%")))
            ->with(['projects' => fn ($q) => $q->withSum('items as billed', 'amount')->withSum('payments as paid', 'amount')->withSum('payments as paid_pkr', 'pkr_amount')])
            ->orderBy('name')->get();

        return $clients->map(fn ($c) => $c->only(['id', 'name', 'contact_person', 'phone', 'email']) + [
            'projects' => $c->projects->count(),
            'active' => $c->projects->where('status', 'active')->count(),
        ] + $this->totals($c->projects));
    }

    public function show(Client $client)
    {
        $projects = $client->projects()->withSum('items as billed', 'amount')->withSum('payments as paid', 'amount')->withSum('payments as paid_pkr', 'pkr_amount')
            ->withSum('expenses as expenses_total', 'amount')->latest('id')->get();

        return [
            'client' => $client,
            'projects' => $projects->map(fn ($p) => $p->toArray() + ['balance' => round((float) $p->billed - (float) $p->paid, 2)]),
            'totals' => $this->totals($projects),
        ];
    }

    public function store(Request $request)
    {
        return Client::create($request->validate($this->rules()));
    }

    public function update(Request $request, Client $client)
    {
        $client->update($request->validate($this->rules()));

        return $client;
    }

    public function destroy(Client $client)
    {
        if ($client->projects()->exists()) {
            abort(422, 'This client has projects. Delete or move them first.');
        }
        $client->delete();

        return response()->noContent();
    }
}

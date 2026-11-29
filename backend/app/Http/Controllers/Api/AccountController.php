<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountAdjustment;
use App\Services\Ledger;
use App\Services\ProjectFinance;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function show()
    {
        $entries = Ledger::entries();
        $balance = (float) ($entries->last()['balance'] ?? 0);

        return [
            'balance' => $balance,
            'total_in' => round((float) $entries->where('type', 'in')->sum('amount'), 2),
            'total_out' => round((float) $entries->where('type', 'out')->sum('amount'), 2),
            'owed_partners' => ProjectFinance::owedToPartners(),
            'entries' => $entries->reverse()->values(),
        ];
    }

    public function adjust(Request $request)
    {
        return AccountAdjustment::create($request->validate([
            'type' => 'required|in:deposit,withdrawal', 'amount' => 'required|numeric|gt:0',
            'adjusted_on' => 'required|date', 'note' => 'required|string|max:255',
        ]));
    }

    public function destroyAdjustment(AccountAdjustment $adjustment)
    {
        $adjustment->delete();

        return response()->noContent();
    }
}

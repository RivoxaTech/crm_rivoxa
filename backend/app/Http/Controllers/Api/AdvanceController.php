<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Models\PartnerAdvance;
use App\Models\Project;
use App\Services\ProjectFinance;
use App\Support\Money;
use Illuminate\Http\Request;

/**
 * A partner takes part of their profit before the project is closed (the client has not paid in full yet).
 * It leaves the company account straight away and, when the project closes, counts as already paid towards their share.
 */
class AdvanceController extends Controller
{
    public function store(Request $request, Project $project)
    {
        abort_if($project->isClosed(), 422, 'This project is closed. Pay the partner from the profit split instead.');
        $data = $request->validate([
            'partner_id' => 'required|exists:partners,id', 'amount' => 'required|numeric|gt:0',
            'given_on' => 'required|date', 'method' => 'required|in:bank,cash,easypaisa,jazzcash,cheque,other', 'note' => 'nullable|string|max:255',
        ]);

        $room = collect(ProjectController::advanceRoom($project, ProjectFinance::summary($project), Partner::orderBy('id')->pluck('name', 'id')->all()))
            ->firstWhere('partner_id', (int) $data['partner_id']);
        abort_if($data['amount'] > $room['available'] + 0.001, 422, 'Only '.Money::rs($room['available']).' of profit has been earned so far for this partner on this project.');

        return $project->advances()->create($data)->load('partner:id,name');
    }

    public function destroy(PartnerAdvance $advance)
    {
        abort_if($advance->project->isClosed(), 422, 'This project is closed, so the advance is already part of the partner share.');
        $advance->delete();

        return response()->noContent();
    }
}

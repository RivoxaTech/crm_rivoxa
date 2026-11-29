<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Expense;
use App\Models\PartnerAdvance;
use App\Models\Payment;
use App\Models\Payout;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * The company account is computed from source records, so it can never drift out of sync.
 * It is always in rupees and only holds money that was actually received or paid out. A USD project only touches it
 * with rupees: its payments count once the rupees received are entered. Expenses are the rupees really paid.
 */
class Ledger
{
    public static function entries(): Collection
    {
        $rows = collect();

        Payment::with('project.client')->get()->each(function ($p) use ($rows) {
            $note = '';
            $amount = $p->amount;
            if ($p->project->isUsd()) {
                if ($p->pkr_amount === null) {
                    return; // dollars invoiced, rupees not received yet: nothing in the bank
                }
                $amount = $p->pkr_amount;
                $note = ' · '.Money::usd($p->amount).' at '.number_format($p->pkr_amount / $p->amount, 2);
            }
            $rows->push([
                'date' => $p->paid_at->toDateString(), 'sort' => 1, 'id' => "pay-$p->id", 'type' => 'in', 'kind' => 'client_payment',
                'title' => 'Payment from '.$p->project->client->name, 'detail' => $p->project->title.($p->label ? ' · '.$p->label : '').$note,
                'amount' => $amount, 'project_id' => $p->project_id,
            ]);
        });

        // expenses are always the rupees that were really paid
        Expense::with('project', 'partner')->get()->each(function ($e) use ($rows) {
            $project = $e->project?->title;

            if ($e->paid_by === 'company') {
                $rows->push([
                    'date' => $e->spent_on->toDateString(), 'sort' => 2, 'id' => "exp-$e->id", 'type' => 'out',
                    'kind' => $e->project_id ? 'project_expense' : 'company_expense', 'title' => $e->title,
                    'detail' => ($project ? "$project · " : '').$e->reason, 'amount' => $e->amount, 'project_id' => $e->project_id,
                ]);
            } elseif ($e->reimbursed_on) {
                $rows->push([
                    'date' => $e->reimbursed_on->toDateString(), 'sort' => 3, 'id' => "rei-$e->id", 'type' => 'out', 'kind' => 'reimbursement',
                    'title' => 'Reimbursed '.($e->partner?->name ?? 'partner'), 'detail' => $e->title.' · '.$e->reason,
                    'amount' => $e->amount, 'project_id' => $e->project_id,
                ]);
            }
        });

        PartnerAdvance::with('partner', 'project')->get()->each(fn ($a) => $rows->push([
            'date' => $a->given_on->toDateString(), 'sort' => 4, 'id' => "adv-$a->id", 'type' => 'out', 'kind' => 'advance',
            'title' => 'Advance to '.$a->partner->name, 'detail' => $a->project->title.($a->note ? ' · '.$a->note : ''),
            'amount' => $a->amount, 'project_id' => $a->project_id,
        ]));

        Payout::with('partner', 'share.project')->get()->each(fn ($o) => $rows->push([
            'date' => $o->paid_on->toDateString(), 'sort' => 4, 'id' => "out-$o->id", 'type' => 'out', 'kind' => 'payout',
            'title' => 'Profit payout to '.$o->partner->name, 'detail' => (string) $o->share?->project?->title,
            'amount' => $o->amount, 'project_id' => $o->share?->project_id,
        ]));

        AccountAdjustment::all()->each(fn ($a) => $rows->push([
            'date' => $a->adjusted_on->toDateString(), 'sort' => 0, 'id' => "adj-$a->id", 'type' => $a->type === 'deposit' ? 'in' : 'out',
            'kind' => 'adjustment', 'title' => $a->type === 'deposit' ? 'Money added' : 'Money taken out', 'detail' => $a->note,
            'amount' => $a->amount, 'project_id' => null,
        ]));

        $balance = 0.0;

        return $rows->sortBy([['date', 'asc'], ['sort', 'asc'], ['id', 'asc']])->values()->map(function ($r) use (&$balance) {
            $balance = round($balance + ($r['type'] === 'in' ? $r['amount'] : -$r['amount']), 2);

            return $r + ['balance' => $balance];
        });
    }

    public static function balance(): float
    {
        return (float) (self::entries()->last()['balance'] ?? 0);
    }
}

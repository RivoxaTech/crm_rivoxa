<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\PartnerAdvance;
use App\Models\Payment;
use App\Models\Project;
use App\Models\ProjectShare;
use App\Support\Money;

/**
 * Money figures of one project.
 *
 * Expenses are always rupees: what was really paid.
 * PKR project: billed / paid / balance / profit are rupees.
 * USD project: billed / paid / balance are dollars. The `pkr` block holds the rupee side: what actually reached the
 * bank, the rate that gives (rupees received ÷ dollars they settled), the expenses (also shown in dollars at that
 * rate, for information only) and the profit. Profit that is shared out is always the rupee profit.
 */
class ProjectFinance
{
    /** Partner-paid expenses still waiting to be reimbursed, in rupees (optionally for one partner). */
    public static function owedExpenses(?int $partnerId = null): float
    {
        return round((float) Expense::where('paid_by', 'partner')->whereNull('reimbursed_on')
            ->when($partnerId, fn ($q, $id) => $q->where('partner_id', $id))->sum('amount'), 2);
    }

    /**
     * Expenses that belong to no project (a domain for the company itself, a subscription…), in rupees. They come off the
     * company's revenue. Project expenses are not counted here: they already reduce that project's profit.
     */
    public static function generalExpenses(): float
    {
        return round((float) Expense::whereNull('project_id')->sum('amount'), 2);
    }

    /**
     * Everything the company still has to pay its partners: profit shares not yet paid out, less what each partner already
     * took as an advance on open projects (a partner who is ahead owes nothing, and never reduces another's share),
     * plus expenses they paid from their own pocket.
     */
    public static function owedToPartners(): float
    {
        $unpaid = ProjectShare::where('party', 'partner')->get()->groupBy('partner_id')->map(fn ($g) => (float) $g->sum(fn ($s) => $s->amount - $s->paid_amount));
        $advanced = PartnerAdvance::whereHas('project', fn ($q) => $q->where('status', 'active'))->selectRaw('partner_id, SUM(amount) as total')->groupBy('partner_id')->pluck('total', 'partner_id');

        $owed = 0.0;
        foreach ($unpaid as $partnerId => $amount) {
            $owed += max($amount - (float) ($advanced[$partnerId] ?? 0), 0);
        }

        return round($owed + self::owedExpenses(), 2);
    }

    /**
     * Rupees received from clients, all of it in rupees: a rupee project's payments as they are, a dollar project's
     * payments at the rupees that actually arrived (nothing until they are entered).
     */
    public static function receivedRupees(?string $from = null, ?string $to = null): float
    {
        return round((float) Payment::join('projects', 'projects.id', '=', 'payments.project_id')
            ->when($from, fn ($q) => $q->where('payments.paid_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('payments.paid_at', '<=', $to))
            ->selectRaw("SUM(CASE WHEN projects.currency = 'USD' THEN COALESCE(payments.pkr_amount, 0) ELSE payments.amount END) as total")
            ->value('total'), 2);
    }

    public static function summary(Project $p): array
    {
        $cur = $p->currency ?: 'PKR';
        $billed = round((float) $p->items()->sum('amount'), 2);
        $paid = round((float) $p->payments()->sum('amount'), 2);
        $expenses = round((float) $p->expenses()->sum('amount'), 2);
        $balance = round($billed - $paid, 2);
        $pending = $p->items()->whereNull('amount')->count();
        $unreimbursed = $p->expenses()->where('paid_by', 'partner')->whereNull('reimbursed_on')->count();

        $pkr = $p->isUsd() ? self::rupeeSide($p, $billed, $expenses) : null;

        $blockers = [];
        if (! $p->items()->exists()) {
            $blockers[] = 'Add at least one item before closing.';
        }
        if ($pending) {
            $blockers[] = "$pending item(s) still waiting for the final amount (set the quantity or amount).";
        }
        if ($balance > 0) {
            $blockers[] = 'Client still owes '.Money::cur($balance, $cur).'.';
        } elseif ($balance < 0) {
            $blockers[] = 'Payments exceed the total by '.Money::cur(-$balance, $cur).'. Fix the payments or add an item.';
        }
        if ($pkr && $pkr['unconfirmed']) {
            $blockers[] = $pkr['unconfirmed'].' payment(s) are missing the rupees received. Enter the PKR amount for each, so the rate is known.';
        }
        if ($unreimbursed) {
            $blockers[] = "$unreimbursed partner expense(s) not yet reimbursed from the company account.";
        }

        // profit made so far, in rupees: what is in hand minus what was spent. Partners can draw an advance against it.
        $realized = $pkr ? $pkr['profit'] : round($paid - $expenses, 2);

        return [
            'currency' => $cur,
            'billed' => $billed, 'paid' => $paid, 'balance' => $balance,
            'expenses' => $expenses,                                   // rupees
            'profit' => $pkr ? ($pkr['expected_profit'] ?? 0.0) : round($billed - $expenses, 2), // rupees, once the quote is paid
            'realized' => $realized,
            'pkr' => $pkr,
            'pending_items' => $pending, 'unreimbursed' => $unreimbursed,
            'blockers' => $blockers, 'can_close' => ! $p->isClosed() && $blockers === [],
        ];
    }

    /** @return array{rate:?float,received:float,settled_usd:float,unconfirmed:int,expenses:float,expenses_usd:?float,profit:float,expected_profit:?float} */
    private static function rupeeSide(Project $p, float $billed, float $expenses): array
    {
        $confirmed = $p->payments()->whereNotNull('pkr_amount');
        $received = round((float) (clone $confirmed)->sum('pkr_amount'), 2);
        $settled = round((float) (clone $confirmed)->sum('amount'), 2);
        $rate = $settled > 0 ? $received / $settled : null;

        return [
            'rate' => $rate !== null ? round($rate, 4) : null,
            'received' => $received,
            'settled_usd' => $settled,
            'unconfirmed' => $p->payments()->whereNull('pkr_amount')->count(),
            'expenses' => $expenses,
            // the dollar value of what was spent, known once rupees have come in: for display only
            'expenses_usd' => $rate !== null ? round($expenses / $rate, 2) : null,
            // what is really in hand: rupees received minus the costs
            'profit' => round($received - $expenses, 2),
            // what it will be once the whole quote is paid at this rate
            'expected_profit' => $rate !== null ? round($billed * $rate - $expenses, 2) : null,
        ];
    }

    /**
     * Revenue, expenses and profit in rupees: the numbers frozen on closing and shared between partners.
     *
     * @return array{revenue:float,expenses:float,profit:float,rate:?float}
     */
    public static function rupeeFigures(array $summary): array
    {
        if ($pkr = $summary['pkr']) {
            return ['revenue' => $pkr['received'], 'expenses' => $pkr['expenses'], 'profit' => $pkr['profit'], 'rate' => $pkr['rate']];
        }

        return ['revenue' => $summary['billed'], 'expenses' => $summary['expenses'], 'profit' => $summary['profit'], 'rate' => null];
    }
}

<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Partner;
use App\Models\Project;
use App\Models\User;
use App\Services\Ledger;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * A $560 project: website $500 and a domain sold for $60. The domain really cost Rs 10,000 (expenses are rupees).
 * Rupees arrive in two payments.
 */
class UsdProjectTest extends TestCase
{
    // each test boots a fresh in-memory sqlite database; migrating directly avoids needing Mockery (dev-only)
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate');
    }

    private function setUpProject(string $currency, float $domainCost = 10000): array
    {
        $this->actingAs(User::factory()->create());
        Partner::create(['name' => 'Usman']);
        Partner::create(['name' => 'Mahrose']);
        $client = Client::create(['name' => 'Acme Inc']);

        $id = $this->postJson('/api/projects', [
            'client_id' => $client->id, 'title' => 'Acme website', 'type' => 'one_time', 'split_mode' => 'half', 'currency' => $currency,
            'items' => [
                ['name' => 'Website', 'kind' => 'Web', 'billing' => 'fixed', 'unit_price' => 500, 'cost' => 0],
                ['name' => 'Domain', 'kind' => 'Domain', 'billing' => 'fixed', 'unit_price' => 60, 'cost' => $domainCost],
            ],
        ])->assertSuccessful()->json('project.id');

        return [$client, Project::findOrFail($id)];
    }

    private function pay(Project $p, float $amount, ?float $pkr, ?string $date = null)
    {
        return $this->postJson("/api/projects/{$p->id}/payments", ['amount' => $amount, 'pkr_amount' => $pkr, 'method' => 'bank', 'paid_at' => $date ?? now()->toDateString()]);
    }

    public function test_project_defaults_to_pkr_and_keeps_rupee_behaviour(): void
    {
        [, $p] = $this->setUpProject('PKR', 40);
        $this->assertSame('PKR', $p->currency);
        $this->pay($p, 560, null)->assertSuccessful();

        $s = $this->getJson("/api/projects/{$p->id}")->json('summary');
        $this->assertSame('PKR', $s['currency']);
        $this->assertNull($s['pkr']);
        $this->assertSame(0.0, (float) $s['balance']);
        $this->assertSame(520.0, (float) $s['profit']);
        $this->assertSame(520.0, Ledger::balance());
    }

    public function test_dollar_project_uses_the_rate_from_the_rupees_received(): void
    {
        [, $p] = $this->setUpProject('USD');
        $this->assertSame('USD', $p->currency);

        // the domain was paid for in rupees: it leaves the account straight away, no rate needed
        $this->assertSame(-10000.0, Ledger::balance());

        $this->pay($p, 280, 71000)->assertSuccessful();
        $s = $this->getJson("/api/projects/{$p->id}")->json('summary');
        $this->assertSame(280.0, (float) $s['balance']);
        $this->assertEqualsWithDelta(253.5714, $s['pkr']['rate'], 0.0001);
        $this->assertEqualsWithDelta(10000.0, $s['pkr']['expenses'], 0.01);
        $this->assertEqualsWithDelta(39.44, $s['pkr']['expenses_usd'], 0.01);   // dollar value, for information

        // the second payment arrives without its rupees: the project cannot close, and the bank only knows the first
        $this->pay($p, 280, null)->assertSuccessful();
        $this->postJson("/api/projects/{$p->id}/close")->assertStatus(422);
        $this->assertEqualsWithDelta(71000 - 10000, Ledger::balance(), 0.01);

        // rupees confirmed: 142,000 / 560
        $second = $p->payments()->whereNull('pkr_amount')->first();
        $this->postJson("/api/payments/{$second->id}", ['amount' => 280, 'pkr_amount' => 71000, 'method' => 'bank', 'paid_at' => now()->toDateString()])->assertSuccessful();

        $s = $this->getJson("/api/projects/{$p->id}")->json('summary');
        $this->assertSame(560.0, (float) $s['billed']);
        $this->assertSame(0.0, (float) $s['balance']);
        $this->assertEqualsWithDelta(142000.0, $s['pkr']['received'], 0.01);
        $this->assertEqualsWithDelta(132000.0, $s['pkr']['profit'], 0.01);      // rupees received - rupees spent
        $this->assertTrue($s['can_close']);

        $this->postJson("/api/projects/{$p->id}/close")->assertSuccessful();
        $p->refresh();
        $this->assertEqualsWithDelta(132000.0, $p->final_profit, 0.01);
        $this->assertEqualsWithDelta(142000.0, $p->final_revenue, 0.01);
        $this->assertEqualsWithDelta(253.5714, $p->final_rate, 0.0001);

        // profit is shared in rupees: partners 25% each, company 50%
        $this->assertEqualsWithDelta(33000.0, (float) $p->shares()->where('party', 'partner')->first()->amount, 0.01);
        $this->assertEqualsWithDelta(66000.0, (float) $p->shares()->where('party', 'company')->first()->amount, 0.01);
        $this->assertEqualsWithDelta(132000.0, Ledger::balance(), 0.01);

        // company revenue is the company's own share, counted only now that the project is closed
        $d = $this->getJson('/api/dashboard')->json();
        $this->assertEqualsWithDelta(66000.0, $d['kpi']['company_revenue'], 0.01);
        $this->assertEqualsWithDelta(66000.0, $d['kpi']['partners_profit'], 0.01);
    }

    public function test_company_revenue_is_in_rupees_and_dollar_balances_stay_apart(): void
    {
        [$client, $usd] = $this->setUpProject('USD');
        $this->pay($usd, 280, 71000)->assertSuccessful();

        $d = $this->getJson('/api/dashboard')->assertSuccessful()->json();
        $this->assertSame(0.0, (float) $d['kpi']['company_revenue']);              // nothing closed yet: no confirmed profit
        $this->assertEqualsWithDelta(71000.0, $d['kpi']['revenue_total'], 0.01);   // rupees that arrived, not dollars
        $this->assertEqualsWithDelta(71000.0, $d['kpi']['received_month'], 0.01);
        $this->assertSame(0.0, (float) $d['kpi']['outstanding']);                  // the $280 balance is not rupees
        $this->assertTrue($d['usd']['has']);
        $this->assertSame(280.0, (float) $d['usd']['outstanding']);
        $this->assertSame(280.0, (float) $d['usd']['received_usd']);
        $this->assertEqualsWithDelta(71000.0, $d['usd']['received_pkr'], 0.01);

        $c = collect($this->getJson('/api/clients')->json())->firstWhere('id', $client->id);
        $this->assertSame(0.0, (float) $c['billed']);
        $this->assertSame(560.0, (float) $c['usd']['billed']);
        $this->assertSame(280.0, (float) $c['usd']['paid']);
        $this->assertEqualsWithDelta(71000.0, $c['usd']['received_pkr'], 0.01);
    }

    public function test_invoice_is_in_dollars_and_never_mentions_rupees_received(): void
    {
        [, $p] = $this->setUpProject('USD');
        $this->pay($p, 280, 71000)->assertSuccessful();

        $preview = $this->getJson("/api/projects/{$p->id}/invoice-preview")->assertSuccessful()->json('snapshot');
        $this->assertSame('USD', $preview['currency']);
        $this->assertSame(560.0, (float) $preview['subtotal']);
        $this->assertSame(280.0, (float) $preview['balance']);
        $this->assertStringContainsString('$280', $preview['payment_record']);
        $this->assertStringNotContainsString('Rs', $preview['payment_record']);

        $id = $this->postJson("/api/projects/{$p->id}/invoices", ['issue_date' => '2026-11-22', 'payment_terms' => 'Due on receipt'])->assertSuccessful()->json('id');
        $this->get("/api/invoices/$id/pdf")->assertSuccessful()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_currency_cannot_be_changed_after_creation(): void
    {
        [$client, $p] = $this->setUpProject('USD');
        $this->putJson("/api/projects/{$p->id}", ['client_id' => $client->id, 'title' => 'Renamed', 'type' => 'one_time', 'split_mode' => 'half', 'currency' => 'PKR'])->assertSuccessful();

        $this->assertSame('USD', $p->fresh()->currency);
        $this->assertSame('Renamed', $p->fresh()->title);
    }

    public function test_partner_can_draw_profit_earned_so_far_and_the_rest_is_paid_when_the_project_closes(): void
    {
        [, $p] = $this->setUpProject('PKR', 40);
        [$usman] = Partner::orderBy('id')->get();
        $this->pay($p, 300, null)->assertSuccessful();   // 300 in, 40 spent: 260 profit so far, 65 for each partner (25%)

        $room = collect($this->getJson("/api/projects/{$p->id}")->json('advance_room'))->firstWhere('partner_id', $usman->id);
        $this->assertSame(65.0, (float) $room['available']);

        $advance = fn (float $amount) => $this->postJson("/api/projects/{$p->id}/advances", ['partner_id' => $usman->id, 'amount' => $amount, 'given_on' => now()->toDateString(), 'method' => 'cash']);
        $advance(66)->assertStatus(422);                 // more than has been earned
        $advance(65)->assertSuccessful();
        $advance(1)->assertStatus(422);                  // nothing left to draw until more arrives
        $this->assertSame(260.0 - 65.0, Ledger::balance());   // it left the company account right away

        // it comes off what the partner is owed straight away, and nobody else's share changes
        $partner = $this->getJson("/api/partners/{$usman->id}")->json('partner');
        $this->assertSame(65.0, (float) $partner['advanced_open']);
        $this->assertSame(-65.0, (float) $partner['unpaid']);
        $other = collect($this->getJson('/api/partners')->json())->firstWhere('id', '!=', $usman->id);
        $this->assertSame(0.0, (float) $other['unpaid']);

        // the client pays the rest and the project closes: profit 520, 130 each, 65 of it already taken
        $this->pay($p, 260, null)->assertSuccessful();
        $this->postJson("/api/projects/{$p->id}/close")->assertSuccessful();
        $share = $p->shares()->where('partner_id', $usman->id)->first();
        $this->assertSame(130.0, (float) $share->amount);
        $this->assertSame(65.0, (float) $share->paid_amount);
        $this->assertSame(65.0, $share->remaining());
        $partner = $this->getJson("/api/partners/{$usman->id}")->json('partner');
        $this->assertSame(0.0, (float) $partner['advanced_open']);          // settled into the share
        $this->assertSame(65.0, (float) $partner['unpaid']);                // 130 earned - 65 already taken

        // the account is charged once for the advance, and not again when the share is settled
        $this->assertSame(520.0 - 65.0, Ledger::balance());
        $this->postJson("/api/shares/{$share->id}/payouts", ['amount' => 65, 'paid_on' => now()->toDateString(), 'method' => 'bank'])->assertSuccessful();
        $this->assertSame(520.0 - 130.0, Ledger::balance());

        $this->postJson("/api/projects/{$p->id}/reopen")->assertStatus(422);   // a payout was made
    }

    public function test_expenses_without_a_project_come_off_company_revenue(): void
    {
        [, $p] = $this->setUpProject('PKR', 40);   // 560 billed, 40 cost: profit 520, company 50% = 260
        $this->pay($p, 560, null)->assertSuccessful();
        $this->postJson("/api/projects/{$p->id}/close")->assertSuccessful();
        $expense = fn (?int $project, float $amount) => $this->postJson('/api/expenses', ['project_id' => $project, 'title' => 'Domain', 'reason' => 'rivoxa.tech', 'amount' => $amount, 'spent_on' => now()->toDateString(), 'paid_by' => 'company']);

        $this->assertEqualsWithDelta(260.0, $this->getJson('/api/dashboard')->json('kpi.company_revenue'), 0.01);

        $expense(null, 100)->assertSuccessful();   // belongs to no project: reduces the company's revenue
        $kpi = $this->getJson('/api/dashboard')->json('kpi');
        $this->assertEqualsWithDelta(160.0, $kpi['company_revenue'], 0.01);
        $this->assertEqualsWithDelta(260.0, $kpi['company_share'], 0.01);
        $this->assertEqualsWithDelta(100.0, $kpi['general_expenses'], 0.01);
        $this->assertEqualsWithDelta(520.0 - 100.0, Ledger::balance(), 0.01);   // the cash still left the account

        // charged to an open project instead: it is that project's cost, and company revenue is untouched
        [, $other] = $this->setUpProject('PKR', 0);
        $expense($other->id, 30)->assertSuccessful();
        $this->assertSame(30.0, (float) $this->getJson("/api/projects/{$other->id}")->json('summary.expenses'));
        $this->assertEqualsWithDelta(160.0, $this->getJson('/api/dashboard')->json('kpi.company_revenue'), 0.01);
    }

    public function test_advances_are_for_open_projects_and_can_be_removed(): void
    {
        [, $p] = $this->setUpProject('PKR', 40);
        [$usman] = Partner::orderBy('id')->get();
        $this->pay($p, 300, null);

        $id = $this->postJson("/api/projects/{$p->id}/advances", ['partner_id' => $usman->id, 'amount' => 20, 'given_on' => now()->toDateString(), 'method' => 'bank'])->assertSuccessful()->json('id');
        $this->deleteJson("/api/advances/$id")->assertSuccessful();
        $this->assertSame(260.0, Ledger::balance());
    }
}

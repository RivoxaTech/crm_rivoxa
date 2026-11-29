<?php

namespace Tests\Feature;

use App\Models\CatalogService;
use App\Models\Client;
use App\Models\ClientService;
use App\Models\Expense;
use App\Models\Partner;
use App\Models\Project;
use App\Models\User;
use App\Services\ServiceKinds;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Domains and hosting are recorded where they are sold (the project item), never from the client page. */
class DomainHostingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate');
        ServiceKinds::forget();
        $this->actingAs(User::factory()->create());
        Partner::create(['name' => 'Usman']);
        CatalogService::create(['name' => 'Domain Registration', 'kind' => 'Domain Registration', 'billing' => 'fixed', 'tracks' => 'domain']);
        CatalogService::create(['name' => 'Server & Hosting', 'kind' => 'Server & Hosting', 'billing' => 'fixed', 'tracks' => 'hosting']);
    }

    private function project(array $items): Project
    {
        $client = Client::create(['name' => 'Acme']);
        $id = $this->postJson('/api/projects', ['client_id' => $client->id, 'title' => 'Site', 'type' => 'one_time', 'split_mode' => 'half', 'items' => $items])->assertSuccessful()->json('project.id');

        return Project::findOrFail($id);
    }

    private function domainItem(array $extra = []): array
    {
        return ['name' => 'Domain Registration', 'kind' => 'Domain Registration', 'billing' => 'fixed', 'unit_price' => 15700, 'cost' => 12700] + $extra;
    }

    public function test_domain_details_given_with_the_item_become_a_record_linked_to_it(): void
    {
        $p = $this->project([$this->domainItem(['service' => ['name' => 'acme.com', 'provider' => 'Hostinger', 'purchased_on' => '2026-11-01', 'expires_on' => '2029-10-31']])]);

        $s = ClientService::firstOrFail();
        $this->assertSame('domain', $s->kind);
        $this->assertSame('acme.com', $s->name);
        $this->assertSame($p->client_id, $s->client_id);
        $this->assertSame($p->items()->first()->id, $s->project_item_id);
        $this->assertSame('acme.com', $this->getJson("/api/projects/{$p->id}")->json('items.0.service.name'));
        $this->assertCount(1, $this->getJson('/api/renewals')->json());
    }

    public function test_details_are_optional_and_follow_the_item(): void
    {
        $p = $this->project([$this->domainItem()]);
        $this->assertSame(0, ClientService::count());                       // nothing typed: no record

        $item = $p->items()->first();
        $payload = $this->domainItem(['service' => ['name' => 'acme.com']]);
        $this->putJson("/api/items/{$item->id}", $payload)->assertSuccessful();
        $this->assertSame(1, ClientService::count());

        $this->putJson("/api/items/{$item->id}", $this->domainItem(['service' => ['name' => 'acme.pk', 'provider' => 'PKNIC']]))->assertSuccessful();
        $this->assertSame(1, ClientService::count());                       // edited in place, not duplicated
        $this->assertSame('PKNIC', ClientService::first()->provider);

        $this->deleteJson("/api/items/{$item->id}")->assertSuccessful();
        $this->assertSame(0, ClientService::count());                       // sold line gone, record gone
    }

    public function test_other_services_ignore_domain_details(): void
    {
        $p = $this->project([['name' => 'Website', 'kind' => 'Website Development', 'billing' => 'fixed', 'unit_price' => 100, 'cost' => 0, 'service' => ['name' => 'x.com']]]);
        $this->assertSame(0, ClientService::count());
    }

    public function test_domain_costs_are_one_expense_category_however_the_line_was_named(): void
    {
        $this->project([$this->domainItem()]);
        $this->project([['name' => 'Domain', 'kind' => 'domain', 'billing' => 'fixed', 'unit_price' => 100, 'cost' => 300]]);   // old-style line kind
        $this->project([['name' => 'Hosting', 'kind' => 'Server & Hosting', 'billing' => 'fixed', 'unit_price' => 100, 'cost' => 50]]);
        Expense::create(['title' => 'Facebook ads', 'reason' => 'Ads', 'category' => 'Ads', 'amount' => 70, 'spent_on' => now(), 'paid_by' => 'company']);

        $kinds = collect($this->getJson('/api/dashboard')->json('expense_kinds'))->pluck('total', 'category');
        $this->assertSame(13000.0, (float) $kinds['domain']);
        $this->assertSame(50.0, (float) $kinds['hosting']);
        $this->assertSame(70.0, (float) $kinds['ads']);
        $this->assertCount(3, $kinds);
    }

    public function test_clients_no_longer_carry_domain_records_and_cannot_add_them(): void
    {
        $client = Client::create(['name' => 'Acme']);
        $this->assertArrayNotHasKey('services', $this->getJson("/api/clients/{$client->id}")->json());
        $this->postJson('/api/renewals', ['client_id' => $client->id, 'kind' => 'domain', 'name' => 'x.com'])->assertStatus(405);
    }
}

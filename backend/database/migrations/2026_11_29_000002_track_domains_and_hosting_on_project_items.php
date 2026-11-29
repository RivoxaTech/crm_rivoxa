<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Domains and hosting are recorded when they are quoted in a project, not from the client page.
 * - catalog_services.tracks marks the services that are a domain or hosting (set for the existing ones by name);
 * - client_services.project_item_id links a domain/hosting record to the project line that sold it;
 * - expense categories of project costs are made consistent ("Domain Registration" and "domain" become "domain").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_services', fn (Blueprint $t) => $t->string('tracks', 10)->nullable()->after('kind')); // domain | hosting
        Schema::table('client_services', fn (Blueprint $t) => $t->foreignId('project_item_id')->nullable()->after('project_id')->constrained('project_items')->cascadeOnDelete());

        $guess = function (string $s) {
            $k = mb_strtolower($s);

            return str_contains($k, 'domain') ? 'domain' : (str_contains($k, 'hosting') || str_contains($k, 'server') ? 'hosting' : null);
        };

        foreach (DB::table('catalog_services')->get(['id', 'name']) as $c) {
            DB::table('catalog_services')->where('id', $c->id)->update(['tracks' => $guess($c->name)]);
        }

        // a domain/hosting record that was typed in for a project: link it to that project's matching line
        foreach (DB::table('client_services')->whereNotNull('project_id')->whereNull('project_item_id')->get() as $s) {
            $item = DB::table('project_items')->where('project_id', $s->project_id)->get(['id', 'kind'])
                ->first(fn ($i) => $guess((string) $i->kind) === $s->kind && ! DB::table('client_services')->where('project_item_id', $i->id)->exists());
            if ($item) {
                DB::table('client_services')->where('id', $s->id)->update(['project_item_id' => $item->id]);
            }
        }

        foreach (DB::table('expenses')->whereNotNull('project_item_id')->get(['id', 'project_item_id']) as $e) {
            $kind = (string) DB::table('project_items')->where('id', $e->project_item_id)->value('kind');
            $category = $guess($kind) ?? (['website' => 'website development', 'images' => 'image resizing & logo changes', 'addon' => 'add-on'][mb_strtolower($kind)] ?? mb_strtolower($kind));
            DB::table('expenses')->where('id', $e->id)->update(['category' => $category]);
        }
    }

    public function down(): void
    {
        Schema::table('client_services', function (Blueprint $t) {
            $t->dropConstrainedForeignId('project_item_id');
        });
        Schema::table('catalog_services', fn (Blueprint $t) => $t->dropColumn('tracks'));
    }
};

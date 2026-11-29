<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Partner advances: money handed to a partner out of the company account against a project's profit before the
 *    project is closed. On closing, the advance counts as already paid towards that partner's share.
 * 2. Expenses are always rupees now (what was really paid). Expenses that were entered in dollars on a USD project
 *    are converted once, at that project's rate, so nothing is left in the wrong currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_advances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('partner_id')->constrained()->cascadeOnDelete();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->decimal('amount', 14, 2);
            $t->date('given_on');
            $t->string('method', 20)->default('bank');
            $t->string('note')->nullable();
            $t->timestamps();
        });

        $rates = DB::table('payments')->whereNotNull('pkr_amount')->selectRaw('project_id, SUM(amount) as usd, SUM(pkr_amount) as pkr')->groupBy('project_id')->get()
            ->filter(fn ($r) => $r->usd > 0)->mapWithKeys(fn ($r) => [$r->project_id => $r->pkr / $r->usd]);
        foreach (DB::table('projects')->where('currency', 'USD')->pluck('id') as $id) {
            if ($rate = $rates[$id] ?? null) {
                DB::table('expenses')->where('project_id', $id)->update(['amount' => DB::raw('ROUND(amount * '.(float) $rate.', 2)')]);
                DB::table('project_items')->where('project_id', $id)->update(['cost' => DB::raw('ROUND(cost * '.(float) $rate.', 2)')]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_advances');
    }
};

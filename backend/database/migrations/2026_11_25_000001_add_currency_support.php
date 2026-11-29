<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projects can be billed in USD. Items, invoices, payments and expenses of a USD project are kept in dollars;
 * the rupees actually received (payments.pkr_amount) give the project its own rate, which is used to turn
 * dollar expenses into rupees for profit. Existing projects stay PKR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $t) {
            $t->string('currency', 3)->default('PKR')->after('type');   // PKR | USD
            $t->decimal('final_rate', 14, 4)->nullable()->after('final_profit'); // PKR per USD, frozen when a USD project closes
        });

        Schema::table('payments', function (Blueprint $t) {
            $t->decimal('pkr_amount', 14, 2)->nullable()->after('amount');      // USD projects: rupees that reached the bank
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('pkr_amount'));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn(['currency', 'final_rate']));
    }
};

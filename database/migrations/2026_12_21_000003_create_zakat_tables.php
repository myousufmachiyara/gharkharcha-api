<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zakat calculator (PDF page 22): what the household owns for one zakat year,
 * and the zakat paid in pieces during that year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zakat_years', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->bigInteger('cash_at_home')->default(0);
            $table->bigInteger('bank_and_wallets')->default(0);
            $table->bigInteger('committee_paid')->nullable();   // null = fill from the app
            $table->bigInteger('gold_silver')->default(0);
            $table->bigInteger('business_stock')->default(0);
            $table->bigInteger('lent_to_others')->nullable();   // null = fill from the app
            $table->bigInteger('debts_due')->nullable();        // null = fill from the app
            $table->bigInteger('silver_rate_per_tola')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['household_id', 'year']);
        });

        Schema::create('zakat_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('zakat_year_id')->constrained('zakat_years')->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->date('paid_on');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zakat_payments');
        Schema::dropIfExists('zakat_years');
    }
};

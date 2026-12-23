<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved utility bills: K-Electric, SSGC, KW&SC water, internet. The family
 * saves the consumer number and due day once; the app reminds them before
 * the due date, and a paid bill goes into Kharcha as an expense.
 * (Fetching the bill amount and paying it in the app needs a 1LINK/1BILL
 * partner and comes in V5.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('utility_bills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);          // ke, ssgc, kwsc, ptcl, other
            $table->string('kind', 20);              // electricity, gas, water, internet
            $table->string('nickname', 40)->nullable();
            $table->string('consumer_number', 30);
            $table->unsignedTinyInteger('due_day');
            $table->bigInteger('usual_amount')->nullable();
            $table->unsignedTinyInteger('remind_days_before')->default(3);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('utility_bill_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('utility_bill_id')->constrained('utility_bills')->cascadeOnDelete();
            $table->char('month', 7);                // Y-m the bill is for
            $table->bigInteger('amount');
            $table->date('paid_on');
            $table->foreignUuid('expense_id')->nullable()->constrained('expenses')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['utility_bill_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utility_bill_payments');
        Schema::dropIfExists('utility_bills');
    }
};

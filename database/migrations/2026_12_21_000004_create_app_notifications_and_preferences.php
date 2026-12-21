<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In-app notifications (PDF page 29) and per-user settings (page 30).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);          // loan_due, income_late, budget, yearly_cost, committee, report
            $table->string('level', 10);         // danger | warning | info | good
            $table->string('title');
            $table->string('body')->nullable();
            $table->string('action', 30)->nullable(); // where the app opens
            $table->string('dedupe_key');        // the same alert is never created twice
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['household_id', 'dedupe_key']);
            $table->index(['household_id', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('preferences')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_notifications');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('preferences');
        });
    }
};

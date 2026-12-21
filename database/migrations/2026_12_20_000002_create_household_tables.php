<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GharKharcha Version 1 data.
 *
 * Rules
 *  - Everything belongs to a household (household_id on every table).
 *  - Every row records who added it (created_by), so Family sync in V4
 *    needs no rebuild.
 *  - Money is whole rupees (bigInteger). The app never shows decimals.
 *  - Rows are soft-deleted (deleted_at) for offline sync later.
 */
return new class extends Migration
{
    public const BUDGET_GROUPS = [
        'rent', 'groceries_daily', 'bills', 'school', 'transport',
        'health', 'other', 'savings', 'buffer',
    ];

    public const INCOME_TYPES = [
        'salary', 'part_time', 'daily_wages', 'freelance', 'business', 'rental',
        'investment', 'pension', 'remittance', 'farming', 'govt_support', 'bonus_gift',
    ];

    public const PAYMENT_METHODS = [
        'cash', 'jazzcash', 'easypaisa', 'card', 'bank', 'khata', 'other',
    ];

    public function up(): void
    {
        // ---------------------------------------------------------------
        // Households and members
        // ---------------------------------------------------------------
        Schema::create('households', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->default('My household');
            $table->string('city')->default('Karachi');
            $table->string('area')->nullable();
            $table->enum('plan', ['free', 'family'])->default('free');
            $table->timestamp('plan_renews_at')->nullable();
            $table->unsignedTinyInteger('salary_day')->nullable();
            $table->bigInteger('monthly_income_estimate')->default(0);
            $table->unsignedSmallInteger('adults_count')->default(1);
            $table->unsignedSmallInteger('children_count')->default(0);
            $table->unsignedSmallInteger('elders_count')->default(0);
            $table->enum('food_preference', ['meat_3x', 'less_meat', 'vegetarian'])->default('meat_3x');
            $table->boolean('diabetic_friendly')->default(false);
            $table->json('shop_types')->nullable();
            $table->enum('language', ['en', 'ur', 'roman_ur'])->default('en');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // People in the house. A member may or may not have a login (user_id).
        Schema::create('household_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('display_name');
            $table->enum('age_group', ['adult', 'child', 'elder'])->default('adult');
            $table->enum('role', ['admin', 'earner', 'member', 'child'])->default('member');
            $table->boolean('is_earner')->default(false);
            $table->enum('status', ['home', 'away'])->default('home');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['household_id', 'user_id']);
        });

        // ---------------------------------------------------------------
        // Categories and budgets
        // ---------------------------------------------------------------
        Schema::create('categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->nullable()->constrained()->cascadeOnDelete(); // null = built-in
            $table->string('key')->nullable();
            $table->string('name_en');
            $table->string('name_ur');
            $table->enum('budget_group', self::BUDGET_GROUPS);
            $table->string('icon')->default('receipt');
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['household_id', 'key']);
        });

        Schema::create('budget_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->enum('budget_group', self::BUDGET_GROUPS);
            $table->bigInteger('monthly_amount')->default(0);
            $table->timestamps();
            $table->unique(['household_id', 'budget_group']);
        });

        // ---------------------------------------------------------------
        // Income
        // ---------------------------------------------------------------
        Schema::create('income_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->nullable()->constrained('household_members')->nullOnDelete();
            $table->enum('type', self::INCOME_TYPES);
            $table->string('label');
            $table->bigInteger('expected_amount')->default(0);
            $table->bigInteger('safe_amount')->nullable(); // for "varies": budget the low month
            $table->enum('frequency', ['daily', 'weekly', 'monthly', 'yearly', 'varies', 'once'])->default('monthly');
            $table->unsignedTinyInteger('due_day')->nullable();
            $table->boolean('is_after_tax')->default(true);
            $table->boolean('remind_if_late')->default(false);
            $table->string('payer_name')->nullable(); // tenant, client, sender
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('income_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('source_id')->nullable()->constrained('income_sources')->nullOnDelete();
            $table->foreignUuid('member_id')->nullable()->constrained('household_members')->nullOnDelete();
            $table->bigInteger('amount');
            $table->date('received_on');
            $table->unsignedTinyInteger('spread_months')->default(1); // remittance over 3 months
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['household_id', 'received_on']);
        });

        // ---------------------------------------------------------------
        // Expenses
        // ---------------------------------------------------------------
        Schema::create('expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('category_id')->constrained();
            $table->foreignUuid('member_id')->nullable()->constrained('household_members')->nullOnDelete();
            $table->bigInteger('amount');
            $table->date('spent_on');
            $table->enum('payment_method', self::PAYMENT_METHODS)->default('cash');
            $table->string('note')->nullable();
            $table->boolean('is_personal')->default(false); // V4: family sees only that it happened
            $table->enum('source', ['manual', 'receipt', 'sms', 'order'])->default('manual');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['household_id', 'spent_on']);
            $table->index(['household_id', 'category_id']);
        });

        // ---------------------------------------------------------------
        // Bachat: savings goals and committees
        // ---------------------------------------------------------------
        Schema::create('savings_goals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->enum('kind', ['goal', 'emergency'])->default('goal');
            $table->bigInteger('target_amount');
            $table->date('target_date')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('goal_contributions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('goal_id')->constrained('savings_goals')->cascadeOnDelete();
            $table->bigInteger('amount'); // negative = withdrawal
            $table->date('contributed_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('committees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->string('name')->default('Committee');
            $table->bigInteger('monthly_amount');
            $table->unsignedSmallInteger('members_count');
            $table->date('start_month');
            $table->date('payout_month')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('committee_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('committee_id')->constrained()->cascadeOnDelete();
            $table->date('for_month');
            $table->bigInteger('amount');
            $table->date('paid_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['committee_id', 'for_month']);
        });

        // ---------------------------------------------------------------
        // Udhaar, qist and loans
        // ---------------------------------------------------------------
        Schema::create('loans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['shop_udhaar', 'qist', 'personal_loan', 'bank_loan']);
            $table->enum('direction', ['i_owe', 'owed_to_me'])->default('i_owe');
            $table->string('counterparty'); // Bismillah General Store, Mamu, Refrigerator
            $table->bigInteger('principal');
            $table->bigInteger('monthly_payment')->nullable();
            $table->unsignedSmallInteger('installments_total')->nullable();
            $table->unsignedTinyInteger('due_day')->nullable();
            $table->date('clear_by')->nullable();
            $table->enum('status', ['active', 'closed'])->default('active');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('loan_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('loan_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->date('paid_on');
            $table->enum('payment_method', self::PAYMENT_METHODS)->default('cash');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        // ---------------------------------------------------------------
        // Yearly planner: Qurbani, school admission, winter clothes
        // ---------------------------------------------------------------
        Schema::create('yearly_costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->bigInteger('amount');
            $table->date('due_date');
            $table->bigInteger('saved_amount')->default(0);
            $table->boolean('repeats_yearly')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->addPostgresChecks();
    }

    /**
     * Extra safety rules that PostgreSQL enforces even if the API has a bug.
     * Skipped on SQLite (used by the test suite).
     */
    private function addPostgresChecks(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $checks = [
            'households' => [
                'monthly_income_estimate >= 0',
                'salary_day between 1 and 31',
            ],
            'budget_lines' => ['monthly_amount >= 0'],
            'income_sources' => ['expected_amount >= 0', 'due_day between 1 and 31'],
            'income_entries' => ['amount > 0', 'spread_months between 1 and 24'],
            'expenses' => ['amount > 0'],
            'savings_goals' => ['target_amount > 0'],
            'goal_contributions' => ['amount <> 0'],
            'committees' => ['monthly_amount > 0', 'members_count between 2 and 100'],
            'committee_payments' => ['amount > 0'],
            'loans' => ['principal > 0', 'due_day between 1 and 31'],
            'loan_payments' => ['amount > 0'],
            'yearly_costs' => ['amount > 0', 'saved_amount >= 0'],
        ];

        foreach ($checks as $table => $rules) {
            foreach ($rules as $i => $rule) {
                DB::statement("alter table {$table} add constraint {$table}_check_{$i} check ({$rule})");
            }
        }

        // Built-in categories (household_id is null) must have unique keys.
        DB::statement('create unique index categories_builtin_key on categories (key) where household_id is null');
    }

    public function down(): void
    {
        foreach ([
            'yearly_costs', 'loan_payments', 'loans', 'committee_payments', 'committees',
            'goal_contributions', 'savings_goals', 'expenses', 'income_entries',
            'income_sources', 'budget_lines', 'categories', 'household_members', 'households',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

<?php

namespace Tests\Feature;

use App\Models\Household;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use CreatesHouseholds, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
        // Friday 23 October; salary on the 1st, so payday is 1 November.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-23 12:00', 'Asia/Karachi'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_home_numbers(): void
    {
        $this->newFamily();
        $this->addExpense('transport', 8500, '2026-10-05');
        $this->addExpense('groceries', 29600, '2026-10-10');
        $this->addExpense('groceries', 999, '2026-09-30'); // before this pay period

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('today', '2026-10-23')
            ->assertJsonPath('greeting_name', 'Ayesha')
            ->assertJsonPath('period.start', '2026-10-01')
            ->assertJsonPath('period.next_payday', '2026-11-01')
            ->assertJsonPath('period.days_left', 9)
            ->assertJsonPath('income', 165000)
            ->assertJsonPath('saved', 24800)
            ->assertJsonPath('spent', 38100)
            ->assertJsonPath('left', 102100)          // 165,000 - 24,800 - 38,100
            ->assertJsonPath('daily_limit', 11344)    // 102,100 / 9 days
            ->assertJsonPath('alerts.0.level', 'warning')
            ->assertJsonPath('alerts.0.title', 'Transport is 93% used')
            ->assertJsonPath('alerts.0.detail', 'Rs 600 left for 9 days')
            ->assertJsonCount(3, 'recent');
    }

    public function test_new_household_is_asked_for_a_first_expense(): void
    {
        $this->newFamily();

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('spent', 0)
            ->assertJsonPath('left', 140200)
            ->assertJsonPath('alerts.0.action', 'add_expense');
    }

    public function test_over_budget_comes_first(): void
    {
        $this->newFamily();
        $this->addExpense('transport', 8500, '2026-10-05');   // 93% -> warning
        $this->addExpense('electricity', 16000, '2026-10-06'); // bills over 14,900 -> danger

        $this->getJson('/api/dashboard')
            ->assertJsonPath('alerts.0.level', 'danger')
            ->assertJsonPath('alerts.0.title', 'Bills is over budget')
            ->assertJsonPath('alerts.1.level', 'warning');
    }

    public function test_salary_on_the_31st_works_in_short_months(): void
    {
        $this->newFamily();
        Household::query()->update(['salary_day' => 31]);

        // 23 Oct: last payday 30 Sep (September has 30 days), next 31 Oct.
        $this->getJson('/api/dashboard')
            ->assertJsonPath('period.start', '2026-09-30')
            ->assertJsonPath('period.next_payday', '2026-10-31')
            ->assertJsonPath('period.days_left', 8);
    }

    public function test_last_month_report_only_after_a_full_month(): void
    {
        $this->newFamily(); // created 23 October

        $this->getJson('/api/dashboard')->assertJsonPath('has_last_month_report', false);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-05 12:00', 'Asia/Karachi'));
        $this->getJson('/api/dashboard')->assertJsonPath('has_last_month_report', true);
    }
}

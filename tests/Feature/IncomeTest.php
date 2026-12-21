<?php

namespace Tests\Feature;

use App\Models\IncomeSource;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class IncomeTest extends TestCase
{
    use CreatesHouseholds, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-23 12:00', 'Asia/Karachi'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function addSource(array $data): string
    {
        return $this->postJson('/api/income-sources', $data)->assertCreated()->json('id');
    }

    public function test_setup_income_becomes_the_first_source(): void
    {
        $this->newFamily();

        $this->getJson('/api/income?month=2026-10')
            ->assertOk()
            ->assertJsonPath('summary.safe', 165000)
            ->assertJsonPath('summary.expected', 165000)
            ->assertJsonPath('summary.received', 0)
            ->assertJsonPath('summary.sources_count', 1)
            ->assertJsonPath('sources.0.label', 'Household income')
            ->assertJsonPath('sources.0.status', 'waiting')
            ->assertJsonPath('sources.0.due_date', '2026-10-01');
    }

    public function test_many_kinds_of_income_and_the_safe_amount(): void
    {
        $this->newFamily();
        $setup = IncomeSource::withoutGlobalScopes()->value('id');
        $this->putJson("/api/income-sources/{$setup}", [
            'type' => 'salary', 'label' => 'Salary · Imran', 'expected_amount' => 120000,
            'frequency' => 'monthly', 'due_day' => 1,
        ])->assertOk();

        $this->addSource(['type' => 'rental', 'label' => 'Rent · shop portion', 'expected_amount' => 22000,
            'frequency' => 'monthly', 'due_day' => 5, 'payer_name' => 'Tariq', 'remind_if_late' => true]);
        $this->addSource(['type' => 'part_time', 'label' => 'Home tuition', 'expected_amount' => 15000,
            'safe_amount' => 12000, 'frequency' => 'varies']);
        $this->addSource(['type' => 'pension', 'label' => 'Pension · Dadi Ammi', 'expected_amount' => 8000,
            'frequency' => 'monthly']);
        $this->addSource(['type' => 'daily_wages', 'label' => 'Driver', 'expected_amount' => 1000,
            'frequency' => 'daily']); // 26 working days = 26,000
        $this->addSource(['type' => 'investment', 'label' => 'Savings profit', 'expected_amount' => 36000,
            'frequency' => 'yearly']); // 3,000 a month

        $this->getJson('/api/income?month=2026-10')
            ->assertOk()
            ->assertJsonPath('summary.expected', 120000 + 22000 + 15000 + 8000 + 26000 + 3000)
            ->assertJsonPath('summary.safe', 120000 + 22000 + 12000 + 8000 + 26000 + 3000)
            ->assertJsonPath('summary.sources_count', 6);

        // Home now budgets on the safe income, not the setup estimate.
        $this->getJson('/api/dashboard')->assertJsonPath('income', 191000);
    }

    public function test_mark_received_full_and_partly(): void
    {
        $this->newFamily();
        $salary = IncomeSource::withoutGlobalScopes()->value('id');
        $tuition = $this->addSource(['type' => 'part_time', 'label' => 'Home tuition',
            'expected_amount' => 15000, 'safe_amount' => 9000, 'frequency' => 'varies']);

        // No amount = whatever is still due this month.
        $this->postJson("/api/income-sources/{$salary}/received")
            ->assertCreated()->assertJsonPath('amount', 165000);
        $this->postJson("/api/income-sources/{$tuition}/received", ['amount' => 9000])->assertCreated();

        $sources = collect($this->getJson('/api/income?month=2026-10')->json('sources'))->keyBy('id');

        $this->assertSame('received', $sources[$salary]['status']);
        $this->assertSame('partial', $sources[$tuition]['status']);
        $this->assertSame(9000, $sources[$tuition]['received']);

        $this->getJson('/api/income?month=2026-10')->assertJsonPath('summary.received', 174000);
    }

    public function test_remittance_spread_over_the_next_three_months(): void
    {
        $this->newFamily();

        $this->postJson('/api/income-entries', [
            'amount' => 50000,
            'received_on' => '2026-10-12',
            'spread_months' => 3,
            'note' => 'Remittance · Bilal bhai, Dubai',
        ])->assertCreated();

        // Not counted in October...
        $this->getJson('/api/income?month=2026-10')
            ->assertJsonPath('summary.safe', 165000)
            ->assertJsonCount(0, 'spread');

        // ...but 16,667 a month in November, December and January.
        foreach (['2026-11', '2026-12', '2027-01'] as $month) {
            $this->getJson("/api/income?month={$month}")
                ->assertJsonPath('summary.safe', 165000 + 16667)
                ->assertJsonPath('spread.0.monthly_portion', 16667)
                ->assertJsonPath('spread.0.first_month', '2026-11')
                ->assertJsonPath('spread.0.last_month', '2027-01');
        }

        $this->getJson('/api/income?month=2027-02')->assertJsonPath('summary.safe', 165000);
    }

    public function test_a_one_off_bonus_counts_this_month(): void
    {
        $this->newFamily();

        $this->postJson('/api/income-entries', ['amount' => 20000, 'note' => 'Eid bonus'])->assertCreated();

        $this->getJson('/api/income?month=2026-10')
            ->assertJsonPath('summary.safe', 185000)
            ->assertJsonPath('summary.received', 20000)
            ->assertJsonPath('one_offs.0.note', 'Eid bonus');
    }

    public function test_bad_input_and_privacy(): void
    {
        $this->newFamily('Ayesha');
        $ayeshasSource = IncomeSource::withoutGlobalScopes()->value('id');

        $this->postJson('/api/income-sources', [
            'type' => 'part_time', 'label' => 'Tuition', 'expected_amount' => 10000,
            'safe_amount' => 12000, 'frequency' => 'varies',
        ])->assertStatus(422)->assertJsonValidationErrors('safe_amount');

        $this->postJson('/api/income-sources', ['type' => 'lottery'])
            ->assertStatus(422)->assertJsonValidationErrors(['type', 'label', 'expected_amount', 'frequency']);

        $this->newFamily('Bilal');

        $this->putJson("/api/income-sources/{$ayeshasSource}", ['label' => 'Mine now'])->assertNotFound();
        $this->postJson("/api/income-sources/{$ayeshasSource}/received")->assertNotFound();
        $this->deleteJson("/api/income-sources/{$ayeshasSource}")->assertNotFound();
        $this->getJson('/api/income?month=2026-10')->assertJsonPath('summary.sources_count', 1);
    }

    public function test_members_list(): void
    {
        $this->newFamily('Ayesha');

        $this->getJson('/api/members')
            ->assertOk()
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.display_name', 'Ayesha')
            ->assertJsonPath('members.0.role', 'admin');
    }
}

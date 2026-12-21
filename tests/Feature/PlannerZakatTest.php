<?php

namespace Tests\Feature;

use App\Models\YearlyCost;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class PlannerZakatTest extends TestCase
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

    private function cost(array $data): string
    {
        return $this->postJson('/api/yearly-costs', $data)->assertCreated()->json('id');
    }

    public function test_planner_spreads_big_costs_over_the_months_before_them(): void
    {
        $this->newFamily();
        $winter = $this->cost(['name' => 'Winter clothes', 'amount' => 24000, 'due_date' => '2026-12-05']);
        $this->cost(['name' => 'Ramadan and Eid ul-Fitr', 'amount' => 40000, 'due_date' => '2027-02-15', 'saved_amount' => 9500]);
        $this->cost(['name' => 'Qurbani share', 'amount' => 40000, 'due_date' => '2027-05-15']);
        $this->cost(['name' => 'Gas cylinder deposit', 'amount' => 5000, 'due_date' => '2026-10-28']);

        $res = $this->getJson('/api/planner')->assertOk();
        $costs = collect($res->json('costs'))->keyBy('name');

        $this->assertSame(12000, $costs['Winter clothes']['per_month']);          // 24,000 over Oct, Nov
        $this->assertSame(7650, $costs['Ramadan and Eid ul-Fitr']['per_month']);  // 30,500 / 4, up to 50
        $this->assertSame(5750, $costs['Qurbani share']['per_month']);            // 40,000 / 7, up to 50
        $this->assertSame(5000, $costs['Gas cylinder deposit']['per_month']);     // due this month

        $res->assertJsonPath('monthly_needed', 30400)
            ->assertJsonPath('savings_plan', 24800)
            ->assertJsonPath('gap', 5600)
            ->assertJsonCount(12, 'months')
            ->assertJsonPath('months.0.label', 'Oct')
            ->assertJsonPath('months.0.total', 5000)
            ->assertJsonPath('months.2.total', 24000)
            ->assertJsonPath('months.4.total', 40000);

        // Put 2,000 aside for winter clothes.
        $this->postJson("/api/yearly-costs/{$winter}/save", ['amount' => 2000])
            ->assertOk()->assertJsonPath('saved', 2000);
        $this->assertSame(11000, collect($this->getJson('/api/planner')->json('costs'))
            ->firstWhere('name', 'Winter clothes')['per_month']);
    }

    public function test_yearly_costs_roll_to_next_year(): void
    {
        $this->newFamily();
        $school = $this->cost(['name' => 'School admission', 'amount' => 60000, 'due_date' => '2026-11-10']);
        $once = $this->cost(['name' => 'Wedding gift', 'amount' => 10000, 'due_date' => '2026-11-20',
            'repeats_yearly' => false]);

        // Pretend both dates have passed.
        YearlyCost::withoutGlobalScopes()->whereKey($school)->update(['due_date' => '2025-11-10', 'saved_amount' => 5000]);
        YearlyCost::withoutGlobalScopes()->whereKey($once)->update(['due_date' => '2025-11-20']);

        $costs = collect($this->getJson('/api/planner')->json('costs'));
        $this->assertCount(1, $costs);
        $this->assertSame('2026-11-10', $costs[0]['due_date']); // moved to next year
        $this->assertSame(0, $costs[0]['saved']);               // starts from zero again
    }

    public function test_zakat_uses_app_figures_and_the_silver_nisab(): void
    {
        $this->newFamily();

        // Committee: 6 months paid in, payout still to come.
        $committee = $this->postJson('/api/committees', [
            'monthly_amount' => 10000, 'members_count' => 10,
            'start_month' => '2026-05', 'payout_month' => '2027-02',
        ])->json('id');
        for ($i = 0; $i < 6; $i++) {
            $this->postJson("/api/committees/{$committee}/payments")->assertCreated();
        }
        // Money lent to a cousin, and a qist due this month.
        $this->postJson('/api/loans', ['kind' => 'personal_loan', 'direction' => 'owed_to_me',
            'counterparty' => 'Cousin Saad', 'principal' => 5000])->assertCreated();
        $this->postJson('/api/loans', ['kind' => 'qist', 'counterparty' => 'Refrigerator',
            'principal' => 78000, 'monthly_payment' => 6500, 'due_day' => 10])->assertCreated();

        $this->getJson('/api/zakat')
            ->assertOk()
            ->assertJsonPath('year', 2026)
            ->assertJsonPath('values.committee_paid', 60000)
            ->assertJsonPath('values.lent_to_others', 5000)
            ->assertJsonPath('values.debts_due', 6500)
            ->assertJsonPath('nisab', null)          // no silver rate yet
            ->assertJsonPath('zakat_due', 0);

        $this->putJson('/api/zakat', [
            'cash_at_home' => 20000,
            'bank_and_wallets' => 145000,
            'gold_silver' => 150000,
            'debts_due' => 12450, // user corrects it
            'silver_rate_per_tola' => 2500,
        ])->assertOk()
            ->assertJsonPath('nisab', 131250)        // 52.5 tola x 2,500
            ->assertJsonPath('zakatable', 367550)    // 20k + 145k + 60k + 150k + 5k - 12,450
            ->assertJsonPath('above_nisab', true)
            ->assertJsonPath('zakat_due', 9189);     // 2.5%

        $this->postJson('/api/zakat/payments', ['amount' => 5000, 'note' => 'Masjid'])
            ->assertCreated()
            ->assertJsonPath('paid', 5000)
            ->assertJsonPath('left_to_pay', 4189)
            ->assertJsonPath('payments.0.note', 'Masjid');
    }

    public function test_below_nisab_means_no_zakat_and_privacy(): void
    {
        $this->newFamily('Ayesha');
        $this->putJson('/api/zakat', ['cash_at_home' => 50000, 'silver_rate_per_tola' => 2500])
            ->assertJsonPath('above_nisab', false)
            ->assertJsonPath('zakat_due', 0);
        $cost = $this->cost(['name' => 'Qurbani', 'amount' => 40000, 'due_date' => '2027-05-15']);

        $this->newFamily('Bilal');
        $this->getJson('/api/zakat')->assertJsonPath('values.cash_at_home', 0);
        $this->getJson('/api/planner')->assertJsonCount(0, 'costs');
        $this->postJson("/api/yearly-costs/{$cost}/save", ['amount' => 100])->assertNotFound();

        $this->postJson('/api/yearly-costs', ['name' => 'Old', 'amount' => 100, 'due_date' => '2026-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('due_date');
    }
}

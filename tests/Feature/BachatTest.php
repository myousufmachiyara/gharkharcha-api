<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class BachatTest extends TestCase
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

    private function goal(string $id): array
    {
        return collect($this->getJson('/api/bachat')->assertOk()->json('goals'))->firstWhere('id', $id);
    }

    public function test_goal_with_a_date_shows_what_is_needed_each_month(): void
    {
        $this->newFamily();

        // Eid shopping: 40,000 by 31 March 2027, 9,500 saved before the app.
        $eid = $this->postJson('/api/goals', [
            'name' => 'Eid shopping', 'target_amount' => 40000,
            'target_date' => '2027-03-31', 'starting_amount' => 9500,
        ])->assertCreated()->json('id');

        $g = $this->goal($eid);
        $this->assertSame(9500, $g['saved']);
        $this->assertSame(0, $g['this_month']);   // saved before this month
        $this->assertSame(6, $g['months_left']);   // Oct to Mar
        $this->assertSame(5084, $g['needed_per_month']); // 30,500 / 6, rounded up
        $this->assertSame('behind', $g['status']);

        // Put 20,000 in this month: pace (20,000 / 3 months) is now more than needed.
        $this->postJson("/api/goals/{$eid}/contributions", ['amount' => 20000])->assertCreated();
        $g = $this->goal($eid);
        $this->assertSame(29500, $g['saved']);
        $this->assertSame(20000, $g['this_month']);
        $this->assertSame('on_track', $g['status']);

        // Take 5,000 out.
        $this->postJson("/api/goals/{$eid}/contributions", ['amount' => -5000])->assertCreated();
        $this->assertSame(24500, $this->goal($eid)['saved']);

        // Cannot take out more than is saved.
        $this->postJson("/api/goals/{$eid}/contributions", ['amount' => -99999])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
    }

    public function test_goal_without_a_date_shows_when_it_is_reached(): void
    {
        $this->newFamily();

        $fund = $this->postJson('/api/goals', [
            'name' => 'Emergency fund', 'kind' => 'emergency', 'target_amount' => 200000,
        ])->assertCreated()->json('id');
        $this->postJson("/api/goals/{$fund}/contributions", ['amount' => 48000])->assertCreated();

        $g = $this->goal($fund);
        $this->assertSame('no_date', $g['status']);
        $this->assertSame(16000, $g['pace_per_month']);  // 48,000 over 3 months
        $this->assertSame('2027-07', $g['reach_by']);     // 152,000 left / 16,000 = 10 months
    }

    public function test_committee_months_and_payout(): void
    {
        $this->newFamily();

        // 10,000 a month, 10 members, May 2026 to Feb 2027, our payout in Feb.
        $id = $this->postJson('/api/committees', [
            'monthly_amount' => 10000, 'members_count' => 10,
            'start_month' => '2026-05', 'payout_month' => '2027-02',
        ])->assertCreated()->json('id');

        // Pay oldest unpaid months one by one: May, Jun, Jul, Aug, Sep, Oct.
        foreach (['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10'] as $m) {
            $this->postJson("/api/committees/{$id}/payments")->assertCreated()->assertJsonPath('month', $m);
        }

        $this->postJson("/api/committees/{$id}/payments")
            ->assertStatus(422)->assertJsonValidationErrors('month'); // nothing due yet

        $c = $this->getJson('/api/bachat')->json('committees.0');
        $this->assertSame(6, $c['paid_count']);
        $this->assertSame(100000, $c['payout_amount']);
        $this->assertSame('2027-02', $c['payout_month']);
        $this->assertTrue($c['paid_this_month']);
        $this->assertCount(10, $c['months']);
        $this->assertTrue($c['months'][9]['is_payout']);
        $this->assertSame('Oct', $c['months'][5]['label']);

        // Committee counts as this month's saving: 10,000 of 165,000 = 6%.
        $this->getJson('/api/bachat')
            ->assertJsonPath('this_month.saved', 10000)
            ->assertJsonPath('this_month.percent_of_income', 6)
            ->assertJsonPath('this_month.target_percent', 15); // 24,800 savings budget

        // Undo October.
        $this->deleteJson("/api/committees/{$id}/payments/2026-10")->assertOk();
        $this->assertFalse($this->getJson('/api/bachat')->json('committees.0.paid_this_month'));
    }

    public function test_bad_input_and_privacy(): void
    {
        $this->newFamily('Ayesha');
        $goal = $this->postJson('/api/goals', ['name' => 'Eid', 'target_amount' => 1000])->json('id');
        $committee = $this->postJson('/api/committees', [
            'monthly_amount' => 5000, 'members_count' => 5, 'start_month' => '2026-10',
        ])->json('id');

        $this->postJson('/api/committees', [
            'monthly_amount' => 5000, 'members_count' => 5,
            'start_month' => '2026-10', 'payout_month' => '2027-09', // after the last month
        ])->assertStatus(422)->assertJsonValidationErrors('payout_month');

        $this->postJson('/api/goals', ['name' => 'Old', 'target_amount' => 100, 'target_date' => '2020-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('target_date');

        $this->newFamily('Bilal');
        $this->getJson('/api/bachat')->assertJsonCount(0, 'goals')->assertJsonCount(0, 'committees');
        $this->postJson("/api/goals/{$goal}/contributions", ['amount' => 100])->assertNotFound();
        $this->postJson("/api/committees/{$committee}/payments")->assertNotFound();
        $this->deleteJson("/api/goals/{$goal}")->assertNotFound();
    }
}

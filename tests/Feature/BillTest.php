<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class BillTest extends TestCase
{
    use CreatesHouseholds, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
        $this->travelToKarachi('2026-10-08 12:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function travelToKarachi(string $when): void
    {
        $now = CarbonImmutable::parse($when, 'Asia/Karachi');
        CarbonImmutable::setTestNow($now);
        $this->travelTo($now);
    }

    private function bill(array $data): string
    {
        return $this->postJson('/api/bills', $data)->assertCreated()->json('id');
    }

    public function test_saved_bills_show_whats_late_and_due_soon(): void
    {
        $this->travelToKarachi('2026-09-20 12:00'); // saved last month
        $this->newFamily();
        $ke = $this->bill(['provider' => 'ke', 'consumer_number' => '0400 0123 4567', 'due_day' => 5, 'usual_amount' => 9800]);
        $gas = $this->bill(['provider' => 'ssgc', 'consumer_number' => '1234567890', 'due_day' => 10]);
        $this->bill(['provider' => 'other', 'kind' => 'internet', 'nickname' => 'StormFiber', 'consumer_number' => 'SF-88812', 'due_day' => 25, 'usual_amount' => 3500]);
        $this->travelToKarachi('2026-10-08 12:00');

        $res = $this->getJson('/api/bills')->assertOk()
            ->assertJsonPath('month', '2026-10')
            ->assertJsonPath('totals.bills', 3)
            ->assertJsonPath('totals.late', 1)
            ->assertJsonPath('totals.still_to_pay', 13300);   // 9,800 + 3,500; gas has no amount yet

        // Worst first: late, then due soon, then later.
        $res->assertJsonPath('bills.0.name', 'K-Electric')
            ->assertJsonPath('bills.0.status', 'late')
            ->assertJsonPath('bills.0.kind', 'electricity')
            ->assertJsonPath('bills.1.name', 'SSGC')
            ->assertJsonPath('bills.1.status', 'due_soon')
            ->assertJsonPath('bills.1.days_left', 2)
            ->assertJsonPath('bills.2.name', 'StormFiber')
            ->assertJsonPath('bills.2.status', 'upcoming');

        // Home and notifications remind about both.
        $alerts = collect($this->getJson('/api/dashboard')->json('alerts'))->pluck('title');
        $this->assertContains('K-Electric bill is late', $alerts);
        $this->assertContains('SSGC bill is due in 2 days', $alerts);

        $titles = collect($this->getJson('/api/notifications')->json('notifications'))->pluck('title');
        $this->assertContains('K-Electric bill is late', $titles);
        $this->assertContains('SSGC bill due 10 Oct', $titles);
    }

    public function test_paying_a_bill_adds_it_to_kharcha_and_undo_removes_it(): void
    {
        $this->newFamily();
        $ke = $this->bill(['provider' => 'ke', 'consumer_number' => '0400012345', 'due_day' => 12]);

        $this->postJson("/api/bills/{$ke}/pay", ['amount' => 10450])->assertCreated();

        $this->getJson('/api/bills')
            ->assertJsonPath('bills.0.status', 'paid')
            ->assertJsonPath('bills.0.paid.amount', 10450)
            ->assertJsonPath('bills.0.next_due', '2026-11-12')
            ->assertJsonPath('bills.0.last_amount', 10450)
            ->assertJsonPath('totals.paid_this_month', 10450);

        $kharcha = $this->getJson('/api/expenses')->assertOk();
        $kharcha->assertJsonPath('summary.spent', 10450)
            ->assertJsonPath('expenses.0.category.key', 'electricity')
            ->assertJsonPath('expenses.0.note', 'K-Electric bill · 0400012345');

        // Paying twice in a month is refused.
        $this->postJson("/api/bills/{$ke}/pay", ['amount' => 10450])->assertStatus(422);

        // Undo: bill is unpaid again and the expense is gone.
        $this->deleteJson("/api/bills/{$ke}/payments/2026-10")->assertOk();
        $this->getJson('/api/bills')->assertJsonPath('bills.0.status', 'upcoming');
        $this->getJson('/api/expenses')->assertJsonPath('summary.spent', 0);

        // Deleting the expense from Kharcha also un-marks the bill.
        $expenseId = $this->postJson("/api/bills/{$ke}/pay", ['amount' => 9000])->json('expense_id');
        $this->deleteJson("/api/expenses/{$expenseId}")->assertOk();
        $this->getJson('/api/bills')->assertJsonPath('bills.0.status', 'upcoming');
    }

    public function test_a_bill_saved_after_its_due_date_waits_for_next_month(): void
    {
        $this->newFamily();
        $this->bill(['provider' => 'kwsc', 'consumer_number' => 'KW-77881', 'due_day' => 3]);

        $this->getJson('/api/bills')
            ->assertJsonPath('bills.0.status', 'upcoming')
            ->assertJsonPath('bills.0.kind', 'water')
            ->assertJsonPath('bills.0.next_due', '2026-11-03');

        // Day 31 means the last day in short months.
        $this->bill(['provider' => 'ptcl', 'consumer_number' => '021-3456789', 'due_day' => 31]);
        $this->travelToKarachi('2026-11-10 12:00');
        $bills = collect($this->getJson('/api/bills')->json('bills'))->keyBy('provider');
        $this->assertSame('2026-11-30', $bills['ptcl']['next_due']);
        $this->assertSame('late', $bills['kwsc']['status']);
    }

    public function test_bad_input_and_privacy(): void
    {
        $this->newFamily();
        $this->postJson('/api/bills', [])->assertStatus(422)
            ->assertJsonValidationErrors(['provider', 'consumer_number', 'due_day']);
        $this->postJson('/api/bills', ['provider' => 'other', 'consumer_number' => '123456', 'due_day' => 5])
            ->assertStatus(422)->assertJsonValidationErrors(['kind']);
        $this->postJson('/api/bills', ['provider' => 'ke', 'consumer_number' => '04<script>', 'due_day' => 40])
            ->assertStatus(422)->assertJsonValidationErrors(['consumer_number', 'due_day']);

        $ke = $this->bill(['provider' => 'ke', 'consumer_number' => '0400012345', 'due_day' => 12]);
        $this->postJson("/api/bills/{$ke}/pay", ['amount' => 0])->assertStatus(422);
        $this->postJson("/api/bills/{$ke}/pay", ['amount' => 500, 'paid_on' => '2026-10-20'])->assertStatus(422);

        // Edit: nickname and reminder days.
        $this->putJson("/api/bills/{$ke}", ['nickname' => 'Upper portion', 'remind_days_before' => 5])->assertOk();
        $this->getJson('/api/bills')->assertJsonPath('bills.0.name', 'Upper portion')
            ->assertJsonPath('bills.0.status', 'due_soon');

        // Another family cannot see, pay or delete it.
        $this->newFamily('Bilal');
        $this->getJson('/api/bills')->assertJsonPath('totals.bills', 0);
        $this->postJson("/api/bills/{$ke}/pay", ['amount' => 500])->assertNotFound();
        $this->deleteJson("/api/bills/{$ke}")->assertNotFound();
    }

    public function test_bill_alerts_come_in_urdu(): void
    {
        $this->newFamily();
        $this->bill(['provider' => 'ssgc', 'consumer_number' => '1234567890', 'due_day' => 9]);
        $user = User::query()->latest('id')->first();
        $this->putJson('/api/settings', ['language' => 'ur'])->assertOk();

        $titles = collect($this->getJson('/api/dashboard')->json('alerts'))->pluck('title');
        $this->assertContains('SSGC کا بل کل واجب ہے', $titles);
        $this->assertNotNull($user);
    }
}

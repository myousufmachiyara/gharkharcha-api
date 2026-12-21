<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class LoanTest extends TestCase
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

    private function addLoan(array $data): string
    {
        return $this->postJson('/api/loans', $data)->assertCreated()->json('id');
    }

    private function loan(string $id, string $direction = 'i_owe'): array
    {
        return collect($this->getJson('/api/loans')->assertOk()->json("{$direction}.loans"))
            ->firstWhere('id', $id);
    }

    private function fridge(): string
    {
        // 12 qists of 6,500; 4 already paid before using the app.
        return $this->addLoan([
            'kind' => 'qist', 'counterparty' => 'Refrigerator', 'principal' => 78000,
            'monthly_payment' => 6500, 'installments_total' => 12, 'due_day' => 10,
            'already_paid' => 26000,
        ]);
    }

    public function test_qist_tracks_installments_and_due_dates(): void
    {
        $this->newFamily();
        $id = $this->fridge();

        $row = $this->loan($id);
        $this->assertSame(52000, $row['balance']);
        $this->assertSame(4, $row['installments_paid']);
        $this->assertSame(6500, $row['due_this_month']);
        $this->assertSame('2026-10-10', $row['next_due']);
        $this->assertSame('overdue', $row['status']); // 10 Oct has passed, 23 Oct today

        // Pay this month's qist (no amount = what is due).
        $this->postJson("/api/loans/{$id}/payments", ['payment_method' => 'jazzcash'])
            ->assertCreated()
            ->assertJsonPath('amount', 6500)
            ->assertJsonPath('balance', 45500);

        $row = $this->loan($id);
        $this->assertSame('on_plan', $row['status']);
        $this->assertSame(0, $row['due_this_month']);
        $this->assertSame('2026-11-10', $row['next_due']);
        $this->assertSame(5, $row['installments_paid']);
    }

    public function test_shop_udhaar_and_personal_loan(): void
    {
        $this->newFamily();

        $shop = $this->addLoan(['kind' => 'shop_udhaar', 'counterparty' => 'Bismillah General Store',
            'principal' => 3450, 'clear_by' => '2026-10-28']);
        $mamu = $this->addLoan(['kind' => 'personal_loan', 'counterparty' => 'From Mamu',
            'principal' => 30000, 'monthly_payment' => 2500]);
        $later = $this->addLoan(['kind' => 'shop_udhaar', 'counterparty' => 'Doodh wala',
            'principal' => 4200, 'clear_by' => '2026-11-05']);

        $this->assertSame('due', $this->loan($shop)['status']);
        $this->assertSame(3450, $this->loan($shop)['due_this_month']);
        $this->assertSame(2500, $this->loan($mamu)['due_this_month']);
        $this->assertSame(0, $this->loan($later)['due_this_month']); // due next month

        $this->getJson('/api/loans')
            ->assertJsonPath('i_owe.balance', 3450 + 30000 + 4200)
            ->assertJsonPath('i_owe.due_this_month', 3450 + 2500);

        // "Mark paid in cash": clears the whole udhaar.
        $this->postJson("/api/loans/{$shop}/payments", ['full' => true])
            ->assertCreated()
            ->assertJsonPath('closed', true);

        $this->assertSame('closed', $this->loan($shop)['status']);
        $this->getJson('/api/loans')->assertJsonPath('i_owe.balance', 30000 + 4200);
    }

    public function test_home_takes_loan_payments_out_before_daily_spending(): void
    {
        $this->newFamily();
        $this->fridge(); // 6,500 due (late)
        $this->addLoan(['kind' => 'personal_loan', 'counterparty' => 'From Mamu',
            'principal' => 30000, 'monthly_payment' => 2500]);
        $this->addLoan(['kind' => 'personal_loan', 'direction' => 'owed_to_me',
            'counterparty' => 'Cousin Saad', 'principal' => 5000]); // does not reduce our budget

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('loans_this_month', 9000)
            ->assertJsonPath('loans_still_due', 9000)
            ->assertJsonPath('left', 165000 - 24800 - 9000)
            ->assertJsonPath('alerts.0.level', 'danger')
            ->assertJsonPath('alerts.0.title', 'Refrigerator payment is late')
            ->assertJsonPath('alerts.0.action', 'view_loans');

        $this->getJson('/api/loans')
            ->assertJsonPath('owed_to_me.balance', 5000)
            ->assertJsonCount(1, 'owed_to_me.loans');
    }

    public function test_paying_does_not_change_the_month_total(): void
    {
        $this->newFamily();
        $id = $this->fridge();
        $before = $this->getJson('/api/dashboard')->json('left');

        $this->postJson("/api/loans/{$id}/payments")->assertCreated();

        // Already counted as this month's money out, so paying it does not drop it twice.
        $this->getJson('/api/dashboard')
            ->assertJsonPath('left', $before)
            ->assertJsonPath('loans_still_due', 0);
    }

    public function test_bad_input_and_privacy(): void
    {
        $this->newFamily('Ayesha');
        $id = $this->fridge();

        $this->postJson("/api/loans/{$id}/payments", ['amount' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->postJson('/api/loans', ['kind' => 'qist', 'counterparty' => 'TV',
            'principal' => 10000, 'monthly_payment' => 20000])
            ->assertStatus(422)->assertJsonValidationErrors('monthly_payment');

        $this->postJson('/api/loans', [])
            ->assertStatus(422)->assertJsonValidationErrors(['kind', 'counterparty', 'principal']);

        $this->newFamily('Bilal');
        $this->getJson('/api/loans')->assertJsonCount(0, 'i_owe.loans');
        $this->postJson("/api/loans/{$id}/payments")->assertNotFound();
        $this->putJson("/api/loans/{$id}", ['counterparty' => 'x'])->assertNotFound();
        $this->deleteJson("/api/loans/{$id}")->assertNotFound();
    }
}

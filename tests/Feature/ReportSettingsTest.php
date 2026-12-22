<?php

namespace Tests\Feature;

use App\Mail\DataExportMail;
use App\Models\Expense;
use App\Models\Household;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class ReportSettingsTest extends TestCase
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

    public function test_monthly_report_compares_with_the_month_before(): void
    {
        $this->newFamily();
        $this->addExpense('groceries', 30000, '2026-09-10');
        $this->addExpense('transport', 5000, '2026-09-12');
        $this->addExpense('groceries', 41800, '2026-10-05');
        $this->addExpense('transport', 9400, '2026-10-06');
        $this->addExpense('health', 3900, '2026-10-07');

        $this->getJson('/api/report?month=2026-10')
            ->assertOk()
            ->assertJsonPath('status', 'in_progress')
            ->assertJsonPath('income', 165000)
            ->assertJsonPath('spent', 55100)
            ->assertJsonPath('groups.0.budget_group', 'groceries_daily')
            ->assertJsonPath('groups.0.previous', 30000)
            ->assertJsonPath('notes.0.text', 'Saved Rs 0 of the Rs 24,800 plan')
            ->assertJsonPath('notes.1.text', 'Groceries & daily up Rs 11,800 from September')
            ->assertJsonPath('notes.1.highlight', 'Rs 11,800')
            ->assertJsonPath('notes.2.text', 'Transport up Rs 4,400 from September')
            ->assertJsonPath('notes.3.text', 'Health: Rs 3,900, nothing in September');

        // Default is last month, which is finished.
        $this->getJson('/api/report')
            ->assertJsonPath('month', '2026-09')
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('spent', 35000);
    }

    public function test_notifications_are_created_once_and_can_be_read(): void
    {
        $this->newFamily();
        $this->postJson('/api/loans', ['kind' => 'qist', 'counterparty' => 'Refrigerator',
            'principal' => 78000, 'monthly_payment' => 6500, 'due_day' => 10])->assertCreated(); // late
        $this->addExpense('transport', 8000, '2026-10-05');                                      // 87%
        $this->postJson('/api/yearly-costs', ['name' => 'School admission', 'amount' => 60000,
            'due_date' => '2026-11-10'])->assertCreated();                                       // in 18 days
        $this->postJson('/api/committees', ['monthly_amount' => 10000, 'members_count' => 5,
            'start_month' => '2026-10'])->assertCreated();                                       // not paid, after 10th

        $res = $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unread', 4);
        $titles = collect($res->json('notifications'))->pluck('title');
        $this->assertContains('Refrigerator: Rs 6,500 is late', $titles);
        $this->assertContains('Transport is 87% used', $titles);
        $this->assertContains('School admission on 10 Nov', $titles);
        $this->assertContains('Committee for October not marked paid', $titles);

        // Opening again does not repeat them.
        $this->getJson('/api/notifications')->assertJsonCount(4, 'notifications');
        $this->getJson('/api/dashboard')->assertJsonPath('unread_notifications', 4);

        $first = $res->json('notifications.0.id');
        $this->postJson("/api/notifications/{$first}/read")->assertJsonPath('unread', 3);
        $this->postJson('/api/notifications/read-all')->assertJsonPath('unread', 0);
    }

    public function test_alerts_and_notifications_come_in_the_users_language(): void
    {
        $this->newFamily();
        $this->postJson('/api/loans', ['kind' => 'qist', 'counterparty' => 'Refrigerator',
            'principal' => 78000, 'monthly_payment' => 6500, 'due_day' => 10])->assertCreated(); // late
        $this->postJson('/api/yearly-costs', ['name' => 'School admission', 'amount' => 60000,
            'due_date' => '2026-11-10'])->assertCreated();
        $this->postJson('/api/committees', ['monthly_amount' => 10000, 'members_count' => 5,
            'start_month' => '2026-10'])->assertCreated();

        $this->putJson('/api/settings', ['language' => 'ur'])->assertOk();
        $titles = collect($this->getJson('/api/notifications')->json('notifications'))->pluck('title');
        $this->assertContains('Refrigerator: Rs 6,500 لیٹ ہے', $titles);
        $this->assertContains('School admission، 10 نومبر کو', $titles);
        $this->assertContains('اکتوبر کی کمیٹی ادا شدہ نہیں لکھی گئی', $titles);
        $this->getJson('/api/dashboard')
            ->assertJsonPath('alerts.0.title', 'Refrigerator کی ادائیگی لیٹ ہے')
            ->assertJsonPath('alerts.0.detail', 'Rs 6,500، 10 اکتوبر کو واجب تھے');

        // The same saved notification, read in Roman Urdu.
        $this->putJson('/api/settings', ['language' => 'roman_ur'])->assertOk();
        $titles = collect($this->getJson('/api/notifications')->json('notifications'))->pluck('title');
        $this->assertContains('October ki committee ada shuda nahi likhi gayi', $titles);
    }

    public function test_alert_settings_are_respected(): void
    {
        $this->newFamily();
        $this->putJson('/api/settings', ['preferences' => ['notify_bills' => false]])->assertOk();
        $this->postJson('/api/loans', ['kind' => 'qist', 'counterparty' => 'Refrigerator',
            'principal' => 78000, 'monthly_payment' => 6500, 'due_day' => 10])->assertCreated();

        $this->getJson('/api/notifications')->assertJsonPath('unread', 0);
    }

    public function test_settings(): void
    {
        $this->newFamily('Ayesha');

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('member.role', 'admin')
            ->assertJsonPath('household.plan', 'free')
            ->assertJsonPath('preferences.work_offline', true)
            ->assertJsonPath('preferences.simple_mode', false);

        $this->putJson('/api/settings', [
            'display_name' => 'Ayesha Khan',
            'household_name' => 'Khan household',
            'language' => 'ur',
            'preferences' => ['simple_mode' => true, 'not_a_setting' => true],
        ])->assertOk()
            ->assertJsonPath('member.display_name', 'Ayesha Khan')
            ->assertJsonPath('household.name', 'Khan household')
            ->assertJsonPath('user.language', 'ur')
            ->assertJsonPath('preferences.simple_mode', true)
            ->assertJsonMissingPath('preferences.not_a_setting');
    }

    public function test_download_my_data_by_email(): void
    {
        Mail::fake();
        $this->newFamily();
        $this->addExpense('groceries', 1950, '2026-10-20');

        $this->postJson('/api/account/export')->assertOk();

        Mail::assertSent(DataExportMail::class, function (DataExportMail $mail) {
            $data = json_decode($mail->json, true);

            return count($data['expenses']) === 1 && $data['household']['city'] === 'Karachi';
        });
    }

    public function test_delete_account_removes_the_household_and_its_data(): void
    {
        $this->newFamily('Ayesha');
        $this->addExpense('groceries', 1950, '2026-10-20');
        $this->newFamily('Bilal'); // Bilal deletes his account; Ayesha's family must stay
        $this->addExpense('groceries', 500, '2026-10-20');

        $this->deleteJson('/api/account')->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->deleteJson('/api/account', ['confirm' => 'DELETE'])->assertOk();

        $this->assertSame(1, Household::query()->count());
        $this->assertSame(1, Expense::withoutGlobalScopes()->count());
        $this->assertSame(1, User::query()->count());
        $this->assertSame("Ayesha's household", Household::query()->value('name'));
    }
}

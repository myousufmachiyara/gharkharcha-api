<?php

namespace App\Console\Commands;

use App\Models\HouseholdMember;
use App\Models\User;
use App\Support\PayPeriod;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks the LIVE API end to end, the way the app uses it.
 *
 *   php artisan gharkharcha:smoke
 *
 * It makes two throwaway test accounts (no emails are sent), goes through
 * every V1 feature over HTTPS, checks the numbers add up, then deletes the
 * test accounts and all their data. Real users are never touched.
 */
class SmokeTest extends Command
{
    protected $signature = 'gharkharcha:smoke {--url= : API address, defaults to APP_URL}';

    protected $description = 'Test every V1 feature against the live API with a throwaway account';

    private string $base;

    private int $passed = 0;

    /** @var list<string> */
    private array $failures = [];

    /** @var list<string> */
    private array $tokens = [];

    public function handle(): int
    {
        $this->base = rtrim($this->option('url') ?: config('app.url'), '/').'/api';
        $this->info("Testing {$this->base}");

        try {
            $this->runAll();
        } catch (Throwable $e) {
            $this->failures[] = 'Stopped early: '.$e->getMessage();
            $this->error('  ✗ Stopped early: '.$e->getMessage());
        } finally {
            $this->cleanUp();
        }

        $this->newLine();
        if ($this->failures === []) {
            $this->info("All {$this->passed} checks passed.");

            return self::SUCCESS;
        }

        $this->error(count($this->failures)." failed, {$this->passed} passed:");
        foreach ($this->failures as $f) {
            $this->line("  - {$f}");
        }

        return self::FAILURE;
    }

    private function runAll(): void
    {
        $today = PayPeriod::today();
        $month = $today->format('Y-m');

        $this->section('Server');
        $this->check('Health check', fn () => $this->api()->get('/health')->json('status') === 'ok');
        $this->check('Wrong login code is rejected', fn () => $this->api()->post('/auth/verify-code', [
            'email' => 'nobody-'.Str::random(6).'@example.com', 'code' => '000000',
        ])->status() === 422);

        $this->section('Sign in and setup');
        $a = $this->newAccount('A');
        $this->check('Signed in (GET /me)', fn () => $this->api($a)->get('/me')->ok());
        $this->expect('Household routes need setup first', $this->api($a)->get('/dashboard'), 409);
        $this->expect('Create household', $this->api($a)->post('/households', $this->household('Smoke A')), 201);
        $this->check('Budget has 9 groups', fn () => count($this->api($a)->get('/budget')->json('lines')) === 9);

        $cats = collect($this->api($a)->get('/categories')->json('categories'));
        $groceries = $cats->firstWhere('key', 'groceries')['id'] ?? null;
        $transport = $cats->firstWhere('key', 'transport')['id'] ?? null;
        $this->check('Built-in categories loaded', fn () => $groceries && $transport);

        $this->section('Expenses (Kharcha)');
        $e1 = $this->expect('Add sauda Rs 2,500', $this->api($a)->post('/expenses', [
            'amount' => 2500, 'category_id' => $groceries, 'note' => 'Smoke sauda',
        ]), 201)?->json('expense.id');
        $e2 = $this->expect('Add petrol Rs 800', $this->api($a)->post('/expenses', [
            'amount' => 800, 'category_id' => $transport, 'payment_method' => 'jazzcash',
        ]), 201)?->json('expense.id');
        $this->check('Kharcha total is 3,300', fn () => $this->api($a)->get("/expenses?month={$month}")->json('summary.spent') === 3300);
        $this->expect('Bad amount gets a clear error', $this->api($a)->post('/expenses', [
            'amount' => 0, 'category_id' => $groceries,
        ]), 422);
        $this->expect('Edit sauda to Rs 3,000', $this->api($a)->put("/expenses/{$e1}", ['amount' => 3000]), 200);
        $this->expect('Delete petrol', $this->api($a)->delete("/expenses/{$e2}"), 200);
        $this->check('Kharcha total is now 3,000', fn () => $this->api($a)->get("/expenses?month={$month}")->json('summary.spent') === 3000);

        $this->section('Home');
        $d = $this->api($a)->get('/dashboard')->json();
        $this->check('Home spent matches Kharcha (3,000)', fn () => ($d['spent'] ?? null) === 3000);
        $this->check('Left = income − saved − spent − loans', fn () => isset($d['left'])
            && $d['left'] === $d['income'] - $d['saved'] - $d['spent'] - ($d['loans_this_month'] ?? 0));
        $this->check('Daily limit is set', fn () => ($d['daily_limit'] ?? -1) >= 0 && ($d['period']['days_left'] ?? 0) >= 1);

        $this->section('Income');
        $income = $this->api($a)->get('/income')->json();
        $salary = $income['sources'][0]['id'] ?? null;
        $this->check('Setup income became the first source', fn () => $salary !== null);
        $this->expect('Add freelance income', $this->api($a)->post('/income-sources', [
            'type' => 'freelance', 'label' => 'Smoke freelance', 'expected_amount' => 20000,
            'safe_amount' => 10000, 'frequency' => 'monthly',
        ]), 201);
        $this->expect('Mark salary received', $this->api($a)->post("/income-sources/{$salary}/received"), 201);
        $this->expect('Add a one-off bonus', $this->api($a)->post('/income-entries', [
            'amount' => 5000, 'note' => 'Smoke bonus',
        ]), 201);
        $this->check('Income shows money received', fn () => $this->api($a)->get('/income')->json('summary.received') > 0);

        $this->section('Udhaar and qist');
        $loan = $this->expect('Add a qist', $this->api($a)->post('/loans', [
            'kind' => 'qist', 'counterparty' => 'Smoke electronics', 'principal' => 60000,
            'monthly_payment' => 5000, 'installments_total' => 12, 'due_day' => 10,
        ]), 201)?->json('id');
        $before = $this->api($a)->get('/loans')->json('i_owe.balance');
        $this->expect('Pay one installment', $this->api($a)->post("/loans/{$loan}/payments", []), 201);
        $this->check('Balance went down by 5,000', fn () => $this->api($a)->get('/loans')->json('i_owe.balance') === $before - 5000);
        $this->expect('Add shop udhaar', $this->api($a)->post('/loans', [
            'kind' => 'shop_udhaar', 'counterparty' => 'Smoke kiryana', 'principal' => 1500,
        ]), 201);
        $this->check('Home still adds up with loans', function () use ($a) {
            $d = $this->api($a)->get('/dashboard')->json();

            return $d['left'] === $d['income'] - $d['saved'] - $d['spent'] - $d['loans_this_month'];
        });

        $this->section('Bachat');
        $goal = $this->expect('Create a goal', $this->api($a)->post('/goals', [
            'name' => 'Smoke Eid', 'target_amount' => 50000,
            'target_date' => $today->addMonthsNoOverflow(6)->toDateString(),
        ]), 201)?->json('id');
        $this->expect('Save Rs 5,000 into it', $this->api($a)->post("/goals/{$goal}/contributions", ['amount' => 5000]), 201);
        $this->expect('Taking out more than saved is refused', $this->api($a)->post("/goals/{$goal}/contributions", ['amount' => -9000]), 422);
        $committee = $this->expect('Create a committee', $this->api($a)->post('/committees', [
            'name' => 'Smoke committee', 'monthly_amount' => 10000, 'members_count' => 5, 'start_month' => $month,
        ]), 201)?->json('id');
        $paid = $this->expect('Pay this month', $this->api($a)->post("/committees/{$committee}/payments", []), 201)?->json('month');
        $this->expect('Undo that payment', $this->api($a)->delete("/committees/{$committee}/payments/{$paid}"), 200);
        $this->expect('Bachat screen loads', $this->api($a)->get('/bachat'), 200);

        $this->section('Planner and Zakat');
        $cost = $this->expect('Add a yearly cost', $this->api($a)->post('/yearly-costs', [
            'name' => 'Smoke qurbani', 'amount' => 90000,
            'due_date' => $today->addMonthsNoOverflow(5)->toDateString(), 'repeats_yearly' => true,
        ]), 201)?->json('id');
        $this->check('Save towards it', fn () => $this->api($a)->post("/yearly-costs/{$cost}/save", ['amount' => 10000])->json('saved') === 10000);
        $this->expect('Planner loads', $this->api($a)->get('/planner'), 200);
        $this->expect('Enter zakat figures', $this->api($a)->put('/zakat', [
            'cash_at_home' => 300000, 'silver_rate_per_tola' => 2500,
        ]), 200);
        $this->expect('Zakat loads', $this->api($a)->get('/zakat'), 200);

        $this->section('Utility bills');
        $bill = $this->expect('Save a K-Electric bill', $this->api($a)->post('/bills', [
            'provider' => 'ke', 'consumer_number' => '0400000000', 'due_day' => 15, 'usual_amount' => 7500,
        ]), 201)?->json('id');
        $this->check('Bills list shows it', fn () => collect($this->api($a)->get('/bills')->json('bills'))->contains('id', $bill));
        $this->expect('Mark it paid', $this->api($a)->post("/bills/{$bill}/pay", ['amount' => 7500]), 201);
        $this->check('Paid bill is in Kharcha (10,500)', fn () => $this->api($a)->get("/expenses?month={$month}")->json('summary.spent') === 10500);
        $this->expect('Paying twice is refused', $this->api($a)->post("/bills/{$bill}/pay", ['amount' => 7500]), 422);
        $this->expect('Undo the payment', $this->api($a)->delete("/bills/{$bill}/payments/".$today->format('Y-m')), 200);
        $this->check('Kharcha is back to 3,000', fn () => $this->api($a)->get("/expenses?month={$month}")->json('summary.spent') === 3000);

        $this->section('Report, notifications, settings');
        $this->expect('Monthly report', $this->api($a)->get('/report'), 200);
        $this->expect('Notifications', $this->api($a)->get('/notifications'), 200);
        $this->expect('Mark all read', $this->api($a)->post('/notifications/read-all'), 200);
        $this->expect('Settings load', $this->api($a)->get('/settings'), 200);
        $this->expect('Change language to Urdu', $this->api($a)->put('/settings', ['language' => 'ur']), 200);
        $this->expect('Members list', $this->api($a)->get('/members'), 200);

        $this->section('Privacy between families');
        $b = $this->newAccount('B');
        $this->expect('Second family sets up', $this->api($b)->post('/households', $this->household('Smoke B')), 201);
        $this->check('Cannot see the first family\'s spending', fn () => $this->api($b)->get("/expenses?month={$month}")->json('summary.spent') === 0);
        $this->expect('Cannot edit their expense', $this->api($b)->put("/expenses/{$e1}", ['amount' => 1]), 404);
        $this->expect('Cannot pay their qist', $this->api($b)->post("/loans/{$loan}/payments", []), 404);
        $this->expect('Cannot delete their goal', $this->api($b)->delete("/goals/{$goal}"), 404);
        $this->expect('Cannot pay their bill', $this->api($b)->post("/bills/{$bill}/pay", ['amount' => 1]), 404);

        $this->section('Delete account');
        $this->expect('Delete needs DELETE typed', $this->api($b)->delete('/account', ['confirm' => 'yes']), 422);
        foreach (['B' => $b, 'A' => $a] as $label => $token) {
            $this->expect("Delete account {$label}", $this->api($token)->delete('/account', ['confirm' => 'DELETE']), 200);
        }
        $this->check('Deleted login no longer works', fn () => $this->api($a)->get('/me')->status() === 401);
        $this->tokens = [];
    }

    private function newAccount(string $label): string
    {
        $user = User::forceCreate([
            'name' => "Smoke {$label}",
            'email' => 'smoke-'.Str::lower(Str::random(10)).'@example.com',
        ]);
        $token = $user->createToken('smoke-test')->plainTextToken;
        $this->tokens[] = $token;

        return $token;
    }

    /** @return array<string, mixed> */
    private function household(string $name): array
    {
        return [
            'display_name' => $name, 'adults' => 2, 'children' => 1, 'elders' => 0,
            'food_preference' => 'meat_3x', 'diabetic_friendly' => false, 'shop_types' => ['kiryana'],
            'monthly_income' => 165000, 'salary_day' => 1,
            'budget' => [
                'rent' => 34700, 'groceries_daily' => 42900, 'bills' => 14900, 'school' => 13200,
                'transport' => 9100, 'health' => 4600, 'other' => 4500, 'savings' => 24800, 'buffer' => 16300,
            ],
        ];
    }

    private function api(?string $token = null): PendingRequest
    {
        $request = Http::baseUrl($this->base)->acceptJson()->asJson()->timeout(20);

        return $token ? $request->withToken($token) : $request;
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->comment($title);
    }

    private function check(string $name, callable $test): bool
    {
        try {
            $ok = (bool) $test();
        } catch (Throwable $e) {
            $ok = false;
            $name .= ' ('.Str::limit($e->getMessage(), 120).')';
        }

        if ($ok) {
            $this->passed++;
            $this->line("  <info>✓</info> {$name}");
        } else {
            $this->failures[] = $name;
            $this->line("  <error>✗</error> {$name}");
        }

        return $ok;
    }

    /** Checks the status code; returns the response when it matched. */
    private function expect(string $name, Response $response, int $status): ?Response
    {
        $ok = $response->status() === $status;
        $detail = $ok ? '' : " (got {$response->status()}: ".Str::limit($response->body(), 160).')';
        $this->check($name.$detail, fn () => $ok);

        return $ok ? $response : null;
    }

    /** Removes anything a failed run left behind. */
    private function cleanUp(): void
    {
        $users = User::query()->where('email', 'like', 'smoke-%@example.com')->get();
        foreach ($users as $user) {
            HouseholdMember::withoutGlobalScopes()->where('user_id', $user->id)->with('household')
                ->get()->each(fn ($m) => $m->household?->delete());
            $user->tokens()->delete();
            $user->delete();
        }
        if ($users->isNotEmpty()) {
            $this->warn("Cleaned up {$users->count()} leftover test account(s).");
        }
    }
}

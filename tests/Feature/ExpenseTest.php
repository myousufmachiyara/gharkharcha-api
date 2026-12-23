<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Expense;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesHouseholds;
use Tests\TestCase;

class ExpenseTest extends TestCase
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

    public function test_add_expense_and_see_it_in_kharcha(): void
    {
        $this->newFamily();

        $this->postJson('/api/expenses', [
            'category_id' => $this->categoryId('groceries'),
            'amount' => 1950,
            'payment_method' => 'cash',
            'note' => 'Sabzi & eggs',
        ])->assertCreated()
            ->assertJsonPath('expense.amount', 1950)
            ->assertJsonPath('expense.spent_on', '2026-10-23') // defaults to today, Karachi time
            ->assertJsonPath('expense.category.key', 'groceries')
            ->assertJsonPath('expense.can_edit', true);

        $this->addExpense('transport', 2500, '2026-10-21', ['payment_method' => 'card']);
        $this->addExpense('groceries', 3000, '2026-09-28'); // last month, not counted

        $this->getJson('/api/expenses?month=2026-10')
            ->assertOk()
            ->assertJsonPath('month', '2026-10')
            ->assertJsonPath('summary.spent', 4450)
            ->assertJsonPath('summary.budgeted', 123900)
            ->assertJsonCount(2, 'expenses')
            ->assertJsonPath('expenses.0.note', 'Sabzi & eggs');

        // Without ?month= it shows the current month.
        $this->getJson('/api/expenses')->assertOk()->assertJsonPath('month', '2026-10');
    }

    public function test_group_totals_match_their_budgets(): void
    {
        $this->newFamily();
        $this->addExpense('groceries', 20000, '2026-10-05');
        $this->addExpense('milk_daily', 9600, '2026-10-06');
        $this->addExpense('transport', 8500, '2026-10-07');

        $groups = collect($this->getJson('/api/expenses?month=2026-10')->json('summary.groups'))
            ->keyBy('budget_group');

        $this->assertSame(29600, $groups['groceries_daily']['spent']);
        $this->assertSame(42900, $groups['groceries_daily']['budget']);
        $this->assertSame(8500, $groups['transport']['spent']);
        $this->assertSame('Groceries & daily', $groups['groceries_daily']['label']);
        $this->assertArrayNotHasKey('savings', $groups->all());
    }

    public function test_bad_input_gets_clear_errors(): void
    {
        $this->newFamily();

        $this->postJson('/api/expenses', ['amount' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount', 'category_id']);

        $this->postJson('/api/expenses', [
            'category_id' => $this->categoryId('groceries'),
            'amount' => 500,
            'spent_on' => '2026-10-30', // future
        ])->assertStatus(422)->assertJsonValidationErrors('spent_on');

        $this->postJson('/api/expenses', [
            'category_id' => 'not-a-uuid',
            'amount' => 500,
        ])->assertStatus(422)->assertJsonValidationErrors('category_id');
    }

    public function test_edit_and_delete(): void
    {
        $this->newFamily();
        $id = $this->addExpense('groceries', 1000, '2026-10-20');

        $this->putJson("/api/expenses/{$id}", ['amount' => 1200, 'note' => 'Corrected'])
            ->assertOk()
            ->assertJsonPath('expense.amount', 1200)
            ->assertJsonPath('expense.note', 'Corrected');

        $this->deleteJson("/api/expenses/{$id}")->assertOk();

        $this->getJson('/api/expenses?month=2026-10')->assertJsonCount(0, 'expenses');
        $this->assertSoftDeleted('expenses', ['id' => $id]);
    }

    public function test_other_families_cannot_see_or_change_expenses(): void
    {
        $this->newFamily('Ayesha');
        $ayeshasExpense = $this->addExpense('groceries', 1000, '2026-10-20');

        $this->newFamily('Bilal');

        $this->getJson('/api/expenses?month=2026-10')->assertJsonCount(0, 'expenses');
        $this->putJson("/api/expenses/{$ayeshasExpense}", ['amount' => 1])->assertNotFound();
        $this->deleteJson("/api/expenses/{$ayeshasExpense}")->assertNotFound();

        $this->assertSame(1000, Expense::withoutGlobalScopes()->find($ayeshasExpense)->amount);
    }

    public function test_cannot_use_another_familys_custom_category(): void
    {
        $ayesha = $this->newFamily('Ayesha');
        $custom = Category::withoutGlobalScopes()->create([
            'household_id' => $ayesha,
            'key' => 'pet_food',
            'name_en' => 'Pet food',
            'name_ur' => 'پالتو جانور کی خوراک',
            'budget_group' => 'other',
        ]);

        $this->newFamily('Bilal');

        $this->postJson('/api/expenses', [
            'category_id' => $custom->id,
            'amount' => 500,
        ])->assertStatus(422)->assertJsonValidationErrors('category_id');
    }

    public function test_an_offline_expense_sent_twice_is_saved_once(): void
    {
        $this->newFamily();
        $category = $this->getJson('/api/categories')->json('categories.0.id');
        $id = (string) \Illuminate\Support\Str::uuid();
        $body = ['id' => $id, 'category_id' => $category, 'amount' => 1200, 'spent_on' => now('Asia/Karachi')->toDateString()];

        $this->postJson('/api/expenses', $body)->assertCreated()->assertJsonPath('expense.id', $id);
        // The connection dropped before the app heard back, so it sends again.
        $this->postJson('/api/expenses', $body)->assertOk()->assertJsonPath('already_saved', true);
        $this->getJson('/api/expenses')->assertJsonPath('summary.spent', 1200)->assertJsonCount(1, 'expenses');

        // Another family cannot reuse or read it through that id.
        $this->newFamily('Bilal');
        $other = $this->getJson('/api/categories')->json('categories.0.id');
        $this->postJson('/api/expenses', ['id' => $id, 'category_id' => $other, 'amount' => 5])
            ->assertStatus(422)->assertJsonMissingPath('expense');
        $this->postJson('/api/expenses', ['id' => 'not-a-uuid', 'category_id' => $other, 'amount' => 5])
            ->assertStatus(422)->assertJsonValidationErrors(['id']);
        $this->getJson('/api/expenses')->assertJsonPath('summary.spent', 0);
    }
}

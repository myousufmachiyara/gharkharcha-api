<?php

namespace Tests\Feature;

use App\Models\BudgetLine;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HouseholdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'display_name' => 'Ayesha',
            'adults' => 2,
            'children' => 2,
            'elders' => 1,
            'food_preference' => 'meat_3x',
            'diabetic_friendly' => false,
            'shop_types' => ['kiryana', 'utility_store'],
            'monthly_income' => 165000,
            'salary_day' => 1,
            'budget' => [
                'rent' => 34700, 'groceries_daily' => 42900, 'bills' => 14900,
                'school' => 13200, 'transport' => 9100, 'health' => 4600,
                'other' => 4500, 'savings' => 24800, 'buffer' => 16300,
            ],
        ], $overrides);
    }

    private function actingAsNewUser(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_onboarding_creates_household_member_and_budget(): void
    {
        $user = $this->actingAsNewUser();

        $this->postJson('/api/households', $this->payload())
            ->assertCreated()
            ->assertJsonPath('household.name', "Ayesha's household")
            ->assertJsonPath('household.city', 'Karachi')
            ->assertJsonPath('household.people', 5)
            ->assertJsonPath('member.role', 'admin')
            ->assertJsonCount(9, 'household.budget')
            ->assertJsonPath('household.budget.0.budget_group', 'rent');

        $this->assertDatabaseHas('household_members', ['user_id' => $user->id, 'role' => 'admin']);
        $this->assertSame(165000, (int) BudgetLine::withoutGlobalScopes()->sum('monthly_amount'));

        $this->getJson('/api/me')->assertOk()->assertJsonPath('household.name', "Ayesha's household");
    }

    public function test_a_user_cannot_create_two_households(): void
    {
        $this->actingAsNewUser();

        $this->postJson('/api/households', $this->payload())->assertCreated();
        $this->postJson('/api/households', $this->payload())
            ->assertStatus(409)
            ->assertJsonPath('code', 'household_exists');
    }

    public function test_budget_above_income_is_rejected(): void
    {
        $this->actingAsNewUser();

        $this->postJson('/api/households', $this->payload(['budget' => ['rent' => 200000]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('budget');
    }

    public function test_missing_fields_get_clear_messages(): void
    {
        $this->actingAsNewUser();

        $payload = $this->payload(['display_name' => '']);
        $payload['shop_types'] = [];

        $this->postJson('/api/households', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['display_name', 'shop_types']);
    }

    public function test_household_routes_need_a_household_first(): void
    {
        $this->actingAsNewUser();

        $this->getJson('/api/budget')
            ->assertStatus(409)
            ->assertJsonPath('code', 'household_required');
    }

    public function test_each_family_only_sees_its_own_data(): void
    {
        $this->actingAsNewUser();
        $this->postJson('/api/households', $this->payload())->assertCreated();

        $this->actingAsNewUser();
        $this->postJson('/api/households', $this->payload([
            'display_name' => 'Bilal',
            'monthly_income' => 80000,
            'budget' => [
                'rent' => 20000, 'groceries_daily' => 25000, 'bills' => 8000,
                'school' => 0, 'transport' => 5000, 'health' => 2000,
                'other' => 2000, 'savings' => 10000, 'buffer' => 8000,
            ],
        ]))->assertCreated();

        // 18 budget lines exist in total, but Bilal sees only his 9.
        $this->assertSame(18, BudgetLine::withoutGlobalScopes()->count());

        $this->getJson('/api/budget')
            ->assertOk()
            ->assertJsonCount(9, 'lines')
            ->assertJsonPath('total', 80000)
            ->assertJsonPath('lines.0.monthly_amount', 20000);

        $this->getJson('/api/household')
            ->assertOk()
            ->assertJsonPath('household.name', "Bilal's household");
    }

    public function test_categories_include_built_ins_but_not_other_families_custom_ones(): void
    {
        $this->actingAsNewUser();
        $first = $this->postJson('/api/households', $this->payload())->json('household.id');

        Category::withoutGlobalScopes()->create([
            'household_id' => $first,
            'key' => 'pet_food',
            'name_en' => 'Pet food',
            'name_ur' => 'پالتو جانور کی خوراک',
            'budget_group' => 'other',
        ]);

        $this->getJson('/api/categories')->assertOk()->assertJsonCount(21, 'categories');

        $this->actingAsNewUser();
        $this->postJson('/api/households', $this->payload(['display_name' => 'Bilal']))->assertCreated();

        $this->getJson('/api/categories')->assertOk()->assertJsonCount(20, 'categories');
    }

    public function test_admin_can_update_the_budget(): void
    {
        $this->actingAsNewUser();
        $this->postJson('/api/households', $this->payload())->assertCreated();

        $this->putJson('/api/budget', ['lines' => ['rent' => 36000, 'buffer' => 15000]])
            ->assertOk()
            ->assertJsonPath('lines.0.monthly_amount', 36000);
    }
}

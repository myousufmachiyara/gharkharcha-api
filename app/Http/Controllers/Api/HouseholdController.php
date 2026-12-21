<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateHouseholdRequest;
use App\Http\Resources\HouseholdResource;
use App\Http\Resources\MemberResource;
use App\Models\BudgetLine;
use App\Models\Household;
use App\Models\HouseholdMember;
use App\Models\IncomeSource;
use App\Models\User;
use App\Support\CurrentHousehold;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class HouseholdController extends Controller
{
    /**
     * POST /api/households
     * Creates the household, the admin member and the budget in one transaction.
     */
    public function store(CreateHouseholdRequest $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validated();
        $name = trim($data['display_name']);

        $result = DB::transaction(function () use ($data, $name, $user) {
            // Lock this user's row so two taps on "Use this budget"
            // cannot create two households.
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($user->membership()->exists()) {
                return null;
            }

            $household = Household::create([
                'name' => "{$name}'s household",
                'city' => $data['city'] ?? 'Karachi',
                'salary_day' => $data['salary_day'],
                'monthly_income_estimate' => $data['monthly_income'],
                'adults_count' => $data['adults'],
                'children_count' => $data['children'],
                'elders_count' => $data['elders'],
                'food_preference' => $data['food_preference'],
                'diabetic_friendly' => $data['diabetic_friendly'],
                'shop_types' => array_values($data['shop_types']),
                'language' => $data['language'] ?? 'en',
                'created_by' => $user->id,
            ]);

            $member = HouseholdMember::create([
                'household_id' => $household->id,
                'user_id' => $user->id,
                'display_name' => $name,
                'role' => 'admin',
                'is_earner' => true,
            ]);

            foreach (BudgetLine::GROUPS as $group) {
                BudgetLine::create([
                    'household_id' => $household->id,
                    'budget_group' => $group,
                    'monthly_amount' => $data['budget'][$group],
                ]);
            }

            // The income from setup becomes the first income source,
            // so the Income screen is not empty and can be edited later.
            $source = new IncomeSource([
                'member_id' => $member->id,
                'type' => 'salary',
                'label' => 'Household income',
                'expected_amount' => $data['monthly_income'],
                'frequency' => 'monthly',
                'due_day' => $data['salary_day'],
                'is_after_tax' => true,
            ]);
            $source->household_id = $household->id;
            $source->created_by = $user->id;
            $source->save();

            $user->update(['name' => $name]);

            return [$household, $member];
        });

        if ($result === null) {
            return response()->json([
                'message' => 'You already belong to a household.',
                'code' => 'household_exists',
            ], 409);
        }

        [$household, $member] = $result;

        // Reload so database defaults (plan, status, ...) are included.
        $household = $household->fresh('budgetLines');
        $member = $member->fresh();

        return response()->json([
            'household' => new HouseholdResource($household),
            'member' => new MemberResource($member),
        ], 201);
    }

    /** GET /api/household */
    public function show(CurrentHousehold $current): JsonResponse
    {
        $household = $current->household->load('budgetLines');

        return response()->json([
            'household' => new HouseholdResource($household),
            'member' => new MemberResource($current->member),
        ]);
    }
}

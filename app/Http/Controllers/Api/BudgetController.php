<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BudgetLineResource;
use App\Models\BudgetLine;
use App\Support\CurrentHousehold;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BudgetController extends Controller
{
    /** GET /api/budget */
    public function index(): JsonResponse
    {
        $lines = BudgetLine::query()->get()->sortBy(
            fn (BudgetLine $line) => array_search($line->budget_group, BudgetLine::GROUPS, true),
        )->values();

        return response()->json([
            'lines' => BudgetLineResource::collection($lines),
            'total' => $lines->sum('monthly_amount'),
        ]);
    }

    /**
     * PUT /api/budget  { "lines": { "rent": 35000, "groceries_daily": 42600, ... } }
     * Only admins can change the budget.
     */
    public function update(Request $request, CurrentHousehold $current): JsonResponse
    {
        if (! $current->isAdmin()) {
            return response()->json(['message' => 'Only the household admin can change the budget.'], 403);
        }

        $rules = ['lines' => ['required', 'array']];
        foreach (BudgetLine::GROUPS as $group) {
            $rules["lines.{$group}"] = ['sometimes', 'integer', 'min:0', 'max:100000000'];
        }
        $data = $request->validate($rules);

        // Ignore anything that is not a known budget group.
        $lines = array_intersect_key($data['lines'], array_flip(BudgetLine::GROUPS));

        DB::transaction(function () use ($lines) {
            foreach ($lines as $group => $amount) {
                BudgetLine::updateOrCreate(
                    ['budget_group' => $group],
                    ['monthly_amount' => $amount],
                );
            }
        });

        return $this->index();
    }
}

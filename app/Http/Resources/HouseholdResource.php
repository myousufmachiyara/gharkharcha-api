<?php

namespace App\Http\Resources;

use App\Models\BudgetLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HouseholdResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'city' => $this->city,
            'area' => $this->area,
            'plan' => $this->plan,
            'plan_renews_at' => $this->plan_renews_at?->toIso8601String(),
            'salary_day' => $this->salary_day,
            'monthly_income_estimate' => $this->monthly_income_estimate,
            'adults' => $this->adults_count,
            'children' => $this->children_count,
            'elders' => $this->elders_count,
            'people' => $this->peopleCount(),
            'food_preference' => $this->food_preference,
            'diabetic_friendly' => $this->diabetic_friendly,
            'shop_types' => $this->shop_types ?? [],
            'language' => $this->language,
            'budget' => $this->whenLoaded('budgetLines', fn () => BudgetLineResource::collection(
                $this->budgetLines->sortBy(
                    fn ($line) => array_search($line->budget_group, BudgetLine::GROUPS, true),
                )->values(),
            )),
        ];
    }
}

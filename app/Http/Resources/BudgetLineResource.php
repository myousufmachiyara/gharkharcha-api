<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'budget_group' => $this->budget_group,
            'monthly_amount' => $this->monthly_amount,
        ];
    }
}

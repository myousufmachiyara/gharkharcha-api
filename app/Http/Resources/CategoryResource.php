<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name_en' => $this->name_en,
            'name_ur' => $this->name_ur,
            'budget_group' => $this->budget_group,
            'icon' => $this->icon,
            'is_custom' => $this->household_id !== null,
        ];
    }
}

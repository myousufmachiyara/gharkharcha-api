<?php

namespace App\Http\Resources;

use App\Support\CurrentHousehold;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExpenseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $current = app()->bound(CurrentHousehold::class) ? app(CurrentHousehold::class) : null;
        $userId = $request->user()?->id;

        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'spent_on' => $this->spent_on?->toDateString(),
            'payment_method' => $this->payment_method,
            'note' => $this->note,
            'is_personal' => $this->is_personal,
            'source' => $this->source,
            'member_id' => $this->member_id,
            'category' => $this->whenLoaded('category', fn () => new CategoryResource($this->category)),
            'can_edit' => ($userId !== null && (int) $this->created_by === (int) $userId)
                || ($current?->isAdmin() ?? false),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

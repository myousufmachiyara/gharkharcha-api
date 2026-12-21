<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'household_id' => $this->household_id,
            'user_id' => $this->user_id,
            'display_name' => $this->display_name,
            'age_group' => $this->age_group,
            'role' => $this->role,
            'is_earner' => $this->is_earner,
            'status' => $this->status,
        ];
    }
}

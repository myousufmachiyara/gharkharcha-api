<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Committee extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    protected $fillable = [
        'name',
        'monthly_amount',
        'members_count',
        'start_month',
        'payout_month',
    ];

    protected function casts(): array
    {
        return [
            'monthly_amount' => 'integer',
            'members_count' => 'integer',
            'start_month' => 'date',
            'payout_month' => 'date',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CommitteePayment::class);
    }
}

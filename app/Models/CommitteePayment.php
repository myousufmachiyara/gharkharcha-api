<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommitteePayment extends Model
{
    use BelongsToHousehold, HasUuids;

    protected $fillable = [
        'committee_id',
        'for_month',
        'amount',
        'paid_on',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'for_month' => 'date',
            'paid_on' => 'date',
        ];
    }

    public function committee(): BelongsTo
    {
        return $this->belongsTo(Committee::class);
    }
}

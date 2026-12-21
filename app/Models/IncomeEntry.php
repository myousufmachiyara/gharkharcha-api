<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class IncomeEntry extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    protected $fillable = [
        'source_id',
        'member_id',
        'amount',
        'received_on',
        'spread_months',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'received_on' => 'date',
            'spread_months' => 'integer',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(IncomeSource::class, 'source_id');
    }
}

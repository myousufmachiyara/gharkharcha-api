<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class YearlyCost extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    protected $fillable = [
        'name',
        'amount',
        'due_date',
        'saved_amount',
        'repeats_yearly',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'due_date' => 'date',
            'saved_amount' => 'integer',
            'repeats_yearly' => 'boolean',
        ];
    }
}

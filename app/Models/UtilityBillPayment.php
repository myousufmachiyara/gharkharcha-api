<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class UtilityBillPayment extends Model
{
    use BelongsToHousehold, HasUuids;

    protected $fillable = [
        'utility_bill_id',
        'month',
        'amount',
        'paid_on',
        'expense_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_on' => 'date',
        ];
    }
}

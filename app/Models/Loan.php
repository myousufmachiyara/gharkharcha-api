<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Loan extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    protected $fillable = [
        'kind',
        'direction',
        'counterparty',
        'principal',
        'monthly_payment',
        'installments_total',
        'due_day',
        'clear_by',
        'status',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'principal' => 'integer',
            'monthly_payment' => 'integer',
            'installments_total' => 'integer',
            'due_day' => 'integer',
            'clear_by' => 'date',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(LoanPayment::class);
    }
}

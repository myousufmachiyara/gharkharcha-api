<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ZakatYear extends Model
{
    use BelongsToHousehold, HasUuids;

    protected $fillable = [
        'year',
        'cash_at_home',
        'bank_and_wallets',
        'committee_paid',
        'gold_silver',
        'business_stock',
        'lent_to_others',
        'debts_due',
        'silver_rate_per_tola',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'cash_at_home' => 'integer',
            'bank_and_wallets' => 'integer',
            'committee_paid' => 'integer',
            'gold_silver' => 'integer',
            'business_stock' => 'integer',
            'lent_to_others' => 'integer',
            'debts_due' => 'integer',
            'silver_rate_per_tola' => 'integer',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ZakatPayment::class);
    }
}

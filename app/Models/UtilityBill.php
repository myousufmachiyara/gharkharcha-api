<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class UtilityBill extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    /** provider => [label, kind]. Karachi first; other cities come later. */
    public const PROVIDERS = [
        'ke' => ['K-Electric', 'electricity'],
        'ssgc' => ['SSGC', 'gas'],
        'kwsc' => ['KW&SC', 'water'],
        'ptcl' => ['PTCL', 'internet'],
        'other' => [null, null],
    ];

    /** kind => [label, built-in category key]. */
    public const KINDS = [
        'electricity' => ['Electricity', 'electricity'],
        'gas' => ['Gas', 'gas'],
        'water' => ['Water', 'water'],
        'internet' => ['Internet', 'internet_mobile'],
    ];

    protected $fillable = [
        'provider',
        'kind',
        'nickname',
        'consumer_number',
        'due_day',
        'usual_amount',
        'remind_days_before',
    ];

    protected function casts(): array
    {
        return [
            'due_day' => 'integer',
            'usual_amount' => 'integer',
            'remind_days_before' => 'integer',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(UtilityBillPayment::class);
    }

    /** "Ghar", or "K-Electric", or "Water" for another company. */
    public function displayName(): string
    {
        return $this->nickname
            ?: (self::PROVIDERS[$this->provider][0] ?? null)
            ?: self::KINDS[$this->kind][0];
    }
}

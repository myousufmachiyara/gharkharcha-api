<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'language',
        'password',
        'email_verified_at',
        'preferences',
    ];

    /** Defaults for settings the user has not changed yet (PDF page 30). */
    public const DEFAULT_PREFERENCES = [
        'simple_mode' => false,
        'work_offline' => true,
        'read_sms' => false,
        'share_prices' => true,
        'pantry_offers' => true,
        'notify_bills' => true,
        'notify_budget' => true,
        'notify_income' => true,
        'notify_savings' => true,
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
        ];
    }

    public function settings(): array
    {
        return array_merge(self::DEFAULT_PREFERENCES, $this->preferences ?? []);
    }

    /** V1: one household per user. */
    public function membership(): HasOne
    {
        return $this->hasOne(HouseholdMember::class)->with('household');
    }
}

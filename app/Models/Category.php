<?php

namespace App\Models;

use App\Support\CurrentHousehold;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Built-in categories have household_id = null and are visible to everyone.
 * A household can add its own; those are visible only to that household.
 */
class Category extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'household_id',
        'key',
        'name_en',
        'name_ur',
        'budget_group',
        'icon',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('household', function (Builder $query) {
            if (app()->bound(CurrentHousehold::class)) {
                $query->where(function (Builder $q) {
                    $q->whereNull('categories.household_id')
                        ->orWhere('categories.household_id', app(CurrentHousehold::class)->id());
                });
            }
        });
    }
}

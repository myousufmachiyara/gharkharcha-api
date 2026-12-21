<?php

namespace App\Models\Concerns;

use App\Models\Household;
use App\Support\CurrentHousehold;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Every query on a model using this trait only sees the current
 * household's rows, and new rows are stamped with household_id and
 * created_by automatically. This is GharKharcha's main privacy rule.
 *
 * Models without a created_by column set: const TRACKS_CREATOR = false;
 */
trait BelongsToHousehold
{
    public static function bootBelongsToHousehold(): void
    {
        static::addGlobalScope('household', function (Builder $query) {
            if (app()->bound(CurrentHousehold::class)) {
                $query->where(
                    $query->getModel()->qualifyColumn('household_id'),
                    app(CurrentHousehold::class)->id(),
                );
            }
        });

        static::creating(function ($model) {
            if (app()->bound(CurrentHousehold::class)) {
                $model->household_id ??= app(CurrentHousehold::class)->id();
            }

            $tracksCreator = defined($model::class.'::TRACKS_CREATOR')
                ? constant($model::class.'::TRACKS_CREATOR')
                : true;

            if ($tracksCreator) {
                $model->created_by ??= auth()->id();
            }
        });
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}

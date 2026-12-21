<?php

namespace App\Http\Middleware;

use App\Models\HouseholdMember;
use App\Support\CurrentHousehold;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds the signed-in user's household and makes it the "current"
 * household for this request. Every household model then only sees
 * that household's rows (see BelongsToHousehold).
 */
class EnsureHouseholdMember
{
    public function handle(Request $request, Closure $next): Response
    {
        $member = HouseholdMember::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('user_id', $request->user()->id)
            ->with('household')
            ->first();

        if (! $member || ! $member->household) {
            return response()->json([
                'message' => 'Set up your household first.',
                'code' => 'household_required',
            ], 409);
        }

        app()->instance(CurrentHousehold::class, new CurrentHousehold($member->household, $member));

        try {
            return $next($request);
        } finally {
            // Never let one request's household leak into the next
            // (matters for tests and for Laravel Octane).
            app()->forgetInstance(CurrentHousehold::class);
        }
    }
}

<?php

namespace App\Support;

use App\Models\Household;
use App\Models\HouseholdMember;

/**
 * The household of the signed-in user for this request.
 * Set by the EnsureHouseholdMember middleware.
 */
class CurrentHousehold
{
    public function __construct(
        public readonly Household $household,
        public readonly HouseholdMember $member,
    ) {}

    public function id(): string
    {
        return $this->household->id;
    }

    public function isAdmin(): bool
    {
        return $this->member->role === 'admin';
    }
}

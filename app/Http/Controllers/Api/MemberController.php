<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\MemberResource;
use App\Models\HouseholdMember;
use Illuminate\Http\JsonResponse;

class MemberController extends Controller
{
    /** GET /api/members — people in the household (for "Received by" and later Family). */
    public function index(): JsonResponse
    {
        $members = HouseholdMember::query()
            ->orderByRaw("case role when 'admin' then 0 when 'earner' then 1 else 2 end")
            ->orderBy('created_at')
            ->get();

        return response()->json(['members' => MemberResource::collection($members)]);
    }
}

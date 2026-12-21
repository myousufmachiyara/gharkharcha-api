<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\CurrentHousehold;
use App\Support\PayPeriod;
use App\Support\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    /** GET /api/report?month=2026-09 — default: last month. */
    public function show(Request $request, CurrentHousehold $current): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $month = $request->filled('month')
            ? CarbonImmutable::createFromFormat('!Y-m', (string) $request->input('month'), PayPeriod::TIMEZONE)
            : PayPeriod::today()->startOfMonth()->subMonthNoOverflow();

        return response()->json(ReportCalculator::forMonth($current->household, $month));
    }
}

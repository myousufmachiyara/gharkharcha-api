<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ZakatPayment;
use App\Models\ZakatYear;
use App\Support\PayPeriod;
use App\Support\ZakatCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Zakat guide (PDF page 22).
 */
class ZakatController extends Controller
{
    /** GET /api/zakat?year=2026 */
    public function show(Request $request): JsonResponse
    {
        return response()->json(ZakatCalculator::forYear($this->year($request)));
    }

    /**
     * PUT /api/zakat  { year?, cash_at_home, bank_and_wallets, gold_silver, ... }
     * Fields sent as null for committee_paid, lent_to_others and debts_due go
     * back to "filled in from the app".
     */
    public function update(Request $request): JsonResponse
    {
        $money = ['nullable', 'integer', 'between:0,100000000000'];
        $data = $request->validate([
            'year' => ['nullable', 'integer', 'between:2020,2100'],
            'cash_at_home' => $money,
            'bank_and_wallets' => $money,
            'committee_paid' => $money,
            'gold_silver' => $money,
            'business_stock' => $money,
            'lent_to_others' => $money,
            'debts_due' => $money,
            'silver_rate_per_tola' => ['nullable', 'integer', 'between:1,10000000'],
        ]);

        $year = $this->year($request);
        unset($data['year']);
        foreach (['cash_at_home', 'bank_and_wallets', 'gold_silver', 'business_stock'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] ??= 0;
            }
        }

        ZakatYear::query()->updateOrCreate(['year' => $year], $data);

        return response()->json(ZakatCalculator::forYear($year));
    }

    /** POST /api/zakat/payments  { amount, note?, year? } */
    public function pay(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'between:1,100000000'],
            'note' => ['nullable', 'string', 'max:120'],
            'year' => ['nullable', 'integer', 'between:2020,2100'],
        ]);
        $year = $this->year($request);
        $record = ZakatYear::query()->firstOrCreate(['year' => $year]);

        ZakatPayment::create([
            'zakat_year_id' => $record->id,
            'amount' => $data['amount'],
            'paid_on' => PayPeriod::today()->toDateString(),
            'note' => $data['note'] ?? null,
        ]);

        return response()->json(ZakatCalculator::forYear($year), 201);
    }

    /** DELETE /api/zakat/payments/{id} */
    public function deletePayment(string $id): JsonResponse
    {
        abort_unless(Str::isUuid($id), 404);
        ZakatPayment::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function year(Request $request): int
    {
        return (int) ($request->input('year') ?: PayPeriod::today()->year);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IncomeEntryRequest;
use App\Http\Requests\IncomeSourceRequest;
use App\Models\IncomeEntry;
use App\Models\IncomeSource;
use App\Support\CurrentHousehold;
use App\Support\IncomeCalculator;
use App\Support\PayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Income screen (PDF page 18) and Add income (page 19).
 */
class IncomeController extends Controller
{
    /** GET /api/income?month=2026-10 */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $month = $request->filled('month')
            ? CarbonImmutable::createFromFormat('!Y-m', (string) $request->input('month'), PayPeriod::TIMEZONE)
            : PayPeriod::today()->startOfMonth();

        $result = IncomeCalculator::forMonth($month);

        return response()->json([
            'month' => $month->format('Y-m'),
            'summary' => [
                'safe' => $result['safe'],
                'expected' => $result['expected'],
                'received' => $result['received'],
                'sources_count' => count($result['sources']),
                'earners' => $result['earners'],
            ],
            'sources' => $result['sources'],
            'one_offs' => $result['one_offs'],
            'spread' => $result['spread'],
        ]);
    }

    /** POST /api/income-sources */
    public function storeSource(IncomeSourceRequest $request, CurrentHousehold $current): JsonResponse
    {
        $data = $request->validated();
        $data['member_id'] = $data['member_id'] ?? $current->member->id;

        $source = IncomeSource::create($data);

        return response()->json(['id' => $source->id], 201);
    }

    /** PUT /api/income-sources/{id} */
    public function updateSource(IncomeSourceRequest $request, string $id): JsonResponse
    {
        $source = $this->findSource($id);
        $source->update($request->validated());

        return response()->json(['id' => $source->id]);
    }

    /** DELETE /api/income-sources/{id} */
    public function destroySource(string $id): JsonResponse
    {
        $this->findSource($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * POST /api/income-sources/{id}/received  { amount?, received_on? }
     * "Mark as received". Without an amount it records whatever is still due this month.
     */
    public function markReceived(Request $request, CurrentHousehold $current, string $id): JsonResponse
    {
        $source = $this->findSource($id);
        $today = PayPeriod::today();

        $data = $request->validate([
            'amount' => ['nullable', 'integer', 'between:1,100000000'],
            'received_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
        ]);

        $receivedOn = isset($data['received_on'])
            ? CarbonImmutable::parse($data['received_on'], PayPeriod::TIMEZONE)
            : $today;

        $amount = $data['amount'] ?? null;
        if ($amount === null) {
            $alreadyIn = (int) IncomeEntry::query()
                ->where('source_id', $source->id)
                ->where('spread_months', 1)
                ->whereBetween('received_on', [
                    $receivedOn->startOfMonth()->toDateString(),
                    $receivedOn->endOfMonth()->toDateString(),
                ])
                ->sum('amount');
            $amount = max(1, IncomeCalculator::monthlyExpected($source) - $alreadyIn);
        }

        $entry = IncomeEntry::create([
            'source_id' => $source->id,
            'member_id' => $source->member_id ?? $current->member->id,
            'amount' => $amount,
            'received_on' => $receivedOn->toDateString(),
            'spread_months' => 1,
            'note' => $source->label,
        ]);

        return response()->json(['id' => $entry->id, 'amount' => $amount], 201);
    }

    /** POST /api/income-entries — money received once (remittance, bonus, gift). */
    public function storeEntry(IncomeEntryRequest $request, CurrentHousehold $current): JsonResponse
    {
        $data = $request->validated();

        $entry = IncomeEntry::create([
            'amount' => $data['amount'],
            'received_on' => $data['received_on'] ?? PayPeriod::today()->toDateString(),
            'spread_months' => $data['spread_months'] ?? 1,
            'note' => $data['note'],
            'member_id' => $data['member_id'] ?? $current->member->id,
        ]);

        return response()->json(['id' => $entry->id], 201);
    }

    /** DELETE /api/income-entries/{id} */
    public function destroyEntry(string $id): JsonResponse
    {
        abort_unless(Str::isUuid($id), 404);
        IncomeEntry::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function findSource(string $id): IncomeSource
    {
        abort_unless(Str::isUuid($id), 404);

        return IncomeSource::query()->findOrFail($id);
    }
}

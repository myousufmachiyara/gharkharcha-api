<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\YearlyCost;
use App\Support\PayPeriod;
use App\Support\PlannerCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Yearly planner (PDF page 21).
 */
class PlannerController extends Controller
{
    /** GET /api/planner */
    public function index(): JsonResponse
    {
        return response()->json(PlannerCalculator::overview());
    }

    /** POST /api/yearly-costs */
    public function store(Request $request): JsonResponse
    {
        $cost = YearlyCost::create($this->validated($request));

        return response()->json(['id' => $cost->id], 201);
    }

    /** PUT /api/yearly-costs/{id} */
    public function update(Request $request, string $id): JsonResponse
    {
        $cost = $this->find($id);
        $cost->update($this->validated($request, editing: true));

        return response()->json(['id' => $cost->id]);
    }

    /** DELETE /api/yearly-costs/{id} */
    public function destroy(string $id): JsonResponse
    {
        $this->find($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * POST /api/yearly-costs/{id}/save  { amount }
     * Money put aside for this cost. Negative takes it back out.
     */
    public function save(Request $request, string $id): JsonResponse
    {
        $cost = $this->find($id);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'not_in:0', 'between:-1000000000,1000000000'],
        ], ['amount.not_in' => 'Enter an amount.']);

        $newSaved = (int) $cost->saved_amount + $data['amount'];
        if ($newSaved < 0) {
            throw ValidationException::withMessages([
                'amount' => 'Only Rs '.number_format((int) $cost->saved_amount).' is saved for this.',
            ]);
        }

        $cost->update(['saved_amount' => min($newSaved, (int) $cost->amount)]);

        return response()->json(['saved' => (int) $cost->saved_amount]);
    }

    private function validated(Request $request, bool $editing = false): array
    {
        $required = $editing ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:60'],
            'amount' => [$required, 'integer', 'between:1,1000000000'],
            'due_date' => [$required, 'date_format:Y-m-d', 'after_or_equal:'.PayPeriod::today()->startOfMonth()->toDateString()],
            'saved_amount' => ['sometimes', 'integer', 'min:0'],
            'repeats_yearly' => ['sometimes', 'boolean'],
        ], [
            'name.required' => 'Name the cost, e.g. Qurbani share.',
            'amount.required' => 'Enter the amount.',
            'due_date.required' => 'Pick when it is needed.',
            'due_date.after_or_equal' => 'Pick a date from this month onwards.',
        ]);
    }

    private function find(string $id): YearlyCost
    {
        abort_unless(Str::isUuid($id), 404);

        return YearlyCost::query()->findOrFail($id);
    }
}

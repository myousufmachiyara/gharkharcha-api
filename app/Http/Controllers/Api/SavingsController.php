<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Committee;
use App\Models\CommitteePayment;
use App\Models\GoalContribution;
use App\Models\SavingsGoal;
use App\Support\CurrentHousehold;
use App\Support\PayPeriod;
use App\Support\SavingsCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Bachat tab (PDF page 11).
 */
class SavingsController extends Controller
{
    /** GET /api/bachat */
    public function index(CurrentHousehold $current): JsonResponse
    {
        return response()->json(SavingsCalculator::overview($current->household));
    }

    // ------------------------------------------------------------------ goals

    /** POST /api/goals */
    public function storeGoal(Request $request): JsonResponse
    {
        $data = $this->validateGoal($request);
        $goal = SavingsGoal::create($data);

        if (($data['starting_amount'] ?? 0) > 0) {
            GoalContribution::create([
                'goal_id' => $goal->id,
                'amount' => $data['starting_amount'],
                // Money saved before the app: not counted as this month's saving.
                'contributed_on' => PayPeriod::today()->startOfMonth()->subDay()->toDateString(),
            ]);
        }

        return response()->json(['id' => $goal->id], 201);
    }

    /** PUT /api/goals/{id} */
    public function updateGoal(Request $request, string $id): JsonResponse
    {
        $goal = $this->goal($id);
        $data = $this->validateGoal($request, editing: true);
        unset($data['starting_amount']);
        $goal->update($data);

        return response()->json(['id' => $goal->id]);
    }

    /** DELETE /api/goals/{id} */
    public function destroyGoal(string $id): JsonResponse
    {
        $this->goal($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * POST /api/goals/{id}/contributions  { amount }
     * Positive = put money in. Negative = took money out.
     */
    public function contribute(Request $request, string $id): JsonResponse
    {
        $goal = $this->goal($id);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'not_in:0', 'between:-100000000,100000000'],
            'contributed_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.PayPeriod::today()->toDateString()],
        ], ['amount.not_in' => 'Enter an amount.']);

        if ($data['amount'] < 0) {
            $saved = (int) GoalContribution::query()->where('goal_id', $goal->id)->sum('amount');
            if (-$data['amount'] > $saved) {
                throw ValidationException::withMessages([
                    'amount' => 'Only Rs '.number_format($saved).' is saved in this goal.',
                ]);
            }
        }

        $c = GoalContribution::create([
            'goal_id' => $goal->id,
            'amount' => $data['amount'],
            'contributed_on' => $data['contributed_on'] ?? PayPeriod::today()->toDateString(),
        ]);

        return response()->json(['id' => $c->id], 201);
    }

    // ------------------------------------------------------------- committees

    /** POST /api/committees */
    public function storeCommittee(Request $request): JsonResponse
    {
        $data = $this->validateCommittee($request);
        $committee = Committee::create($data);

        return response()->json(['id' => $committee->id], 201);
    }

    /** PUT /api/committees/{id} */
    public function updateCommittee(Request $request, string $id): JsonResponse
    {
        $committee = $this->committee($id);
        $committee->update($this->validateCommittee($request));

        return response()->json(['id' => $committee->id]);
    }

    /** DELETE /api/committees/{id} */
    public function destroyCommittee(string $id): JsonResponse
    {
        $this->committee($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * POST /api/committees/{id}/payments  { month? "2026-10" }
     * No month = the oldest unpaid month up to now.
     */
    public function payCommittee(Request $request, string $id): JsonResponse
    {
        $committee = $this->committee($id);
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $row = collect(SavingsCalculator::overview(app(CurrentHousehold::class)->household)['committees'])
            ->firstWhere('id', $committee->id);
        $month = $data['month'] ?? $row['next_to_pay'];

        if ($month === null) {
            throw ValidationException::withMessages(['month' => 'Nothing to pay right now.']);
        }
        $known = collect($row['months'])->firstWhere('month', $month);
        if (! $known) {
            throw ValidationException::withMessages(['month' => 'That month is not part of this committee.']);
        }
        if ($known['paid']) {
            throw ValidationException::withMessages(['month' => 'That month is already paid.']);
        }

        CommitteePayment::create([
            'committee_id' => $committee->id,
            'for_month' => $month.'-01',
            'amount' => $committee->monthly_amount,
            'paid_on' => PayPeriod::today()->toDateString(),
        ]);

        return response()->json(['month' => $month], 201);
    }

    /** DELETE /api/committees/{id}/payments/{month} — undo a payment marked by mistake. */
    public function unpayCommittee(string $id, string $month): JsonResponse
    {
        $committee = $this->committee($id);
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 404);

        $first = CarbonImmutable::createFromFormat('!Y-m', $month);
        CommitteePayment::query()
            ->where('committee_id', $committee->id)
            ->whereBetween('for_month', [$first->toDateString(), $first->endOfMonth()->toDateString()])
            ->delete();

        return response()->json(['message' => 'Removed.']);
    }

    // ---------------------------------------------------------------- helpers

    private function validateGoal(Request $request, bool $editing = false): array
    {
        $required = $editing ? 'sometimes' : 'required';
        $today = PayPeriod::today()->toDateString();

        return $request->validate([
            'name' => [$required, 'string', 'max:60'],
            'kind' => ['sometimes', Rule::in(['goal', 'emergency'])],
            'target_amount' => [$required, 'integer', 'between:1,1000000000'],
            'target_date' => ['nullable', 'date_format:Y-m-d', "after:{$today}"],
            'starting_amount' => ['nullable', 'integer', 'min:0'],
        ], [
            'name.required' => 'Give the goal a name, e.g. Eid shopping.',
            'target_amount.required' => 'Enter how much you want to save.',
            'target_date.after' => 'Pick a date in the future.',
        ]);
    }

    private function validateCommittee(Request $request): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:60'],
            'monthly_amount' => ['required', 'integer', 'between:1,10000000'],
            'members_count' => ['required', 'integer', 'between:2,100'],
            'start_month' => ['required', 'date_format:Y-m'],
            'payout_month' => ['nullable', 'date_format:Y-m'],
        ], [
            'monthly_amount.required' => 'Enter the monthly amount.',
            'members_count.required' => 'Enter how many members.',
            'start_month.required' => 'Pick the first month.',
        ]);

        $start = CarbonImmutable::createFromFormat('!Y-m', $data['start_month']);
        $end = $start->addMonthsNoOverflow($data['members_count'] - 1)->format('Y-m');
        if (! empty($data['payout_month'])
            && ($data['payout_month'] < $data['start_month'] || $data['payout_month'] > $end)) {
            throw ValidationException::withMessages([
                'payout_month' => 'Your payout month must be between the first and last month.',
            ]);
        }

        return [
            'name' => $data['name'] ?? 'Committee',
            'monthly_amount' => $data['monthly_amount'],
            'members_count' => $data['members_count'],
            'start_month' => $data['start_month'].'-01',
            'payout_month' => empty($data['payout_month']) ? null : $data['payout_month'].'-01',
        ];
    }

    private function goal(string $id): SavingsGoal
    {
        abort_unless(Str::isUuid($id), 404);

        return SavingsGoal::query()->findOrFail($id);
    }

    private function committee(string $id): Committee
    {
        abort_unless(Str::isUuid($id), 404);

        return Committee::query()->findOrFail($id);
    }
}

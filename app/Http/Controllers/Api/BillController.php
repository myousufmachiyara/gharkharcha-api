<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Expense;
use App\Models\UtilityBill;
use App\Models\UtilityBillPayment;
use App\Support\BillCalculator;
use App\Support\CurrentHousehold;
use App\Support\PayPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saved utility bills (V1): consumer numbers, due-date reminders, and a
 * paid bill going into Kharcha.
 */
class BillController extends Controller
{
    /** GET /api/bills */
    public function index(): JsonResponse
    {
        return response()->json(BillCalculator::overview());
    }

    /** POST /api/bills */
    public function store(Request $request): JsonResponse
    {
        $bill = UtilityBill::create($this->validated($request));

        return response()->json(['id' => $bill->id], 201);
    }

    /** PUT /api/bills/{id} */
    public function update(Request $request, string $id): JsonResponse
    {
        $bill = $this->find($id);
        $bill->update($this->validated($request, $bill));

        return response()->json(['id' => $bill->id]);
    }

    /** DELETE /api/bills/{id} — past payments stay in Kharcha. */
    public function destroy(string $id): JsonResponse
    {
        $this->find($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * POST /api/bills/{id}/pay  { amount, paid_on? }
     * Marks this month's bill paid and adds it to Kharcha.
     */
    public function pay(Request $request, CurrentHousehold $current, string $id): JsonResponse
    {
        $bill = $this->find($id);
        $today = PayPeriod::today();
        $data = $request->validate([
            'amount' => ['required', 'integer', 'between:1,10000000'],
            'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString(),
                'after_or_equal:'.$today->startOfMonth()->toDateString()],
        ], [
            'amount.required' => 'Enter the bill amount.',
            'amount.between' => 'Enter the bill amount.',
            'paid_on.before_or_equal' => 'The date cannot be in the future.',
            'paid_on.after_or_equal' => 'Pick a date in this month.',
        ]);
        $month = $today->format('Y-m');

        if (UtilityBillPayment::query()->where('utility_bill_id', $bill->id)->where('month', $month)->exists()) {
            throw ValidationException::withMessages(['amount' => 'This month\'s bill is already marked paid.']);
        }

        $categoryKey = UtilityBill::KINDS[$bill->kind][1];
        $categoryId = Category::query()->whereNull('household_id')->where('key', $categoryKey)->value('id');
        abort_if($categoryId === null, 500, 'Bill categories are missing.');

        $payment = DB::transaction(function () use ($bill, $data, $month, $today, $categoryId, $current) {
            $expense = Expense::create([
                'category_id' => $categoryId,
                'member_id' => $current->member->id,
                'amount' => $data['amount'],
                'spent_on' => $data['paid_on'] ?? $today->toDateString(),
                'payment_method' => 'cash',
                'note' => $bill->displayName().' bill · '.$bill->consumer_number,
                'is_personal' => false,
                'source' => 'manual',
            ]);

            return UtilityBillPayment::create([
                'utility_bill_id' => $bill->id,
                'month' => $month,
                'amount' => $data['amount'],
                'paid_on' => $data['paid_on'] ?? $today->toDateString(),
                'expense_id' => $expense->id,
            ]);
        });

        return response()->json(['id' => $payment->id, 'expense_id' => $payment->expense_id], 201);
    }

    /** DELETE /api/bills/{id}/payments/{month} — undo; the Kharcha entry goes too. */
    public function unpay(string $id, string $month): JsonResponse
    {
        $bill = $this->find($id);
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 404);

        $payment = UtilityBillPayment::query()
            ->where('utility_bill_id', $bill->id)
            ->where('month', $month)
            ->firstOrFail();

        DB::transaction(function () use ($payment) {
            if ($payment->expense_id) {
                Expense::query()->whereKey($payment->expense_id)->delete();
            }
            $payment->delete();
        });

        return response()->json(['message' => 'Deleted.']);
    }

    private function validated(Request $request, ?UtilityBill $bill = null): array
    {
        $required = $bill ? 'sometimes' : 'required';
        $data = $request->validate([
            'provider' => [$required, Rule::in(array_keys(UtilityBill::PROVIDERS))],
            'kind' => ['nullable', Rule::in(array_keys(UtilityBill::KINDS))],
            'nickname' => ['nullable', 'string', 'max:40'],
            'consumer_number' => [$required, 'string', 'regex:/^[A-Za-z0-9 \-]{4,30}$/'],
            'due_day' => [$required, 'integer', 'between:1,31'],
            'usual_amount' => ['nullable', 'integer', 'between:1,10000000'],
            'remind_days_before' => ['sometimes', 'integer', 'between:0,10'],
        ], [
            'provider.required' => 'Pick the company.',
            'consumer_number.required' => 'Enter the consumer or account number from the bill.',
            'consumer_number.regex' => 'Use the number printed on the bill (letters, digits and dashes).',
            'due_day.required' => 'Enter the day of the month the bill is due.',
            'due_day.between' => 'Enter a day from 1 to 31.',
            'usual_amount.between' => 'Enter a usual amount, or leave it empty.',
        ]);

        // The company decides the kind; "other" needs one picked.
        $provider = $data['provider'] ?? $bill?->provider;
        $fixedKind = UtilityBill::PROVIDERS[$provider][1];
        if ($fixedKind) {
            $data['kind'] = $fixedKind;
        } elseif (empty($data['kind']) && ! $bill?->kind) {
            throw ValidationException::withMessages(['kind' => 'Pick electricity, gas, water or internet.']);
        } elseif (empty($data['kind'])) {
            unset($data['kind']);
        }

        if (isset($data['consumer_number'])) {
            $data['consumer_number'] = trim(preg_replace('/\s+/', ' ', $data['consumer_number']));
        }

        return $data;
    }

    private function find(string $id): UtilityBill
    {
        abort_unless(Str::isUuid($id), 404);

        return UtilityBill::query()->findOrFail($id);
    }
}

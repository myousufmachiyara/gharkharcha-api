<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoanRequest;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Support\LoanCalculator;
use App\Support\PayPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Udhaar and loans screen (PDF page 20).
 */
class LoanController extends Controller
{
    /** GET /api/loans */
    public function index(): JsonResponse
    {
        $result = LoanCalculator::forToday();

        return response()->json([
            'i_owe' => [
                'balance' => $result['totals']['i_owe']['balance'],
                'due_this_month' => $result['totals']['i_owe']['due_this_month'],
                'loans' => $result['rows']['i_owe'],
            ],
            'owed_to_me' => [
                'balance' => $result['totals']['owed_to_me']['balance'],
                'due_this_month' => $result['totals']['owed_to_me']['due_this_month'],
                'loans' => $result['rows']['owed_to_me'],
            ],
        ]);
    }

    /** POST /api/loans */
    public function store(LoanRequest $request): JsonResponse
    {
        $data = $request->validated();
        $alreadyPaid = (int) ($data['already_paid'] ?? 0);
        unset($data['already_paid']);

        $loan = DB::transaction(function () use ($data, $alreadyPaid) {
            $loan = Loan::create($data + ['direction' => 'i_owe', 'status' => 'active']);

            if ($alreadyPaid > 0) {
                // Dated before this month so it does not count as this month's payment.
                LoanPayment::create([
                    'loan_id' => $loan->id,
                    'amount' => $alreadyPaid,
                    'paid_on' => PayPeriod::today()->startOfMonth()->subDay()->toDateString(),
                    'payment_method' => 'other',
                ]);
            }

            return $loan;
        });

        return response()->json(['id' => $loan->id], 201);
    }

    /** PUT /api/loans/{id} */
    public function update(LoanRequest $request, string $id): JsonResponse
    {
        $loan = $this->find($id);
        $data = $request->validated();
        unset($data['already_paid']);
        $loan->update($data);

        return response()->json(['id' => $loan->id]);
    }

    /** DELETE /api/loans/{id} */
    public function destroy(string $id): JsonResponse
    {
        $this->find($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * POST /api/loans/{id}/payments  { amount?, paid_on?, payment_method?, full? }
     * No amount = this month's due (or the full balance when full=true).
     */
    public function pay(Request $request, string $id): JsonResponse
    {
        $loan = $this->find($id);
        $today = PayPeriod::today()->toDateString();

        $data = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'paid_on' => ['nullable', 'date_format:Y-m-d', "before_or_equal:{$today}"],
            'payment_method' => ['nullable', Rule::in(['cash', 'jazzcash', 'easypaisa', 'card', 'bank', 'other'])],
            'full' => ['nullable', 'boolean'],
        ]);

        $row = collect(LoanCalculator::forToday()['rows'])->flatten(1)->firstWhere('id', $loan->id);
        $balance = $row['balance'];

        if ($balance <= 0) {
            throw ValidationException::withMessages(['amount' => 'This is already fully paid.']);
        }

        $amount = $data['amount']
            ?? (($data['full'] ?? false) || $row['due_this_month'] === 0 ? $balance : $row['due_this_month']);

        if ($amount > $balance) {
            throw ValidationException::withMessages([
                'amount' => 'That is more than what is left: Rs '.number_format($balance).'.',
            ]);
        }

        DB::transaction(function () use ($loan, $amount, $data, $today, $balance) {
            LoanPayment::create([
                'loan_id' => $loan->id,
                'amount' => $amount,
                'paid_on' => $data['paid_on'] ?? $today,
                'payment_method' => $data['payment_method'] ?? 'cash',
            ]);

            if ($amount >= $balance) {
                $loan->update(['status' => 'closed']);
            }
        });

        return response()->json([
            'amount' => $amount,
            'balance' => $balance - $amount,
            'closed' => $amount >= $balance,
        ], 201);
    }

    private function find(string $id): Loan
    {
        abort_unless(Str::isUuid($id), 404);

        return Loan::query()->findOrFail($id);
    }
}

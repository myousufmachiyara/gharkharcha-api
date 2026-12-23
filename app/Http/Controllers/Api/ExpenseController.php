<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExpenseRequest;
use App\Http\Resources\ExpenseResource;
use App\Models\BudgetLine;
use App\Models\Expense;
use App\Models\UtilityBillPayment;
use App\Support\BudgetGroups;
use App\Support\CurrentHousehold;
use App\Support\PayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ExpenseController extends Controller
{
    /**
     * GET /api/expenses?month=2026-10
     * The Kharcha screen: one calendar month's spending per budget group,
     * plus the list of expenses (newest first).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        $month = $request->filled('month')
            ? CarbonImmutable::createFromFormat('!Y-m', (string) $request->input('month'), PayPeriod::TIMEZONE)
            : PayPeriod::today()->startOfMonth();

        $from = $month->startOfMonth()->toDateString();
        $to = $month->endOfMonth()->toDateString();

        $expenses = Expense::query()
            ->with('category')
            ->whereBetween('spent_on', [$from, $to])
            ->orderByDesc('spent_on')
            ->orderByDesc('created_at')
            ->limit(500)
            ->get();

        // Spent per budget group (database does the sum).
        $spentByGroup = Expense::query()
            ->join('categories', 'categories.id', '=', 'expenses.category_id')
            ->whereBetween('expenses.spent_on', [$from, $to])
            ->groupBy('categories.budget_group')
            ->select('categories.budget_group', DB::raw('sum(expenses.amount) as spent'))
            ->get()
            ->pluck('spent', 'budget_group')
            ->map(fn ($v) => (int) $v);

        $budgets = BudgetLine::query()->pluck('monthly_amount', 'budget_group')->map(fn ($v) => (int) $v);

        $groups = [];
        foreach (BudgetGroups::SPENDING as $group) {
            $spent = $spentByGroup[$group] ?? 0;
            $budget = $budgets[$group] ?? 0;
            if ($spent === 0 && $budget === 0) {
                continue;
            }
            $groups[] = [
                'budget_group' => $group,
                'label' => BudgetGroups::label($group),
                'spent' => $spent,
                'budget' => $budget,
            ];
        }

        return response()->json([
            'month' => $month->format('Y-m'),
            'summary' => [
                'spent' => (int) $spentByGroup->sum(),
                'budgeted' => (int) collect(BudgetGroups::SPENDING)->sum(fn ($g) => $budgets[$g] ?? 0),
                'groups' => $groups,
            ],
            'expenses' => ExpenseResource::collection($expenses),
        ]);
    }

    /** POST /api/expenses */
    public function store(ExpenseRequest $request, CurrentHousehold $current): JsonResponse
    {
        $data = $request->validated();

        // Sent again by the offline outbox? Then it is already saved: answer
        // with the saved one instead of adding a copy.
        if (isset($data['id'])) {
            $existing = Expense::withoutGlobalScopes()->withTrashed()->find($data['id']);
            if ($existing && $existing->household_id === $current->household->id) {
                return response()->json([
                    'expense' => new ExpenseResource($existing->load('category')),
                    'already_saved' => true,
                ]);
            }
            if ($existing) {
                return response()->json([
                    'message' => 'Try again.',
                    'errors' => ['id' => ['Try again.']],
                ], 422);
            }
        }

        $expense = new Expense([
            'category_id' => $data['category_id'],
            'amount' => $data['amount'],
            'spent_on' => $data['spent_on'] ?? PayPeriod::today()->toDateString(),
            'payment_method' => $data['payment_method'] ?? 'cash',
            'note' => $data['note'] ?? null,
            'is_personal' => $data['is_personal'] ?? false,
            'member_id' => $current->member->id,
            'source' => 'manual',
        ]);
        if (isset($data['id'])) {
            $expense->id = strtolower($data['id']);
        }
        $expense->save();

        return response()->json([
            'expense' => new ExpenseResource($expense->load('category')),
        ], 201);
    }

    /** PUT /api/expenses/{id} — whoever added it, or an admin. */
    public function update(ExpenseRequest $request, CurrentHousehold $current, string $id): JsonResponse
    {
        $expense = $this->findEditable($request, $current, $id);

        $expense->update($request->validated());

        return response()->json([
            'expense' => new ExpenseResource($expense->fresh('category')),
        ]);
    }

    /** DELETE /api/expenses/{id} — soft delete. */
    public function destroy(Request $request, CurrentHousehold $current, string $id): JsonResponse
    {
        $expense = $this->findEditable($request, $current, $id);
        DB::transaction(function () use ($expense) {
            // A paid bill deleted from Kharcha is no longer marked paid.
            UtilityBillPayment::query()->where('expense_id', $expense->id)->delete();
            $expense->delete();
        });

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * Looks the expense up inside the current household only, so another
     * family's expense id simply returns 404.
     */
    private function findEditable(Request $request, CurrentHousehold $current, string $id): Expense
    {
        abort_unless(Str::isUuid($id), 404);

        $expense = Expense::query()->findOrFail($id);

        $isOwner = (int) $expense->created_by === (int) $request->user()->id;
        abort_unless($isOwner || $current->isAdmin(), 403, 'Only the person who added this, or the household admin, can change it.');

        return $expense;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ExpenseResource;
use App\Models\BudgetLine;
use App\Models\Expense;
use App\Support\BudgetGroups;
use App\Support\CurrentHousehold;
use App\Support\IncomeCalculator;
use App\Support\BillCalculator;
use App\Support\Lingo;
use App\Support\LoanCalculator;
use App\Support\NotificationGenerator;
use App\Models\AppNotification;
use Carbon\CarbonImmutable;
use App\Support\PayPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/dashboard — everything the Home screen (PDF page 4) shows.
 * All the maths happens here so every phone shows the same numbers.
 */
class DashboardController extends Controller
{
    private const MAX_ALERTS = 3;

    public function __invoke(CurrentHousehold $current): JsonResponse
    {
        $household = $current->household;
        $period = PayPeriod::forSalaryDay($household->salary_day);

        $from = $period->start->toDateString();
        $to = $period->today->toDateString();

        // Real income from the Income screen; the setup estimate only until
        // the household has income sources.
        $incomeMonth = IncomeCalculator::forMonth($period->start->startOfMonth());
        $income = $incomeMonth['has_sources']
            ? $incomeMonth['safe']
            : (int) $household->monthly_income_estimate;
        $budgets = BudgetLine::query()->pluck('monthly_amount', 'budget_group')->map(fn ($v) => (int) $v);
        $saved = $budgets['savings'] ?? 0; // "savings first": set aside at the start

        $spentByGroup = Expense::query()
            ->join('categories', 'categories.id', '=', 'expenses.category_id')
            ->whereBetween('expenses.spent_on', [$from, $to])
            ->groupBy('categories.budget_group')
            ->select('categories.budget_group', DB::raw('sum(expenses.amount) as spent'))
            ->get()
            ->pluck('spent', 'budget_group')
            ->map(fn ($v) => (int) $v);

        $spent = (int) $spentByGroup->sum();

        // Udhaar, qist and loan payments for this month come out before daily spending.
        $loans = LoanCalculator::forToday($period->today);
        $loansThisMonth = $loans['totals']['i_owe']['month_commitment'];
        $loansStillDue = $loans['totals']['i_owe']['due_this_month'];

        $left = $income - $saved - $spent - $loansThisMonth;
        $daysLeft = $period->daysLeft();
        $dailyLimit = $left > 0 ? intdiv($left, $daysLeft) : 0;

        $recent = Expense::query()
            ->with('category')
            ->orderByDesc('spent_on')
            ->orderByDesc('created_at')
            ->limit(3)
            ->get();

        return response()->json([
            'today' => $period->today->toDateString(),
            'greeting_name' => $current->member->display_name,
            // Last month's report only exists once the family was using the app before this month.
            'has_last_month_report' => $household->created_at
                ->setTimezone(PayPeriod::TIMEZONE)
                ->lt($period->today->copy()->startOfMonth()),
            'period' => [
                'start' => $from,
                'next_payday' => $period->nextPayday->toDateString(),
                'days_left' => $daysLeft,
            ],
            'income' => $income,
            'saved' => $saved,
            'spent' => $spent,
            'left' => $left,
            'daily_limit' => $dailyLimit,
            'unread_notifications' => $this->unreadNotifications($current),
            'loans_this_month' => $loansThisMonth,
            'loans_still_due' => $loansStillDue,
            'alerts' => $this->alerts($period, $budgets, $spentByGroup, $income, $saved + $loansThisMonth, $spent, $recent->isEmpty(), $loans['rows']['i_owe'], request()->user()?->language ?? 'en', BillCalculator::overview($period->today)['bills']),
            'recent' => ExpenseResource::collection($recent),
        ]);
    }

    private function unreadNotifications(CurrentHousehold $current): int
    {
        NotificationGenerator::run($current->household, request()->user());

        return AppNotification::query()->whereNull('read_at')->count();
    }

    /**
     * "Needs attention": the most important 3, worst first.
     * level: danger | warning | good. action: what the button does in the app.
     */
    private function alerts(
        PayPeriod $period,
        $budgets,
        $spentByGroup,
        int $income,
        int $saved,
        int $spent,
        bool $noExpensesYet,
        array $loans = [],
        string $language = 'en',
        array $bills = [],
    ): array {
        $alerts = [];
        $daysLeft = $period->daysLeft();

        // Udhaar and qist that are late or due within 3 days.
        $today = $period->today;
        foreach ($loans as $loan) {
            if ($loan['due_this_month'] <= 0 || $loan['next_due'] === null) {
                continue;
            }
            $dueOn = CarbonImmutable::parse($loan['next_due'], PayPeriod::TIMEZONE);
            $days = (int) round($today->diffInDays($dueOn, false));

            if ($loan['status'] === 'overdue') {
                $alerts[] = [
                    'level' => 'danger',
                    'title' => ':name payment is late',
                    'detail' => ':amount was due on :date',
                    'params' => ['name' => $loan['counterparty'], 'amount' => $loan['due_this_month'], 'date' => $loan['next_due']],
                    'action' => 'view_loans',
                    'sort' => 3000,
                ];
            } elseif ($days <= 3) {
                $alerts[] = [
                    'level' => 'warning',
                    'title' => match ($days) {
                        0 => ':name is due today',
                        1 => ':name is due tomorrow',
                        default => ':name is due in :count days',
                    },
                    'detail' => ':amount to pay',
                    'params' => ['name' => $loan['counterparty'], 'amount' => $loan['due_this_month'], 'count' => $days],
                    'action' => 'view_loans',
                    'sort' => 900,
                ];
            }
        }

        // Saved utility bills that are late or due soon.
        foreach ($bills as $bill) {
            $params = ['name' => $bill['name'], 'amount' => $bill['expected'] ?? 0, 'date' => $bill['next_due'], 'count' => $bill['days_left']];
            if ($bill['status'] === 'late') {
                $alerts[] = [
                    'level' => 'danger',
                    'title' => ':name bill is late',
                    'detail' => 'It was due on :date',
                    'params' => $params,
                    'action' => 'view_bills',
                    'sort' => 2900,
                ];
            } elseif ($bill['status'] === 'due_soon' && $bill['days_left'] <= 3) {
                $alerts[] = [
                    'level' => 'warning',
                    'title' => match ($bill['days_left']) {
                        0 => ':name bill is due today',
                        1 => ':name bill is due tomorrow',
                        default => ':name bill is due in :count days',
                    },
                    'detail' => $bill['expected'] ? 'About :amount' : 'Tap to mark it paid',
                    'params' => $params,
                    'action' => 'view_bills',
                    'sort' => 880,
                ];
            }
        }

        if ($noExpensesYet) {
            $alerts[] = [
                'level' => 'good',
                'title' => 'Add your first expense',
                'detail' => "Log today's sauda or a bill to see where the money goes.",
                'action' => 'add_expense',
            ];
        }

        foreach (BudgetGroups::SPENDING as $group) {
            $budget = $budgets[$group] ?? 0;
            $groupSpent = $spentByGroup[$group] ?? 0;
            if ($budget <= 0 || $groupSpent <= 0) {
                continue;
            }

            $percent = (int) floor($groupSpent * 100 / $budget);
            $label = BudgetGroups::label($group);

            if ($groupSpent > $budget) {
                $alerts[] = [
                    'level' => 'danger',
                    'title' => ':group is over budget',
                    'detail' => ':amount more than planned this month',
                    'params' => ['group' => $label, 'amount' => $groupSpent - $budget],
                    'action' => 'view_kharcha',
                    'sort' => 1000 + $percent,
                ];
            } elseif ($percent >= 80) {
                $alerts[] = [
                    'level' => 'warning',
                    'title' => ':group is :count% used',
                    'detail' => $daysLeft === 1 ? ':amount left for 1 day' : ':amount left for :count_days days',
                    'params' => ['group' => $label, 'count' => $percent, 'amount' => $budget - $groupSpent, 'count_days' => $daysLeft],
                    'action' => 'view_kharcha',
                    'sort' => $percent,
                ];
            }
        }

        // On pace to spend more than the income allows?
        $spendable = $income - $saved;
        if ($spent > 0 && $spendable > 0) {
            $projected = (int) round($spent / $period->daysElapsed() * $period->totalDays());
            if ($projected > $spendable && $spent <= $spendable) {
                $alerts[] = [
                    'level' => 'warning',
                    'title' => 'Spending is ahead of plan',
                    'detail' => 'At this pace you go over by :amount before payday',
                    'params' => ['amount' => $projected - $spendable],
                    'action' => 'view_kharcha',
                    'sort' => 500,
                ];
            } elseif ($spent > $spendable) {
                $alerts[] = [
                    'level' => 'danger',
                    'title' => 'Spending is more than income',
                    'detail' => ':amount over, including savings and loan payments',
                    'params' => ['amount' => $spent - $spendable],
                    'action' => 'view_kharcha',
                    'sort' => 2000,
                ];
            }
        }

        usort($alerts, function ($a, $b) {
            $rank = ['danger' => 0, 'warning' => 1, 'good' => 2];

            return [$rank[$a['level']], -($a['sort'] ?? 0)] <=> [$rank[$b['level']], -($b['sort'] ?? 0)];
        });

        // Texts are English templates; send them in the user's language.
        return array_map(
            fn ($a) => [
                'level' => $a['level'],
                'title' => Lingo::t($a['title'], $a['params'] ?? [], $language),
                'detail' => Lingo::t($a['detail'], $a['params'] ?? [], $language),
                'action' => $a['action'],
            ],
            array_slice($alerts, 0, self::MAX_ALERTS),
        );
    }
}

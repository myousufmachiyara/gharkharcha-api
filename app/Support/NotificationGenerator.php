<?php

namespace App\Support;

use App\Models\AppNotification;
use App\Models\BudgetLine;
use App\Models\Expense;
use App\Models\Household;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Creates in-app notifications (PDF page 29) from the household's data.
 * Safe to run any number of times: each alert has a dedupe key, so it is
 * created once. Runs when the app opens Notifications or Home.
 * (Phone push notifications are added with Firebase before launch.)
 */
class NotificationGenerator
{
    public static function run(Household $household, ?User $user = null, ?CarbonImmutable $today = null): void
    {
        $today ??= PayPeriod::today();
        $ym = $today->format('Y-m');
        $prefs = $user?->settings() ?? User::DEFAULT_PREFERENCES;

        // Udhaar and qist: late, or due within 3 days.
        if ($prefs['notify_bills']) {
            foreach (LoanCalculator::forToday($today)['rows']['i_owe'] as $loan) {
                if ($loan['due_this_month'] <= 0 || $loan['next_due'] === null) {
                    continue;
                }
                $due = CarbonImmutable::parse($loan['next_due'], PayPeriod::TIMEZONE);
                $days = (int) round($today->diffInDays($due, false));
                if ($loan['status'] === 'overdue') {
                    self::add('loan_late', 'danger', ':name: :amount is late', 'It was due on :date',
                        'view_loans', "loan-late-{$loan['id']}-{$ym}",
                        ['name' => $loan['counterparty'], 'amount' => $loan['due_this_month'], 'date' => $loan['next_due']]);
                } elseif ($days <= 3) {
                    self::add('loan_due', 'warning', ':name due :date', ':amount to pay · money is set aside',
                        'view_loans', "loan-due-{$loan['id']}-{$loan['next_due']}",
                        ['name' => $loan['counterparty'], 'amount' => $loan['due_this_month'], 'date' => $loan['next_due']]);
                }
            }
        }

        // Saved utility bills: late, or due within the bill's reminder days.
        if ($prefs['notify_bills']) {
            foreach (BillCalculator::overview($today)['bills'] as $bill) {
                $params = ['name' => $bill['name'], 'date' => $bill['next_due'], 'ref' => $bill['consumer_number']];
                if ($bill['status'] === 'late') {
                    self::add('bill_late', 'danger', ':name bill is late', 'It was due on :date',
                        'view_bills', "bill-late-{$bill['id']}-{$ym}", $params);
                } elseif ($bill['status'] === 'due_soon') {
                    self::add('bill_due', 'warning', ':name bill due :date', 'Consumer no. :ref',
                        'view_bills', "bill-due-{$bill['id']}-{$ym}", $params);
                }
            }
        }

        // Income that should have come by now (only sources with "remind me").
        if ($prefs['notify_income']) {
            foreach (IncomeCalculator::forMonth($today->startOfMonth())['sources'] as $s) {
                if (! $s['remind_if_late'] || ! $s['due_day'] || $s['status'] === 'received') {
                    continue;
                }
                if ($today->day > min($s['due_day'] + 2, $today->daysInMonth)) {
                    $still = max(0, $s['monthly_expected'] - $s['received']);
                    self::add('income_late', 'warning', ':name: :amount still to come', 'Expected on day :count of the month',
                        'view_income', "income-late-{$s['id']}-{$ym}",
                        ['name' => $s['label'], 'amount' => $still, 'count' => $s['due_day']]);
                }
            }
        }

        // Budget groups at 80% or over, this calendar month.
        if ($prefs['notify_budget']) {
            $budgets = BudgetLine::query()->pluck('monthly_amount', 'budget_group');
            $spent = Expense::query()
                ->join('categories', 'categories.id', '=', 'expenses.category_id')
                ->whereBetween('expenses.spent_on', [$today->startOfMonth()->toDateString(), $today->toDateString()])
                ->groupBy('categories.budget_group')
                ->select('categories.budget_group', DB::raw('sum(expenses.amount) as spent'))
                ->get()->pluck('spent', 'budget_group');

            foreach (BudgetGroups::SPENDING as $g) {
                $budget = (int) ($budgets[$g] ?? 0);
                $used = (int) ($spent[$g] ?? 0);
                if ($budget <= 0 || $used <= 0) {
                    continue;
                }
                $label = BudgetGroups::label($g);
                if ($used > $budget) {
                    self::add('budget', 'danger', ':group is over budget', ':amount more than planned this month',
                        'view_kharcha', "budget-over-{$g}-{$ym}", ['group' => $label, 'amount' => $used - $budget]);
                } elseif ($used * 100 >= $budget * 80) {
                    self::add('budget', 'warning', ':group is :count% used', ':amount left this month',
                        'view_kharcha', "budget-80-{$g}-{$ym}",
                        ['group' => $label, 'count' => intdiv($used * 100, $budget), 'amount' => $budget - $used]);
                }
            }
        }

        if ($prefs['notify_savings']) {
            // Yearly costs in the next 30 days that are not fully set aside.
            foreach (PlannerCalculator::overview($today)['costs'] as $c) {
                $due = CarbonImmutable::parse($c['due_date'], PayPeriod::TIMEZONE);
                if ($c['remaining'] > 0 && $today->diffInDays($due, false) <= 30) {
                    self::add('yearly_cost', 'info', ':name on :date', ':amount still to set aside',
                        'view_planner', "yearly-{$c['id']}-{$c['due_date']}",
                        ['name' => $c['name'], 'date' => $c['due_date'], 'amount' => $c['remaining']]);
                }
            }

            // Committee not paid yet this month, after the 10th.
            if ($today->day > 10) {
                foreach (SavingsCalculator::overview($household, $today)['committees'] as $c) {
                    $current = collect($c['months'])->firstWhere('month', $ym);
                    if ($current && ! $current['paid']) {
                        self::add('committee', 'warning', 'Committee for :month not marked paid', ':amount · tap to mark it paid',
                            'view_bachat', "committee-{$c['id']}-{$ym}", ['month' => $ym, 'amount' => $c['monthly_amount']]);
                    }
                }
            }
        }

        // Last month's report, in the first week of the month.
        if ($today->day <= 7) {
            $prev = $today->startOfMonth()->subMonthNoOverflow();
            self::add('report', 'good', 'Your :month report is ready', 'Income, spending and savings at a glance',
                'view_report', "report-{$prev->format('Y-m')}", ['month' => $prev->format('Y-m')]);
        }
    }

    /** $title and $body are English templates; Lingo fills in $params in the reader's language. */
    private static function add(string $type, string $level, string $title, ?string $body, ?string $action, string $key, array $params = []): void
    {
        AppNotification::query()->firstOrCreate(
            ['dedupe_key' => $key],
            ['type' => $type, 'level' => $level, 'title' => $title, 'body' => $body, 'params' => $params, 'action' => $action],
        );
    }
}

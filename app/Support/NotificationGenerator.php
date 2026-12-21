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
        $rs = fn (int $v) => 'Rs '.number_format($v);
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
                    self::add('loan_late', 'danger', "{$loan['counterparty']}: {$rs($loan['due_this_month'])} is late",
                        'It was due on '.$due->format('j M'), 'view_loans', "loan-late-{$loan['id']}-{$ym}");
                } elseif ($days <= 3) {
                    self::add('loan_due', 'warning', "{$loan['counterparty']} due ".$due->format('j M'),
                        "{$rs($loan['due_this_month'])} to pay · money is set aside", 'view_loans',
                        "loan-due-{$loan['id']}-{$loan['next_due']}");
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
                    self::add('income_late', 'warning', "{$s['label']}: {$rs($still)} still to come",
                        'Expected on the '.self::ordinal($s['due_day']), 'view_income',
                        "income-late-{$s['id']}-{$ym}");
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
                    self::add('budget', 'danger', "{$label} is over budget",
                        "{$rs($used - $budget)} more than planned this month", 'view_kharcha', "budget-over-{$g}-{$ym}");
                } elseif ($used * 100 >= $budget * 80) {
                    self::add('budget', 'warning', "{$label} is ".intdiv($used * 100, $budget).'% used',
                        "{$rs($budget - $used)} left this month", 'view_kharcha', "budget-80-{$g}-{$ym}");
                }
            }
        }

        if ($prefs['notify_savings']) {
            // Yearly costs in the next 30 days that are not fully set aside.
            foreach (PlannerCalculator::overview($today)['costs'] as $c) {
                $due = CarbonImmutable::parse($c['due_date'], PayPeriod::TIMEZONE);
                if ($c['remaining'] > 0 && $today->diffInDays($due, false) <= 30) {
                    self::add('yearly_cost', 'info', "{$c['name']} on ".$due->format('j M'),
                        "{$rs($c['remaining'])} still to set aside", 'view_planner', "yearly-{$c['id']}-{$c['due_date']}");
                }
            }

            // Committee not paid yet this month, after the 10th.
            if ($today->day > 10) {
                foreach (SavingsCalculator::overview($household, $today)['committees'] as $c) {
                    $current = collect($c['months'])->firstWhere('month', $ym);
                    if ($current && ! $current['paid']) {
                        self::add('committee', 'warning', "Committee for {$today->format('F')} not marked paid",
                            "{$rs($c['monthly_amount'])} · tap to mark it paid", 'view_bachat', "committee-{$c['id']}-{$ym}");
                    }
                }
            }
        }

        // Last month's report, in the first week of the month.
        if ($today->day <= 7) {
            $prev = $today->startOfMonth()->subMonthNoOverflow();
            self::add('report', 'good', "Your {$prev->format('F')} report is ready",
                'Income, spending and savings at a glance', 'view_report', "report-{$prev->format('Y-m')}");
        }
    }

    private static function add(string $type, string $level, string $title, ?string $body, ?string $action, string $key): void
    {
        AppNotification::query()->firstOrCreate(
            ['dedupe_key' => $key],
            ['type' => $type, 'level' => $level, 'title' => $title, 'body' => $body, 'action' => $action],
        );
    }

    private static function ordinal(int $day): string
    {
        if ($day >= 11 && $day <= 13) {
            return "{$day}th";
        }

        return $day.match ($day % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }
}

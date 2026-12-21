<?php

namespace App\Support;

use App\Models\BudgetLine;
use App\Models\Committee;
use App\Models\CommitteePayment;
use App\Models\GoalContribution;
use App\Models\Household;
use App\Models\SavingsGoal;
use Carbon\CarbonImmutable;

/**
 * Bachat (PDF page 11): savings goals and committees (ROSCA).
 *
 * Goals: saved so far, the monthly amount needed to reach the target date,
 * and whether the recent pace is enough ("on track" or "behind").
 * Committees: which months are paid and when the payout comes.
 */
class SavingsCalculator
{
    public static function overview(Household $household, ?CarbonImmutable $today = null): array
    {
        $today ??= PayPeriod::today();
        $thisMonth = $today->format('Y-m');

        // ------------------------------------------------------------ goals
        $contributions = GoalContribution::query()->get()->groupBy('goal_id');
        $goals = [];
        $savedTotal = 0;
        $savedThisMonth = 0;

        foreach (SavingsGoal::query()->orderBy('created_at')->get() as $goal) {
            $list = $contributions[$goal->id] ?? collect();
            $saved = max(0, (int) $list->sum('amount'));
            $thisMonthAmount = (int) $list
                ->filter(fn ($c) => self::monthOf($c->contributed_on) === $thisMonth)
                ->sum('amount');

            // Average of the last 3 months (this month included) = the pace.
            $threeMonthsAgo = $today->startOfMonth()->subMonthsNoOverflow(2)->format('Y-m');
            $recent = (int) $list
                ->filter(fn ($c) => self::monthOf($c->contributed_on) >= $threeMonthsAgo)
                ->sum('amount');
            $pace = (int) round(max(0, $recent) / 3);

            $target = (int) $goal->target_amount;
            $remaining = max(0, $target - $saved);

            $neededPerMonth = null;
            $monthsLeft = null;
            if ($goal->target_date && $remaining > 0) {
                $targetMonth = CarbonImmutable::parse(self::dateOf($goal->target_date))->startOfMonth();
                $monthsLeft = max(1, self::monthsBetween($today->startOfMonth(), $targetMonth) + 1);
                $neededPerMonth = (int) ceil($remaining / $monthsLeft);
            }

            $reachBy = ($remaining > 0 && $pace > 0)
                ? $today->startOfMonth()->addMonthsNoOverflow((int) ceil($remaining / $pace) - 1)->format('Y-m')
                : null;

            $status = match (true) {
                $remaining === 0 => 'done',
                $neededPerMonth !== null && $pace < $neededPerMonth => 'behind',
                $neededPerMonth !== null => 'on_track',
                default => 'no_date',
            };

            $goals[] = [
                'id' => $goal->id,
                'name' => $goal->name,
                'kind' => $goal->kind,
                'target_amount' => $target,
                'target_date' => $goal->target_date ? self::dateOf($goal->target_date) : null,
                'saved' => $saved,
                'this_month' => $thisMonthAmount,
                'remaining' => $remaining,
                'pace_per_month' => $pace,
                'needed_per_month' => $neededPerMonth,
                'months_left' => $monthsLeft,
                'reach_by' => $reachBy,
                'status' => $status,
                'progress' => $target > 0 ? round(min(1, $saved / $target), 3) : 0,
            ];

            $savedTotal += $saved;
            $savedThisMonth += max(0, $thisMonthAmount);
        }

        // ------------------------------------------------------- committees
        $payments = CommitteePayment::query()->get()->groupBy('committee_id');
        $committees = [];

        foreach (Committee::query()->orderBy('created_at')->get() as $c) {
            $start = CarbonImmutable::parse(self::dateOf($c->start_month))->startOfMonth();
            $payout = $c->payout_month ? self::monthOf($c->payout_month) : null;
            $paidMonths = ($payments[$c->id] ?? collect())
                ->map(fn ($p) => self::monthOf($p->for_month))
                ->all();

            $months = [];
            for ($i = 0; $i < (int) $c->members_count; $i++) {
                $m = $start->addMonthsNoOverflow($i);
                $key = $m->format('Y-m');
                $months[] = [
                    'month' => $key,
                    'label' => $m->format('M'),
                    'paid' => in_array($key, $paidMonths, true),
                    'is_payout' => $key === $payout,
                    'is_current' => $key === $thisMonth,
                ];
            }

            $paidThisMonth = in_array($thisMonth, $paidMonths, true);
            if ($paidThisMonth) {
                $savedThisMonth += (int) $c->monthly_amount;
            }

            $firstUnpaid = collect($months)->first(fn ($m) => ! $m['paid'] && $m['month'] <= $thisMonth);

            $committees[] = [
                'id' => $c->id,
                'name' => $c->name,
                'monthly_amount' => (int) $c->monthly_amount,
                'members_count' => (int) $c->members_count,
                'start_month' => $start->format('Y-m'),
                'payout_month' => $payout,
                'payout_amount' => (int) $c->monthly_amount * (int) $c->members_count,
                'paid_count' => count(array_filter($months, fn ($m) => $m['paid'])),
                'paid_this_month' => $paidThisMonth,
                'next_to_pay' => $firstUnpaid['month'] ?? null,
                'finished' => $start->addMonthsNoOverflow((int) $c->members_count - 1)->format('Y-m') < $thisMonth,
                'months' => $months,
            ];
        }

        // --------------------------------------------------- this month vs income
        $income = IncomeCalculator::forMonth($today->startOfMonth());
        $incomeAmount = $income['has_sources'] ? $income['safe'] : (int) $household->monthly_income_estimate;
        $savingsBudget = (int) (BudgetLine::query()->where('budget_group', 'savings')->value('monthly_amount') ?? 0);

        return [
            'saved_total' => $savedTotal,
            'this_month' => [
                'saved' => $savedThisMonth,
                'budget' => $savingsBudget,
                'percent_of_income' => $incomeAmount > 0 ? (int) round($savedThisMonth * 100 / $incomeAmount) : 0,
                'target_percent' => $incomeAmount > 0 ? (int) round($savingsBudget * 100 / $incomeAmount) : 0,
            ],
            'committees' => $committees,
            'goals' => $goals,
        ];
    }

    private static function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return ((int) $to->format('Y') - (int) $from->format('Y')) * 12
            + ((int) $to->format('n') - (int) $from->format('n'));
    }

    public static function dateOf(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    public static function monthOf(mixed $value): string
    {
        return substr(self::dateOf($value), 0, 7);
    }
}

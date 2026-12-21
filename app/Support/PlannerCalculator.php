<?php

namespace App\Support;

use App\Models\BudgetLine;
use App\Models\YearlyCost;
use Carbon\CarbonImmutable;

/**
 * Yearly planner (PDF page 21): big costs in the next 12 months and how much
 * to put aside each month so they do not break one month's budget.
 */
class PlannerCalculator
{
    public static function overview(?CarbonImmutable $today = null): array
    {
        $today ??= PayPeriod::today();
        $thisMonth = $today->startOfMonth();

        $costs = [];
        foreach (YearlyCost::query()->orderBy('due_date')->get() as $cost) {
            // A yearly cost whose date has passed moves to next year, starting from zero.
            $due = CarbonImmutable::parse(self::dateOf($cost->due_date), PayPeriod::TIMEZONE);
            if ($due->lessThan($thisMonth) && $cost->repeats_yearly) {
                while ($due->lessThan($thisMonth)) {
                    $due = $due->addYearNoOverflow();
                }
                $cost->update(['due_date' => $due->toDateString(), 'saved_amount' => 0]);
            }
            if ($due->lessThan($thisMonth)) {
                continue; // one-time cost that is over
            }

            $amount = (int) $cost->amount;
            $saved = min($amount, (int) $cost->saved_amount);
            $remaining = $amount - $saved;
            $monthsLeft = max(1, self::monthsBetween($thisMonth, $due->startOfMonth()));
            $perMonth = $remaining > 0 ? self::roundUp50((int) ceil($remaining / $monthsLeft)) : 0;

            $costs[] = [
                'id' => $cost->id,
                'name' => $cost->name,
                'amount' => $amount,
                'due_date' => $due->toDateString(),
                'saved' => $saved,
                'remaining' => $remaining,
                'months_left' => $monthsLeft,
                'per_month' => $perMonth,
                'repeats_yearly' => (bool) $cost->repeats_yearly,
            ];
        }

        // 12 bars: this month and the next 11.
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $thisMonth->addMonthsNoOverflow($i);
            $key = $m->format('Y-m');
            $months[] = [
                'month' => $key,
                'label' => $m->format('M'),
                'total' => array_sum(array_map(
                    fn ($c) => substr($c['due_date'], 0, 7) === $key ? $c['amount'] : 0,
                    $costs,
                )),
            ];
        }

        $needed = array_sum(array_column($costs, 'per_month'));
        $plan = (int) (BudgetLine::query()->where('budget_group', 'savings')->value('monthly_amount') ?? 0);

        return [
            'months' => $months,
            'costs' => $costs,
            'monthly_needed' => $needed,
            'savings_plan' => $plan,
            'gap' => $needed - $plan, // > 0 means the savings plan is not enough
        ];
    }

    /** Whole months from $from to $to (Oct to Dec = 2). */
    public static function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return ((int) $to->format('Y') - (int) $from->format('Y')) * 12
            + ((int) $to->format('n') - (int) $from->format('n'));
    }

    private static function roundUp50(int $value): int
    {
        return (int) (ceil($value / 50) * 50);
    }

    public static function dateOf(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}

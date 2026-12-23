<?php

namespace App\Support;

use App\Models\UtilityBill;
use App\Models\UtilityBillPayment;
use Carbon\CarbonImmutable;

/**
 * Saved utility bills for this calendar month.
 *
 * status: paid      paid for this month
 *         late      due date has passed, not paid
 *         due_soon  due within the bill's reminder days (default 3)
 *         upcoming  later this month, or next month for a bill saved
 *                   after this month's due date
 */
class BillCalculator
{
    private const ORDER = ['late' => 0, 'due_soon' => 1, 'upcoming' => 2, 'paid' => 3];

    public static function overview(?CarbonImmutable $today = null): array
    {
        $today = ($today ?? PayPeriod::today())->startOfDay();
        $ym = $today->format('Y-m');

        $bills = UtilityBill::query()->orderBy('created_at')->get();
        $payments = UtilityBillPayment::query()
            ->whereIn('utility_bill_id', $bills->pluck('id'))
            ->orderByDesc('month')
            ->get()
            ->groupBy('utility_bill_id');

        $rows = [];
        foreach ($bills as $bill) {
            $history = $payments[$bill->id] ?? collect();
            $paid = $history->firstWhere('month', $ym);
            $last = $history->first();

            $dueThisMonth = self::dueIn($today, $bill->due_day);
            $nextMonthDue = self::dueIn($today->startOfMonth()->addMonthNoOverflow(), $bill->due_day);
            $savedAfterDue = $bill->created_at
                && $bill->created_at->timezone(PayPeriod::TIMEZONE)->format('Y-m') === $ym
                && $bill->created_at->timezone(PayPeriod::TIMEZONE)->startOfDay()->gt($dueThisMonth);

            if ($paid) {
                $status = 'paid';
                $nextDue = $nextMonthDue;
            } elseif ($savedAfterDue) {
                $status = 'upcoming';
                $nextDue = $nextMonthDue;
            } elseif ($today->gt($dueThisMonth)) {
                $status = 'late';
                $nextDue = $dueThisMonth;
            } else {
                $nextDue = $dueThisMonth;
                $status = $today->diffInDays($dueThisMonth) <= $bill->remind_days_before ? 'due_soon' : 'upcoming';
            }

            $rows[] = [
                'id' => $bill->id,
                'provider' => $bill->provider,
                'kind' => $bill->kind,
                'name' => $bill->displayName(),
                'nickname' => $bill->nickname,
                'consumer_number' => $bill->consumer_number,
                'due_day' => $bill->due_day,
                'next_due' => $nextDue->toDateString(),
                'days_left' => (int) $today->diffInDays($nextDue, false),
                'usual_amount' => $bill->usual_amount,
                'last_amount' => $last ? (int) $last->amount : null,
                'expected' => $bill->usual_amount ?? ($last ? (int) $last->amount : null),
                'remind_days_before' => $bill->remind_days_before,
                'status' => $status,
                'paid' => $paid ? [
                    'amount' => (int) $paid->amount,
                    'paid_on' => $paid->paid_on->toDateString(),
                    'month' => $paid->month,
                ] : null,
                'history' => $history->take(6)->map(fn ($p) => [
                    'month' => $p->month,
                    'amount' => (int) $p->amount,
                ])->values()->all(),
            ];
        }

        usort($rows, fn ($a, $b) => [self::ORDER[$a['status']], $a['next_due']] <=> [self::ORDER[$b['status']], $b['next_due']]);

        $unpaid = array_filter($rows, fn ($r) => $r['status'] !== 'paid');

        return [
            'month' => $ym,
            'totals' => [
                'bills' => count($rows),
                'unpaid' => count($unpaid),
                'late' => count(array_filter($rows, fn ($r) => $r['status'] === 'late')),
                'still_to_pay' => (int) array_sum(array_map(fn ($r) => $r['expected'] ?? 0, $unpaid)),
                'paid_this_month' => (int) array_sum(array_map(fn ($r) => $r['paid']['amount'] ?? 0, $rows)),
            ],
            'bills' => $rows,
        ];
    }

    /** The due date in $month's calendar month; day 31 means the last day. */
    public static function dueIn(CarbonImmutable $month, int $day): CarbonImmutable
    {
        $start = $month->startOfMonth();

        return $start->setDay(min($day, $start->daysInMonth))->startOfDay();
    }
}

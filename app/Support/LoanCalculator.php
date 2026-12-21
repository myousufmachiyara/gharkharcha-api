<?php

namespace App\Support;

use App\Models\Loan;
use App\Models\LoanPayment;
use Carbon\CarbonImmutable;

/**
 * Udhaar, qist and loans (PDF page 20).
 *
 * For every open loan it works out:
 *  - balance:        what is still owed
 *  - planned:        what should be paid this month (the qist, the monthly
 *                    plan, or the whole udhaar when it must be cleared this month)
 *  - paid_this_month and due_this_month (what is still left to pay this month)
 *  - status:         overdue | due | on_plan | no_date | closed
 *
 * Money for "I owe" loans this month is taken out of the budget before daily
 * spending, so Home's daily limit already allows for it.
 */
class LoanCalculator
{
    public static function forToday(?CarbonImmutable $today = null): array
    {
        $today ??= PayPeriod::today();
        $monthStart = $today->startOfMonth();
        $monthEnd = $today->endOfMonth();

        $loans = Loan::query()->orderBy('created_at')->get();
        $payments = LoanPayment::query()->get()->groupBy('loan_id');

        $rows = ['i_owe' => [], 'owed_to_me' => []];
        $totals = [
            'i_owe' => ['balance' => 0, 'due_this_month' => 0, 'month_commitment' => 0],
            'owed_to_me' => ['balance' => 0, 'due_this_month' => 0, 'month_commitment' => 0],
        ];

        foreach ($loans as $loan) {
            $loanPayments = $payments[$loan->id] ?? collect();

            $paidTotal = (int) $loanPayments->sum('amount');
            $paidBeforeMonth = (int) $loanPayments
                ->filter(fn ($p) => self::dateOf($p->paid_on) < $monthStart->toDateString())
                ->sum('amount');
            $paidThisMonth = (int) $loanPayments
                ->filter(fn ($p) => self::dateOf($p->paid_on) >= $monthStart->toDateString()
                    && self::dateOf($p->paid_on) <= $monthEnd->toDateString())
                ->sum('amount');

            $principal = (int) $loan->principal;
            $balance = max(0, $principal - $paidTotal);
            $balanceAtMonthStart = max(0, $principal - $paidBeforeMonth);
            $clearBy = $loan->clear_by ? self::dateOf($loan->clear_by) : null;

            // What should be paid this month.
            if ($loan->status === 'closed' || $balanceAtMonthStart === 0) {
                $planned = 0;
            } elseif ($loan->monthly_payment) {
                $planned = min((int) $loan->monthly_payment, $balanceAtMonthStart);
            } elseif ($clearBy !== null && $clearBy <= $monthEnd->toDateString()) {
                $planned = $balanceAtMonthStart; // udhaar to clear this month (or overdue)
            } else {
                $planned = 0;
            }

            $dueThisMonth = max(0, $planned - $paidThisMonth);

            // Next date something is due.
            $nextDue = null;
            if ($balance > 0) {
                if ($loan->due_day) {
                    $thisMonthDue = $monthStart->setDay(min($loan->due_day, $monthStart->daysInMonth));
                    $nextDue = $dueThisMonth > 0
                        ? $thisMonthDue
                        : $monthStart->addMonthNoOverflow()->setDay(
                            min($loan->due_day, $monthStart->addMonthNoOverflow()->daysInMonth));
                    $nextDue = $nextDue->toDateString();
                } elseif ($clearBy !== null) {
                    $nextDue = $clearBy;
                }
            }

            $status = match (true) {
                $balance === 0 || $loan->status === 'closed' => 'closed',
                $dueThisMonth > 0 && $nextDue !== null && $nextDue < $today->toDateString() => 'overdue',
                $dueThisMonth > 0 => 'due',
                $planned > 0 => 'on_plan',
                $nextDue !== null => 'due',
                default => 'no_date',
            };

            $installmentsPaid = ($loan->monthly_payment && $loan->installments_total)
                ? min((int) $loan->installments_total, intdiv($paidTotal, (int) $loan->monthly_payment))
                : null;

            $row = [
                'id' => $loan->id,
                'kind' => $loan->kind,
                'direction' => $loan->direction,
                'counterparty' => $loan->counterparty,
                'principal' => $principal,
                'monthly_payment' => $loan->monthly_payment === null ? null : (int) $loan->monthly_payment,
                'installments_total' => $loan->installments_total,
                'installments_paid' => $installmentsPaid,
                'due_day' => $loan->due_day,
                'clear_by' => $clearBy,
                'note' => $loan->note,
                'paid_total' => $paidTotal,
                'balance' => $balance,
                'paid_this_month' => $paidThisMonth,
                'due_this_month' => $dueThisMonth,
                'next_due' => $nextDue,
                'status' => $status,
                'progress' => $principal > 0 ? round(min(1, $paidTotal / $principal), 3) : 0,
            ];

            $direction = $loan->direction === 'owed_to_me' ? 'owed_to_me' : 'i_owe';
            $rows[$direction][] = $row;

            if ($status !== 'closed') {
                $totals[$direction]['balance'] += $balance;
                $totals[$direction]['due_this_month'] += $dueThisMonth;
            }
            // Money that leaves the budget this month: already paid + still due.
            $totals[$direction]['month_commitment'] += $paidThisMonth + $dueThisMonth;
        }

        // Open ones first, most urgent first; closed at the bottom.
        $rank = ['overdue' => 0, 'due' => 1, 'on_plan' => 2, 'no_date' => 3, 'closed' => 4];
        foreach ($rows as &$list) {
            usort($list, fn ($a, $b) => [$rank[$a['status']], $a['next_due'] ?? '9999'] <=> [$rank[$b['status']], $b['next_due'] ?? '9999']);
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    public static function dateOf(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}

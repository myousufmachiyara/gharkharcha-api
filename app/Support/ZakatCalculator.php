<?php

namespace App\Support;

use App\Models\Committee;
use App\Models\CommitteePayment;
use App\Models\ZakatPayment;
use App\Models\ZakatYear;

/**
 * Zakat guide (PDF page 22). 2.5% of zakatable wealth, when it is above the
 * silver nisab (612.36 g = 52.5 tola). The silver rate is entered by the user,
 * because it changes every day.
 *
 * This is a guide only; the app tells people to ask a scholar for their case.
 */
class ZakatCalculator
{
    public const RATE = 0.025;

    public const NISAB_SILVER_TOLA = 52.5;

    /** Figures the app already knows. */
    public static function fromApp(): array
    {
        $today = PayPeriod::today()->format('Y-m');

        // Committee money paid in, for committees whose payout has not come yet.
        $committeePaid = 0;
        foreach (Committee::query()->get() as $c) {
            $payout = $c->payout_month ? substr(SavingsCalculator::dateOf($c->payout_month), 0, 7) : null;
            if ($payout !== null && $payout <= $today) {
                continue;
            }
            $committeePaid += (int) CommitteePayment::query()->where('committee_id', $c->id)->sum('amount');
        }

        $loans = LoanCalculator::forToday();

        return [
            'committee_paid' => $committeePaid,
            'lent_to_others' => $loans['totals']['owed_to_me']['balance'],
            'debts_due' => $loans['totals']['i_owe']['due_this_month'],
        ];
    }

    public static function forYear(int $year): array
    {
        $record = ZakatYear::query()->where('year', $year)->first();
        $app = self::fromApp();

        $values = [
            'cash_at_home' => (int) ($record?->cash_at_home ?? 0),
            'bank_and_wallets' => (int) ($record?->bank_and_wallets ?? 0),
            'committee_paid' => $record?->committee_paid ?? $app['committee_paid'],
            'gold_silver' => (int) ($record?->gold_silver ?? 0),
            'business_stock' => (int) ($record?->business_stock ?? 0),
            'lent_to_others' => $record?->lent_to_others ?? $app['lent_to_others'],
            'debts_due' => $record?->debts_due ?? $app['debts_due'],
        ];
        $silverRate = $record?->silver_rate_per_tola;

        $assets = $values['cash_at_home'] + $values['bank_and_wallets'] + $values['committee_paid']
            + $values['gold_silver'] + $values['business_stock'] + $values['lent_to_others'];
        $zakatable = max(0, $assets - $values['debts_due']);

        $nisab = $silverRate ? (int) round($silverRate * self::NISAB_SILVER_TOLA) : null;
        $aboveNisab = $nisab !== null ? $zakatable >= $nisab : null;
        $due = ($aboveNisab === true) ? (int) round($zakatable * self::RATE) : 0;

        $payments = $record
            ? ZakatPayment::query()->where('zakat_year_id', $record->id)->orderBy('paid_on')->get()
            : collect();
        $paid = (int) $payments->sum('amount');

        return [
            'year' => $year,
            'values' => $values,
            'from_app' => $app,
            'silver_rate_per_tola' => $silverRate,
            'nisab' => $nisab,
            'above_nisab' => $aboveNisab,
            'zakatable' => $zakatable,
            'zakat_due' => $due,
            'paid' => $paid,
            'left_to_pay' => max(0, $due - $paid),
            'payments' => $payments->map(fn ($p) => [
                'id' => $p->id,
                'amount' => (int) $p->amount,
                'paid_on' => SavingsCalculator::dateOf($p->paid_on),
                'note' => $p->note,
            ])->values()->all(),
        ];
    }
}

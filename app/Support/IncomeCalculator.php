<?php

namespace App\Support;

use App\Models\IncomeEntry;
use App\Models\IncomeSource;
use Carbon\CarbonImmutable;

/**
 * Works out a month's income (PDF page 18):
 *  - expected: what all active sources normally bring in
 *  - safe:     what we budget on; for "varies" sources, their low month
 *  - received: money actually logged as received
 *
 * Remittances and other lump sums can be spread over the following months
 * (Rs 50,000 received 12 Oct, spread over 3 months = 16,667 a month for Nov to Jan).
 * Loans and committee payouts are never income.
 */
class IncomeCalculator
{
    /** Typical working days in a month, for daily wages. */
    private const WORKING_DAYS = 26;

    public static function monthlyExpected(IncomeSource $source): int
    {
        $amount = (int) $source->expected_amount;

        return match ($source->frequency) {
            'daily' => $amount * self::WORKING_DAYS,
            'weekly' => intdiv($amount * 52, 12),
            'yearly' => intdiv($amount, 12),
            'once' => 0,
            default => $amount, // monthly, varies
        };
    }

    public static function monthlySafe(IncomeSource $source): int
    {
        $expected = self::monthlyExpected($source);

        if ($source->frequency === 'varies' && $source->safe_amount !== null) {
            return min((int) $source->safe_amount, $expected);
        }

        return $expected;
    }

    /**
     * @return array{safe:int, expected:int, received:int, has_sources:bool, earners:int,
     *               sources: array<int, array>, spread: array<int, array>, one_offs: array<int, array>}
     */
    public static function forMonth(CarbonImmutable $month): array
    {
        $from = $month->startOfMonth();
        $to = $month->endOfMonth();

        $sources = IncomeSource::query()
            ->with('member')
            ->where('active', true)
            ->orderByDesc('expected_amount')
            ->get();

        // Money logged in this month that counts in this month (not spread).
        $monthEntries = IncomeEntry::query()
            ->where('spread_months', 1)
            ->whereBetween('received_on', [$from->toDateString(), $to->toDateString()])
            ->get();

        $receivedBySource = $monthEntries->whereNotNull('source_id')
            ->groupBy('source_id')
            ->map(fn ($group) => (int) $group->sum('amount'));

        // Lump sums received in an earlier month and spread into this one.
        $spreadEntries = IncomeEntry::query()
            ->where('spread_months', '>', 1)
            ->where('received_on', '<', $from->toDateString())
            ->where('received_on', '>=', $from->subMonths(24)->toDateString())
            ->get()
            ->filter(function (IncomeEntry $e) use ($from) {
                // Compare plain "2026-11" months, so timezones cannot shift the result.
                [$first, $last] = self::spreadMonths($e);
                $month = $from->format('Y-m');

                return $month >= $first && $month <= $last;
            });

        $safe = 0;
        $expected = 0;
        $received = 0;
        $sourceRows = [];

        foreach ($sources as $source) {
            $monthlyExpected = self::monthlyExpected($source);
            $monthlySafe = self::monthlySafe($source);
            $got = $receivedBySource[$source->id] ?? 0;

            $safe += $monthlySafe;
            $expected += $monthlyExpected;
            $received += $got;

            $dueDate = $source->due_day
                ? $from->setDay(min($source->due_day, $from->daysInMonth))->toDateString()
                : null;

            $status = match (true) {
                $monthlyExpected > 0 && $got >= $monthlyExpected => 'received',
                $got > 0 => 'partial',
                default => 'waiting',
            };

            $sourceRows[] = [
                'id' => $source->id,
                'type' => $source->type,
                'label' => $source->label,
                'member_id' => $source->member_id,
                'member_name' => $source->member?->display_name,
                'expected_amount' => (int) $source->expected_amount,
                'safe_amount' => $source->safe_amount === null ? null : (int) $source->safe_amount,
                'frequency' => $source->frequency,
                'due_day' => $source->due_day,
                'is_after_tax' => (bool) $source->is_after_tax,
                'remind_if_late' => (bool) $source->remind_if_late,
                'payer_name' => $source->payer_name,
                'monthly_expected' => $monthlyExpected,
                'monthly_safe' => $monthlySafe,
                'received' => $got,
                'status' => $status,
                'due_date' => $dueDate,
            ];
        }

        // One-off money with no source (bonus, gift) received this month.
        $oneOffs = [];
        foreach ($monthEntries->whereNull('source_id') as $entry) {
            $safe += (int) $entry->amount;
            $expected += (int) $entry->amount;
            $received += (int) $entry->amount;
            $oneOffs[] = self::entryRow($entry);
        }

        $spreadRows = [];
        foreach ($spreadEntries as $entry) {
            $portion = (int) round($entry->amount / $entry->spread_months);
            $safe += $portion;
            $expected += $portion;
            $received += $portion;

            [$first, $last] = self::spreadMonths($entry);
            $spreadRows[] = self::entryRow($entry) + [
                'monthly_portion' => $portion,
                'first_month' => $first,
                'last_month' => $last,
            ];
        }

        return [
            'safe' => $safe,
            'expected' => $expected,
            'received' => $received,
            'has_sources' => $sources->isNotEmpty() || $oneOffs !== [] || $spreadRows !== [],
            'earners' => $sources->pluck('member_id')->filter()->unique()->count(),
            'sources' => $sourceRows,
            'one_offs' => $oneOffs,
            'spread' => $spreadRows,
        ];
    }

    /**
     * First and last month ("2026-11", "2027-01") a spread entry counts in:
     * the months after it was received.
     *
     * @return array{0: string, 1: string}
     */
    private static function spreadMonths(IncomeEntry $entry): array
    {
        $received = CarbonImmutable::createFromFormat('!Y-m-d', self::dateOf($entry->received_on));
        $first = $received->startOfMonth()->addMonthNoOverflow();
        $last = $first->addMonthsNoOverflow($entry->spread_months - 1);

        return [$first->format('Y-m'), $last->format('Y-m')];
    }

    /** "2026-10-12" from a date cast, whatever timezone it carries. */
    private static function dateOf(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    private static function entryRow(IncomeEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'amount' => (int) $entry->amount,
            'received_on' => self::dateOf($entry->received_on),
            'spread_months' => (int) $entry->spread_months,
            'note' => $entry->note,
        ];
    }
}

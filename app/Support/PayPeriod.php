<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The stretch from the last salary day to the next one.
 * "Left until payday" and the safe daily limit are worked out over this period.
 */
class PayPeriod
{
    /** Households are in Pakistan, so "today" is always Karachi time. */
    public const TIMEZONE = 'Asia/Karachi';

    public function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $nextPayday,
        public readonly CarbonImmutable $today,
    ) {}

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public static function forSalaryDay(?int $salaryDay, ?CarbonImmutable $today = null): self
    {
        $today ??= self::today();
        $salaryDay = $salaryDay ?: 1;

        $thisMonthPayday = self::dayInMonth($today, $salaryDay);

        if ($today->greaterThanOrEqualTo($thisMonthPayday)) {
            $start = $thisMonthPayday;
            $next = self::dayInMonth($today->startOfMonth()->addMonth(), $salaryDay);
        } else {
            $start = self::dayInMonth($today->startOfMonth()->subMonth(), $salaryDay);
            $next = $thisMonthPayday;
        }

        return new self($start, $next, $today);
    }

    /** Salary on the 31st falls on the last day in shorter months. */
    private static function dayInMonth(CarbonImmutable $month, int $day): CarbonImmutable
    {
        $first = $month->startOfMonth();

        return $first->setDay(min($day, $first->daysInMonth))->startOfDay();
    }

    /** Days from today until payday (payday itself not counted). At least 1. */
    public function daysLeft(): int
    {
        return max(1, (int) round($this->today->diffInDays($this->nextPayday, true)));
    }

    public function totalDays(): int
    {
        return max(1, (int) round($this->start->diffInDays($this->nextPayday, true)));
    }

    /** Days already lived in this period, including today. */
    public function daysElapsed(): int
    {
        return min($this->totalDays(), (int) round($this->start->diffInDays($this->today, true)) + 1);
    }
}

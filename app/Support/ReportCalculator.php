<?php

namespace App\Support;

use App\Models\BudgetLine;
use App\Models\CommitteePayment;
use App\Models\Expense;
use App\Models\GoalContribution;
use App\Models\Household;
use App\Models\LoanPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Monthly report (PDF page 28): income, spent and saved for a month,
 * each budget group next to the month before, and a few plain-language notes.
 * (The "your inflation" basket needs pantry prices and comes in Version 2.)
 */
class ReportCalculator
{
    public static function forMonth(Household $household, CarbonImmutable $month): array
    {
        $month = $month->startOfMonth();
        $previous = $month->subMonthNoOverflow();
        $today = PayPeriod::today();

        $spentNow = self::spentByGroup($month);
        $spentBefore = self::spentByGroup($previous);

        $income = IncomeCalculator::forMonth($month);
        $incomeAmount = $income['received'] > 0
            ? $income['received']
            : ($income['has_sources'] ? $income['safe'] : (int) $household->monthly_income_estimate);

        [$from, $to] = [$month->toDateString(), $month->endOfMonth()->toDateString()];

        $saved = max(0, (int) GoalContribution::query()->whereBetween('contributed_on', [$from, $to])->sum('amount'))
            + (int) CommitteePayment::query()->whereBetween('for_month', [$from, $to])->sum('amount');

        $loansPaid = (int) LoanPayment::query()
            ->join('loans', 'loans.id', '=', 'loan_payments.loan_id')
            ->where('loans.direction', 'i_owe')
            ->whereBetween('loan_payments.paid_on', [$from, $to])
            ->sum('loan_payments.amount');

        $groups = [];
        foreach (BudgetGroups::SPENDING as $group) {
            $now = $spentNow[$group] ?? 0;
            $before = $spentBefore[$group] ?? 0;
            if ($now === 0 && $before === 0) {
                continue;
            }
            $groups[] = [
                'budget_group' => $group,
                'label' => BudgetGroups::label($group),
                'spent' => $now,
                'previous' => $before,
            ];
        }
        usort($groups, fn ($a, $b) => $b['spent'] <=> $a['spent']);

        $spent = (int) $spentNow->sum();
        $spentPrevious = (int) $spentBefore->sum();
        $savingsPlan = (int) (BudgetLine::query()->where('budget_group', 'savings')->value('monthly_amount') ?? 0);

        return [
            'month' => $month->format('Y-m'),
            'previous_month' => $previous->format('Y-m'),
            'status' => $month->format('Y-m') < $today->format('Y-m') ? 'ready' : 'in_progress',
            'ready_on' => $month->addMonthNoOverflow()->toDateString(),
            'income' => $incomeAmount,
            'spent' => $spent,
            'saved' => $saved,
            'loans_paid' => $loansPaid,
            'groups' => $groups,
            'notes' => self::notes($groups, $spent, $spentPrevious, $saved, $savingsPlan, $previous),
        ];
    }

    private static function spentByGroup(CarbonImmutable $month)
    {
        return Expense::query()
            ->join('categories', 'categories.id', '=', 'expenses.category_id')
            ->whereBetween('expenses.spent_on', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->groupBy('categories.budget_group')
            ->select('categories.budget_group', DB::raw('sum(expenses.amount) as spent'))
            ->get()
            ->pluck('spent', 'budget_group')
            ->map(fn ($v) => (int) $v);
    }

    /**
     * Up to 4 notes. level: good | warning. "highlight" is the part to show in bold.
     */
    private static function notes(array $groups, int $spent, int $spentPrevious, int $saved, int $plan, CarbonImmutable $previous): array
    {
        $prevName = $previous->format('F');
        $rs = fn (int $v) => 'Rs '.number_format($v);
        $notes = [];

        if ($plan > 0) {
            $notes[] = $saved >= $plan
                ? ['level' => 'good', 'text' => "Saved {$rs($saved)}, your full plan", 'highlight' => $rs($saved)]
                : ['level' => 'warning', 'text' => "Saved {$rs($saved)} of the {$rs($plan)} plan", 'highlight' => $rs($saved)];
        }

        if ($spentPrevious > 0 && $spent < $spentPrevious) {
            $diff = $spentPrevious - $spent;
            $notes[] = ['level' => 'good', 'text' => "Spent {$rs($diff)} less than in {$prevName}", 'highlight' => $rs($diff)];
        }

        $changes = [];
        foreach ($groups as $g) {
            $diff = $g['spent'] - $g['previous'];
            if ($g['previous'] > 0 && abs($diff) >= 1000 && abs($diff) / $g['previous'] >= 0.2) {
                $changes[] = $diff < 0
                    ? ['level' => 'good', 'text' => "{$g['label']} down {$rs(-$diff)} from {$prevName}", 'highlight' => $rs(-$diff), 'size' => -$diff]
                    : ['level' => 'warning', 'text' => "{$g['label']} up {$rs($diff)} from {$prevName}", 'highlight' => $rs($diff), 'size' => $diff];
            } elseif ($g['previous'] === 0 && $g['spent'] >= 2000) {
                $changes[] = ['level' => 'warning', 'text' => "{$g['label']}: {$rs($g['spent'])}, nothing in {$prevName}", 'highlight' => $rs($g['spent']), 'size' => $g['spent']];
            }
        }
        usort($changes, fn ($a, $b) => $b['size'] <=> $a['size']);
        foreach ($changes as $c) {
            unset($c['size']);
            $notes[] = $c;
        }

        return array_slice($notes, 0, 4);
    }
}

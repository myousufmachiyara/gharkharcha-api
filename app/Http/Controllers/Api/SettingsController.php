<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\DataExportMail;
use App\Models\BudgetLine;
use App\Models\Category;
use App\Models\Committee;
use App\Models\CommitteePayment;
use App\Models\Expense;
use App\Models\GoalContribution;
use App\Models\HouseholdMember;
use App\Models\IncomeEntry;
use App\Models\IncomeSource;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\LoginCode;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Models\UtilityBill;
use App\Models\UtilityBillPayment;
use App\Models\YearlyCost;
use App\Models\ZakatPayment;
use App\Models\ZakatYear;
use App\Support\CurrentHousehold;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Settings (PDF page 30), data download and account deletion.
 * Google Play requires that people can delete their account from the app.
 */
class SettingsController extends Controller
{
    /** GET /api/settings */
    public function show(Request $request, CurrentHousehold $current): JsonResponse
    {
        return response()->json($this->payload($request->user(), $current));
    }

    /** PUT /api/settings */
    public function update(Request $request, CurrentHousehold $current): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['sometimes', 'string', 'min:1', 'max:60'],
            'household_name' => ['sometimes', 'string', 'min:1', 'max:80'],
            'language' => ['sometimes', Rule::in(['en', 'ur', 'roman_ur'])],
            'preferences' => ['sometimes', 'array'],
            'preferences.*' => ['boolean'],
        ]);
        $user = $request->user();

        if (isset($data['display_name'])) {
            $current->member->update(['display_name' => trim($data['display_name'])]);
            $user->update(['name' => trim($data['display_name'])]);
        }
        if (isset($data['household_name'])) {
            abort_unless($current->isAdmin(), 403, 'Only the household admin can rename the household.');
            $current->household->update(['name' => trim($data['household_name'])]);
        }
        if (isset($data['language'])) {
            $user->update(['language' => $data['language']]);
        }
        if (isset($data['preferences'])) {
            $known = array_intersect_key($data['preferences'], User::DEFAULT_PREFERENCES);
            $user->update(['preferences' => array_merge($user->preferences ?? [], $known)]);
        }

        return response()->json($this->payload($user->fresh(), $current));
    }

    /** POST /api/account/export — emails all household data as a JSON file. */
    public function export(Request $request, CurrentHousehold $current): JsonResponse
    {
        $data = [
            'exported_at' => now()->toIso8601String(),
            'household' => $current->household->toArray(),
            'members' => HouseholdMember::query()->get()->toArray(),
            'categories' => Category::query()->whereNotNull('household_id')->get()->toArray(),
            'budget' => BudgetLine::query()->get()->toArray(),
            'income_sources' => IncomeSource::query()->get()->toArray(),
            'income_entries' => IncomeEntry::query()->get()->toArray(),
            'expenses' => Expense::query()->get()->toArray(),
            'savings_goals' => SavingsGoal::query()->get()->toArray(),
            'goal_contributions' => GoalContribution::query()->get()->toArray(),
            'committees' => Committee::query()->get()->toArray(),
            'committee_payments' => CommitteePayment::query()->get()->toArray(),
            'loans' => Loan::query()->get()->toArray(),
            'loan_payments' => LoanPayment::query()->get()->toArray(),
            'yearly_costs' => YearlyCost::query()->get()->toArray(),
            'utility_bills' => UtilityBill::query()->get()->toArray(),
            'utility_bill_payments' => UtilityBillPayment::query()->get()->toArray(),
            'zakat_years' => ZakatYear::query()->get()->toArray(),
            'zakat_payments' => ZakatPayment::query()->get()->toArray(),
        ];

        Mail::to($request->user()->email)->send(
            new DataExportMail(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
        );

        return response()->json(['message' => 'Your data is on its way to '.$request->user()->email.'.']);
    }

    /**
     * DELETE /api/account  { confirm: "DELETE" }
     * Deletes the user. If nobody else in the household has a login,
     * the whole household and all its data are deleted too.
     */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'in:DELETE']], [
            'confirm.in' => 'Type DELETE to confirm.',
            'confirm.required' => 'Type DELETE to confirm.',
        ]);
        $user = $request->user();

        $member = HouseholdMember::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('user_id', $user->id)
            ->with('household')
            ->first();

        $otherLogins = $member && HouseholdMember::withoutGlobalScopes()
            ->where('household_id', $member->household_id)
            ->whereNull('deleted_at')
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $user->id)
            ->exists();

        if ($member && $member->role === 'admin' && $otherLogins) {
            return response()->json([
                'message' => 'Make another member the admin before deleting your account.',
                'code' => 'admin_must_transfer',
            ], 409);
        }

        DB::transaction(function () use ($user, $member, $otherLogins) {
            if ($member && ! $otherLogins) {
                $member->household?->delete(); // all household data goes with it
            } elseif ($member) {
                $member->delete();
            }
            LoginCode::where('email', $user->email)->delete();
            $user->tokens()->delete();
            $user->delete();
        });

        return response()->json(['message' => 'Your account has been deleted.']);
    }

    private function payload(User $user, CurrentHousehold $current): array
    {
        return [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'language' => $user->language,
            ],
            'member' => [
                'id' => $current->member->id,
                'display_name' => $current->member->fresh()->display_name,
                'role' => $current->member->role,
            ],
            'household' => [
                'name' => $current->household->fresh()->name,
                'plan' => $current->household->plan,
                'city' => $current->household->city,
            ],
            'preferences' => $user->settings(),
        ];
    }
}

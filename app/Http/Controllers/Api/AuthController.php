<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\HouseholdResource;
use App\Http\Resources\MemberResource;
use App\Http\Resources\UserResource;
use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sign in with a 6-digit code sent by email. No passwords.
 * Phone codes (SMS) replace email before launch; the flow stays the same.
 */
class AuthController extends Controller
{
    private const CODE_TTL_MINUTES = 10;

    private const MAX_CODES_PER_10_MIN = 3;

    /** POST /api/auth/request-code  { email } */
    public function requestCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
        ]);
        $email = Str::lower(trim($data['email']));

        $limiterKey = 'login-code:'.sha1($email);
        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_CODES_PER_10_MIN)) {
            $seconds = RateLimiter::availableIn($limiterKey);

            return response()->json([
                'message' => 'Too many codes asked for. Try again in '.ceil($seconds / 60).' minutes.',
                'retry_after' => $seconds,
            ], 429);
        }
        RateLimiter::hit($limiterKey, 600);

        // Only the newest code works.
        LoginCode::where('email', $email)->whereNull('consumed_at')->update(['consumed_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        LoginCode::create([
            'email' => $email,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
            'ip' => $request->ip(),
        ]);

        Mail::to($email)->send(new LoginCodeMail($code));

        $response = [
            'message' => 'Code sent.',
            'expires_in' => self::CODE_TTL_MINUTES * 60,
        ];

        // Local development only: show the code so you can test without email.
        if (app()->isLocal() && config('app.debug')) {
            $response['debug_code'] = $code;
        }

        return response()->json($response);
    }

    /** POST /api/auth/verify-code  { email, code, device_name? } */
    public function verifyCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'code' => ['required', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $email = Str::lower(trim($data['email']));

        $login = LoginCode::where('email', $email)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if (! $login || ! $login->isUsable()) {
            throw ValidationException::withMessages([
                'code' => 'This code has expired. Ask for a new one.',
            ]);
        }

        $login->increment('attempts');

        if (! Hash::check($data['code'], $login->code_hash)) {
            $left = max(0, 5 - $login->attempts);

            throw ValidationException::withMessages([
                'code' => $left > 0
                    ? "Wrong code. {$left} tries left."
                    : 'Too many wrong tries. Ask for a new code.',
            ]);
        }

        $login->update(['consumed_at' => now()]);

        $user = User::firstOrCreate(
            ['email' => $email],
            ['name' => Str::before($email, '@'), 'email_verified_at' => now()],
        );

        $token = $user->createToken($data['device_name'] ?? 'mobile')->plainTextToken;

        return response()->json([
            'token' => $token,
            ...self::sessionPayload($user),
        ]);
    }

    /** POST /api/auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    /** GET /api/me — who am I, and do I have a household yet? */
    public function me(Request $request): JsonResponse
    {
        return response()->json(self::sessionPayload($request->user()));
    }

    /**
     * @return array{user: UserResource, household: ?HouseholdResource, member: ?MemberResource}
     */
    public static function sessionPayload(User $user): array
    {
        $membership = $user->membership()->first();

        return [
            'user' => new UserResource($user),
            'household' => $membership?->household ? new HouseholdResource($membership->household) : null,
            'member' => $membership ? new MemberResource($membership) : null,
        ];
    }
}

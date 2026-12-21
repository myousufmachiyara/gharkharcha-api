<?php

namespace Tests\Feature;

use App\Mail\LoginCodeMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthCodeTest extends TestCase
{
    use RefreshDatabase;

    private function requestCode(string $email = 'ayesha@example.com'): string
    {
        Mail::fake();

        $this->postJson('/api/auth/request-code', ['email' => $email])->assertOk();

        $code = null;
        Mail::assertSent(LoginCodeMail::class, function (LoginCodeMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    public function test_right_code_signs_in_and_returns_a_token(): void
    {
        $code = $this->requestCode();

        $response = $this->postJson('/api/auth/verify-code', [
            'email' => 'Ayesha@Example.com', // case does not matter
            'code' => $code,
            'device_name' => 'test-phone',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.email', 'ayesha@example.com')
            ->assertJsonPath('household', null);

        $this->assertNotEmpty($response->json('token'));

        $this->withToken($response->json('token'))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'ayesha@example.com');
    }

    public function test_wrong_code_is_rejected(): void
    {
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->postJson('/api/auth/verify-code', [
            'email' => 'ayesha@example.com',
            'code' => $wrong,
        ])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_code_works_only_once(): void
    {
        $code = $this->requestCode();
        $payload = ['email' => 'ayesha@example.com', 'code' => $code];

        $this->postJson('/api/auth/verify-code', $payload)->assertOk();
        $this->postJson('/api/auth/verify-code', $payload)->assertStatus(422);
    }

    public function test_only_the_newest_code_works(): void
    {
        $first = $this->requestCode();
        $second = $this->requestCode();

        if ($first !== $second) {
            $this->postJson('/api/auth/verify-code', [
                'email' => 'ayesha@example.com', 'code' => $first,
            ])->assertStatus(422);
        }

        $this->postJson('/api/auth/verify-code', [
            'email' => 'ayesha@example.com', 'code' => $second,
        ])->assertOk();
    }

    public function test_too_many_code_requests_are_slowed_down(): void
    {
        Mail::fake();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/request-code', ['email' => 'a@example.com'])->assertOk();
        }

        $this->postJson('/api/auth/request-code', ['email' => 'a@example.com'])->assertStatus(429);
    }

    public function test_household_routes_need_a_login(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->getJson('/api/budget')->assertUnauthorized();
    }
}

<?php

namespace Tests\Feature;

use App\Mail\PasswordChanged;
use App\Mail\PasswordResetCode;
use App\Models\TokenMacBinding;
use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetApiTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = 'AA:BB:CC:DD:EE:FF';
    private const NEW_PASSWORD = 'NewSecret123';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Artisan::call('passport:client', ['--personal' => true, '--name' => 'Test', '--no-interaction' => true]);
    }

    private function activeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'email'             => 'jane@example.com',
            'status'            => 'approved',
            'email_verified_at' => now(),
            'password'          => bcrypt('OldSecret123'),
            'is_admin'          => false,
        ], $attrs));
    }

    /** Ask for a code and return the one that was emailed. */
    private function requestCode(string $email = 'jane@example.com'): string
    {
        $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertOk();

        $code = null;
        Mail::assertSent(PasswordResetCode::class, function (PasswordResetCode $mail) use ($email, &$code) {
            if ($mail->hasTo($email)) {
                $code = $mail->code;
            }
            return true;
        });

        return $code;
    }

    private function resetPayload(string $code, array $overrides = []): array
    {
        return array_merge([
            'email'                 => 'jane@example.com',
            'code'                  => $code,
            'password'              => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ], $overrides);
    }

    private function wrongCode(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    // ── forgot-password ───────────────────────────────────────────

    /** @test */
    public function forgot_password_emails_a_code_and_stores_it_hashed(): void
    {
        $this->activeUser();

        $this->postJson('/api/auth/forgot-password', ['email' => 'jane@example.com'])
            ->assertOk()
            ->assertJson(['code_expires_in' => PasswordResetService::CODE_TTL_MINUTES * 60]);

        $code = null;
        Mail::assertSent(PasswordResetCode::class, function ($mail) use (&$code) {
            $code = $mail->code;
            return $mail->hasTo('jane@example.com');
        });

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $stored = DB::table('password_reset_tokens')->where('email', 'jane@example.com')->value('token');
        $this->assertNotSame($code, $stored);
        $this->assertTrue(Hash::check($code, $stored));
    }

    /** @test */
    public function forgot_password_answers_the_same_for_unknown_and_inactive_emails(): void
    {
        $this->activeUser();
        $this->activeUser(['email' => 'off@example.com', 'status' => 'disabled']);
        $this->activeUser(['email' => 'unverified@example.com', 'status' => 'pending', 'email_verified_at' => null]);
        $this->activeUser(['email' => 'admin@example.com', 'is_admin' => true]);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'jane@example.com'])->assertOk()->json();

        foreach (['nobody@example.com', 'off@example.com', 'unverified@example.com', 'admin@example.com'] as $email) {
            $this->postJson('/api/auth/forgot-password', ['email' => $email])
                ->assertOk()
                ->assertExactJson($known);
        }

        Mail::assertSentCount(1);
        $this->assertSame(1, DB::table('password_reset_tokens')->count());
    }

    /** @test */
    public function forgot_password_validates_the_email(): void
    {
        $this->postJson('/api/auth/forgot-password', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    /** @test */
    public function forgot_password_has_a_cooldown_per_email_even_for_unknown_emails(): void
    {
        $this->activeUser();

        foreach (['jane@example.com', 'nobody@example.com'] as $email) {
            $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertOk();
            $this->postJson('/api/auth/forgot-password', ['email' => $email])
                ->assertStatus(429)
                ->assertHeader('Retry-After')
                ->assertJsonStructure(['message', 'retry_after']);
        }

        Mail::assertSentCount(1);
    }

    /** @test */
    public function forgot_password_is_capped_per_hour(): void
    {
        $this->activeUser();

        for ($i = 0; $i < PasswordResetService::MAX_REQUESTS_PER_HOUR; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => 'jane@example.com'])->assertOk();
            $this->travel(PasswordResetService::REQUEST_COOLDOWN + 1)->seconds();
        }

        $this->postJson('/api/auth/forgot-password', ['email' => 'jane@example.com'])
            ->assertStatus(429)
            ->assertJson(['message' => 'Too many codes requested. Try again later.']);
    }

    /** @test */
    public function a_new_code_replaces_the_old_one(): void
    {
        $this->activeUser();
        $first = $this->requestCode();

        $this->travel(61)->seconds();
        Mail::fake();
        $second = $this->requestCode();

        if ($first !== $second) {
            $this->postJson('/api/auth/reset-password', $this->resetPayload($first))->assertStatus(422);
        }
        $this->postJson('/api/auth/reset-password', $this->resetPayload($second))->assertOk();
    }

    // ── reset-password ────────────────────────────────────────────

    /** @test */
    public function reset_password_changes_the_password_and_signs_out_every_device(): void
    {
        $user = $this->activeUser();
        $old  = $user->createToken('desktop-app');
        TokenMacBinding::bind($old->token->id, self::MAC);

        $code = $this->requestCode();

        $this->postJson('/api/auth/reset-password', $this->resetPayload($code))
            ->assertOk()
            ->assertJson(['message' => 'Password changed. All devices have been signed out.'])
            ->assertJsonMissing(['token_type' => 'Bearer']);

        $user->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        $this->assertTrue($old->token->fresh()->revoked);
        $this->assertSame(0, TokenMacBinding::count());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Mail::assertSent(PasswordChanged::class, fn ($mail) => $mail->hasTo('jane@example.com'));

        // Old password no longer works, the new one does.
        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'OldSecret123', 'mac_address' => self::MAC])
            ->assertStatus(401);
        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => self::NEW_PASSWORD, 'mac_address' => self::MAC])
            ->assertOk();
    }

    /** @test */
    public function reset_password_with_mac_address_signs_the_user_in(): void
    {
        $this->activeUser();
        $code = $this->requestCode();

        $token = $this->postJson('/api/auth/reset-password', $this->resetPayload($code, ['mac_address' => self::MAC]))
            ->assertOk()
            ->assertJsonStructure(['message', 'token_type', 'access_token', 'expires_in', 'user' => ['id', 'name', 'email']])
            ->json('access_token');

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Mac-Address' => self::MAC])
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJson(['email' => 'jane@example.com']);
    }

    /** @test */
    public function a_code_works_only_once(): void
    {
        $this->activeUser();
        $code = $this->requestCode();

        $this->postJson('/api/auth/reset-password', $this->resetPayload($code))->assertOk();
        $this->postJson('/api/auth/reset-password', $this->resetPayload($code, [
            'password' => 'Another123', 'password_confirmation' => 'Another123',
        ]))->assertStatus(422)->assertJson(['code' => 'reset_code_invalid']);
    }

    /** @test */
    public function a_wrong_code_is_rejected_and_the_password_is_unchanged(): void
    {
        $user = $this->activeUser();
        $code = $this->requestCode();

        $this->postJson('/api/auth/reset-password', $this->resetPayload($this->wrongCode($code)))
            ->assertStatus(422)
            ->assertJson(['code' => 'reset_code_invalid'])
            ->assertJsonValidationErrors('code');

        $this->assertTrue(Hash::check('OldSecret123', $user->fresh()->password));
    }

    /** @test */
    public function an_unknown_email_gets_the_same_error_as_a_wrong_code(): void
    {
        $this->activeUser();
        $code = $this->requestCode();

        $wrong = $this->postJson('/api/auth/reset-password', $this->resetPayload($this->wrongCode($code)))->json();
        $unknown = $this->postJson('/api/auth/reset-password', $this->resetPayload('123456', ['email' => 'nobody@example.com']))->json();

        $this->assertSame($wrong, $unknown);
    }

    /** @test */
    public function an_expired_code_is_rejected_and_deleted(): void
    {
        $this->activeUser();
        $code = $this->requestCode();

        $this->travel(PasswordResetService::CODE_TTL_MINUTES + 1)->minutes();

        $this->postJson('/api/auth/reset-password', $this->resetPayload($code))
            ->assertStatus(422)
            ->assertJson(['code' => 'reset_code_expired']);

        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    /** @test */
    public function five_wrong_codes_burn_the_code(): void
    {
        $this->activeUser();
        $code  = $this->requestCode();
        $wrong = $this->wrongCode($code);

        for ($i = 1; $i < PasswordResetService::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/auth/reset-password', $this->resetPayload($wrong))->assertStatus(422);
        }

        $this->postJson('/api/auth/reset-password', $this->resetPayload($wrong))
            ->assertStatus(429)
            ->assertJson(['code' => 'reset_code_locked']);

        // Even the right code is refused now, and it is gone.
        $this->postJson('/api/auth/reset-password', $this->resetPayload($code))->assertStatus(429);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    /** @test */
    public function a_new_code_unlocks_after_a_lockout(): void
    {
        $this->activeUser();
        $code = $this->requestCode();

        for ($i = 0; $i < PasswordResetService::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/auth/reset-password', $this->resetPayload($this->wrongCode($code)));
        }

        $this->travel(61)->seconds();
        Mail::fake();
        $fresh = $this->requestCode();

        $this->postJson('/api/auth/reset-password', $this->resetPayload($fresh))->assertOk();
    }

    /** @test */
    public function reset_password_enforces_the_sign_up_password_rules(): void
    {
        $this->activeUser();
        $code = $this->requestCode();

        $this->postJson('/api/auth/reset-password', $this->resetPayload($code, ['password' => 'weak', 'password_confirmation' => 'weak']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->postJson('/api/auth/reset-password', $this->resetPayload($code, ['password_confirmation' => 'Different123']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->postJson('/api/auth/reset-password', $this->resetPayload('12ab'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    /** @test */
    public function an_account_disabled_after_requesting_a_code_cannot_reset(): void
    {
        $user = $this->activeUser();
        $code = $this->requestCode();

        $user->update(['status' => 'disabled']);

        $this->postJson('/api/auth/reset-password', $this->resetPayload($code))
            ->assertStatus(422)
            ->assertJson(['code' => 'reset_code_invalid']);
    }

    /** @test */
    public function the_endpoints_are_throttled_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => "user{$i}@example.com"])->assertOk();
        }

        $this->postJson('/api/auth/forgot-password', ['email' => 'another@example.com'])->assertStatus(429);
    }
}

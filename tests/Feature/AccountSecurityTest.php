<?php

namespace Tests\Feature;

use App\Livewire\Admin\Users;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\Register;
use App\Livewire\Auth\VerifyOtp;
use App\Mail\VerifyEmailOtp;
use App\Mail\WelcomeApproved;
use App\Models\EmailVerificationOtp;
use App\Models\TokenMacBinding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Token;
use Livewire\Livewire;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = 'AA:BB:CC:DD:EE:FF';

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('passport:client', [
            '--personal'       => true,
            '--name'           => 'Test Personal Access Client',
            '--no-interaction' => true,
        ]);
    }

    private function approvedUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'status'            => 'approved',
            'email_verified_at' => now(),
            'password'          => bcrypt('password'),
        ], $attrs));
    }

    private function tokenFor(User $user): array
    {
        $result = $user->createToken('desktop-app');
        TokenMacBinding::bind($result->token->id, self::MAC);

        return ['jwt' => $result->accessToken, 'id' => $result->token->id];
    }

    private function admin(): User
    {
        return User::factory()->create([
            'is_admin' => true, 'status' => 'approved', 'email_verified_at' => now(),
        ]);
    }

    // ── Disabled / deactivated users lose API access ──────────────

    /** @test */
    public function me_rejects_and_revokes_token_of_user_disabled_after_login(): void
    {
        $user  = $this->approvedUser();
        $token = $this->tokenFor($user);

        $user->update(['status' => 'disabled']);

        $this->withHeaders(['Authorization' => 'Bearer '.$token['jwt'], 'X-Mac-Address' => self::MAC])
            ->getJson('/api/auth/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'account_inactive']);

        $this->assertTrue(Token::find($token['id'])->revoked);
        $this->assertDatabaseMissing('token_mac_bindings', ['token_id' => $token['id']]);
    }

    /** @test */
    public function refresh_is_refused_for_deactivated_user(): void
    {
        $user  = $this->approvedUser();
        $token = $this->tokenFor($user);

        $user->update(['status' => 'deactivated']);

        $this->withHeaders(['Authorization' => 'Bearer '.$token['jwt'], 'X-Mac-Address' => self::MAC])
            ->postJson('/api/auth/refresh')
            ->assertStatus(403);
    }

    /** @test */
    public function admin_disable_revokes_all_user_tokens(): void
    {
        $user = $this->approvedUser();
        $t1   = $this->tokenFor($user);
        $t2   = $this->tokenFor($user);

        Livewire::actingAs($this->admin())
            ->test(Users::class)
            ->call('disable', $user->id);

        $this->assertSame('disabled', $user->fresh()->status);
        $this->assertTrue(Token::find($t1['id'])->revoked);
        $this->assertTrue(Token::find($t2['id'])->revoked);
        $this->assertSame(0, TokenMacBinding::count());
    }

    /** @test */
    public function admin_deactivate_revokes_all_user_tokens(): void
    {
        $user  = $this->approvedUser();
        $token = $this->tokenFor($user);

        Livewire::actingAs($this->admin())
            ->test(Users::class)
            ->call('deactivate', $user->id);

        $this->assertTrue(Token::find($token['id'])->revoked);
    }

    /** @test */
    public function disable_is_temporary(): void
    {
        $user = $this->approvedUser();

        Livewire::actingAs($this->admin())
            ->test(Users::class)
            ->call('disable', $user->id)
            ->assertSeeHtml('title="Re-enable account"')
            ->assertSeeHtml('title="Deactivate account (permanent)"')
            ->call('enable', $user->id);

        $this->assertSame('approved', $user->fresh()->status);
    }

    /** @test */
    public function deactivate_is_permanent(): void
    {
        Mail::fake();
        $user = $this->approvedUser();

        $page = Livewire::actingAs($this->admin())
            ->test(Users::class)
            ->call('deactivate', $user->id)
            ->assertDontSeeHtml('title="Re-enable account"')
            ->assertDontSeeHtml('title="Re-activate"')
            ->assertDontSeeHtml('title="Deactivate account (permanent)"');

        foreach (['enable', 'approve', 'disable'] as $action) {
            $page->call($action, $user->id)->assertSee('permanently closed');
            $this->assertSame('deactivated', $user->fresh()->status, $action);
        }

        Mail::assertNothingSent();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => $user->email]);
    }

    /** @test */
    public function disabled_account_can_be_deactivated(): void
    {
        $user = $this->approvedUser(['status' => 'disabled']);

        Livewire::actingAs($this->admin())
            ->test(Users::class)
            ->call('deactivate', $user->id);

        $this->assertSame('deactivated', $user->fresh()->status);
    }

    /** @test */
    public function admin_can_filter_and_approve_pending_users(): void
    {
        Mail::fake();
        $pending = User::factory()->create(['status' => 'pending', 'email_verified_at' => null]);
        $this->approvedUser();

        Livewire::actingAs($this->admin())
            ->test(Users::class)
            ->set('filter', 'pending')
            ->assertSee($pending->email)
            ->call('approve', $pending->id);

        $this->assertSame('approved', $pending->fresh()->status);
        Mail::assertSent(WelcomeApproved::class);
    }

    // ── Rate limiting ─────────────────────────────────────────────

    /** @test */
    public function api_login_is_throttled_after_five_attempts(): void
    {
        $user = $this->approvedUser();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email, 'password' => 'wrong', 'mac_address' => self::MAC,
            ])->assertStatus(401);
        }

        $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password', 'mac_address' => self::MAC,
        ])->assertStatus(429);
    }

    /** @test */
    public function admin_login_is_throttled_after_five_failures(): void
    {
        $admin = $this->admin();

        for ($i = 0; $i < 5; $i++) {
            Livewire::test(Login::class)
                ->set('email', $admin->email)->set('password', 'wrong')
                ->call('login')
                ->assertHasErrors('email');
        }

        Livewire::test(Login::class)
            ->set('email', $admin->email)->set('password', 'password')
            ->call('login')
            ->assertHasErrors('email');

        $this->assertGuest();
    }

    /** @test */
    public function otp_is_burned_after_five_wrong_codes(): void
    {
        $user = User::factory()->create(['status' => 'pending', 'email_verified_at' => null]);
        $otp  = EmailVerificationOtp::generate($user->email);
        $bad  = $otp->otp === '000000' ? '111111' : '000000';

        session()->put('registered_email', $user->email);
        $component = Livewire::test(VerifyOtp::class);

        for ($i = 0; $i < 5; $i++) {
            $component->set('otp', $bad)->call('verify')->assertHasErrors('otp');
        }

        $this->assertDatabaseMissing('email_verification_otps', ['email' => $user->email]);

        $component->set('otp', $otp->otp)->call('verify')->assertHasErrors('otp');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    /** @test */
    public function correct_otp_verifies_and_approves(): void
    {
        Mail::fake();
        $user = User::factory()->create(['status' => 'pending', 'email_verified_at' => null]);
        $otp  = EmailVerificationOtp::generate($user->email);

        session()->put('registered_email', $user->email);
        Livewire::test(VerifyOtp::class)
            ->set('otp', $otp->otp)
            ->call('verify')
            ->assertRedirect(route('auth.verified'));

        $this->assertSame('approved', $user->fresh()->status);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    /** @test */
    public function otp_resend_has_a_cooldown(): void
    {
        Mail::fake();
        $user = User::factory()->create(['status' => 'pending', 'email_verified_at' => null]);

        session()->put('registered_email', $user->email);
        Livewire::test(VerifyOtp::class)
            ->call('resend')
            ->assertSet('resent', true)
            ->call('resend')
            ->assertHasErrors('otp');

        Mail::assertSentCount(1);
    }

    // ── Unverified users can register again ───────────────────────

    /** @test */
    public function unverified_user_can_register_again_and_gets_new_code(): void
    {
        Mail::fake();
        $user = User::factory()->create([
            'email' => 'stuck@example.com', 'status' => 'pending', 'email_verified_at' => null,
        ]);

        Livewire::test(Register::class)
            ->set('name', 'New Name')
            ->set('organization', 'Org')
            ->set('designation', 'Dev')
            ->set('email', 'stuck@example.com')
            ->set('password', 'Secret123')
            ->set('password_confirmation', 'Secret123')
            ->set('terms', true)
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect(route('auth.verify-otp'));

        $this->assertSame(1, User::where('email', 'stuck@example.com')->count());
        $this->assertSame('New Name', $user->fresh()->name);
        $this->assertDatabaseHas('email_verification_otps', ['email' => 'stuck@example.com']);
        Mail::assertSent(VerifyEmailOtp::class);
    }

    /** @test */
    public function verified_email_cannot_be_registered_again(): void
    {
        $this->approvedUser(['email' => 'taken@example.com']);

        Livewire::test(Register::class)
            ->set('name', 'X')->set('organization', 'O')->set('designation', 'D')
            ->set('email', 'taken@example.com')
            ->set('password', 'Secret123')->set('password_confirmation', 'Secret123')
            ->set('terms', true)
            ->call('register')
            ->assertHasErrors('email');
    }

    /** @test */
    public function registration_survives_a_mail_failure(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('ZeptoMail down'));

        Livewire::test(Register::class)
            ->set('name', 'X')->set('organization', 'O')->set('designation', 'D')
            ->set('email', 'new@example.com')
            ->set('password', 'Secret123')->set('password_confirmation', 'Secret123')
            ->set('terms', true)
            ->call('register')
            ->assertRedirect(route('auth.verify-otp'));

        $this->assertDatabaseHas('users', ['email' => 'new@example.com']);
    }
}

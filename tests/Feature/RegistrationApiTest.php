<?php

namespace Tests\Feature;

use App\Livewire\Admin\EditUser;
use App\Livewire\Auth\Register;
use App\Mail\VerifyEmailOtp;
use App\Mail\WelcomeApproved;
use App\Models\EmailVerificationOtp;
use App\Models\TokenMacBinding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class RegistrationApiTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = 'AA:BB:CC:DD:EE:FF';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Artisan::call('passport:client', ['--personal' => true, '--name' => 'Test', '--no-interaction' => true]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name'                  => 'Jane Smith',
            'organization'          => 'Emergent Consulting',
            'designation'           => 'Data Analyst',
            'email'                 => 'jane@example.com',
            'password'              => 'Secret123',
            'password_confirmation' => 'Secret123',
            'linkedin_url'          => 'https://www.linkedin.com/in/jane-smith',
            'terms_accepted'        => true,
        ], $overrides);
    }

    private function code(string $email = 'jane@example.com'): string
    {
        return EmailVerificationOtp::where('email', $email)->value('otp');
    }

    // ── register ──────────────────────────────────────────────────

    /** @test */
    public function register_creates_pending_user_and_emails_code(): void
    {
        $this->postJson('/api/auth/register', $this->payload())
            ->assertStatus(201)
            ->assertJson(['email' => 'jane@example.com', 'status' => 'pending_verification', 'code_sent' => true]);

        $user = User::where('email', 'jane@example.com')->first();
        $this->assertSame('pending', $user->status);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('https://www.linkedin.com/in/jane-smith', $user->linkedin_url);
        Mail::assertSent(VerifyEmailOtp::class);
    }

    /** @test */
    public function register_validates_fields(): void
    {
        $this->postJson('/api/auth/register', $this->payload([
            'email' => 'not-an-email', 'password' => 'weak', 'terms_accepted' => false,
            'linkedin_url' => 'https://example.com/me', 'organization' => '',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password', 'terms_accepted', 'linkedin_url', 'organization']);

        $this->assertSame(0, User::count());
    }

    /** @test */
    public function linkedin_is_optional_and_normalised(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['linkedin_url' => null]))->assertStatus(201);
        $this->assertNull(User::first()->linkedin_url);

        $this->postJson('/api/auth/register', $this->payload(['email' => 'raj@example.com', 'linkedin_url' => 'linkedin.com/in/raj']))
            ->assertStatus(201);
        $this->assertSame('https://linkedin.com/in/raj', User::where('email', 'raj@example.com')->value('linkedin_url'));
    }

    /** @test */
    public function verified_email_cannot_register_again_but_unverified_can(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertStatus(201);
        $this->postJson('/api/auth/register', $this->payload(['name' => 'Jane S.']))->assertStatus(201);
        $this->assertSame(1, User::count());
        $this->assertSame('Jane S.', User::first()->name);

        User::first()->update(['email_verified_at' => now(), 'status' => 'approved']);
        $this->postJson('/api/auth/register', $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    /** @test */
    public function register_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/register', $this->payload(['email' => "u{$i}@example.com"]))->assertStatus(201);
        }
        $this->postJson('/api/auth/register', $this->payload(['email' => 'u11@example.com']))->assertStatus(429);
    }

    // ── verify-email ──────────────────────────────────────────────

    /** @test */
    public function verify_email_activates_account_and_can_sign_in(): void
    {
        $this->postJson('/api/auth/register', $this->payload());

        $res = $this->postJson('/api/auth/verify-email', [
            'email' => 'jane@example.com', 'otp' => $this->code(), 'mac_address' => self::MAC,
        ])->assertOk()
          ->assertJson(['status' => 'approved', 'token_type' => 'Bearer', 'user' => ['email' => 'jane@example.com']]);

        $this->assertNotNull(User::first()->email_verified_at);
        Mail::assertSent(WelcomeApproved::class);
        $this->assertSame(1, TokenMacBinding::count());

        $this->withHeaders(['Authorization' => 'Bearer '.$res->json('access_token'), 'X-Mac-Address' => self::MAC])
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJson(['linkedin_url' => 'https://www.linkedin.com/in/jane-smith']);
    }

    /** @test */
    public function verify_email_without_mac_returns_no_token(): void
    {
        $this->postJson('/api/auth/register', $this->payload());

        $this->postJson('/api/auth/verify-email', ['email' => 'jane@example.com', 'otp' => $this->code()])
            ->assertOk()
            ->assertJsonMissing(['token_type' => 'Bearer']);

        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'Secret123', 'mac_address' => self::MAC])
            ->assertOk();
    }

    /** @test */
    public function wrong_code_is_rejected_and_locked_after_five(): void
    {
        $this->postJson('/api/auth/register', $this->payload());
        $good = $this->code();
        $bad  = $good === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/verify-email', ['email' => 'jane@example.com', 'otp' => $bad])
                ->assertStatus(422)->assertJson(['code' => 'otp_invalid']);
        }
        $this->postJson('/api/auth/verify-email', ['email' => 'jane@example.com', 'otp' => $bad])
            ->assertStatus(429)->assertJson(['code' => 'otp_locked']);

        $this->postJson('/api/auth/verify-email', ['email' => 'jane@example.com', 'otp' => $good])
            ->assertStatus(429);
        $this->assertNull(User::first()->email_verified_at);
    }

    /** @test */
    public function expired_code_is_rejected(): void
    {
        $this->postJson('/api/auth/register', $this->payload());
        EmailVerificationOtp::query()->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/auth/verify-email', ['email' => 'jane@example.com', 'otp' => $this->code()])
            ->assertStatus(422)->assertJson(['code' => 'otp_expired']);
    }

    // ── resend-otp ────────────────────────────────────────────────

    /** @test */
    public function resend_sends_new_code_with_cooldown_and_hides_unknown_emails(): void
    {
        $this->postJson('/api/auth/register', $this->payload());
        $first = $this->code();

        $this->postJson('/api/auth/resend-otp', ['email' => 'jane@example.com'])->assertOk();
        $this->assertNotNull($this->code());
        Mail::assertSent(VerifyEmailOtp::class, 2);

        $this->postJson('/api/auth/resend-otp', ['email' => 'jane@example.com'])
            ->assertStatus(429)->assertHeader('Retry-After');

        $this->postJson('/api/auth/resend-otp', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJson(['message' => 'If this email is waiting for verification, a new code has been sent.']);
    }

    // ── web form + admin ──────────────────────────────────────────

    /** @test */
    public function web_registration_saves_linkedin_and_validates_it(): void
    {
        Livewire::test(Register::class)
            ->set('name', 'Jane')->set('organization', 'O')->set('designation', 'D')
            ->set('email', 'web@example.com')->set('linkedin_url', 'example.com/me')
            ->set('password', 'Secret123')->set('password_confirmation', 'Secret123')->set('terms', true)
            ->call('register')
            ->assertHasErrors('linkedin_url');

        Livewire::test(Register::class)
            ->set('name', 'Jane')->set('organization', 'O')->set('designation', 'D')
            ->set('email', 'web@example.com')->set('linkedin_url', 'www.linkedin.com/in/jane')
            ->set('password', 'Secret123')->set('password_confirmation', 'Secret123')->set('terms', true)
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect(route('auth.verify-otp'));

        $this->assertSame('https://www.linkedin.com/in/jane', User::where('email', 'web@example.com')->value('linkedin_url'));
    }

    /** @test */
    public function register_page_shows_linkedin_field(): void
    {
        $this->get('/register')->assertOk()->assertSee('LinkedIn Profile');
    }

    /** @test */
    public function admin_can_edit_linkedin(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'approved', 'email_verified_at' => now()]);
        $user  = User::factory()->create(['status' => 'approved']);

        Livewire::actingAs($admin)->test(EditUser::class, ['id' => $user->id])
            ->set('linkedin_url', 'https://www.linkedin.com/in/someone/')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('https://www.linkedin.com/in/someone/', $user->fresh()->linkedin_url);
    }

    // ── blocked accounts ──────────────────────────────────────────

    /** @test */
    public function blocked_account_cannot_register_again(): void
    {
        foreach (['deactivated', 'disabled', 'rejected'] as $status) {
            foreach ([now(), null] as $verified) {
                $user = User::factory()->create(['name' => 'Original', 'status' => $status, 'email_verified_at' => $verified]);

                $this->postJson('/api/auth/register', $this->payload(['email' => $user->email]))
                    ->assertStatus(403)
                    ->assertJsonPath('code', 'account_'.$status)
                    ->assertJsonStructure(['message', 'errors' => ['email']]);

                Livewire::test(Register::class)
                    ->set('email', $user->email)
                    ->call('register')
                    ->assertHasErrors('email')
                    ->assertSee('cannot be registered again');

                $user->refresh();
                $this->assertSame([$status, 'Original'], [$user->status, $user->name]);
            }
        }

        Mail::assertNothingSent();
    }

    /** @test */
    public function account_deactivated_before_verifying_cannot_use_its_code(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertStatus(201);
        $code = $this->code();
        User::first()->update(['status' => 'deactivated']);

        $this->postJson('/api/auth/verify-email', ['email' => 'jane@example.com', 'otp' => $code, 'mac_address' => self::MAC])
            ->assertStatus(422)->assertJsonPath('code', 'otp_invalid');
        $this->postJson('/api/auth/resend-otp', ['email' => 'jane@example.com'])->assertOk();

        $this->assertSame('deactivated', User::first()->status);
        Mail::assertSentCount(1); // only the original code
    }
}

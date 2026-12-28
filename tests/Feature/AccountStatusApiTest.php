<?php

namespace Tests\Feature;

use App\Models\TokenMacBinding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AccountStatusApiTest extends TestCase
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

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'status'            => 'approved',
            'email_verified_at' => now(),
        ], $attrs));
    }

    private function tokenFor(User $user): string
    {
        $result = $user->createToken('desktop-app');
        TokenMacBinding::bind($result->token->id, self::MAC);

        return $result->accessToken;
    }

    private function check(string $jwt, ?string $mac = self::MAC): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->getJson('/api/auth/status', array_filter([
            'Authorization' => 'Bearer '.$jwt,
            'X-Mac-Address' => $mac,
        ]));
    }

    /** @test */
    public function active_user_gets_active_true(): void
    {
        $this->check($this->tokenFor($this->user()))
            ->assertOk()
            ->assertExactJson([
                'active'         => true,
                'logout'         => false,
                'status'         => 'approved',
                'code'           => null,
                'message'        => 'Your account is active.',
                'check_again_in' => 300,
            ]);
    }

    /** @test */
    public function app_learns_why_after_admin_disables_and_revokes(): void
    {
        foreach (['disabled', 'deactivated'] as $status) {
            $user = $this->user();
            $jwt  = $this->tokenFor($user);

            $user->update(['status' => $status]);
            $user->revokeAllTokens();

            // Repeated polls keep giving the same answer
            foreach ([1, 2] as $_) {
                $this->check($jwt)
                    ->assertOk()
                    ->assertJson([
                        'active'        => false,
                        'logout'        => true,
                        'status'        => $status,
                        'code'          => 'account_'.$status,
                    ]);
            }
        }
    }

    /** @test */
    public function inactive_user_with_a_live_token_is_reported_inactive(): void
    {
        $user = $this->user();
        $jwt  = $this->tokenFor($user);
        $user->update(['status' => 'disabled']);

        $this->check($jwt)->assertOk()
            ->assertJson(['active' => false, 'logout'        => true, 'code' => 'account_disabled']);
    }

    /** @test */
    public function re_enabled_user_must_sign_in_again(): void
    {
        $user = $this->user();
        $jwt  = $this->tokenFor($user);
        $user->revokeAllTokens();

        $this->check($jwt)->assertOk()
            ->assertJson(['active' => true, 'logout'        => true, 'code' => 'session_revoked']);
    }

    /** @test */
    public function unverified_email_is_reported(): void
    {
        $this->check($this->tokenFor($this->user(['email_verified_at' => null])))
            ->assertOk()
            ->assertJson(['active' => false, 'code' => 'email_unverified']);
    }

    /** @test */
    public function missing_forged_or_orphaned_tokens_get_401(): void
    {
        $this->getJson('/api/auth/status')->assertStatus(401)->assertJsonPath('code', 'token_invalid');

        $user = $this->user();
        $jwt  = $this->tokenFor($user);
        [$head, $body, $sig] = explode('.', $jwt);
        $this->check("$head.$body.".strrev($sig))->assertStatus(401);

        $user->delete();
        $this->check($jwt)->assertStatus(401);
    }

    /** @test */
    public function expired_token_gets_401(): void
    {
        \Laravel\Passport\Passport::personalAccessTokensExpireIn(now()->subMinute());

        try {
            $jwt = $this->tokenFor($this->user());
        } finally {
            \Laravel\Passport\Passport::personalAccessTokensExpireIn(now()->addYear());
        }

        $this->check($jwt)->assertStatus(401)->assertJsonPath('code', 'token_invalid');
    }

    /** @test */
    public function mac_is_still_enforced(): void
    {
        $jwt = $this->tokenFor($this->user());

        $this->check($jwt, null)->assertStatus(422)->assertJsonPath('code', 'mac_missing');
        $this->check($jwt, '11:22:33:44:55:66')->assertStatus(401)->assertJsonPath('code', 'mac_mismatch');
        $this->check($jwt)->assertOk()->assertJsonPath('code', 'session_revoked');
    }

    /** @test */
    public function polling_has_its_own_rate_limit(): void
    {
        $jwt = $this->tokenFor($this->user());

        for ($i = 0; $i < 30; $i++) {
            $this->check($jwt)->assertOk();
        }

        $this->check($jwt)->assertStatus(429);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$jwt, 'X-Mac-Address' => self::MAC])
            ->assertOk();
    }

    /** @test */
    public function login_is_refused_with_a_code_for_every_inactive_state(): void
    {
        $cases = [
            ['deactivated', now(), 'account_deactivated'],
            ['deactivated', null, 'account_deactivated'],
            ['disabled', now(), 'account_disabled'],
            ['rejected', now(), 'account_rejected'],
            ['pending', now(), 'account_pending'],
            ['approved', null, 'email_unverified'],
        ];

        foreach ($cases as $i => [$status, $verified, $code]) {
            $user = $this->user(['status' => $status, 'email_verified_at' => $verified, 'password' => bcrypt('Secret123')]);

            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$i"])
                ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Secret123', 'mac_address' => self::MAC])
                ->assertStatus(403)
                ->assertJson(['code' => $code, 'status' => $status])
                ->assertJsonMissingPath('access_token');

            // The state is only revealed to someone who knows the password
            $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong', 'mac_address' => self::MAC])
                ->assertStatus(401)->assertJsonMissingPath('code');
        }

        $this->assertSame(0, TokenMacBinding::count());
    }
}

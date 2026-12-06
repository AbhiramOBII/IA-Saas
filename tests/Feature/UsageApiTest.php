<?php

namespace Tests\Feature;

use App\Livewire\Admin\UsageMetrics;
use App\Models\Accelerator;
use App\Models\AcceleratorRun;
use App\Models\TokenMacBinding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

class UsageApiTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = 'AA:BB:CC:DD:EE:FF';

    private User $user;
    private string $jwt;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('passport:client', [
            '--personal' => true, '--name' => 'Test', '--no-interaction' => true,
        ]);

        $this->user = User::factory()->create(['status' => 'approved', 'email_verified_at' => now()]);
        $result     = $this->user->createToken('desktop-app');
        TokenMacBinding::bind($result->token->id, self::MAC);
        $this->jwt  = $result->accessToken;
    }

    private function api(): self
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$this->jwt,
            'X-Mac-Address' => self::MAC,
        ]);
    }

    private function run_(array $overrides = []): array
    {
        return array_replace_recursive([
            'run_id'          => 'RUN-'.uniqid(),
            'accelerator'     => ['key' => 'zorvian-data-mapper', 'name' => 'Zorvian Data Mapper', 'category' => 'Analytics', 'version' => '2.1'],
            'status'          => 'completed',
            'started_at'      => now()->subHour()->toIso8601String(),
            'duration_ms'     => 202000,
            'files_count'     => 1,
            'bytes_processed' => 19293798,
            'input_file_name' => 'sales_Q3_2026.csv',
            'app_version'     => '1.1.0',
        ], $overrides);
    }

    // ── POST /api/usage/runs ──────────────────────────────────────

    /** @test */
    public function push_requires_token_and_mac(): void
    {
        $this->postJson('/api/usage/runs', ['runs' => [$this->run_()]])->assertStatus(401);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->jwt])
            ->postJson('/api/usage/runs', ['runs' => [$this->run_()]])
            ->assertStatus(422)->assertJson(['code' => 'mac_missing']);
    }

    /** @test */
    public function push_stores_runs_and_creates_accelerators(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['run_id' => 'RUN-1']),
            $this->run_(['run_id' => 'RUN-2', 'accelerator' => ['key' => 'lumeta-data-cleaner', 'name' => 'Lumeta Data Cleaner', 'category' => 'Others'], 'bytes_processed' => 1000]),
        ]])
            ->assertStatus(201)
            ->assertJson(['received' => 2, 'created' => 2, 'duplicates' => 0]);

        $this->assertSame(2, Accelerator::count());
        $this->assertDatabaseHas('accelerator_runs', [
            'user_id'             => $this->user->id,
            'client_run_id'       => 'RUN-1',
            'bytes_processed'     => 19293798,
            'accelerator_version' => '2.1',
            'mac_address'         => 'aa:bb:cc:dd:ee:ff',
        ]);
    }

    /** @test */
    public function resending_a_batch_does_not_double_count(): void
    {
        $batch = ['runs' => [$this->run_(['run_id' => 'RUN-1']), $this->run_(['run_id' => 'RUN-2'])]];

        $this->api()->postJson('/api/usage/runs', $batch)->assertStatus(201);
        $this->api()->postJson('/api/usage/runs', $batch)
            ->assertStatus(200)
            ->assertJson(['created' => 0, 'duplicates' => 2]);

        $this->assertSame(2, AcceleratorRun::count());
    }

    /** @test */
    public function run_ids_are_scoped_per_user(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [$this->run_(['run_id' => 'RUN-1'])]]);

        $other  = User::factory()->create(['status' => 'approved', 'email_verified_at' => now()]);
        $result = $other->createToken('desktop-app');
        TokenMacBinding::bind($result->token->id, self::MAC);

        $this->app['auth']->forgetGuards(); // the test app caches the first user

        $this->withHeaders(['Authorization' => 'Bearer '.$result->accessToken, 'X-Mac-Address' => self::MAC])
            ->postJson('/api/usage/runs', ['runs' => [$this->run_(['run_id' => 'RUN-1'])]])
            ->assertStatus(201);

        $this->assertSame(2, AcceleratorRun::count());
    }

    /** @test */
    public function invalid_batch_is_rejected_whole(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['run_id' => 'OK-1']),
            $this->run_(['run_id' => 'BAD', 'bytes_processed' => -5, 'status' => 'running']),
        ]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['runs.1.bytes_processed', 'runs.1.status']);

        $this->assertSame(0, AcceleratorRun::count());
    }

    /** @test */
    public function batch_size_and_future_dates_are_limited(): void
    {
        $runs = [];
        for ($i = 0; $i < 101; $i++) {
            $runs[] = $this->run_(['run_id' => "R-$i"]);
        }
        $this->api()->postJson('/api/usage/runs', ['runs' => $runs])->assertStatus(422);

        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['started_at' => now()->addDay()->toIso8601String()]),
        ]])->assertStatus(422)->assertJsonValidationErrors(['runs.0.started_at']);
    }

    /** @test */
    public function duplicate_run_ids_in_one_batch_are_rejected(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['run_id' => 'SAME']), $this->run_(['run_id' => 'SAME']),
        ]])->assertStatus(422);
    }

    /** @test */
    public function accelerator_key_must_be_a_slug(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['accelerator' => ['key' => 'Bad Key!']]),
        ]])->assertStatus(422)->assertJsonValidationErrors(['runs.0.accelerator.key']);
    }

    /** @test */
    public function disabled_user_cannot_push_usage(): void
    {
        $this->user->update(['status' => 'disabled']);

        $this->api()->postJson('/api/usage/runs', ['runs' => [$this->run_()]])->assertStatus(403);
        $this->assertSame(0, AcceleratorRun::count());
    }

    // ── GET /api/usage/summary + /api/usage/runs ──────────────────

    /** @test */
    public function summary_returns_totals_per_accelerator(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['run_id' => 'A', 'bytes_processed' => 100, 'files_count' => 2]),
            $this->run_(['run_id' => 'B', 'bytes_processed' => 300, 'status' => 'failed']),
            $this->run_(['run_id' => 'C', 'bytes_processed' => 50, 'accelerator' => ['key' => 'lumeta', 'name' => 'Lumeta']]),
            $this->run_(['run_id' => 'OLD', 'bytes_processed' => 999, 'started_at' => now()->subMonths(3)->toIso8601String()]),
        ]]);

        $this->api()->getJson('/api/usage/summary?period=month')
            ->assertOk()
            ->assertJson([
                'period' => 'month',
                'totals' => ['runs' => 3, 'completed' => 2, 'failed' => 1, 'files_processed' => 4, 'bytes_processed' => 450, 'accelerators_used' => 2],
            ])
            ->assertJsonPath('accelerators.0.key', 'zorvian-data-mapper')
            ->assertJsonPath('accelerators.0.runs', 2)
            ->assertJsonPath('accelerators.0.bytes_processed', 400);

        $this->api()->getJson('/api/usage/summary?period=all')
            ->assertJsonPath('totals.runs', 4);
    }

    /** @test */
    public function run_history_is_paginated_and_only_shows_own_runs(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['run_id' => 'A']), $this->run_(['run_id' => 'B', 'status' => 'failed']),
        ]]);

        $other = User::factory()->create();
        AcceleratorRun::create([
            'user_id' => $other->id, 'accelerator_id' => Accelerator::first()->id,
            'client_run_id' => 'X', 'status' => 'completed', 'started_at' => now(), 'bytes_processed' => 1,
        ]);

        $this->api()->getJson('/api/usage/runs?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2);

        $this->api()->getJson('/api/usage/runs?status=failed')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.run_id', 'B');
    }

    // ── Admin Usage Metrics page ──────────────────────────────────

    /** @test */
    public function admin_usage_metrics_page_shows_aggregates(): void
    {
        $this->api()->postJson('/api/usage/runs', ['runs' => [
            $this->run_(['run_id' => 'A', 'bytes_processed' => 1048576]),
        ]]);

        $admin = User::factory()->create(['is_admin' => true, 'status' => 'approved', 'email_verified_at' => now()]);

        $this->actingAs($admin)->get('/admin/usage-metrics')
            ->assertOk()
            ->assertSee('Zorvian Data Mapper')
            ->assertSee('1.0 MB')
            ->assertSee($this->user->name);

        Livewire::actingAs($admin)->test(UsageMetrics::class)
            ->call('filterUser', $this->user->id)
            ->assertSee('sales_Q3_2026.csv')
            ->set('period', '7d')
            ->assertOk();
    }
}

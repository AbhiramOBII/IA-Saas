<?php

namespace Tests\Feature;

use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\UserUsage;
use App\Models\Accelerator;
use App\Models\AcceleratorRun;
use App\Models\User;
use App\Support\UsageStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UsageDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $jane;
    private User $raj;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true, 'status' => 'approved', 'email_verified_at' => now()]);
        $this->jane  = User::factory()->create(['name' => 'Jane Smith', 'status' => 'approved', 'email_verified_at' => now()]);
        $this->raj   = User::factory()->create(['name' => 'Raj Patel', 'status' => 'approved', 'email_verified_at' => now()]);

        $mapper  = Accelerator::create(['key' => 'zorvian-data-mapper', 'name' => 'Zorvian Data Mapper']);
        $cleaner = Accelerator::create(['key' => 'lumeta-data-cleaner', 'name' => 'Lumeta Data Cleaner']);

        $n = 0;
        $run = function (User $u, Accelerator $a, $when, int $bytes, string $status = 'completed') use (&$n) {
            AcceleratorRun::create([
                'user_id' => $u->id, 'accelerator_id' => $a->id, 'client_run_id' => 'R'.(++$n),
                'status' => $status, 'started_at' => $when, 'bytes_processed' => $bytes,
                'files_count' => 1, 'input_file_name' => "file{$n}.csv", 'duration_ms' => 60000,
            ]);
        };

        // Current 30 days: Jane 3 runs, Raj 1 run
        $run($this->jane, $mapper, now()->subDays(1), 1000);
        $run($this->jane, $mapper, now()->subDays(2), 2000, 'failed');
        $run($this->jane, $cleaner, now()->subDays(3), 3000);
        $run($this->raj, $cleaner, now()->subDays(5), 4000);
        // Previous 30 days: 2 runs
        $run($this->jane, $mapper, now()->subDays(40), 500);
        $run($this->raj, $mapper, now()->subDays(45), 500);
        // Long ago
        $run($this->jane, $mapper, now()->subDays(200), 9999);
    }

    /** @test */
    public function stats_totals_and_change_are_correct(): void
    {
        $stats  = UsageStats::lastDays(30);
        $totals = $stats->totals();

        $this->assertSame(4, $totals['runs']);
        $this->assertSame(10000, $totals['bytes']);
        $this->assertSame(2, $totals['users']);
        $this->assertSame(75.0, (float) $totals['success_rate']);
        $this->assertSame(2, $stats->previous()->totals()['runs']);
        $this->assertSame(100, UsageStats::change(4, 2));
        $this->assertNull(UsageStats::change(4, 0));
    }

    /** @test */
    public function daily_series_is_zero_filled_for_every_day(): void
    {
        $daily = UsageStats::lastDays(30)->daily();

        $this->assertCount(30, $daily);
        $this->assertSame(4, $daily->sum('runs'));
        $this->assertSame(1, $daily->sum('failed'));
        $this->assertSame(now()->toDateString(), $daily->last()['date']->toDateString());
    }

    /** @test */
    public function per_user_stats_only_count_that_user(): void
    {
        $totals = UsageStats::lastDays(30, $this->jane->id)->totals();

        $this->assertSame(3, $totals['runs']);
        $this->assertSame(2, $totals['accelerators']);
        $this->assertSame(6000, $totals['bytes']);
        $this->assertSame(5, UsageStats::allTime($this->jane->id)->totals()['runs']);
    }

    /** @test */
    public function admin_dashboard_shows_consolidated_usage(): void
    {
        $this->actingAs($this->admin)->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('Platform usage')
            ->assertSee('4 accelerator runs by 2 users')
            ->assertSee('Zorvian Data Mapper')
            ->assertSee('Lumeta Data Cleaner')
            ->assertSee('Jane Smith')
            ->assertSee('▲ 100%', false);

        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->set('days', 7)->assertSee('4 accelerator runs')
            ->set('days', 90)->assertSee('6 accelerator runs');
    }

    /** @test */
    public function admin_dashboard_handles_no_usage(): void
    {
        AcceleratorRun::query()->delete();

        $this->actingAs($this->admin)->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('No accelerator runs reported');
    }

    /** @test */
    public function user_usage_dashboard_shows_only_that_user(): void
    {
        $this->actingAs($this->admin)->get(route('admin.users.usage', $this->jane->id))
            ->assertOk()
            ->assertSee('Jane Smith')
            ->assertSee('file1.csv')
            ->assertSee('file3.csv')
            ->assertDontSee('file4.csv'); // Raj's run

        Livewire::actingAs($this->admin)->test(UserUsage::class, ['id' => $this->jane->id])
            ->set('status', 'failed')
            ->assertSee('file2.csv')
            ->assertDontSee('file1.csv')
            ->set('status', '')
            ->set('days', 0)
            ->assertSee('file7.csv');
    }

    /** @test */
    public function user_usage_dashboard_requires_admin_and_hides_admins(): void
    {
        $this->actingAs($this->jane)->get(route('admin.users.usage', $this->raj->id))
            ->assertRedirect(route('admin.login'));

        $this->actingAs($this->admin)->get(route('admin.users.usage', $this->admin->id))
            ->assertNotFound();
    }

    /** @test */
    public function users_list_links_to_usage_dashboard(): void
    {
        $this->actingAs($this->admin)->get('/admin/users')
            ->assertOk()
            ->assertSee(route('admin.users.usage', $this->jane->id));
    }
}

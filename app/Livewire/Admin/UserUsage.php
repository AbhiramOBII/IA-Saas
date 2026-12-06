<?php

namespace App\Livewire\Admin;

use App\Models\AcceleratorRun;
use App\Models\User;
use App\Support\UsageStats;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Usage dashboard for one user: /admin/users/{id}/usage */
class UserUsage extends Component
{
    use WithPagination;

    public const PERIODS = [7 => '7 days', 30 => '30 days', 90 => '90 days', 0 => 'All time'];

    public User $user;

    #[Url]
    public int $days = 30;

    #[Url]
    public string $status = '';

    public function mount(int $id): void
    {
        $this->user = User::whereNot('is_admin', true)->findOrFail($id);
    }

    public function updatedDays(): void   { $this->resetPage(); }
    public function updatedStatus(): void { $this->resetPage(); }

    public function render()
    {
        $days  = array_key_exists($this->days, self::PERIODS) ? $this->days : 30;
        $stats = $days ? UsageStats::lastDays($days, $this->user->id) : UsageStats::allTime($this->user->id);

        $totals   = $stats->totals();
        $previous = $stats->previous()?->totals();

        // Chart window: the selected period, or the last 90 days for "All time".
        $chartStats = $days ? $stats : UsageStats::lastDays(90, $this->user->id);

        $runs = $stats->query()
            ->with('accelerator:id,name,category')
            ->when(in_array($this->status, AcceleratorRun::STATUSES, true), fn ($q) => $q->where('status', $this->status))
            ->orderByDesc('started_at')
            ->paginate(15);

        $firstRun = AcceleratorRun::where('user_id', $this->user->id)->min('started_at');

        return view('livewire.admin.user-usage', [
            'periods'      => self::PERIODS,
            'days'         => $days,
            'totals'       => $totals,
            'change'       => $previous ? [
                'runs'  => UsageStats::change($totals['runs'], $previous['runs']),
                'bytes' => UsageStats::change($totals['bytes'], $previous['bytes']),
            ] : ['runs' => null, 'bytes' => null],
            'daily'        => $chartStats->daily(),
            'chartDays'    => $days ?: 90,
            'accelerators' => $stats->byAccelerator(),
            'runs'         => $runs,
            'firstRunAt'   => $firstRun ? \Carbon\CarbonImmutable::parse($firstRun) : null,
            'devices'      => AcceleratorRun::where('user_id', $this->user->id)->whereNotNull('mac_address')->distinct()->count('mac_address'),
        ])->layout('layouts.admin', ['title' => $this->user->name.' · Usage']);
    }
}

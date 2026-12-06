<?php

namespace App\Livewire\Admin;

use App\Models\Accelerator;
use App\Models\AcceleratorRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class UsageMetrics extends Component
{
    use WithPagination;

    public const PERIODS = ['7d' => 'Last 7 days', '30d' => 'Last 30 days', '90d' => 'Last 90 days', 'all' => 'All time'];

    #[Url]
    public string $period = '30d';

    #[Url(as: 'user')]
    public ?int $userId = null;

    #[Url(as: 'accelerator')]
    public ?int $acceleratorId = null;

    public function updated($property): void
    {
        if (in_array($property, ['period', 'userId', 'acceleratorId'], true)) {
            $this->resetPage();
        }
    }

    public function filterUser(?int $id): void
    {
        $this->userId = $id;
        $this->resetPage();
    }

    public function filterAccelerator(?int $id): void
    {
        $this->acceleratorId = $id;
        $this->resetPage();
    }

    /** Runs in the selected period, user and accelerator. */
    private function runs(): Builder
    {
        $from = match ($this->period) {
            '7d'    => now()->subDays(7),
            '90d'   => now()->subDays(90),
            'all'   => null,
            default => now()->subDays(30),
        };

        return AcceleratorRun::query()
            ->when($from, fn ($q) => $q->where('accelerator_runs.started_at', '>=', $from))
            ->when($this->userId, fn ($q) => $q->where('accelerator_runs.user_id', $this->userId))
            ->when($this->acceleratorId, fn ($q) => $q->where('accelerator_runs.accelerator_id', $this->acceleratorId));
    }

    #[Computed]
    public function totals(): object
    {
        return $this->runs()
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw('COALESCE(SUM(files_count), 0) as files')
            ->selectRaw('COALESCE(SUM(bytes_processed), 0) as bytes')
            ->selectRaw('COUNT(DISTINCT user_id) as users')
            ->selectRaw('COUNT(DISTINCT accelerator_id) as accelerators')
            ->first();
    }

    #[Computed]
    public function byAccelerator()
    {
        return $this->runs()
            ->join('accelerators', 'accelerators.id', '=', 'accelerator_runs.accelerator_id')
            ->groupBy('accelerators.id', 'accelerators.name', 'accelerators.category')
            ->select('accelerators.id', 'accelerators.name', 'accelerators.category')
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw("SUM(CASE WHEN accelerator_runs.status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw('COUNT(DISTINCT accelerator_runs.user_id) as users')
            ->selectRaw('COALESCE(SUM(accelerator_runs.bytes_processed), 0) as bytes')
            ->selectRaw('MAX(accelerator_runs.started_at) as last_used_at')
            ->orderByDesc('runs')
            ->get();
    }

    #[Computed]
    public function byUser()
    {
        return $this->runs()
            ->join('users', 'users.id', '=', 'accelerator_runs.user_id')
            ->groupBy('users.id', 'users.name', 'users.email', 'users.organization')
            ->select('users.id', 'users.name', 'users.email', 'users.organization')
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw('COUNT(DISTINCT accelerator_runs.accelerator_id) as accelerators')
            ->selectRaw('COALESCE(SUM(accelerator_runs.bytes_processed), 0) as bytes')
            ->selectRaw('MAX(accelerator_runs.started_at) as last_used_at')
            ->orderByDesc('runs')
            ->limit(25)
            ->get();
    }

    #[Computed]
    public function selectedUser(): ?User
    {
        return $this->userId ? User::find($this->userId) : null;
    }

    #[Computed]
    public function selectedAccelerator(): ?Accelerator
    {
        return $this->acceleratorId ? Accelerator::find($this->acceleratorId) : null;
    }

    public function render()
    {
        return view('livewire.admin.usage-metrics', [
            'recentRuns' => $this->runs()
                ->with(['user:id,name,email', 'accelerator:id,name'])
                ->orderByDesc('started_at')
                ->paginate(15),
            'periods'    => self::PERIODS,
        ])->layout('layouts.admin', ['title' => 'Usage Metrics']);
    }
}

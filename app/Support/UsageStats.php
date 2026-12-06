<?php

namespace App\Support;

use App\Models\AcceleratorRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Aggregates over accelerator_runs, shared by the admin Dashboard,
 * the Usage Metrics page and the per-user usage dashboard.
 *
 * Every method takes a window (from/to) and an optional user, so the same
 * numbers can be shown platform-wide or for one person.
 */
class UsageStats
{
    public function __construct(
        public readonly ?CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly ?int $userId = null,
    ) {}

    /** Window of the last $days days (including today), optionally for one user. */
    public static function lastDays(int $days, ?int $userId = null): self
    {
        $to = CarbonImmutable::now();

        return new self($to->subDays($days - 1)->startOfDay(), $to, $userId);
    }

    public static function allTime(?int $userId = null): self
    {
        return new self(null, CarbonImmutable::now(), $userId);
    }

    /** The window of equal length right before this one (null for all time). */
    public function previous(): ?self
    {
        if (! $this->from) {
            return null;
        }

        $days = (int) $this->from->diffInDays($this->to->endOfDay()) + 1;

        return new self($this->from->subDays($days), $this->from->subSecond(), $this->userId);
    }

    public function query(): Builder
    {
        return AcceleratorRun::query()
            ->when($this->from, fn ($q) => $q->where('accelerator_runs.started_at', '>=', $this->from))
            ->where('accelerator_runs.started_at', '<=', $this->to)
            ->when($this->userId, fn ($q) => $q->where('accelerator_runs.user_id', $this->userId));
    }

    /** runs, completed, failed, files, bytes, users, accelerators, duration_ms, success_rate, last_run_at */
    public function totals(): array
    {
        $row = $this->query()
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) as failed")
            ->selectRaw('COALESCE(SUM(files_count), 0) as files')
            ->selectRaw('COALESCE(SUM(bytes_processed), 0) as bytes')
            ->selectRaw('COALESCE(SUM(duration_ms), 0) as duration_ms')
            ->selectRaw('COUNT(DISTINCT user_id) as users')
            ->selectRaw('COUNT(DISTINCT accelerator_id) as accelerators')
            ->selectRaw('MAX(started_at) as last_run_at')
            ->first();

        $runs = (int) $row->runs;

        return [
            'runs'         => $runs,
            'completed'    => (int) $row->completed,
            'failed'       => (int) $row->failed,
            'files'        => (int) $row->files,
            'bytes'        => (int) $row->bytes,
            'duration_ms'  => (int) $row->duration_ms,
            'users'        => (int) $row->users,
            'accelerators' => (int) $row->accelerators,
            'success_rate' => $runs ? round($row->completed / $runs * 100) : null,
            'last_run_at'  => $row->last_run_at ? CarbonImmutable::parse($row->last_run_at) : null,
        ];
    }

    /**
     * One row per day in the window, zero-filled:
     * [['date' => CarbonImmutable, 'runs' => int, 'bytes' => int, 'failed' => int], ...]
     */
    public function daily(): Collection
    {
        $from = $this->from ?? CarbonImmutable::parse(
            $this->query()->min('started_at') ?? $this->to
        )->startOfDay();

        $rows = $this->query()
            ->selectRaw('DATE(started_at) as day')
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw('COALESCE(SUM(bytes_processed), 0) as bytes')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) as failed")
            ->groupByRaw('DATE(started_at)')
            ->get()
            ->keyBy(fn ($r) => (string) $r->day);

        $days = collect();
        for ($d = $from->startOfDay(); $d->lte($this->to); $d = $d->addDay()) {
            $r = $rows->get($d->toDateString());
            $days->push([
                'date'   => $d,
                'runs'   => (int) ($r->runs ?? 0),
                'bytes'  => (int) ($r->bytes ?? 0),
                'failed' => (int) ($r->failed ?? 0),
            ]);
        }

        return $days;
    }

    /** Per accelerator: id, name, category, runs, completed, users, files, bytes, last_used_at. */
    public function byAccelerator(?int $limit = null): Collection
    {
        return $this->query()
            ->join('accelerators', 'accelerators.id', '=', 'accelerator_runs.accelerator_id')
            ->groupBy('accelerators.id', 'accelerators.name', 'accelerators.category')
            ->select('accelerators.id', 'accelerators.name', 'accelerators.category')
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw("COALESCE(SUM(CASE WHEN accelerator_runs.status = 'completed' THEN 1 ELSE 0 END), 0) as completed")
            ->selectRaw('COUNT(DISTINCT accelerator_runs.user_id) as users')
            ->selectRaw('COALESCE(SUM(accelerator_runs.files_count), 0) as files')
            ->selectRaw('COALESCE(SUM(accelerator_runs.bytes_processed), 0) as bytes')
            ->selectRaw('MAX(accelerator_runs.started_at) as last_used_at')
            ->orderByDesc('runs')
            ->when($limit, fn ($q) => $q->limit($limit))
            ->get();
    }

    /** Per user: id, name, email, organization, runs, accelerators, bytes, last_used_at. */
    public function byUser(?int $limit = null): Collection
    {
        return $this->query()
            ->join('users', 'users.id', '=', 'accelerator_runs.user_id')
            ->groupBy('users.id', 'users.name', 'users.email', 'users.organization')
            ->select('users.id', 'users.name', 'users.email', 'users.organization')
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw('COUNT(DISTINCT accelerator_runs.accelerator_id) as accelerators')
            ->selectRaw('COALESCE(SUM(accelerator_runs.bytes_processed), 0) as bytes')
            ->selectRaw('MAX(accelerator_runs.started_at) as last_used_at')
            ->orderByDesc('runs')
            ->when($limit, fn ($q) => $q->limit($limit))
            ->get();
    }

    /** Percentage change from $before to $now, or null when there is no baseline. */
    public static function change(int|float $now, int|float $before): ?int
    {
        if ($before == 0) {
            return null;
        }

        return (int) round(($now - $before) / $before * 100);
    }
}

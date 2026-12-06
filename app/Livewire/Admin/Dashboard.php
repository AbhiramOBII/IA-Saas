<?php

namespace App\Livewire\Admin;

use App\Models\AcceleratorRun;
use App\Models\User;
use App\Support\UsageStats;
use Laravel\Passport\Token;
use Livewire\Attributes\Url;
use Livewire\Component;

class Dashboard extends Component
{
    public const PERIODS = [7 => '7 days', 30 => '30 days', 90 => '90 days'];

    #[Url]
    public int $days = 30;

    public function render()
    {
        $days = array_key_exists($this->days, self::PERIODS) ? $this->days : 30;

        $stats    = UsageStats::lastDays($days);
        $totals   = $stats->totals();
        $previous = $stats->previous()->totals();

        $base = User::where('is_admin', false);

        return view('livewire.admin.dashboard', [
            'periods'       => self::PERIODS,
            'days'          => $days,
            'totals'        => $totals,
            'change'        => [
                'runs'  => UsageStats::change($totals['runs'], $previous['runs']),
                'bytes' => UsageStats::change($totals['bytes'], $previous['bytes']),
                'users' => UsageStats::change($totals['users'], $previous['users']),
            ],
            'daily'         => $stats->daily(),
            'accelerators'  => $stats->byAccelerator(6),
            'topUsers'      => $stats->byUser(5),
            'recentRuns'    => AcceleratorRun::with(['user:id,name', 'accelerator:id,name'])
                ->latest('started_at')->limit(8)->get(),
            'allTime'       => UsageStats::allTime()->totals(),
            'totalUsers'    => (clone $base)->count(),
            'approvedUsers' => (clone $base)->where('status', 'approved')->count(),
            'pendingUsers'  => (clone $base)->where('status', 'pending')->count(),
            'activeTokens'  => Token::where('revoked', false)->count(),
        ])->layout('layouts.admin', ['title' => 'Dashboard']);
    }
}

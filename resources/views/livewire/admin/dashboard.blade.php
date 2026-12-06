@php
    $fmtBytes = fn ($b) => \App\Models\AcceleratorRun::formatBytes($b);
@endphp
<div>

    {{-- ===== Header + period ===== --}}
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3 mb-6">
        <div>
            <h2 class="text-lg font-semibold text-ia-text">Platform usage</h2>
            <p class="text-sm text-slate-500 mt-0.5">
                @if($totals['runs'])
                    {{ number_format($totals['runs']) }} accelerator runs by {{ number_format($totals['users']) }} {{ Str::plural('user', $totals['users']) }} in the last {{ $days }} days.
                @else
                    No accelerator runs reported in the last {{ $days }} days.
                @endif
            </p>
        </div>
        <div class="flex rounded-lg border border-slate-200 bg-white overflow-hidden text-sm shrink-0">
            @foreach($periods as $val => $label)
                <button wire:click="$set('days', {{ $val }})"
                        class="px-3.5 py-2 transition {{ $days === $val ? 'bg-ia-primary text-white font-medium' : 'text-slate-500 hover:bg-slate-50' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>
    </div>

    {{-- ===== Usage KPIs ===== --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5 mb-6">
        <x-usage.stat label="Accelerator runs" :value="number_format($totals['runs'])" :change="$change['runs']"
                      :sub="'vs previous '.$days.' days'" />
        <x-usage.stat label="Data processed" :value="$fmtBytes($totals['bytes'])" :change="$change['bytes']"
                      :sub="number_format($totals['files']).' files'" />
        <x-usage.stat label="Active users" :value="number_format($totals['users'])" :change="$change['users']"
                      :sub="'of '.number_format($approvedUsers).' approved'" />
        <x-usage.stat label="Success rate" :value="is_null($totals['success_rate']) ? '—' : $totals['success_rate'].'%'"
                      :sub="number_format($totals['failed']).' failed runs'" />
    </div>

    {{-- ===== Daily chart + top accelerators ===== --}}
    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5 mb-6">
        <div class="xl:col-span-2 bg-ia-surface rounded-2xl border border-slate-100 shadow-sm p-6">
            <div class="flex items-center justify-between mb-5">
                <h3 class="text-base font-semibold text-ia-text">Runs per day</h3>
                <a href="{{ route('admin.usage-metrics') }}" wire:navigate class="text-sm text-ia-primary hover:underline">Usage details</a>
            </div>
            <x-usage.daily-chart :days="$daily" />
        </div>

        <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm p-6">
            <h3 class="text-base font-semibold text-ia-text mb-5">Most used accelerators</h3>
            <x-usage.accelerator-bars :rows="$accelerators" />
        </div>
    </div>

    {{-- ===== Top users + recent runs ===== --}}
    <div class="grid grid-cols-1 xl:grid-cols-5 gap-5 mb-8">
        <div class="xl:col-span-2 bg-ia-surface rounded-2xl border border-slate-100 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-slate-100"><h3 class="text-base font-semibold text-ia-text">Top users</h3></div>
            <ul class="divide-y divide-slate-100">
                @forelse($topUsers as $u)
                    <li>
                        <a href="{{ route('admin.users.usage', $u->id) }}" wire:navigate class="flex items-center gap-3 px-6 py-3 hover:bg-slate-50/70">
                            <span class="w-9 h-9 rounded-full bg-ia-primary/10 text-ia-primary font-semibold flex items-center justify-center shrink-0">{{ strtoupper(substr($u->name, 0, 1)) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-ia-text truncate">{{ $u->name }}</span>
                                <span class="block text-xs text-slate-400 truncate">{{ $u->organization ?: $u->email }}</span>
                            </span>
                            <span class="text-right shrink-0">
                                <span class="block text-sm font-semibold tabular-nums">{{ number_format($u->runs) }} runs</span>
                                <span class="block text-xs text-slate-400 tabular-nums">{{ $fmtBytes($u->bytes) }}</span>
                            </span>
                        </a>
                    </li>
                @empty
                    <li class="px-6 py-10 text-center text-sm text-slate-400">No active users in this period.</li>
                @endforelse
            </ul>
        </div>

        <div class="xl:col-span-3 bg-ia-surface rounded-2xl border border-slate-100 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-slate-100"><h3 class="text-base font-semibold text-ia-text">Latest runs</h3></div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <tbody class="divide-y divide-slate-100">
                        @forelse($recentRuns as $run)
                            <tr>
                                <td class="px-6 py-3">
                                    <span class="block font-medium text-ia-text">{{ $run->accelerator?->name }}</span>
                                    <a href="{{ route('admin.users.usage', $run->user_id) }}" wire:navigate class="text-xs text-slate-400 hover:text-ia-primary">{{ $run->user?->name }}</a>
                                </td>
                                <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap">{{ $fmtBytes($run->bytes_processed) }}</td>
                                <td class="px-3 py-3">
                                    <span class="inline-block px-2 py-0.5 rounded-full text-xs font-semibold capitalize
                                        {{ $run->status === 'completed' ? 'bg-ia-success/10 text-ia-success' : ($run->status === 'failed' ? 'bg-ia-error/10 text-ia-error' : 'bg-slate-100 text-slate-500') }}">{{ $run->status }}</span>
                                </td>
                                <td class="px-6 py-3 text-right text-xs text-slate-400 whitespace-nowrap">{{ $run->started_at->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td class="px-6 py-10 text-center text-sm text-slate-400">
                                No runs yet. They appear here once the desktop app sends them to <code>POST /api/usage/runs</code>.
                            </td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- ===== Accounts ===== --}}
    <h3 class="text-sm font-semibold text-slate-500 mb-3">Accounts and all-time totals</h3>
    <div class="grid grid-cols-2 xl:grid-cols-5 gap-4">
        @foreach([
            ['Registered users', number_format($totalUsers), route('admin.users')],
            ['Awaiting approval', number_format($pendingUsers), route('admin.users', ['filter' => 'pending'])],
            ['Active desktop sessions', number_format($activeTokens), null],
            ['Runs, all time', number_format($allTime['runs']), route('admin.usage-metrics', ['period' => 'all'])],
            ['Data, all time', $fmtBytes($allTime['bytes']), route('admin.usage-metrics', ['period' => 'all'])],
        ] as [$label, $value, $href])
            <div class="bg-ia-surface rounded-xl border border-slate-100 px-4 py-3">
                <p class="text-xs text-slate-500">{{ $label }}</p>
                @if($href)
                    <a href="{{ $href }}" wire:navigate class="text-xl font-bold text-ia-text hover:text-ia-primary">{{ $value }}</a>
                @else
                    <p class="text-xl font-bold text-ia-text">{{ $value }}</p>
                @endif
            </div>
        @endforeach
    </div>
</div>

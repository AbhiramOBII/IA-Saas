@php
    $fmtBytes = fn ($b) => \App\Models\AcceleratorRun::formatBytes($b);
    $fmtDuration = function ($ms) {
        if (! $ms) return '—';
        $s = intdiv($ms, 1000);
        return $s >= 3600 ? sprintf('%dh %02dm', intdiv($s, 3600), intdiv($s % 3600, 60)) : sprintf('%dm %02ds', intdiv($s, 60), $s % 60);
    };
    $badge = match($user->status) {
        'approved'    => 'bg-ia-success/10 text-ia-success',
        'disabled'    => 'bg-ia-warning/10 text-ia-warning',
        'deactivated', 'rejected' => 'bg-ia-error/10 text-ia-error',
        default       => 'bg-slate-100 text-slate-500',
    };
    $periodText = $days ? 'in the last '.$days.' days' : 'all time';
@endphp
<div>

    {{-- Breadcrumb --}}
    <div class="flex items-center gap-2 text-sm text-slate-400 mb-5">
        <a href="{{ route('admin.users') }}" wire:navigate class="hover:text-ia-primary transition">Users</a>
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5"/></svg>
        <span class="text-ia-text font-medium">{{ $user->name }}</span>
    </div>

    {{-- Identity + period --}}
    <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm p-5 mb-6 flex flex-col lg:flex-row lg:items-center gap-4">
        <div class="flex items-center gap-4 min-w-0 flex-1">
            <div class="w-12 h-12 rounded-full bg-ia-primary/10 flex items-center justify-center text-ia-primary font-bold text-lg shrink-0">
                {{ strtoupper(substr($user->name, 0, 1)) }}
            </div>
            <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                    <p class="font-semibold text-ia-text">{{ $user->name }}</p>
                    <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold capitalize {{ $badge }}">{{ $user->status }}</span>
                </div>
                <p class="text-sm text-slate-400 truncate">
                    {{ $user->email }}@if($user->organization) · {{ $user->organization }}@endif @if($user->designation) · {{ $user->designation }}@endif
                </p>
                <p class="text-xs text-slate-400 mt-0.5">
                    Registered {{ $user->created_at->format('d M Y') }}
                    @if($firstRunAt) · first run {{ $firstRunAt->format('d M Y') }}@endif
                    · {{ $devices }} {{ Str::plural('device', $devices) }}
                </p>
            </div>
        </div>
        <div class="flex items-center gap-3 flex-wrap">
            @if($user->linkedin_url)
                <a href="{{ $user->linkedin_url }}" target="_blank" rel="noopener noreferrer" class="text-sm text-ia-primary hover:underline">LinkedIn</a>
            @endif
            <a href="{{ route('admin.users.edit', $user->id) }}" wire:navigate class="text-sm text-ia-primary hover:underline">Edit profile</a>
            <div class="flex rounded-lg border border-slate-200 bg-white overflow-hidden text-sm">
                @foreach($periods as $val => $label)
                    <button wire:click="$set('days', {{ $val }})"
                            class="px-3 py-2 transition {{ $days === $val ? 'bg-ia-primary text-white font-medium' : 'text-slate-500 hover:bg-slate-50' }}">{{ $label }}</button>
                @endforeach
            </div>
        </div>
    </div>

    {{-- KPIs --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5 mb-6">
        <x-usage.stat label="Runs" :value="number_format($totals['runs'])" :change="$change['runs']" :sub="$periodText" />
        <x-usage.stat label="Data processed" :value="$fmtBytes($totals['bytes'])" :change="$change['bytes']"
                      :sub="number_format($totals['files']).' files'" />
        <x-usage.stat label="Accelerators used" :value="number_format($totals['accelerators'])"
                      :sub="$totals['duration_ms'] ? $fmtDuration($totals['duration_ms']).' total run time' : 'No run time reported'" />
        <x-usage.stat label="Success rate" :value="is_null($totals['success_rate']) ? '—' : $totals['success_rate'].'%'"
                      :sub="$totals['last_run_at'] ? 'Last run '.$totals['last_run_at']->diffForHumans() : 'No runs yet'" />
    </div>

    {{-- Chart + accelerators --}}
    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5 mb-6">
        <div class="xl:col-span-2 bg-ia-surface rounded-2xl border border-slate-100 shadow-sm p-6">
            <h3 class="text-base font-semibold text-ia-text mb-5">Runs per day <span class="text-sm font-normal text-slate-400">· last {{ $chartDays }} days</span></h3>
            <x-usage.daily-chart :days="$daily" />
        </div>
        <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm p-6">
            <h3 class="text-base font-semibold text-ia-text mb-5">Accelerators</h3>
            <x-usage.accelerator-bars :rows="$accelerators" :user-id="$user->id" />
        </div>
    </div>

    {{-- Run history --}}
    <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between gap-3 flex-wrap">
            <h3 class="text-base font-semibold text-ia-text">Run history</h3>
            <select wire:model.live="status" id="run-status"
                    class="text-sm rounded-lg border border-slate-200 bg-white px-3 py-2 focus:outline-none focus:ring-2 focus:ring-ia-primary/30">
                <option value="">All statuses</option>
                <option value="completed">Completed</option>
                <option value="failed">Failed</option>
                <option value="cancelled">Cancelled</option>
            </select>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs text-slate-500 uppercase tracking-wide">
                    <tr>
                        <th class="px-6 py-2.5 text-left font-medium">Run at</th>
                        <th class="px-3 py-2.5 text-left font-medium">Accelerator</th>
                        <th class="px-3 py-2.5 text-left font-medium">Input file</th>
                        <th class="px-3 py-2.5 text-right font-medium">Size</th>
                        <th class="px-3 py-2.5 text-right font-medium">Duration</th>
                        <th class="px-6 py-2.5 text-left font-medium">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($runs as $run)
                        <tr wire:key="run-{{ $run->id }}">
                            <td class="px-6 py-3 text-xs text-slate-500 whitespace-nowrap">{{ $run->started_at->format('d M Y, H:i') }}</td>
                            <td class="px-3 py-3">
                                <span class="font-medium text-ia-text">{{ $run->accelerator?->name }}</span>
                                @if($run->accelerator_version)<span class="text-xs text-slate-400"> v{{ $run->accelerator_version }}</span>@endif
                            </td>
                            <td class="px-3 py-3 text-xs text-slate-500 max-w-[16rem] truncate">
                                {{ $run->input_file_name ?? '—' }}@if($run->files_count > 1) <span class="text-slate-400">+{{ $run->files_count - 1 }} more</span>@endif
                            </td>
                            <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap">{{ $fmtBytes($run->bytes_processed) }}</td>
                            <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap">{{ $fmtDuration($run->duration_ms) }}</td>
                            <td class="px-6 py-3">
                                <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold capitalize
                                    {{ $run->status === 'completed' ? 'bg-ia-success/10 text-ia-success' : ($run->status === 'failed' ? 'bg-ia-error/10 text-ia-error' : 'bg-slate-100 text-slate-500') }}">{{ $run->status }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-12 text-center text-slate-400">{{ $user->name }} has no runs {{ $periodText }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($runs->hasPages())
            <div class="px-6 py-3 border-t border-slate-100">{{ $runs->links() }}</div>
        @endif
    </div>
</div>

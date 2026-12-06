@php
    $fmtBytes = fn ($b) => \App\Models\AcceleratorRun::formatBytes($b);
    $fmtDate  = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d M Y, H:i') : '—';
    $t = $this->totals;
@endphp
<div>

    {{-- ── Header + filters ─────────────────────────────────────── --}}
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-6">
        <div>
            <h2 class="text-lg font-semibold text-ia-text">Usage Metrics</h2>
            <p class="text-sm text-slate-500 mt-0.5">Accelerator runs reported by the desktop app</p>
        </div>

        <div class="flex rounded-lg border border-slate-200 bg-white overflow-hidden text-sm shrink-0">
            @foreach($periods as $val => $label)
                <button wire:click="$set('period', '{{ $val }}')"
                        class="px-3.5 py-2 transition {{ $period === $val ? 'bg-ia-primary text-white font-medium' : 'text-slate-500 hover:bg-slate-50' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>
    </div>

    {{-- Active drill-down filters --}}
    @if($this->selectedUser || $this->selectedAccelerator)
        <div class="flex flex-wrap items-center gap-2 mb-5 text-sm">
            <span class="text-slate-500">Showing only:</span>
            @if($this->selectedUser)
                <button wire:click="filterUser(null)"
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-ia-primary/10 text-ia-primary font-medium">
                    {{ $this->selectedUser->name }} <span aria-hidden="true">×</span>
                </button>
            @endif
            @if($this->selectedAccelerator)
                <button wire:click="filterAccelerator(null)"
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-ia-accent/10 text-ia-accent font-medium">
                    {{ $this->selectedAccelerator->name }} <span aria-hidden="true">×</span>
                </button>
            @endif
        </div>
    @endif

    {{-- ── Stat tiles ───────────────────────────────────────────── --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5 mb-8">
        @foreach([
            ['Total Runs',        number_format($t->runs),                      $t->runs ? round($t->completed / $t->runs * 100).'% completed' : 'No runs yet'],
            ['Data Processed',    $fmtBytes($t->bytes),                         number_format($t->files).' files'],
            ['Active Users',      number_format($t->users),                     'Users with at least one run'],
            ['Accelerators Used', number_format($t->accelerators),              'Distinct accelerators run'],
        ] as [$label, $value, $sub])
            <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm p-5">
                <p class="text-sm text-slate-500 font-medium">{{ $label }}</p>
                <p class="text-3xl font-bold text-ia-text mt-0.5">{{ $value }}</p>
                <p class="text-xs text-slate-400 mt-1">{{ $sub }}</p>
            </div>
        @endforeach
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-8">

        {{-- ── By accelerator ──────────────────────────────────── --}}
        <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100">
                <h3 class="text-sm font-semibold text-ia-text">By accelerator</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-xs text-slate-500 uppercase tracking-wide">
                        <tr>
                            <th class="px-5 py-2.5 text-left font-medium">Accelerator</th>
                            <th class="px-3 py-2.5 text-right font-medium">Runs</th>
                            <th class="px-3 py-2.5 text-right font-medium">Users</th>
                            <th class="px-3 py-2.5 text-right font-medium">Data</th>
                            <th class="px-5 py-2.5 text-right font-medium">Success</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($this->byAccelerator as $row)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-5 py-3">
                                    <button wire:click="filterAccelerator({{ $row->id }})" class="text-left hover:text-ia-primary">
                                        <span class="font-medium text-ia-text">{{ $row->name }}</span>
                                        @if($row->category)
                                            <span class="block text-xs text-slate-400">{{ $row->category }}</span>
                                        @endif
                                    </button>
                                </td>
                                <td class="px-3 py-3 text-right tabular-nums">{{ number_format($row->runs) }}</td>
                                <td class="px-3 py-3 text-right tabular-nums">{{ number_format($row->users) }}</td>
                                <td class="px-3 py-3 text-right tabular-nums">{{ $fmtBytes($row->bytes) }}</td>
                                <td class="px-5 py-3 text-right tabular-nums">{{ $row->runs ? round($row->completed / $row->runs * 100) : 0 }}%</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-10 text-center text-slate-400">No runs in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- ── By user ─────────────────────────────────────────── --}}
        <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100">
                <h3 class="text-sm font-semibold text-ia-text">Top users</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-xs text-slate-500 uppercase tracking-wide">
                        <tr>
                            <th class="px-5 py-2.5 text-left font-medium">User</th>
                            <th class="px-3 py-2.5 text-right font-medium">Runs</th>
                            <th class="px-3 py-2.5 text-right font-medium">Accel.</th>
                            <th class="px-3 py-2.5 text-right font-medium">Data</th>
                            <th class="px-5 py-2.5 text-right font-medium">Last run</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($this->byUser as $row)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-5 py-3">
                                    <button wire:click="filterUser({{ $row->id }})" class="text-left hover:text-ia-primary">
                                        <span class="font-medium text-ia-text">{{ $row->name }}</span>
                                        <span class="block text-xs text-slate-400">{{ $row->organization ?: $row->email }}</span>
                                    </button>
                                </td>
                                <td class="px-3 py-3 text-right tabular-nums">{{ number_format($row->runs) }}</td>
                                <td class="px-3 py-3 text-right tabular-nums">
                                    {{ number_format($row->accelerators) }}
                                    <a href="{{ route('admin.users.usage', $row->id) }}" wire:navigate class="block text-xs text-ia-primary hover:underline">Dashboard</a>
                                </td>
                                <td class="px-3 py-3 text-right tabular-nums">{{ $fmtBytes($row->bytes) }}</td>
                                <td class="px-5 py-3 text-right text-xs text-slate-400 whitespace-nowrap">{{ $fmtDate($row->last_used_at) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-10 text-center text-slate-400">No runs in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- ── Recent runs ─────────────────────────────────────────── --}}
    <div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-100">
            <h3 class="text-sm font-semibold text-ia-text">Recent runs</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs text-slate-500 uppercase tracking-wide">
                    <tr>
                        <th class="px-5 py-2.5 text-left font-medium">Run at</th>
                        <th class="px-3 py-2.5 text-left font-medium">User</th>
                        <th class="px-3 py-2.5 text-left font-medium">Accelerator</th>
                        <th class="px-3 py-2.5 text-left font-medium">Input file</th>
                        <th class="px-3 py-2.5 text-right font-medium">Files</th>
                        <th class="px-3 py-2.5 text-right font-medium">Size</th>
                        <th class="px-5 py-2.5 text-left font-medium">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($recentRuns as $run)
                        <tr wire:key="run-{{ $run->id }}" class="hover:bg-slate-50/60">
                            <td class="px-5 py-3 text-xs text-slate-500 whitespace-nowrap">{{ $run->started_at->format('d M Y, H:i') }}</td>
                            <td class="px-3 py-3">{{ $run->user?->name }}</td>
                            <td class="px-3 py-3">{{ $run->accelerator?->name }}</td>
                            <td class="px-3 py-3 text-xs text-slate-500 max-w-[16rem] truncate">{{ $run->input_file_name ?? '—' }}</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ $run->files_count }}</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ $fmtBytes($run->bytes_processed) }}</td>
                            <td class="px-5 py-3">
                                @php
                                    $badge = match($run->status) {
                                        'completed' => 'bg-ia-success/10 text-ia-success',
                                        'failed'    => 'bg-ia-error/10 text-ia-error',
                                        default     => 'bg-slate-100 text-slate-500',
                                    };
                                @endphp
                                <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold capitalize {{ $badge }}">{{ $run->status }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-5 py-12 text-center text-slate-400">
                            No usage has been reported yet. Runs appear here once the desktop app sends them to <code>POST /api/usage/runs</code>.
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($recentRuns->hasPages())
            <div class="px-5 py-3 border-t border-slate-100">{{ $recentRuns->links() }}</div>
        @endif
    </div>
</div>

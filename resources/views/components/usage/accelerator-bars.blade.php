@props(['rows', 'userId' => null])
{{-- Horizontal bars of runs per accelerator, with data processed and success rate. --}}
@php $max = max(1, $rows->max('runs')); @endphp
@if($rows->isEmpty())
    <p class="text-sm text-slate-400 py-8 text-center">No runs in this period.</p>
@else
    <ul class="space-y-3.5">
        @foreach($rows as $row)
            <li>
                <div class="flex items-baseline justify-between gap-3 text-sm mb-1">
                    <a href="{{ route('admin.usage-metrics', array_filter(['accelerator' => $row->id, 'user' => $userId])) }}" wire:navigate
                       class="font-medium text-ia-text hover:text-ia-primary truncate">{{ $row->name }}</a>
                    <span class="text-slate-500 tabular-nums whitespace-nowrap">{{ number_format($row->runs) }} runs</span>
                </div>
                <div class="h-2.5 rounded-full bg-slate-100 overflow-hidden">
                    <div class="h-full rounded-full bg-ia-accent" style="width: {{ round($row->runs / $max * 100, 1) }}%"></div>
                </div>
                <div class="flex justify-between text-xs text-slate-400 mt-1">
                    <span>{{ \App\Models\AcceleratorRun::formatBytes($row->bytes) }} · {{ number_format($row->files) }} files</span>
                    <span>{{ $row->runs ? round($row->completed / $row->runs * 100) : 0 }}% succeeded</span>
                </div>
            </li>
        @endforeach
    </ul>
@endif

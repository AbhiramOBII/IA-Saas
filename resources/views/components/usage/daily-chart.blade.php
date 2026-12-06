@props(['days', 'metric' => 'runs'])
{{-- Daily column chart drawn with HTML so it needs no JS library.
     $days: collection of ['date' => Carbon, 'runs' => int, 'bytes' => int, 'failed' => int] --}}
@php
    $max   = max(1, $days->max($metric));
    $count = $days->count();
    $every = $count > 45 ? 14 : ($count > 20 ? 7 : ($count > 10 ? 2 : 1));
    $fmt   = fn ($v) => $metric === 'bytes' ? \App\Models\AcceleratorRun::formatBytes($v) : number_format($v);
@endphp
<div>
    <div class="flex items-stretch gap-2">
        <div class="flex flex-col justify-between text-[11px] text-slate-400 text-right tabular-nums w-14 shrink-0 h-48 py-0.5">
            <span>{{ $fmt($max) }}</span>
            <span>{{ $fmt($metric === 'bytes' ? $max / 2 : (int) ceil($max / 2)) }}</span>
            <span>0</span>
        </div>
        <div class="relative flex-1 h-48 border-l border-b border-slate-200">
            <div class="absolute inset-x-0 top-1/2 border-t border-dashed border-slate-100"></div>
            <div class="absolute inset-0 flex items-end gap-px sm:gap-0.5 px-0.5">
                @foreach($days as $d)
                    @php
                        $v = $d[$metric];
                        $h = $v > 0 ? max(2, round($v / $max * 100, 1)) : 0;
                        $failedShare = ($metric === 'runs' && $d['runs'] > 0) ? round($d['failed'] / $d['runs'] * 100, 1) : 0;
                    @endphp
                    <div class="group relative flex-1 h-full flex items-end" title="{{ $d['date']->format('D d M') }}: {{ $fmt($v) }}{{ $metric === 'runs' && $d['failed'] ? ' ('.$d['failed'].' failed)' : '' }}">
                        <div class="w-full rounded-t-sm bg-ia-primary/85 group-hover:bg-ia-primary flex flex-col justify-start overflow-hidden" style="height: {{ $h }}%">
                            @if($failedShare > 0)
                                <div class="w-full bg-ia-error/80" style="height: {{ $failedShare }}%"></div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
    <div class="flex gap-2 mt-1.5">
        <div class="w-14 shrink-0"></div>
        <div class="flex-1 flex px-0.5">
            @foreach($days as $i => $d)
                <div class="flex-1 text-[11px] text-slate-400 whitespace-nowrap overflow-visible">
                    @if(($count - 1 - $i) % $every === 0){{ $d['date']->format('d M') }}@endif
                </div>
            @endforeach
        </div>
    </div>
    @if($metric === 'runs')
        <div class="flex gap-4 mt-3 text-xs text-slate-500">
            <span class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-ia-primary/85"></span>Runs</span>
            <span class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-ia-error/80"></span>Failed</span>
        </div>
    @endif
</div>

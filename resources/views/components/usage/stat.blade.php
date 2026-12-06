@props(['label', 'value', 'sub' => null, 'change' => null, 'invert' => false])
{{-- A usage KPI tile. $change is a % vs the previous period (null hides it). --}}
<div class="bg-ia-surface rounded-2xl border border-slate-100 shadow-sm p-5">
    <p class="text-sm text-slate-500 font-medium">{{ $label }}</p>
    <div class="flex items-baseline gap-2 mt-0.5 flex-wrap">
        <p class="text-3xl font-bold text-ia-text whitespace-nowrap">{{ $value }}</p>
        @if(! is_null($change))
            @php $good = $invert ? $change <= 0 : $change >= 0; @endphp
            <span class="text-xs font-semibold whitespace-nowrap {{ $good ? 'text-ia-success' : 'text-ia-error' }}">
                {{ $change >= 0 ? '▲' : '▼' }} {{ abs($change) }}%
            </span>
        @endif
    </div>
    @if($sub)
        <p class="text-xs text-slate-400 mt-1">{{ $sub }}</p>
    @endif
</div>

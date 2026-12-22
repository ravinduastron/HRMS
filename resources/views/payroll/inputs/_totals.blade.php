{{-- Component total cards, shared by every pay-inputs screen.
     $totals: [key => ['sum' => decimal string, 'count' => int]]; $labels: [key => label]; $m: money formatter. --}}
@if (! empty($totals))
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 {{ $class ?? '' }}">
        @foreach ($totals as $key => $t)
            <x-stat-card :label="$labels[$key] ?? 'Component'" :value="$m($t['sum'])" :delta="$t['count'].' '.\Illuminate\Support\Str::plural('employee', $t['count'])" />
        @endforeach
    </div>
@endif

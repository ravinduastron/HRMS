@extends('layouts.app')
@section('title', 'Variance · '.$run->label())

@section('content')
@php
    $m = fn ($v) => \App\Payroll\Statutory\Format::money((string) $v);
    $var = $sum['variance'] ?? null;
    $amt = fn ($v) => $v === null ? '—' : $m($v);
    $signed = fn ($v) => $v === null ? '—' : ((float) $v > 0 ? '+' : '').$m($v);
    $percent = fn (array $row) => $row['pct'] !== null ? ((float) $row['pct'] > 0 ? '+' : '').$row['pct'].'%'
        : ($row['previous'] !== null && (float) $row['previous'] == 0 && (float) $row['now'] != 0 ? 'New' : '—');
    $field = 'block rounded-md border border-slate-300 bg-white py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600';
@endphp
<x-page-header :title="'Variance: '.$run->label()" :description="'Net pay of each employee against their previous run ('.$run->scheme->name.' · '.$run->period->label().')'">
    <x-slot:actions>
        <x-button :href="route('pay-runs.show', $run)" variant="secondary">Back to the run</x-button>
        <x-button :href="route('pay-runs.register', $run)" variant="secondary">Register</x-button>
    </x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @if (! $run->calculated_at || ! $var)
        <x-alert type="info">Calculate the run to see the variance.</x-alert>
    @else
        @if ($run->status === 'draft')<x-alert type="warning">The run changed after the last calculation, so this is out of date. Recalculate it.</x-alert>@endif
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-stat-card label="Compared" :value="number_format($var['compared'])" :delta="'With a previous run in the last '.config('payruns.variance_lookback_days').' days'" />
            <x-stat-card label="Flagged" :value="number_format($var['flagged'])" :trend="$var['flagged'] ? 'down' : 'up'" :delta="'More than '.$var['threshold'].'% and at least '.$m($var['min_amount'])" />
            <x-stat-card label="New (no previous run)" :value="number_format($var['new'])" />
            <x-stat-card label="Net pay, compared employees" :value="$m($var['this_net'])" :delta="'Previous: '.$m($var['previous_net'])" trend="down" />
        </div>

        <x-card :padding="false">
            <form method="GET" class="flex flex-wrap items-center gap-3 border-b border-slate-200 p-4">
                <input type="search" name="q" value="{{ $q }}" placeholder="Name or employee no" class="{{ $field }} w-64">
                <select name="show" class="{{ $field }}">
                    <option value="">All employees</option>
                    <option value="flagged" @selected($filter === 'flagged')>Flagged only</option>
                    <option value="new" @selected($filter === 'new')>New only</option>
                </select>
                <x-button type="submit" variant="secondary">Filter</x-button>
            </form>
            <div x-data="{ open: {} }">
            <x-table>
                <x-slot:head>
                    <tr><th class="px-5 py-3 font-medium">Employee</th><th class="px-5 py-3 font-medium">Previous run</th><th class="px-5 py-3 text-right font-medium">Previous net</th>
                        <th class="px-5 py-3 text-right font-medium">Net now</th><th class="px-5 py-3 text-right font-medium">Change</th><th class="px-5 py-3 text-right font-medium">%</th><th class="px-5 py-3"></th></tr>
                </x-slot:head>
                @forelse ($entries as $e)
                    @php $v = $e['v']; @endphp
                    @php $id = $e['row_id']; @endphp
                    <tr @class(['cursor-pointer hover:bg-slate-50', 'bg-amber-50/60' => $e['kind'] === 'flagged'])
                        @click="if (! $event.target.closest('a, button')) open[{{ $id }}] = ! open[{{ $id }}]">
                        <td class="px-5 py-3">
                            <div class="flex items-start gap-2">
                                <button type="button" @click="open[{{ $id }}] = ! open[{{ $id }}]" :aria-expanded="!! open[{{ $id }}]" aria-controls="breakdown-{{ $id }}"
                                    aria-label="Show the component breakdown of {{ $e['name'] }}" class="mt-0.5 rounded text-slate-400 hover:text-slate-700 focus-visible:outline-2 focus-visible:outline-brand-600">
                                    <x-icon name="chevron-down" class="size-4 -rotate-90 transition-transform" ::class="open[{{ $id }}] && '!rotate-0'" />
                                </button>
                                <div><a href="{{ route('pay-runs.employee', [$run, $id]) }}" class="font-medium text-slate-900 hover:underline">{{ $e['name'] }}</a>
                                    <p class="text-xs text-slate-500">{{ $e['no'] }}@if ($e['dept']) · {{ $e['dept'] }}@endif</p></div>
                            </div>
                        </td>
                        <td class="px-5 py-3 text-sm text-slate-600">
                            @if ($v)<a href="{{ route('pay-runs.show', $v['run_id']) }}" class="hover:underline">{{ $v['run'] }}</a><span class="block text-xs text-slate-500">{{ $v['period'] }} · {{ ucfirst($v['status']) }}</span>
                            @else<x-badge>New</x-badge>@endif
                        </td>
                        <td class="px-5 py-3 text-right font-mono">{{ $v ? $m($v['net']) : '—' }}</td>
                        <td class="px-5 py-3 text-right font-mono font-medium">{{ $m($e['net']) }}</td>
                        <td class="px-5 py-3 text-right font-mono">{{ $v ? $m($v['delta']) : '—' }}</td>
                        <td class="px-5 py-3 text-right font-mono">{{ $v && $v['pct'] !== null ? ($v['pct'][0] === '-' ? '' : '+').$v['pct'].'%' : '—' }}</td>
                        <td class="px-5 py-3">@if ($e['kind'] === 'flagged')<x-badge color="amber">Flagged</x-badge>@endif</td>
                    </tr>
                    @php $b = $breakdowns[$id]; @endphp
                    <tr x-show="open[{{ $id }}]" x-cloak id="breakdown-{{ $id }}">
                        <td colspan="7" class="bg-slate-50 px-5 py-4">
                            @if ($b['missing'])<p class="mb-2 text-xs text-amber-700">The previous run has no component details for this employee, so only the current amounts are shown.</p>@endif
                            @if ($b['recalculated'])<p class="mb-2 text-xs text-amber-700">The previous run was calculated again after this one. Recalculate this run to bring the totals up to date.</p>@endif
                            <div class="overflow-x-auto rounded-md border border-slate-200 bg-white">
                                <table class="min-w-full text-left text-sm">
                                    <thead class="border-b border-slate-200 text-xs text-slate-500">
                                        <tr><th class="px-4 py-2 font-medium">Component</th><th class="px-4 py-2 text-right font-medium">Previous</th><th class="px-4 py-2 text-right font-medium">Now</th>
                                            <th class="px-4 py-2 text-right font-medium">Change</th><th class="px-4 py-2 text-right font-medium">%</th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($b['sections'] as $section)
                                            <tr><th colspan="5" class="px-4 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $section['title'] }}</th></tr>
                                            @foreach (array_merge($section['rows'], $section['total'] ? [$section['total'] + ['is_total' => true]] : []) as $row)
                                                <tr @class(['border-t border-slate-100 font-medium text-slate-900' => ! empty($row['is_total'])])>
                                                    <td class="px-4 py-1.5">@if ($row['code'] !== '')<span class="mr-2 font-mono text-xs font-medium">{{ $row['code'] }}</span>@endif{{ $row['name'] }}</td>
                                                    <td class="px-4 py-1.5 text-right font-mono">{{ $amt($row['previous']) }}</td>
                                                    <td class="px-4 py-1.5 text-right font-mono">{{ $amt($row['now']) }}</td>
                                                    <td @class(['px-4 py-1.5 text-right font-mono', 'text-slate-400' => (float) $row['delta'] == 0])>{{ $signed($row['delta']) }}</td>
                                                    <td @class(['px-4 py-1.5 text-right font-mono', 'text-slate-400' => (float) $row['delta'] == 0])>{{ $percent($row) }}</td>
                                                </tr>
                                            @endforeach
                                        @endforeach
                                        <tr class="border-t border-slate-200 bg-slate-50 font-semibold text-slate-900">
                                            <td class="px-4 py-2">{{ $b['net']['name'] }}</td>
                                            <td class="px-4 py-2 text-right font-mono">{{ $amt($b['net']['previous']) }}</td>
                                            <td class="px-4 py-2 text-right font-mono">{{ $amt($b['net']['now']) }}</td>
                                            <td class="px-4 py-2 text-right font-mono">{{ $signed($b['net']['delta']) }}</td>
                                            <td class="px-4 py-2 text-right font-mono">{{ $percent($b['net']) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-5 py-10 text-center text-slate-500">No employee matches.</td></tr>
                @endforelse
            </x-table>
            </div>
            @if ($entries->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $entries->links() }}</div>@endif
        </x-card>
        <p class="text-xs text-slate-500">The previous run is the same employee's latest earlier run that is calculated, reviewed, approved or locked and whose period ended before this one began. A flagged change also appears as a warning on the employee. Employees with errors are not compared @if ($excluded > 0) ({{ $excluded }} now) @endif.</p>
    @endif
</div>
@endsection

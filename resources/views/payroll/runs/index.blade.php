@extends('layouts.app')
@section('title', 'Pay runs')

@section('content')
@php
    $field = 'block rounded-md border border-slate-300 py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600';
    $color = ['draft' => 'slate', 'calculated' => 'amber', 'reviewed' => 'amber', 'approved' => 'brand', 'locked' => 'green', 'cancelled' => 'red'];
@endphp
<x-page-header title="Pay runs" description="A pay run is a scheme, a pay period and a set of employees. Different sets of the same period can have their own runs.">
    @can('pay-runs.create')
        <x-slot:actions><x-button :href="route('pay-runs.create')"><x-icon name="plus" class="size-4" /> New pay run</x-button></x-slot:actions>
    @endcan
</x-page-header>

<x-card :padding="false">
    <form method="GET" class="flex flex-wrap items-center gap-3 border-b border-slate-200 p-4">
        <div class="w-64"><x-combobox name="scheme" :options="$schemes->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->values()" :value="request('scheme')" empty="All schemes" /></div>
        <select name="status" class="{{ $field }}">
            <option value="">Any status</option>
            @foreach (\App\Payroll\PayRunStatus::ALL as $k => $t)<option value="{{ $k }}" @selected($status === $k)>{{ $t }}</option>@endforeach
        </select>
        <x-button type="submit" variant="secondary">Filter</x-button>
    </form>
    <x-table>
        <x-slot:head>
            <tr><th class="px-5 py-3 font-medium">Run</th><th class="px-5 py-3 font-medium">Scheme</th><th class="px-5 py-3 font-medium">Pay period</th>
                <th class="px-5 py-3 text-right font-medium">Employees</th><th class="px-5 py-3 text-right font-medium">On hold</th>
                <th class="px-5 py-3 font-medium">Status</th><th class="px-5 py-3 font-medium">Created</th><th class="px-5 py-3"></th></tr>
        </x-slot:head>
        @forelse ($runs as $r)
            <tr>
                <td class="px-5 py-3"><a href="{{ route('pay-runs.show', $r) }}" class="font-medium text-slate-900 hover:underline">{{ $r->label() }}</a>
                    <p class="text-xs text-slate-500">{{ $r->scope === 'all' ? 'All employees' : 'Selected employees' }}</p></td>
                <td class="px-5 py-3">{{ $r->scheme->name }}</td>
                <td class="whitespace-nowrap px-5 py-3">{{ $r->period->label() }}<p class="text-xs text-slate-500">{{ $r->period->period_start->format('d M') }} – {{ $r->period->period_end->format('d M Y') }}</p></td>
                <td class="px-5 py-3 text-right">{{ $r->employee_count }}</td>
                <td class="px-5 py-3 text-right">{{ $r->held_count ?: '—' }}</td>
                <td class="px-5 py-3"><x-badge :color="$color[$r->status] ?? 'slate'">{{ \App\Payroll\PayRunStatus::ALL[$r->status] ?? $r->status }}</x-badge></td>
                <td class="px-5 py-3 text-slate-500">{{ $r->created_by_name ?? 'System' }}<span class="block text-xs">{{ $r->created_at->format('d M Y H:i') }}</span></td>
                <td class="px-5 py-3 text-right"><x-button :href="route('pay-runs.show', $r)" variant="ghost" size="sm">Open</x-button></td>
            </tr>
        @empty
            <tr><td colspan="8" class="px-5 py-10 text-center text-slate-500">No pay runs yet.</td></tr>
        @endforelse
    </x-table>
    @if ($runs->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $runs->links() }}</div>@endif
</x-card>
@endsection

@extends('layouts.app')
@section('title', 'Expense claims')

@section('content')
@php
    $m = fn ($v) => \App\Payroll\Statutory\Format::money((string) $v);
    $canPay = auth()->user()->can('expense-claims.pay');
    $rows = collect($sheet['rows'] ?? []);
    $unpaid = $rows->filter(fn ($r) => ! $r['paid']);
    $cols = $sheet['columns'] ?? [];
    $cents = $unpaid->mapWithKeys(fn ($r) => [(string) $r['employee']->id => (int) \App\Payroll\Decimal::mul($r['total'], '100')]);
    $ids = $unpaid->map(fn ($r) => (string) $r['employee']->id)->values();
    $colspan = count($cols) + 4;
@endphp
<x-page-header title="Expense claims" description="Pay items set to be paid as an expense claim, per employee for a pay period. They are not part of the pay run.">
    <x-slot:actions>
        @if ($period)<x-button :href="route('pay-inputs.index', ['scheme' => $period->scheme_id, 'period' => $period->id])" variant="secondary">Pay inputs</x-button>@endif
    </x-slot:actions>
</x-page-header>

<div class="space-y-6">
    <x-card>@include('payroll.inputs._picker', ['action' => route('expense-claims.index')])</x-card>

    @if ($period && $sheet)
        @if ($period->isOpen())
            <x-alert type="info">This pay period is still open, so pay inputs can still change. The amounts are saved exactly as shown when you mark an employee as paid.</x-alert>
        @endif
        @if ($sheet['unsupported'])
            <x-alert type="warning">{{ implode(', ', $sheet['unsupported']) }} {{ count($sheet['unsupported']) === 1 ? 'is' : 'are' }} set to be paid as an expense claim but {{ count($sheet['unsupported']) === 1 ? 'is' : 'are' }} calculated by formula or by another module, so {{ count($sheet['unsupported']) === 1 ? 'it' : 'they' }} cannot be listed here yet.</x-alert>
        @endif
        @if ($sheet['noAmount'] > 0)
            <x-alert type="info">{{ $sheet['noAmount'] }} employee(s) have an expense-claim item but no amount for this period yet. Enter or upload it under Pay inputs.</x-alert>
        @endif

        <div class="grid gap-4 sm:grid-cols-3">
            <x-stat-card label="Employees" :value="number_format($rows->count())" :delta="$unpaid->count().' unpaid'" trend="down" />
            <x-stat-card label="Unpaid total" :value="$m($sheet['unpaidTotal'])" />
            <x-stat-card label="Paid total" :value="$m($sheet['paidTotal'])" />
        </div>

        <form method="POST" action="{{ route('expense-claims.pay') }}"
            x-data="{ picked: [], cents: @js($cents), ids: @js($ids),
                get total() { return this.picked.reduce((s, i) => s + (this.cents[i] || 0), 0); },
                fmt(c) { const s = String(Math.round(c)).padStart(3, '0'); return s.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + s.slice(-2); },
                toggleAll(on) { this.picked = on ? [...this.ids] : []; }, confirmed: false }"
            @submit="if (!confirmed) {
                $event.preventDefault();
                confirmDialog({ title: 'Mark as paid?', message: 'Mark ' + picked.length + ' employee(s) as paid. Total ' + fmt(total) + '.', confirm: 'Mark as paid', variant: 'primary' })
                    .then(ok => { if (ok) { confirmed = true; $el.requestSubmit(); } });
            }">
            @csrf
            <input type="hidden" name="period" value="{{ $period->id }}">

            <x-card :title="$period->label().' · '.$period->period_start->format('d M').' – '.$period->period_end->format('d M Y')" :padding="false">
                @if ($canPay && $unpaid->isNotEmpty())
                    <x-slot:actions>
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="text-sm text-slate-500" x-show="picked.length > 0" x-cloak><span x-text="picked.length"></span> selected · <span class="font-mono font-medium text-slate-900" x-text="fmt(total)"></span></span>
                            <label class="flex items-center gap-2 text-sm text-slate-700">Paid on
                                <input type="date" name="paid_on" value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}" required
                                    class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600"></label>
                            <x-button type="submit" size="sm" x-bind:disabled="picked.length === 0">Mark as paid</x-button>
                        </div>
                    </x-slot:actions>
                @endif

                <x-table>
                    <x-slot:head>
                        <tr>
                            <th class="w-10 px-5 py-3">@if ($canPay && $unpaid->isNotEmpty())<input type="checkbox" class="size-4 accent-brand-700" aria-label="Select all unpaid" :checked="picked.length === ids.length && ids.length > 0" @change="toggleAll($event.target.checked)">@endif</th>
                            <th class="px-5 py-3 font-medium">Employee</th>
                            @foreach ($cols as $c)
                                <th class="px-5 py-3 text-right font-medium">{{ $c['code'] }}<span class="block text-xs font-normal text-slate-400">{{ $c['name'] }}</span></th>
                            @endforeach
                            <th class="px-5 py-3 text-right font-medium">Total</th>
                            <th class="px-5 py-3 font-medium">Status</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($rows as $r)
                        @php $e = $r['employee']; @endphp
                        <tr>
                            <td class="px-5 py-3">@if ($canPay && ! $r['paid'])<input type="checkbox" name="employee_ids[]" value="{{ $e->id }}" x-model="picked" class="size-4 accent-brand-700" aria-label="Select {{ $e->employee_no }}">@endif</td>
                            <td class="px-5 py-3"><a href="{{ route('employees.show', $e) }}" class="font-medium text-slate-900 hover:underline">{{ $e->display_name ?? $e->full_name }}</a>
                                <p class="text-xs text-slate-500">{{ $e->employee_no }}@if ($e->department) · {{ $e->department }}@endif</p>
                                @foreach ($r['notes'] as $n)<p class="text-xs text-amber-700">{{ $n }}</p>@endforeach</td>
                            @foreach ($cols as $cid => $c)
                                <td class="px-5 py-3 text-right font-mono">{{ isset($r['amounts'][$cid]) ? $m($r['amounts'][$cid]) : '—' }}</td>
                            @endforeach
                            <td class="px-5 py-3 text-right font-mono font-medium text-slate-900">{{ $m($r['total']) }}</td>
                            <td class="px-5 py-3">
                                @if ($r['paid'])<x-badge color="green">Paid</x-badge><span class="block text-xs text-slate-500">{{ $r['paid']['on']->format('d M Y') }} · {{ $r['paid']['by'] }}</span>
                                @else<x-badge color="amber">Unpaid</x-badge>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $colspan }}" class="px-5 py-10 text-center text-slate-500">No employee has an expense claim amount for this pay period.</td></tr>
                    @endforelse
                    @if ($rows->isNotEmpty())
                        <tr class="bg-slate-50 font-medium text-slate-900">
                            <td class="px-5 py-3"></td><td class="px-5 py-3">Total</td>
                            @foreach ($cols as $cid => $c)<td class="px-5 py-3 text-right font-mono">{{ $m($sheet['colTotals'][$cid] ?? '0') }}</td>@endforeach
                            <td class="px-5 py-3 text-right font-mono">{{ $m(\App\Payroll\Decimal::add($sheet['unpaidTotal'], $sheet['paidTotal'])) }}</td><td class="px-5 py-3"></td>
                        </tr>
                    @endif
                </x-table>
            </x-card>
        </form>
    @endif
</div>
@endsection

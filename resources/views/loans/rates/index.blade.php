@extends('layouts.app')
@section('title', 'Bulk rate change')

@section('content')
@php
    $m = fn ($v) => \App\Payroll\Statutory\Format::money((string) $v);
    $plain = fn ($v) => \App\Payroll\Decimal::plain((string) $v);
    $field = 'mt-1.5 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600';
    $ready = $rows?->whereNull('error');
@endphp
<x-page-header title="Bulk interest rate change" description="Change the rate of many loans of one scheme and loan type. The unpaid installments from the chosen month are re-calculated.">
    <x-slot:actions><x-button :href="route('loans.index')" variant="secondary">All loans</x-button></x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @if (session('skipped'))
        <x-alert type="warning">Not changed:
            <ul class="mt-1 list-disc pl-5">@foreach (session('skipped') as $s)<li>{{ $s }}</li>@endforeach</ul>
        </x-alert>
    @endif
    @if ($errors->hasAny(['loan_ids', 'change_note']))<x-alert type="warning">{{ $errors->first('loan_ids') ?: $errors->first('change_note') }}</x-alert>@endif

    <x-card>
        <form method="GET" action="{{ route('loans.rates.index') }}" class="grid items-start gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <x-combobox name="scheme" label="Scheme" :options="$schemes->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->values()" :value="request('scheme')" />
            <x-combobox name="type" label="Loan type" :options="$types->map(fn ($t) => ['value' => $t->id, 'label' => $t->name])->values()" :value="request('type')" />
            <x-input name="month" type="month" label="Applies from (month)" :value="request('month', today()->addMonthNoOverflow()->format('Y-m'))" required />
            <x-input name="rate" label="New rate (% a year)" :value="request('rate')" inputmode="decimal" required />
            <div class="sm:pt-6"><x-button type="submit" variant="secondary">Show loans</x-button></div>
        </form>
    </x-card>

    @if ($rows !== null)
        <div x-data="{ selected: [], q: '', ids: @js($ready->map(fn ($r) => (string) $r['loan']->id)->values()),
                texts: @js($rows->mapWithKeys(fn ($r) => [$r['loan']->id => mb_strtolower($r['loan']->reference.' '.$r['loan']->employee->employee_no.' '.($r['loan']->employee->display_name ?? $r['loan']->employee->full_name))])),
                shown(id) { return this.texts[id].includes(this.q.trim().toLowerCase()); },
                visible() { return this.ids.filter(id => this.shown(id)); },
                allOn() { const v = this.visible(); return v.length > 0 && v.every(id => this.selected.includes(id)); },
                toggleAll(on) { const v = this.visible(); this.selected = on ? [...new Set([...this.selected, ...v])] : this.selected.filter(id => ! v.includes(id)); } }">
            <x-card :title="$rows->count().' active '.\Illuminate\Support\Str::plural('loan', $rows->count()).', '.$ready->count().' can be changed to '.$plain($filters['rate']).'% from '.$filters['month']->format('M Y')" :padding="false">
                <div class="flex flex-wrap items-center gap-3 border-b border-slate-200 p-4">
                    <input type="search" x-model="q" placeholder="Find by name, employee no, reference" class="w-72 rounded-md border border-slate-300 px-3 py-2 text-sm">
                    <span class="text-sm text-slate-600"><strong x-text="selected.length">0</strong> selected</span>
                    <div class="ml-auto">
                        <x-confirm-action :action="route('loans.rates.apply')" title="Change the interest rate?" confirm="Apply the new rate" variant="primary" phrase="APPLY">
                            <x-slot:trigger><x-button x-bind:disabled="! selected.length">Apply to selected</x-button></x-slot:trigger>
                            <strong x-text="selected.length"></strong> loan(s) will change to {{ $plain($filters['rate']) }}% from {{ $filters['month']->format('M Y') }}. This cannot be undone in bulk.
                            <input type="hidden" name="scheme" value="{{ $filters['scheme'] }}">
                            <input type="hidden" name="type" value="{{ $filters['type'] }}">
                            <input type="hidden" name="month" value="{{ $filters['month']->format('Y-m') }}">
                            <input type="hidden" name="rate" value="{{ $filters['rate'] }}">
                            <input type="hidden" name="loan_ids" :value="selected.join(',')">
                            <input type="text" name="change_note" maxlength="500" required placeholder="Reason" class="{{ $field }}">
                        </x-confirm-action>
                    </div>
                </div>
                <x-table>
                    <x-slot:head>
                        <tr>
                            <th class="px-5 py-3"><input type="checkbox" class="size-4 accent-brand-700" aria-label="Select all shown" :checked="allOn()" @change="toggleAll($event.target.checked)"></th>
                            <th class="px-5 py-3 font-medium">Employee</th><th class="px-5 py-3 font-medium">Loan</th><th class="px-5 py-3 text-right font-medium">Rate now</th>
                            <th class="px-5 py-3 text-right font-medium">Outstanding re-priced</th><th class="px-5 py-3 text-right font-medium">Installment before → after</th>
                            <th class="px-5 py-3 text-right font-medium">Interest to come before → after</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($rows as $r)
                        @php $l = $r['loan']; $p = $r['plan']; @endphp
                        <tr x-show="shown({{ $l->id }})" @class(['text-slate-400' => ! $p])>
                            <td class="px-5 py-3">@if ($p)<input type="checkbox" class="size-4 accent-brand-700" value="{{ $l->id }}" x-model="selected" aria-label="Select {{ $l->reference }}">@endif</td>
                            <td class="px-5 py-3"><span class="font-medium">{{ $l->employee->display_name ?? $l->employee->full_name }}</span><p class="text-xs text-slate-500">{{ $l->employee->employee_no }}</p></td>
                            <td class="px-5 py-3"><a href="{{ route('loans.show', $l) }}" class="hover:underline">{{ $l->reference }}</a></td>
                            <td class="px-5 py-3 text-right font-mono">{{ $plain($l->current_rate) }}%</td>
                            @if ($p)
                                <td class="px-5 py-3 text-right font-mono">{{ $m($p['outstanding']) }}<p class="text-xs text-slate-500">{{ $p['count'] }} installments</p></td>
                                <td class="px-5 py-3 text-right font-mono text-xs">{{ $m($p['old_installment']) }} → {{ $m($p['new_installment']) }}</td>
                                <td class="px-5 py-3 text-right font-mono text-xs">{{ $m($p['old_interest']) }} → {{ $m($p['new_interest']) }}</td>
                            @else
                                <td colspan="3" class="px-5 py-3 text-xs">{{ $r['error'] }}</td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-5 py-10 text-center text-slate-500">No active loans of this type in this scheme.</td></tr>
                    @endforelse
                </x-table>
            </x-card>
        </div>
    @endif
</div>
@endsection

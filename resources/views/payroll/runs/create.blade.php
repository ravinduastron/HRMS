@extends('layouts.app')
@section('title', 'New pay run')

@section('content')
@php $field = 'block w-full rounded-md border border-slate-300 bg-white py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600'; @endphp
<x-page-header title="New pay run" description="Choose the scheme and pay period, then the employees. Attendance and leave are not used: pay cuts and proration are entered by hand afterwards.">
    <x-slot:actions><x-button :href="route('pay-runs.index')" variant="secondary">All pay runs</x-button></x-slot:actions>
</x-page-header>

<div class="space-y-6">
    <x-card>@include('payroll.inputs._picker', ['action' => route('pay-runs.create')])</x-card>

    @if ($period && $period->status === 'locked')
        <x-alert type="warning">This pay period is locked by an earlier pay run, so no new run can be made for it.</x-alert>
    @elseif ($period && $cfg)
        @if ($period->isOpen())
            <x-alert type="info">This pay period is still open. A run can be made now, but the period must be closed before the run can be locked.</x-alert>
        @endif
        @foreach ($taken as $t)
            <x-alert type="info"><a href="{{ route('pay-runs.show', $t['run']) }}" class="font-medium underline">{{ $t['run']->label() }}</a> already has {{ $t['count'] }} employee(s) of this period. They are not listed here.</x-alert>
        @endforeach
        @if ($outside > 0)
            <x-alert type="info">{{ $outside }} payroll employee(s) were not employed at all in this period (they joined later or left earlier) and are not listed.</x-alert>
        @endif

        @if (count($cfg['rows']) === 0)
            <x-alert type="warning">No employee is available for this period. Everyone is already in a run, or no payroll employee was employed in it.</x-alert>
        @else
            <form method="POST" action="{{ route('pay-runs.store') }}" class="space-y-6">
                @csrf
                <input type="hidden" name="period" value="{{ $period->id }}">
                @include('payroll.runs._picker_list', ['submit' => 'Create pay run'])
                <x-card title="Paying account and note">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <div class="space-y-1.5">
                            <label for="company_bank_account_id" class="block text-sm font-medium text-slate-700">Paying account</label>
                            <select id="company_bank_account_id" name="company_bank_account_id" class="{{ $field }}">
                                <option value="">Choose later</option>
                                @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected((string) old('company_bank_account_id', $defaultAccount) === (string) $a->id)>{{ $a->name }} ({{ $a->masked() }}){{ $a->is_default ? ' · default' : '' }}</option>@endforeach
                            </select>
                            <p class="text-sm text-slate-500">Can be changed until the run is locked. The pay date is entered later, when the payment file is made.</p>
                        </div>
                        <x-input name="note" label="Note" :value="old('note')" hint="Optional, for example: Casual staff, first half." />
                    </div>
                </x-card>
            </form>
        @endif
    @endif
</div>
@endsection

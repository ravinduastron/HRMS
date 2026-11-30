@extends('layouts.app')
@section('title', ($e->display_name ?? $e->full_name).' · '.$run->label())

@section('content')
@php
    $m = fn ($v) => \App\Payroll\Statutory\Format::money((string) $v);
    $editable = $run->isEditable();
    $canManual = auth()->user()->can('pay-runs.manual');
    $canHold = auth()->user()->can('pay-runs.hold') && $run->status !== 'cancelled';
    $input = 'mt-1.5 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600';
    $labels = \App\Payroll\SystemVariables::all();
    $plain = fn ($v) => $v === null ? '' : (str_contains((string) $v, '.') ? rtrim(rtrim((string) $v, '0'), '.') : (string) $v);
@endphp
<x-page-header :title="$e->display_name ?? $e->full_name" :description="$e->employee_no.' · '.$run->label().' · '.$run->period->label()">
    <x-slot:actions>
        <x-badge :color="$re->on_hold ? 'amber' : 'green'">{{ $re->on_hold ? 'Payment on hold' : 'To be paid' }}</x-badge>
        <x-button :href="route('pay-runs.show', $run)" variant="secondary">Back to the run</x-button>
        @if ($canHold)
            @if ($re->on_hold)
                <x-confirm-action :action="route('pay-runs.employee.release', [$run, $re])" title="Release this payment?" confirm="Release payment" variant="primary">
                    <x-slot:trigger><x-button variant="secondary">Release payment</x-button></x-slot:trigger>
                    The payment can be made again (with the next payment file).
                    <input type="hidden" name="return" value="employee">
                    <input type="text" name="reason" maxlength="500" required placeholder="Reason" class="{{ $input }}">
                </x-confirm-action>
            @else
                <x-confirm-action :action="route('pay-runs.employee.hold', [$run, $re])" title="Hold this payment?" confirm="Hold payment">
                    <x-slot:trigger><x-button variant="secondary">Hold payment</x-button></x-slot:trigger>
                    The employee is still calculated, but the payment is held and left out of the payment file until released. Possible at any time, also after the run is locked.
                    <input type="hidden" name="return" value="employee">
                    <input type="text" name="reason" maxlength="500" required placeholder="Reason" class="{{ $input }}">
                </x-confirm-action>
            @endif
        @endif
    </x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @unless ($editable)
        <x-alert type="info">This pay run is {{ strtolower(\App\Payroll\PayRunStatus::ALL[$run->status] ?? $run->status) }}, so the entries below can no longer be changed.</x-alert>
    @endunless
    @unless ($flags['salary'])
        <x-alert type="warning">This employee has no salary in force at the end of the period. The run cannot calculate them until a salary is assigned.</x-alert>
    @endunless

    <x-card title="Days and hours to pay">
        <form method="POST" action="{{ route('pay-runs.employee.basis', [$run, $re]) }}" class="grid items-start gap-5 sm:grid-cols-3">
            @csrf @method('PUT')
            <x-input name="days" label="Days to pay" :value="old('days', $re->days_to_pay !== null ? $plain($re->days_to_pay) : '')" inputmode="decimal" :disabled="! $editable || ! $canManual"
                :placeholder="$flags['daily'] ? 'Needed (daily wage)' : 'Default '.$defaultDays"
                :hint="'The period has '.$periodDays.' calendar days.'.($dayNote ? ' '.$dayNote.': '.$defaultDays.' days employed.' : '')" />
            <x-input name="hours" label="Hours to pay" :value="old('hours', $re->hours_to_pay !== null ? $plain($re->hours_to_pay) : '')" inputmode="decimal" :disabled="! $editable || ! $canManual"
                :placeholder="$flags['hourly'] ? 'Needed (hourly)' : '—'" hint="Needed only for hourly lines." />
            <div class="sm:pt-[1.625rem]">@if ($editable && $canManual)<x-button type="submit">Save</x-button>@endif</div>
        </form>
        <p class="mt-3 text-sm text-slate-500">
            @if ($flags['daily'])Daily-wage line: pay = daily rate × days to pay. The run cannot be calculated until days are entered. @endif
            @if ($flags['hourly'])Hourly line: pay = hourly rate × hours to pay. The run cannot be calculated until hours are entered. @endif
            Days to pay is the formula variable PAID_DAYS and hours to pay is PAID_HOURS. Leave a box empty to use the default.
        </p>
    </x-card>

    <x-card title="Manual variables">
        <p class="mb-4 text-sm text-slate-500">Values you would normally get from attendance and leave. They feed your formulas (no-pay leave, late deduction, overtime...) exactly as the system variables do. Leave a box empty for 0.</p>
        <form method="POST" action="{{ route('pay-runs.employee.variables', [$run, $re]) }}" class="space-y-5">
            @csrf @method('PUT')
            <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach (\App\Services\PayRunService::MANUAL_VARIABLES as $name)
                    <label class="block text-sm font-medium text-slate-700"><span class="font-mono text-xs">{{ $name }}</span>
                        <span class="block text-xs font-normal text-slate-500">{{ $labels[$name][0] ?? $name }} ({{ $labels[$name][1] ?? '' }})</span>
                        <input type="text" name="vars[{{ $name }}]" value="{{ old('vars.'.$name, isset($vars[$name]) ? $plain($vars[$name]->value) : '') }}" inputmode="decimal" autocomplete="off"
                            @disabled(! $editable || ! $canManual) class="{{ $input }} font-mono disabled:bg-slate-50">
                    </label>
                @endforeach
            </div>
            @if ($editable && $canManual)<div class="flex justify-end"><x-button type="submit">Save variables</x-button></div>@endif
        </form>
    </x-card>

    <x-card title="Manual lines" :padding="false">
        <p class="border-b border-slate-100 px-5 py-3 text-sm text-slate-500">A one-off earning or deduction for this run only, for example a pay cut. The component decides whether the amount is added or deducted. Bonuses (lump sums) and expense claims are not paid in the run.</p>
        <x-table>
            <x-slot:head>
                <tr><th class="px-5 py-3 font-medium">Component</th><th class="px-5 py-3 font-medium">Effect</th><th class="px-5 py-3 text-right font-medium">Amount</th><th class="px-5 py-3 font-medium">Reason</th><th class="px-5 py-3"></th></tr>
            </x-slot:head>
            @forelse ($lines as $l)
                <tr>
                    <td class="px-5 py-3"><span class="font-mono text-xs font-medium text-slate-900">{{ $l->component->code }}</span><span class="block text-xs text-slate-500">{{ $l->component->name }}</span></td>
                    <td class="px-5 py-3"><x-badge :color="$l->component->type === 'earning' ? 'green' : 'red'">{{ $l->component->type === 'earning' ? 'Added' : 'Deducted' }}</x-badge></td>
                    <td class="px-5 py-3 text-right font-mono font-medium">{{ $m($l->amount) }}</td>
                    <td class="px-5 py-3 text-slate-600">{{ $l->reason }}<span class="block text-xs text-slate-500">{{ $l->created_by_name ?? 'System' }} · {{ $l->created_at->format('d M Y H:i') }}</span></td>
                    <td class="px-5 py-3 text-right">
                        @if ($editable && $canManual)
                            <x-confirm-action :action="route('pay-runs.employee.lines.destroy', [$run, $re, $l])" method="DELETE" title="Remove this line?" confirm="Remove">
                                <x-slot:trigger><x-button variant="ghost" size="sm"><span class="text-red-600">Remove</span></x-button></x-slot:trigger>
                                {{ $l->component->code }} is taken out of this employee's pay for this run.
                            </x-confirm-action>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-5 py-8 text-center text-slate-500">No manual lines.</td></tr>
            @endforelse
        </x-table>
        @if ($editable && $canManual)
            <form method="POST" action="{{ route('pay-runs.employee.lines.store', [$run, $re]) }}" class="grid items-start gap-4 border-t border-slate-200 p-5 sm:grid-cols-2 lg:grid-cols-4">
                @csrf
                <x-combobox name="pay_component_id" label="Component" placeholder="Choose a component" :options="$components" />
                <x-input name="amount" label="Amount (Rs)" :value="old('amount')" inputmode="decimal" required />
                <x-input name="reason" label="Reason" :value="old('reason')" required />
                <div class="lg:pt-[1.625rem]"><x-button type="submit">Add line</x-button></div>
            </form>
        @endif
    </x-card>

    <x-card title="Payment hold history" :padding="false">
        <x-table>
            <x-slot:head>
                <tr><th class="px-5 py-3 font-medium">When</th><th class="px-5 py-3 font-medium">Action</th><th class="px-5 py-3 font-medium">By</th><th class="px-5 py-3 font-medium">Reason</th></tr>
            </x-slot:head>
            @forelse ($holds as $h)
                <tr>
                    <td class="whitespace-nowrap px-5 py-3 text-slate-500">{{ $h->created_at->format('d M Y H:i') }}</td>
                    <td class="px-5 py-3"><x-badge :color="$h->action === 'hold' ? 'amber' : 'green'">{{ $h->action === 'hold' ? 'Held' : 'Released' }}</x-badge></td>
                    <td class="px-5 py-3 text-slate-500">{{ $h->created_by_name ?? 'System' }}</td>
                    <td class="px-5 py-3 text-slate-600">{{ $h->reason }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="px-5 py-8 text-center text-slate-500">The payment has never been held.</td></tr>
            @endforelse
        </x-table>
    </x-card>
</div>
@endsection

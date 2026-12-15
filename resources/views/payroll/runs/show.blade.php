@extends('layouts.app')
@section('title', $run->label())

@section('content')
@php
    $color = ['draft' => 'slate', 'calculated' => 'amber', 'reviewed' => 'amber', 'approved' => 'brand', 'locked' => 'green', 'cancelled' => 'red'];
    $editable = $run->isEditable();
    $cancelled = $run->status === 'cancelled';
    $input = 'mt-3 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600';
    $period = $run->period;
    $sum = $run->calc_summary;
    $canAmounts = auth()->user()->can('pay-runs.amounts');
    $m = fn ($v) => \App\Payroll\Statutory\Format::money((string) $v);
@endphp
<x-page-header :title="'Pay run '.$run->label()" :description="$run->scheme->name.' · '.$period->label().' ('.$period->period_start->format('d M').' – '.$period->period_end->format('d M Y').')'">
    <x-slot:actions>
        <x-badge :color="$color[$run->status] ?? 'slate'">{{ \App\Payroll\PayRunStatus::ALL[$run->status] ?? $run->status }}</x-badge>
        <x-button :href="route('pay-runs.index')" variant="secondary">All pay runs</x-button>
        @if ($run->calculated_at)
            @can('pay-runs.amounts')<x-button :href="route('pay-runs.register', $run)" variant="secondary">Register</x-button><x-button :href="route('pay-runs.variance', $run)" variant="secondary">Variance</x-button>@endcan
        @endif
        @if ($editable)
            @can('pay-runs.manual')<x-button :href="route('pay-runs.entry', $run)" variant="secondary">Days &amp; hours</x-button>@endcan
            @can('pay-runs.create')<x-button :href="route('pay-runs.add', $run)" variant="secondary">Add employees</x-button>@endcan
            @can('pay-runs.calculate')
                <x-confirm-action :action="route('pay-runs.calculate', $run)" :title="$run->calculated_at ? 'Recalculate this pay run?' : 'Calculate this pay run?'" confirm="Calculate" variant="primary">
                    <x-slot:trigger><x-button>{{ $run->calculated_at ? 'Recalculate' : 'Calculate' }}</x-button></x-slot:trigger>
                    Every employee is calculated from the salary in force at the end of the period, pay inputs, loan and hire purchase installments, and the days, hours, variables and manual lines entered here. Those entries are kept. Nothing is paid or recorded yet.
                </x-confirm-action>
            @endcan
            @can('pay-runs.cancel')
                <x-confirm-action :action="route('pay-runs.cancel', $run)" title="Cancel this pay run?" confirm="Cancel pay run">
                    <x-slot:trigger><x-button variant="secondary"><span class="text-red-600">Cancel run</span></x-button></x-slot:trigger>
                    The employees in it are freed, so a new run can take them. A cancelled run cannot be brought back. Manual entries stay visible for reference.
                    <input type="text" name="reason" maxlength="500" required placeholder="Reason" class="{{ $input }}">
                </x-confirm-action>
            @endcan
        @endif
    </x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @if ($cancelled)
        <x-alert type="warning" title="Cancelled">{{ $run->cancelled_at?->format('d M Y H:i') }} by {{ $run->cancelled_by_name }}: {{ $run->cancelled_reason }}</x-alert>
    @elseif ($run->status === 'draft' && ! $run->calculated_at)
        <x-alert type="info">Not calculated yet. Enter days to pay for daily-wage staff and hours for hourly staff (Days &amp; hours), and any manual variables or lines on each employee, then press Calculate.</x-alert>
    @elseif ($run->status === 'draft')
        <x-alert type="warning">This run was changed after it was calculated, so the results below are out of date. Press Recalculate.</x-alert>
    @endif
    
    @include('payroll.runs._lifecycle')

    <div class="grid gap-4 sm:grid-cols-3">
        <x-stat-card label="Employees" :value="number_format($counts['employees'])" />
        <x-stat-card label="Payment on hold" :value="number_format($counts['held'])" :trend="$counts['held'] ? 'down' : 'up'" :delta="$counts['held'] ? 'Calculated, not to be paid' : null" />
        <x-stat-card label="Manual lines" :value="number_format($counts['lines'])" />
    </div>

    @if ($notInRun && $notInRun['count'] > 0)
        <x-alert type="warning">{{ $notInRun['count'] }} payroll employee(s) of this scheme are not in any run of this pay period (for example {{ implode(', ', $notInRun['sample']) }}). @if ($editable)@can('pay-runs.create')<a href="{{ route('pay-runs.add', $run) }}" class="font-medium underline">Add them to this run</a>, or make another run for them.@endcan @endif</x-alert>
    @endif

    @if ($sum)
        @if ($sum['period_open'])
            <x-alert type="info">The pay period is still open, so pay inputs can still change. The period must be closed before the run can be locked.</x-alert>
        @endif
        @if ($sum['with_errors'] > 0)
            <x-alert type="error" :title="$sum['with_errors'].' employee(s) have errors'">A run with errors cannot be approved. Fix the causes below and recalculate.</x-alert>
        @endif
        @if ($canAmounts)
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-stat-card label="Gross pay" :value="$m($sum['totals']['gross'])" :delta="'Employees without errors: '.$sum['ok']" />
                <x-stat-card label="Net pay" :value="$m($sum['totals']['net'])" />
                <x-stat-card label="To be paid now" :value="$m($sum['totals']['to_pay_now'])" :delta="$sum['totals']['held_net'] !== '0.00' ? $m($sum['totals']['held_net']).' on hold' : null" trend="down" />
                <x-stat-card label="Employer cost (EPF / MSPS + ETF)" :value="$m(\App\Payroll\Decimal::add($sum['totals']['employer_fund'], $sum['totals']['employer_etf']))" />
            </div>
        @endif
        @if (! empty($sum['variance']) && $canAmounts)
            <p class="text-sm text-slate-600">Against the previous run: {{ $sum['variance']['compared'] }} compared, <strong class="font-medium {{ $sum['variance']['flagged'] ? 'text-amber-700' : 'text-slate-900' }}">{{ $sum['variance']['flagged'] }} flagged</strong>, {{ $sum['variance']['new'] }} new. @can('pay-runs.amounts')<a href="{{ route('pay-runs.variance', $run) }}" class="font-medium text-brand-700 hover:underline">See the variance</a>@endcan</p>
        @endif
        @if (! empty($sum['issues']))
            <x-card title="What needs attention" :padding="false">
                <ul class="divide-y divide-slate-100 text-sm">
                    @foreach ($sum['issues'] as $i)
                        <li class="flex items-start justify-between gap-4 px-5 py-3">
                            <div>
                                <p class="{{ $i['kind'] === 'error' ? 'font-medium text-red-700' : 'text-amber-800' }}">{{ $i['message'] }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">e.g. {{ implode(', ', $i['sample']) }}@if ($i['count'] > count($i['sample'])) …@endif</p>
                            </div>
                            <x-badge :color="$i['kind'] === 'error' ? 'red' : 'amber'">{{ $i['count'] }}</x-badge>
                        </li>
                    @endforeach
                </ul>
            </x-card>
        @endif
        <p class="text-xs text-slate-500">Calculated {{ $run->calculated_at?->format('d M Y H:i') }} by {{ $run->calculated_by_name }}@if ($sum['tax_table']) · APIT {{ $sum['tax_table'] }}@endif @if ($sum['rates_from']) · EPF / MSPS / ETF rates from {{ \Illuminate\Support\Carbon::parse($sum['rates_from'])->format('d M Y') }}@endif. Totals cover employees without errors.</p>
    @endif

    <x-card title="Details">
        <dl class="grid gap-x-6 gap-y-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-slate-500">Pay period</dt><dd class="mt-0.5 font-medium text-slate-900">{{ $period->label() }}<span class="block text-xs font-normal text-slate-500">{{ \App\Models\PayPeriod::STATUSES[$period->status] ?? $period->status }}</span></dd></div>
            <div><dt class="text-slate-500">Employees chosen</dt><dd class="mt-0.5 font-medium text-slate-900">{{ $run->scope === 'all' ? 'All available' : 'A selection' }}</dd></div>
            <div><dt class="text-slate-500">Created</dt><dd class="mt-0.5 font-medium text-slate-900">{{ $run->created_by_name ?? 'System' }}<span class="block text-xs font-normal text-slate-500">{{ $run->created_at->format('d M Y H:i') }}</span></dd></div>
            <div><dt class="text-slate-500">Note</dt><dd class="mt-0.5 font-medium text-slate-900">{{ $run->note ?: '—' }}</dd></div>
            <div class="sm:col-span-2 lg:col-span-4">
                <dt class="text-slate-500">Paying account</dt>
                <dd class="mt-0.5 flex flex-wrap items-center gap-3 font-medium text-slate-900">
                    <span>{{ $run->account ? $run->account->name.' ('.$run->account->masked().')' : 'Not chosen yet' }}</span>
                    @if ($accounts->isNotEmpty())
                        @can('pay-runs.create')
                            <form method="POST" action="{{ route('pay-runs.account', $run) }}" class="flex items-center gap-2">
                                @csrf @method('PATCH')
                                <select name="company_bank_account_id" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm font-normal">
                                    <option value="">Not chosen</option>
                                    @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected($run->company_bank_account_id === $a->id)>{{ $a->name }} ({{ $a->masked() }})</option>@endforeach
                                </select>
                                <x-button type="submit" variant="secondary" size="sm">Change</x-button>
                            </form>
                        @endcan
                    @endif
                </dd>
            </div>
        </dl>
    </x-card>

    <x-card title="Employees" :padding="false">
        <form method="GET" class="flex flex-wrap items-center gap-3 border-b border-slate-200 p-4">
            <input type="search" name="q" value="{{ $q }}" placeholder="Name or employee no" class="block w-64 rounded-md border border-slate-300 py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600">
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="held" value="1" @checked($held) class="size-4 accent-brand-700"> On hold only</label>
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="errors" value="1" @checked($errorsOnly) class="size-4 accent-brand-700"> With errors only</label>
            <x-button type="submit" variant="secondary">Filter</x-button>
        </form>
        <x-table>
            <x-slot:head>
                <tr><th class="px-5 py-3 font-medium">Employee</th><th class="px-5 py-3 font-medium">Pay basis</th><th class="px-5 py-3 text-right font-medium">Days to pay</th>
                    <th class="px-5 py-3 text-right font-medium">Hours to pay</th><th class="px-5 py-3 font-medium">Manual entries</th><th class="px-5 py-3 text-right font-medium">Net pay</th><th class="px-5 py-3 font-medium">Payment</th><th class="px-5 py-3 text-right font-medium">Actions</th></tr>
            </x-slot:head>
            @forelse ($rows as $r)
                @php $e = $r->employee; $f = $flags[$r->employee_id] ?? ['salary' => false, 'daily' => false, 'hourly' => false]; @endphp
                <tr>
                    <td class="px-5 py-3"><a href="{{ route('pay-runs.employee', [$run, $r]) }}" class="font-medium text-slate-900 hover:underline">{{ $e->display_name ?? $e->full_name }}</a>
                        <p class="text-xs text-slate-500">{{ $e->employee_no }}@if ($e->department) · {{ $e->department }}@endif</p></td>
                    <td class="px-5 py-3">
                        <div class="flex flex-wrap gap-1">
                            @if (! $f['salary'])<x-badge color="red">No salary</x-badge>@endif
                            @if ($f['daily'])<x-badge color="brand">Daily wage</x-badge>@endif
                            @if ($f['hourly'])<x-badge color="brand">Hourly</x-badge>@endif
                            @if ($f['salary'] && ! $f['daily'] && ! $f['hourly'])<x-badge>Monthly</x-badge>@endif
                        </div>
                    </td>
                    <td class="px-5 py-3 text-right font-mono">
                        @if ($r->days_to_pay !== null){{ rtrim(rtrim((string) $r->days_to_pay, '0'), '.') ?: '0' }}
                        @elseif ($f['daily'])<x-badge color="amber">Needed</x-badge>
                        @else<span class="text-slate-400">Default</span>@endif
                    </td>
                    <td class="px-5 py-3 text-right font-mono">
                        @if ($r->hours_to_pay !== null){{ rtrim(rtrim((string) $r->hours_to_pay, '0'), '.') ?: '0' }}
                        @elseif ($f['hourly'])<x-badge color="amber">Needed</x-badge>
                        @else<span class="text-slate-400">—</span>@endif
                    </td>
                    <td class="px-5 py-3 text-xs text-slate-600">{{ $r->manual_vars_count }} {{ \Illuminate\Support\Str::plural('variable', $r->manual_vars_count) }}, {{ $r->manual_lines_count }} {{ \Illuminate\Support\Str::plural('line', $r->manual_lines_count) }}</td>
                    <td class="px-5 py-3 text-right">
                        @if (! $run->calculated_at)<span class="text-slate-400">—</span>
                        @elseif ($r->errors)<x-badge color="red">{{ count($r->errors) }} {{ \Illuminate\Support\Str::plural('error', count($r->errors)) }}</x-badge>
                        @elseif ($canAmounts && $r->net_pay !== null)<span class="font-mono font-medium text-slate-900">{{ $m($r->net_pay) }}</span>
                        @else<span class="text-slate-400">—</span>@endif
                        @if ($r->warnings)<span class="block text-xs text-amber-700">{{ count($r->warnings) }} {{ \Illuminate\Support\Str::plural('warning', count($r->warnings)) }}</span>@endif
                    </td>
                    <td class="px-5 py-3"><x-badge :color="$r->on_hold ? 'amber' : 'green'">{{ $r->on_hold ? 'On hold' : 'To be paid' }}</x-badge></td>
                    <td class="px-5 py-3">
                        <div class="flex justify-end gap-1">
                            <x-button :href="route('pay-runs.employee', [$run, $r])" variant="ghost" size="sm">Open</x-button>
                            @can('pay-runs.hold')
                                @if (! $cancelled)
                                    @if ($r->on_hold)
                                        <x-confirm-action :action="route('pay-runs.employee.release', [$run, $r])" title="Release this payment?" confirm="Release payment" variant="primary">
                                            <x-slot:trigger><x-button variant="ghost" size="sm">Release</x-button></x-slot:trigger>
                                            The payment can be made again (with the next payment file).
                                            <input type="text" name="reason" maxlength="500" required placeholder="Reason" class="{{ $input }}">
                                        </x-confirm-action>
                                    @else
                                        <x-confirm-action :action="route('pay-runs.employee.hold', [$run, $r])" title="Hold this payment?" confirm="Hold payment">
                                            <x-slot:trigger><x-button variant="ghost" size="sm">Hold</x-button></x-slot:trigger>
                                            The employee is still calculated (deductions, EPF and tax are processed), but the payment is held and left out of the payment file until you release it. This is possible at any time, also after the run is locked.
                                            <input type="text" name="reason" maxlength="500" required placeholder="Reason" class="{{ $input }}">
                                        </x-confirm-action>
                                    @endif
                                @endif
                            @endcan
                            @if ($editable && $counts['employees'] > 1)
                                @can('pay-runs.create')
                                    <x-confirm-action :action="route('pay-runs.employee.destroy', [$run, $r])" method="DELETE" title="Remove from this run?" confirm="Remove">
                                        <x-slot:trigger><x-button variant="ghost" size="sm"><span class="text-red-600">Remove</span></x-button></x-slot:trigger>
                                        {{ $e->display_name ?? $e->full_name }} leaves this run, with the days, variables and manual lines entered for it. They can be added to a run again.
                                    </x-confirm-action>
                                @endcan
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-5 py-10 text-center text-slate-500">No employee matches.</td></tr>
            @endforelse
        </x-table>
        @if ($rows->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $rows->links() }}</div>@endif
    </x-card>
</div>
@endsection

@extends('layouts.app')
@section('title', 'Register · '.$run->label())

@section('content')
@php
    $m = fn ($v) => \App\Payroll\Statutory\Format::money((string) $v);
    $text = $table['textCols'];
@endphp
<x-page-header :title="'Register: '.$run->label()" :description="$run->scheme->name.' · '.$run->period->label().' · employees without errors, from the last calculation'">
    <x-slot:actions>
        <x-button :href="route('pay-runs.show', $run)" variant="secondary">Back to the run</x-button>
        <x-button :href="route('pay-runs.variance', $run)" variant="secondary">Variance</x-button>
        @can('pay-runs.export')<x-button :href="route('pay-runs.register.export', ['run' => $run, 'by' => $by])" variant="secondary" data-no-loading>Export CSV</x-button>@endcan
    </x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @if (! $run->calculated_at)
        <x-alert type="info">This run has not been calculated yet.</x-alert>
    @else
        @if ($run->status === 'draft')<x-alert type="warning">The run changed after the last calculation, so this register is out of date. Recalculate it.</x-alert>@endif
        @if ($excluded > 0)<x-alert type="warning">{{ $excluded }} employee(s) have errors and are not in this register. Fix them and recalculate.</x-alert>@endif

        <x-card :padding="false">
            <nav class="flex gap-1 border-b border-slate-200 px-4 pt-3" aria-label="Register views">
                @foreach (\App\Payroll\PayRunRegister::VIEWS as $k => $label)
                    <a href="{{ route('pay-runs.register', ['run' => $run, 'by' => $k === 'summary' ? null : $k]) }}" @class([
                        '-mb-px whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium',
                        'border-brand-700 text-brand-800' => $by === $k,
                        'border-transparent text-slate-500 hover:text-slate-800' => $by !== $k,
                    ])>{{ $label }}</a>
                @endforeach
            </nav>
            <x-table>
                <x-slot:head>
                    <tr>
                        @foreach ($table['head'] as $i => $h)<th @class(['px-5 py-3 font-medium', 'text-right' => $i >= $text])>{{ $h }}</th>@endforeach
                    </tr>
                </x-slot:head>
                @forelse ($rows as $r)
                    <tr @class(['bg-amber-50/60' => $r['hold']])>
                        @foreach ($r['cells'] as $i => $c)
                            @if ($i >= $text)
                                <td class="whitespace-nowrap px-5 py-2.5 text-right font-mono">{{ $m($c) }}</td>
                            @elseif ($i === 0 && $r['indent'] > 0)
                                <td class="py-2.5 pr-5 text-slate-900" style="padding-left: {{ 1.25 + $r['indent'] * 1.5 }}rem">└ {{ $c }}</td>
                            @else
                                <td class="px-5 py-2.5 {{ $i === 0 ? 'font-medium text-slate-900' : 'text-slate-600' }}">{{ $c }}</td>
                            @endif
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($table['head']) }}" class="px-5 py-10 text-center text-slate-500">Nothing to show.</td></tr>
                @endforelse
                @if ($table['foot'] && count($table['rows']))
                    <tr class="bg-slate-50 font-medium text-slate-900">
                        @foreach ($table['foot'] as $i => $c)
                            <td class="whitespace-nowrap px-5 py-3 {{ $i >= $text ? 'text-right font-mono' : '' }}">{{ $i >= $text ? $m($c) : $c }}</td>
                        @endforeach
                    </tr>
                @endif
            </x-table>
            @if ($rows->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $rows->links() }}</div>@endif
        </x-card>
        <p class="text-xs text-slate-500">Rows shaded amber are on payment hold: they are calculated and included here, but will not be paid until released. Totals cover this whole table, not only the page shown. Pay items marked "Not in this cycle" are left out.</p>
    @endif
</div>
@endsection

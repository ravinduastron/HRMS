@extends('layouts.app')
@section('title', 'Salary set-up #'.$batch->id)

@section('content')
@php
    $color = ['staged' => 'amber', 'applied' => 'green', 'discarded' => 'slate'];
    $rowColor = ['valid' => 'green', 'error' => 'red', 'applied' => 'brand'];
    $canReveal = auth()->user()->can('employee-salary.reveal');
    $ids = $rows->pluck('id')->all();
    $staged = $batch->status === 'staged';
@endphp
<x-page-header :title="'Salary set-up #'.$batch->id" :description="$batch->scheme->name.' · effective '.$batch->effective_from->format('d M Y').' · '.($batch->source === 'import' ? 'Excel: '.$batch->file_name : 'entered on screen').' · '.$batch->created_by_name">
    <x-slot:actions>
        <x-badge :color="$color[$batch->status] ?? 'slate'">{{ \App\Models\SalarySetupBatch::STATUSES[$batch->status] ?? $batch->status }}</x-badge>
        <x-button :href="route('salary-setup.index')" variant="secondary">All set-ups</x-button>
        @if ($staged && $canAct)
            <x-confirm-action :action="route('salary-setup.discard', $batch)" title="Discard this set-up?" confirm="Discard">
                <x-slot:trigger><x-button variant="secondary">Discard</x-button></x-slot:trigger>
                Nothing has changed. You can prepare a corrected one.
            </x-confirm-action>
            @if ($batch->valid_rows > 0)
                <x-confirm-action :action="route('salary-setup.apply', $batch)" :title="'Set up '.$batch->valid_rows.' employees?'" confirm="Apply set-up" variant="primary" phrase="APPLY">
                    <x-slot:trigger><x-button>Apply {{ $batch->valid_rows }} {{ Str::plural('employee', $batch->valid_rows) }}</x-button></x-slot:trigger>
                    Each employee gets a salary effective {{ $batch->effective_from->format('d M Y') }}. Only the valid rows are applied, all together. @if ($batch->error_rows)The {{ $batch->error_rows }} rows with errors are skipped: fix them and prepare them again. @endif Applied salaries cannot be rolled back (the history is kept): change them afterwards with Salary adjustments or the employee's Salary tab.
                </x-confirm-action>
            @endif
        @endif
    </x-slot:actions>
</x-page-header>

<div class="mb-4 space-y-3">
    <p class="text-sm text-slate-600"><span class="font-medium text-slate-900">Reason:</span> {{ $batch->reason }}</p>
    @if ($batch->notes)<x-alert type="info" title="Notes">{!! nl2br(e($batch->notes)) !!}</x-alert>@endif
    @if ($staged && ! $canAct)<x-alert type="info">You can see this set-up but not apply it: {{ $batch->source === 'import' ? 'applying an Excel upload' : 'applying a set-up' }} needs another permission.</x-alert>@endif
    @if ($batch->status === 'applied')<x-alert type="info">Applied on {{ $batch->applied_at?->format('d M Y H:i') }} by {{ $batch->applied_by_name }}: salary set up for {{ $batch->employees_set_up }} employee(s).</x-alert>@endif
</div>

<div class="mb-6 grid gap-4 sm:grid-cols-4">
    <x-stat-card label="Employees" :value="number_format($batch->total_rows)" />
    <x-stat-card label="Valid" :value="number_format($batch->valid_rows)" />
    <x-stat-card label="With errors" :value="number_format($batch->error_rows)" :trend="$batch->error_rows ? 'down' : 'up'" :delta="$batch->error_rows ? 'These are skipped' : null" />
    <x-stat-card label="Rows with notes" :value="number_format($warningRows)" trend="down" />
</div>

<div x-data="{ vals: null, loading: false, timer: null,
        async reveal() {
            this.loading = true;
            try {
                const r = await fetch(@js(route('salary-setup.reveal', ['batch' => $batch, 'rows' => implode(',', $ids)])), { headers: { Accept: 'application/json' } });
                if (!r.ok) throw new Error();
                const j = await r.json();
                this.vals = j.rows;
                this.timer = setTimeout(() => this.vals = null, (j.seconds || 20) * 1000);
            } catch (e) { window.toast('Could not load the amounts.', 'error'); }
            this.loading = false;
        },
        hide() { this.vals = null; clearTimeout(this.timer); },
        fmt(v) { if (v === null || v === undefined) return 'not set'; const s = String(v); const p = s.split('.'); return p[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + (p[1] || '').padEnd(2, '0'); } }">
    <x-card title="Employees" :padding="false">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex flex-wrap gap-1 text-xs">
                    <a href="{{ route('salary-setup.show', $batch) }}" @class(['rounded px-2 py-1', 'bg-brand-50 font-medium text-brand-800' => ! $status, 'hover:bg-slate-100' => $status])>All</a>
                    @foreach (['error' => 'Errors', 'valid' => 'Valid', 'applied' => 'Applied'] as $k => $t)
                        <a href="{{ route('salary-setup.show', [$batch, 'status' => $k]) }}" @class(['rounded px-2 py-1', 'bg-brand-50 font-medium text-brand-800' => $status === $k, 'hover:bg-slate-100' => $status !== $k])>{{ $t }}</a>
                    @endforeach
                </div>
                @if ($canReveal && count($ids))
                    <x-button variant="secondary" size="sm" x-show="vals === null" @click="reveal()" x-bind:disabled="loading">Show amounts</x-button>
                    <x-button variant="secondary" size="sm" x-show="vals !== null" x-cloak @click="hide()">Hide amounts</x-button>
                @endif
            </div>
        </x-slot:actions>
        <x-table>
            <x-slot:head>
                <tr><th class="px-5 py-3 font-medium">Row</th><th class="px-5 py-3 font-medium">Employee</th><th class="px-5 py-3 font-medium">Structure</th>
                    <th class="px-5 py-3 font-medium">Starting amounts</th><th class="px-5 py-3 font-medium">Result</th></tr>
            </x-slot:head>
            @forelse ($rows as $r)
                @php $d = $r->data; @endphp
                <tr>
                    <td class="px-5 py-3 text-slate-500">{{ $r->row_no }}</td>
                    <td class="px-5 py-3"><span class="font-medium text-slate-900">{{ $d['employee_name'] ?? '—' }}</span><p class="text-xs text-slate-500">{{ $d['employee_no'] ?? '' }}</p></td>
                    <td class="px-5 py-3">{{ $d['structure_name'] ?? '—' }}</td>
                    <td class="px-5 py-3">
                        @forelse ($d['lines'] ?? [] as $l)
                            <p class="text-xs"><span class="font-mono">{{ $l['code'] }}</span>
                                <span x-show="vals === null" class="text-slate-500">••••••</span><span x-show="vals !== null" x-cloak x-text="vals && vals[{{ $r->id }}] ? fmt(vals[{{ $r->id }}][@js($l['code'])]?.amount) : ''"></span>
                                <span class="text-slate-400">{{ ($l['entered'] ?? false) ? '(entered)' : '(structure default)' }}</span>
                                @if (($l['taxable'] ?? null) !== null)
                                    <span class="ml-2 text-slate-500">Taxable
                                        <span x-show="vals === null">••••••</span><span x-show="vals !== null" x-cloak x-text="vals && vals[{{ $r->id }}] ? fmt(vals[{{ $r->id }}][@js($l['code'])]?.taxable) : ''"></span>
                                        <span class="text-slate-400">{{ ($l['taxable_entered'] ?? false) ? '(entered)' : '(default)' }}</span></span>
                                @endif</p>
                        @empty
                            <span class="text-slate-400">—</span>
                        @endforelse
                    </td>
                    <td class="px-5 py-3">
                        <x-badge :color="$rowColor[$r->status] ?? 'slate'">{{ ucfirst($r->status) }}</x-badge>
                        @foreach ($r->errors ?? [] as $e)<p class="mt-1 text-xs text-red-700">{{ $e }}</p>@endforeach
                        @foreach ($r->warnings ?? [] as $w)<p class="mt-1 text-xs text-amber-700">{{ $w }}</p>@endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-5 py-10 text-center text-slate-500">No rows.</td></tr>
            @endforelse
        </x-table>
        @if ($rows->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $rows->links() }}</div>@endif
    </x-card>
</div>
@endsection

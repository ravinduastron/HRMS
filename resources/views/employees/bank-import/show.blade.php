@extends('layouts.app')
@section('title', 'Bank account upload #'.$batch->id)

@section('content')
@php
    $color = ['staged' => 'amber', 'applied' => 'green', 'discarded' => 'slate'];
    $rowColor = ['valid' => 'green', 'error' => 'red', 'applied' => 'brand'];
@endphp
<x-page-header :title="'Upload #'.$batch->id" :description="$batch->file_name.' · '.$batch->scheme?->name.' · '.$batch->uploaded_by_name.' · '.$batch->created_at->format('d M Y H:i')">
    <x-slot:actions>
        <x-badge :color="$color[$batch->status] ?? 'slate'">{{ ucfirst($batch->status) }}</x-badge>
        <x-button :href="route('employees.bank-import.index', ['scheme' => $batch->scheme_id])" variant="secondary">All uploads</x-button>
        @if ($batch->status === 'staged')
            <x-confirm-action :action="route('employees.bank-import.discard', $batch)" title="Discard this upload?" confirm="Discard">
                <x-slot:trigger><x-button variant="secondary">Discard</x-button></x-slot:trigger>Nothing has been added. You can upload a corrected file.
            </x-confirm-action>
            @if ($batch->valid_rows > 0)
                <x-confirm-action :action="route('employees.bank-import.apply', $batch)" :title="'Add '.$batch->valid_rows.' bank accounts?'" confirm="Add accounts" variant="primary" phrase="APPLY">
                    <x-slot:trigger><x-button>Add {{ $batch->valid_rows }} {{ Str::plural('account', $batch->valid_rows) }}</x-button></x-slot:trigger>
                    Only the valid rows are added. An employee's first account becomes active. @if ($batch->error_rows)The {{ $batch->error_rows }} rows with errors are skipped: fix them and upload them again. @endif
                </x-confirm-action>
            @endif
        @endif
    </x-slot:actions>
</x-page-header>

@error('batch')<x-alert type="warning" class="mb-4">{{ $message }}</x-alert>@enderror

<div class="mb-6 grid gap-4 sm:grid-cols-4">
    <x-stat-card label="Rows with bank details" :value="number_format($batch->total_rows)" />
    <x-stat-card :label="$batch->status === 'applied' ? 'Added' : 'Valid'" :value="number_format($batch->status === 'applied' ? $batch->applied_rows : $batch->valid_rows)" />
    <x-stat-card label="With errors" :value="number_format($batch->error_rows)" />
    <x-stat-card label="Skipped (not filled)" :value="number_format($batch->skipped_rows)" />
</div>

<x-card title="Rows" :padding="false">
    <x-slot:actions>
        <div class="flex flex-wrap gap-1 text-xs">
            <a href="{{ route('employees.bank-import.show', $batch) }}" @class(['rounded px-2 py-1', 'bg-brand-50 font-medium text-brand-800' => ! $status, 'hover:bg-slate-100' => $status])>All</a>
            @foreach (['error' => 'Errors', 'valid' => 'Valid', 'applied' => 'Added'] as $k => $t)
                <a href="{{ route('employees.bank-import.show', [$batch, 'status' => $k]) }}" @class(['rounded px-2 py-1', 'bg-brand-50 font-medium text-brand-800' => $status === $k, 'hover:bg-slate-100' => $status !== $k])>{{ $t }}</a>
            @endforeach
        </div>
    </x-slot:actions>
    <x-table>
        <x-slot:head>
            <tr><th class="px-5 py-3 font-medium">Row</th><th class="px-5 py-3 font-medium">Employee</th><th class="px-5 py-3 font-medium">Bank / branch</th>
                <th class="px-5 py-3 font-medium">Account</th><th class="px-5 py-3 font-medium">Result</th></tr>
        </x-slot:head>
        @forelse ($rows as $r)
            @php $d = $r->data; @endphp
            <tr>
                <td class="px-5 py-3 text-slate-500">{{ $r->row_no }}</td>
                <td class="px-5 py-3"><span class="font-medium text-slate-900">{{ $d['employee_name'] ?: '—' }}</span><p class="text-xs text-slate-500">{{ $d['employee_no'] }}</p></td>
                <td class="px-5 py-3"><span class="font-mono text-xs">{{ $d['bank_code'] }} / {{ $d['branch_code'] }}</span><p class="text-xs text-slate-500">{{ collect([$d['bank_name'], $d['branch_name']])->filter()->implode(' · ') }}</p></td>
                <td class="px-5 py-3"><span class="font-mono text-xs">{{ $d['account_last4'] !== '' ? '•••• '.$d['account_last4'] : '—' }}</span><p class="text-xs text-slate-500">{{ $d['account_holder_name'] }}</p></td>
                <td class="px-5 py-3">
                    <x-badge :color="$rowColor[$r->status] ?? 'slate'">{{ $r->status === 'applied' ? 'Added' : ucfirst($r->status) }}</x-badge>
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
@endsection

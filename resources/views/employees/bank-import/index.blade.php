@extends('layouts.app')
@section('title', 'Bank account upload')

@section('content')
@php $color = ['staged' => 'amber', 'applied' => 'green', 'discarded' => 'slate']; @endphp
<x-page-header title="Bank account upload" description="Choose a scheme, download its sheet, fill in the bank details, upload it, review the result and confirm.">
    <x-slot:actions><x-button :href="route('employees.index')" variant="secondary">Employees</x-button></x-slot:actions>
</x-page-header>

<div class="space-y-6">
    <x-card>
        <form method="GET" action="{{ route('employees.bank-import.index') }}" class="flex flex-wrap items-end gap-3">
            <div class="w-64"><x-combobox name="scheme" label="Scheme" :options="$schemes->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->values()" :value="$scheme?->id"
                @change="$nextTick(() => $root.closest('form').requestSubmit())" /></div>
            <x-button type="submit" variant="secondary">Show</x-button>
        </form>
    </x-card>

    @if ($scheme)
        <div class="grid gap-6 lg:grid-cols-2">
            <x-card title="1. Download the sheet">
                <p class="text-sm text-slate-600">One row for each active employee of {{ $scheme->name }}, with employee number and name filled in. The Banks sheet lists the bank and branch codes.</p>
                <x-button :href="route('employees.bank-import.template', ['scheme' => $scheme->id])" variant="secondary" class="mt-4" data-no-loading>Download the Excel sheet</x-button>
            </x-card>
            <x-card title="2. Upload the filled sheet">
                <form method="POST" action="{{ route('employees.bank-import.upload') }}" enctype="multipart/form-data" class="space-y-3">
                    @csrf
                    <input type="hidden" name="scheme" value="{{ $scheme->id }}">
                    <input type="file" name="file" accept=".xlsx" required class="block w-full text-sm text-slate-700 file:mr-3 file:rounded-md file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-800">
                    @error('file')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <x-button type="submit">Upload and check</x-button>
                    <p class="text-xs text-slate-500">Up to {{ config('bank.import_max_rows') }} rows. Rows without bank details are skipped. Nothing is added until you confirm.</p>
                </form>
            </x-card>
        </div>
    @endif

    <x-card title="Uploads" :padding="false">
        <x-table>
            <x-slot:head>
                <tr><th class="px-5 py-3 font-medium">#</th><th class="px-5 py-3 font-medium">File</th><th class="px-5 py-3 font-medium">Scheme</th><th class="px-5 py-3 font-medium">By</th>
                    <th class="px-5 py-3 text-right font-medium">Rows</th><th class="px-5 py-3 text-right font-medium">Valid</th><th class="px-5 py-3 text-right font-medium">Errors</th>
                    <th class="px-5 py-3 text-right font-medium">Added</th><th class="px-5 py-3 font-medium">Status</th><th class="px-5 py-3"></th></tr>
            </x-slot:head>
            @forelse ($batches as $b)
                <tr>
                    <td class="px-5 py-3 font-medium text-slate-900">#{{ $b->id }}</td>
                    <td class="px-5 py-3">{{ $b->file_name }}<p class="text-xs text-slate-500">{{ $b->created_at->format('d M Y H:i') }}</p></td>
                    <td class="px-5 py-3 text-slate-600">{{ $b->scheme?->name }}</td>
                    <td class="px-5 py-3 text-slate-600">{{ $b->uploaded_by_name }}</td>
                    <td class="px-5 py-3 text-right">{{ $b->total_rows }}</td><td class="px-5 py-3 text-right">{{ $b->valid_rows }}</td><td class="px-5 py-3 text-right">{{ $b->error_rows }}</td><td class="px-5 py-3 text-right">{{ $b->applied_rows }}</td>
                    <td class="px-5 py-3"><x-badge :color="$color[$b->status] ?? 'slate'">{{ ucfirst($b->status) }}</x-badge></td>
                    <td class="px-5 py-3 text-right"><x-button :href="route('employees.bank-import.show', $b)" variant="ghost" size="sm">Open</x-button></td>
                </tr>
            @empty
                <tr><td colspan="10" class="px-5 py-10 text-center text-slate-500">No uploads yet.</td></tr>
            @endforelse
        </x-table>
        @if ($batches->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $batches->links() }}</div>@endif
    </x-card>
</div>
@endsection

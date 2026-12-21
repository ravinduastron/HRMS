@extends('layouts.app')
@section('title', 'Import salary set-up')

@section('content')
@php $color = ['staged' => 'amber', 'applied' => 'green', 'discarded' => 'slate']; @endphp
<x-page-header title="Import salary set-up from Excel" description="Download the sheet of a scheme, choose the structure and fill in the starting amounts per employee, upload it, review the result and confirm.">
    <x-slot:actions><x-button :href="route('salary-setup.index')" variant="secondary">All set-ups</x-button></x-slot:actions>
</x-page-header>

<div class="space-y-6">
    <x-card>
        <form method="GET" action="{{ route('salary-setup.import.index') }}" class="flex flex-wrap items-end gap-3">
            <div class="w-64"><x-combobox name="scheme" label="Scheme" :options="$schemes->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->values()" :value="$scheme?->id" /></div>
            <x-input name="date" type="date" label="Effective from" :value="$date->toDateString()" required />
            <x-button type="submit" variant="secondary">Choose</x-button>
        </form>
    </x-card>

    @if (! $scheme)
        <x-alert type="warning">No schemes are allocated to you.</x-alert>
    @else
        <div class="grid gap-6 lg:grid-cols-2">
            <x-card title="1. Download the sheet">
                <form method="GET" action="{{ route('salary-setup.import.template') }}" data-no-loading class="space-y-3">
                    <input type="hidden" name="scheme" value="{{ $scheme->id }}">
                    <p class="text-sm text-slate-600">One row per employee of {{ $scheme->name }} who has no salary yet ({{ $waiting }} now), with a Structure drop-down, one column per amount a structure carries and a "taxable" column next to components that take a fixed taxable amount. A blank cell uses the structure's default. Here a fixed amount with no default must be filled; on the New set-up screen it may stay blank.</p>
                    <div><x-combobox name="structure_id" label="Fill the Structure column with" :options="$structures->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->values()" empty="Leave it empty" /></div>
                    <x-button type="submit" variant="secondary">Download the Excel sheet</x-button>
                </form>
            </x-card>
            <x-card title="2. Upload the filled sheet">
                <form method="POST" action="{{ route('salary-setup.import.upload') }}" enctype="multipart/form-data" class="space-y-3">
                    @csrf
                    <input type="hidden" name="scheme" value="{{ $scheme->id }}"><input type="hidden" name="effective_from" value="{{ $date->toDateString() }}">
                    <x-input name="reason" label="Reason" :value="old('reason')" required placeholder="e.g. Initial salary set-up" />
                    <p class="text-sm text-slate-600">Effective from <span class="font-medium text-slate-900">{{ $date->format('d M Y') }}</span> (change it above).</p>
                    <input type="file" name="file" accept=".xlsx" required class="block w-full text-sm text-slate-700 file:mr-3 file:rounded-md file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-800">
                    @error('file')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    @error('rows')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    @error('reason')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <x-button type="submit">Upload and check</x-button>
                    <p class="text-xs text-slate-500">The file is checked row by row first; nothing changes until you confirm. The sheet only works for {{ $scheme->name }}.</p>
                </form>
            </x-card>
        </div>
    @endif

    <x-card title="Recent uploads" :padding="false">
        <x-table>
            <x-slot:head>
                <tr><th class="px-5 py-3 font-medium">#</th><th class="px-5 py-3 font-medium">File</th><th class="px-5 py-3 font-medium">Scheme</th><th class="px-5 py-3 font-medium">Effective from</th>
                    <th class="px-5 py-3 text-right font-medium">Rows</th><th class="px-5 py-3 text-right font-medium">Errors</th><th class="px-5 py-3 font-medium">Status</th><th class="px-5 py-3"></th></tr>
            </x-slot:head>
            @forelse ($batches as $b)
                <tr>
                    <td class="px-5 py-3 font-medium text-slate-900">#{{ $b->id }}</td>
                    <td class="px-5 py-3">{{ $b->file_name }}<p class="text-xs text-slate-500">{{ $b->created_by_name }} · {{ $b->created_at->format('d M Y H:i') }}</p></td>
                    <td class="px-5 py-3">{{ $b->scheme->name }}</td>
                    <td class="whitespace-nowrap px-5 py-3">{{ $b->effective_from->format('d M Y') }}</td>
                    <td class="px-5 py-3 text-right">{{ $b->total_rows }}</td><td class="px-5 py-3 text-right">{{ $b->error_rows }}</td>
                    <td class="px-5 py-3"><x-badge :color="$color[$b->status] ?? 'slate'">{{ \App\Models\SalarySetupBatch::STATUSES[$b->status] ?? $b->status }}</x-badge></td>
                    <td class="px-5 py-3 text-right"><x-button :href="route('salary-setup.show', $b)" variant="ghost" size="sm">Open</x-button></td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-5 py-10 text-center text-slate-500">No uploads yet.</td></tr>
            @endforelse
        </x-table>
    </x-card>
</div>
@endsection

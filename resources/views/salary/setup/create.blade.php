@extends('layouts.app')
@section('title', 'New salary set-up')

@section('content')
@php $input = 'block w-28 rounded-md border border-slate-300 bg-white px-2 py-1.5 text-right text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600'; @endphp
<x-page-header title="New salary set-up" description="Assign one structure to employees who have no salary yet and, if you wish, give each of them starting amounts. A blank cell keeps the structure's default; a fixed amount with no default may stay blank and be set later.">
    <x-slot:actions><x-button :href="route('salary-setup.index')" variant="secondary">All set-ups</x-button></x-slot:actions>
</x-page-header>

<div class="space-y-6">
    <x-card>
        <form method="GET" action="{{ route('salary-setup.create') }}" class="flex flex-wrap items-end gap-3">
            <div class="w-64"><x-combobox name="scheme" label="Scheme" :options="$schemes->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->values()" :value="$scheme?->id" /></div>
            <x-input name="date" type="date" label="Effective from" :value="$date->toDateString()" required />
            <x-button type="submit" variant="secondary">Show employees</x-button>
        </form>
    </x-card>

    @if (! $scheme)
        <x-alert type="warning">No schemes are allocated to you.</x-alert>
    @elseif ($structures->isEmpty())
        <x-alert type="warning">{{ $scheme->name }} has no active salary structure. Create one under Compensation > Salary structures first.</x-alert>
    @elseif ($employees->isEmpty())
        <x-alert type="info">Every active employee of {{ $scheme->name }} already has a salary.</x-alert>
    @else
        <form method="POST" action="{{ route('salary-setup.store') }}" class="space-y-6"
            x-data="{ structure: @js((string) old('structure_id')), structures: @js($cfg), q: '', fillVals: {},
                cols() {
                    const out = [];
                    for (const l of (this.structures[this.structure]?.lines ?? [])) {
                        out.push({ kind: 'amounts', id: l.id, label: l.code, hint: l.name + (l.variable ? ' (variable)' : '') });
                        if (l.taxable) out.push({ kind: 'taxables', id: l.id, label: l.code + ' taxable', hint: 'Fixed taxable amount' });
                    }
                    return out;
                },
                problem() { return this.structures[this.structure]?.problem ?? null; },
                fill(col) {
                    const v = (this.fillVals[col] ?? '').trim();
                    this.$root.querySelectorAll('tr[data-emp]').forEach(r => {
                        if (r.hidden || !r.querySelector('[data-check]').checked) return;
                        const i = r.querySelector('input[data-col=&quot;' + col + '&quot;]');
                        if (i) i.value = v;
                    });
                } }">
            @csrf
            <input type="hidden" name="scheme" value="{{ $scheme->id }}"><input type="hidden" name="effective_from" value="{{ $date->toDateString() }}">
            <x-card title="Structure and reason">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><x-combobox name="structure_id" label="Salary structure" x-model="structure" :options="$structures->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->values()" :value="old('structure_id')" /></div>
                    <x-input name="reason" label="Reason" :value="old('reason')" required placeholder="e.g. Initial salary set-up" />
                </div>
                <p class="mt-3 text-sm text-slate-600">Effective from <span class="font-medium text-slate-900">{{ $date->format('d M Y') }}</span> (change it above).</p>
                <p x-show="problem()" x-cloak class="mt-2 text-sm text-red-600" x-text="problem()"></p>
                @error('structure_id')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                @error('reason')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
            </x-card>

            <x-card :title="'Employees without a salary ('.$employees->count().')'" :padding="false">
                <div class="flex flex-wrap items-center gap-3 border-b border-slate-200 p-4">
                    <input type="search" x-model="q" placeholder="Search by number or name" class="block w-64 rounded-md border border-slate-300 px-3 py-2 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="size-4 accent-brand-700"
                        @change="$root.querySelectorAll('tr[data-emp]').forEach(r => { if (!r.hidden) r.querySelector('[data-check]').checked = $event.target.checked })"> Select all shown</label>
                    <p x-show="!structure" x-cloak class="text-sm text-slate-500">Choose a structure to enter amounts.</p>
                </div>
                <x-table>
                    <x-slot:head>
                        <tr>
                            <th class="w-10 px-5 py-3"></th><th class="px-5 py-3 font-medium">Employee No</th><th class="px-5 py-3 font-medium">Name</th>
                            <template x-for="c in cols()" x-bind:key="c.kind + c.id">
                                <th class="px-3 py-3 text-right font-medium" x-bind:title="c.hint">
                                    <span x-text="c.label"></span>
                                    <span class="mt-1 flex items-center justify-end gap-1 font-normal">
                                        <input type="text" inputmode="decimal" placeholder="all" x-model="fillVals[c.kind + '-' + c.id]" class="block w-20 rounded border border-slate-300 bg-white px-1.5 py-1 text-right text-xs">
                                        <button type="button" @click="fill(c.kind + '-' + c.id)" class="text-xs font-medium text-brand-700 hover:underline" title="Set this value for the ticked employees (empty clears)">Set</button>
                                    </span>
                                </th>
                            </template>
                        </tr>
                    </x-slot:head>
                    @foreach ($employees as $e)
                        @php $name = $e->display_name ?? $e->full_name ?? $e->employee_no; @endphp
                        <tr data-emp x-bind:hidden="q.trim() !== '' && !@js(mb_strtolower($e->employee_no.' '.$name)).includes(q.trim().toLowerCase())">
                            <td class="px-5 py-3"><input type="checkbox" data-check name="employee_ids[]" value="{{ $e->id }}" @checked(in_array($e->id, array_map('intval', (array) old('employee_ids', [])), true)) class="size-4 accent-brand-700"></td>
                            <td class="px-5 py-3 font-mono text-xs">{{ $e->employee_no }}</td><td class="px-5 py-3">{{ $name }}</td>
                            <template x-for="c in cols()" x-bind:key="c.kind + c.id">
                                <td class="px-3 py-2 text-right">
                                    <input type="text" inputmode="decimal" placeholder="default" autocomplete="off" class="{{ $input }}"
                                        x-bind:name="c.kind + '[{{ $e->id }}][' + c.id + ']'" x-bind:data-col="c.kind + '-' + c.id">
                                </td>
                            </template>
                        </tr>
                    @endforeach
                </x-table>
                @error('employee_ids')<p class="px-5 py-3 text-sm text-red-600">{{ $message }}</p>@enderror
                @error('rows')<p class="px-5 py-3 text-sm text-red-600">{{ $message }}</p>@enderror
                @foreach ($errors->getMessages() as $key => $messages)
                    @if (str_starts_with($key, 'amounts') || str_starts_with($key, 'taxables'))<p class="px-5 py-3 text-sm text-red-600">{{ $messages[0] }}</p>@endif
                @endforeach
            </x-card>
            <p class="text-sm text-slate-500">Only ticked employees are set up. Amounts: 0 or more, up to 2 decimals. The review page checks every cell and nothing changes until you confirm.</p>
            <x-button type="submit">Preview</x-button>
        </form>
    @endif
</div>
@endsection

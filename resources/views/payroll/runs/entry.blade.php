@extends('layouts.app')
@section('title', 'Days & hours · '.$run->label())

@section('content')
@php $field = 'block rounded-md border border-slate-300 bg-white py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600'; @endphp
<x-page-header :title="'Days & hours: '.$run->label()" :description="$run->scheme->name.' · '.$run->period->label().' · '.$cfg['periodDays'].' calendar days. Daily-wage lines are paid rate × days to pay; hourly lines rate × hours to pay.'">
    <x-slot:actions><x-button :href="route('pay-runs.show', $run)" variant="secondary">Back to the run</x-button></x-slot:actions>
</x-page-header>

@if (! $run->isEditable())
    <x-alert type="info">This pay run is {{ strtolower(\App\Payroll\PayRunStatus::ALL[$run->status] ?? $run->status) }}, so days and hours can no longer be changed.</x-alert>
@else
<form method="POST" action="{{ route('pay-runs.entry.save', $run) }}" x-data="payRunEntry(@js($cfg))" class="space-y-6">
    @csrf
    <input type="hidden" name="entries_json" :value="entriesJson">

    <x-alert type="info">Monthly-rate staff can be left empty: they are paid the whole period, or from the joining date / to the last day if that falls inside it. Daily-wage staff <strong>must</strong> have days to pay, hourly staff hours to pay, before the run can be calculated. Zero is allowed.</x-alert>

    <x-card :title="$run->label()" :padding="false">
        <div class="flex flex-wrap items-end gap-3 border-b border-slate-200 p-4">
            <input type="search" x-model="q" placeholder="Find an employee" aria-label="Find an employee" class="{{ $field }} w-56">
            <select x-model="filter" aria-label="Show" class="{{ $field }} w-52">
                <option value="">All employees</option>
                <option value="daily">Daily wage</option>
                <option value="hourly">Hourly</option>
                <option value="missing">Days or hours still needed</option>
            </select>
            <p class="ml-auto pb-2 text-sm text-slate-500" x-text="filtered.length + ' of ' + rows.length + ' shown'"></p>
        </div>
        <div class="flex flex-wrap items-end gap-3 border-b border-slate-200 bg-slate-50 px-4 py-3">
            <label class="text-sm font-medium text-slate-700">Value for many employees
                <input type="text" x-model="bulk" inputmode="decimal" autocomplete="off" placeholder="e.g. 26" class="{{ $field }} mt-1.5 w-40 font-mono">
            </label>
            <x-button variant="secondary" @click="fill('days')" x-bind:disabled="!bulkOk('days') || selectedShown === 0">Set days for selected (<span x-text="selectedShown"></span>)</x-button>
            <x-button variant="secondary" @click="fill('hours')" x-bind:disabled="!bulkOk('hours') || selectedShown === 0">Set hours for selected</x-button>
            <p class="pb-2 text-xs text-slate-500">Tick the employees first (or "select all shown"). This only fills the boxes; nothing is saved until you press Save.</p>
        </div>
        <x-table>
            <x-slot:head>
                <tr>
                    <th class="w-10 px-5 py-3"><input type="checkbox" :checked="allShown" @change="toggleShown($event.target.checked)" class="size-4 accent-brand-700" aria-label="Select all shown employees"></th>
                    <th class="px-5 py-3 font-medium">Employee</th><th class="px-5 py-3 font-medium">Pay basis</th>
                    <th class="px-5 py-3 font-medium">Days to pay</th><th class="px-5 py-3 font-medium">Hours to pay</th>
                </tr>
            </x-slot:head>
            <template x-for="r in filtered" :key="r.id">
                <tr>
                    <td class="px-5 py-2.5"><input type="checkbox" x-model="r.selected" class="size-4 accent-brand-700" :aria-label="'Select ' + r.name"></td>
                    <td class="px-5 py-2.5"><span class="font-medium text-slate-900" x-text="r.name"></span>
                        <span x-show="r.hold" class="ml-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-inset ring-amber-600/20">On hold</span>
                        <p class="text-xs text-slate-500" x-text="r.no + (r.dept ? ' · ' + r.dept : '')"></p></td>
                    <td class="px-5 py-2.5 text-xs text-slate-600">
                        <span x-show="r.noSalary" class="text-red-700">No salary</span>
                        <span x-show="r.daily">Daily wage </span><span x-show="r.hourly">Hourly </span>
                        <span x-show="!r.daily && !r.hourly && !r.noSalary">Monthly</span>
                    </td>
                    <td class="px-5 py-2.5">
                        <input type="text" x-model="r.days" inputmode="decimal" autocomplete="off" :aria-label="'Days to pay for ' + r.name" :placeholder="r.daily ? 'Needed' : 'Default ' + r.defaultDays"
                            :class="badDays(r) ? 'border-red-400' : (r.daily && blank(r.days) ? 'border-amber-400' : 'border-slate-300')"
                            class="block w-full max-w-36 rounded-md border bg-white px-3 py-2 font-mono text-sm shadow-xs focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600">
                        <p x-show="badDays(r)" x-cloak class="mt-1 text-xs text-red-600" x-text="'0 to ' + cfg.periodDays + ', up to 2 decimals'"></p>
                    </td>
                    <td class="px-5 py-2.5">
                        <input type="text" x-model="r.hours" inputmode="decimal" autocomplete="off" :aria-label="'Hours to pay for ' + r.name" :placeholder="r.hourly ? 'Needed' : '—'"
                            :class="badHours(r) ? 'border-red-400' : (r.hourly && blank(r.hours) ? 'border-amber-400' : 'border-slate-300')"
                            class="block w-full max-w-36 rounded-md border bg-white px-3 py-2 font-mono text-sm shadow-xs focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600">
                        <p x-show="badHours(r)" x-cloak class="mt-1 text-xs text-red-600">0 to 744, up to 2 decimals</p>
                    </td>
                </tr>
            </template>
            <tr x-show="filtered.length === 0" x-cloak><td colspan="5" class="px-5 py-10 text-center text-slate-500">No employee matches.</td></tr>
        </x-table>
    </x-card>

    <div class="flex items-center justify-end gap-4">
        <p x-show="invalid > 0" x-cloak class="text-sm text-red-600" x-text="invalid + ' value(s) are not valid.'"></p>
        <p class="text-sm text-slate-500" x-text="changedCount + ' employee(s) changed'"></p>
        <x-button type="submit" x-bind:disabled="changedCount === 0 || invalid > 0">Save</x-button>
    </div>
</form>

<script>
    document.addEventListener('alpine:init', () => {
        Alpine.data('payRunEntry', (cfg) => ({
            cfg: cfg, q: '', filter: '', bulk: '',
            rows: cfg.rows.map((r) => Object.assign({}, r, { selected: false, origDays: r.days, origHours: r.hours, s: (r.no + ' ' + r.name + ' ' + r.dept).toLowerCase() })),
            clean(v) { return String(v == null ? '' : v).replace(/[, ]/g, ''); },
            blank(v) { return this.clean(v) === ''; },
            okNum(v, max) { const s = this.clean(v); return /^\d{1,4}(\.\d{1,2})?$/.test(s) && Number(s) <= max; },
            badDays(r) { return !this.blank(r.days) && !this.okNum(r.days, this.cfg.periodDays); },
            badHours(r) { return !this.blank(r.hours) && !this.okNum(r.hours, 744); },
            norm(v) { return this.blank(v) ? '' : Number(this.clean(v)).toFixed(2); },
            same(a, b) { return this.norm(a) === this.norm(b); },
            changed(r) { return !this.same(r.days, r.origDays) || !this.same(r.hours, r.origHours); },
            get changedCount() { return this.rows.filter((r) => this.changed(r)).length; },
            get invalid() { return this.rows.filter((r) => this.badDays(r) || this.badHours(r)).length; },
            get entriesJson() {
                const o = {};
                this.rows.filter((r) => this.changed(r)).forEach((r) => { o[r.id] = { days: this.clean(r.days), hours: this.clean(r.hours) }; });
                return JSON.stringify(o);
            },
            get filtered() {
                const q = this.q.trim().toLowerCase();
                return this.rows.filter((r) => (!q || r.s.includes(q))
                    && (this.filter === '' || (this.filter === 'daily' && r.daily) || (this.filter === 'hourly' && r.hourly)
                        || (this.filter === 'missing' && ((r.daily && this.blank(r.days)) || (r.hourly && this.blank(r.hours))))));
            },
            get selectedShown() { return this.filtered.filter((r) => r.selected).length; },
            get allShown() { const f = this.filtered; return f.length > 0 && f.every((r) => r.selected); },
            toggleShown(on) { this.filtered.forEach((r) => { r.selected = on; }); },
            bulkOk(kind) { return !this.blank(this.bulk) && this.okNum(this.bulk, kind === 'days' ? this.cfg.periodDays : 744); },
            fill(kind) { if (!this.bulkOk(kind)) return; const v = this.norm(this.bulk); this.filtered.filter((r) => r.selected).forEach((r) => { r[kind] = v; }); },
        }));
    });
</script>
@endif
@endsection

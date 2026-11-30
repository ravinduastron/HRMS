{{-- Employee picker for create and add. Must sit inside a <form>. Vars: $cfg = ['mode', 'allowAll', 'rows' => [id, no, name, dept, note]]. Posts scope and employee_ids_json. --}}
@php $field = 'block rounded-md border border-slate-300 bg-white py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600'; @endphp
<div x-data="payRunPicker(@js($cfg))" class="space-y-6">
    <input type="hidden" name="scope" :value="mode">
    <input type="hidden" name="employee_ids_json" :value="idsJson">
    <x-card title="Employees" :padding="false">
        @if ($cfg['allowAll'])
            <div class="flex flex-wrap gap-3 border-b border-slate-200 p-4">
                <label class="flex items-center gap-2 rounded-md border border-slate-200 px-3 py-2 text-sm"><input type="radio" value="all" x-model="mode" class="size-4 accent-brand-700"> All available payroll employees (<span x-text="rows.length"></span>)</label>
                <label class="flex items-center gap-2 rounded-md border border-slate-200 px-3 py-2 text-sm"><input type="radio" value="selected" x-model="mode" class="size-4 accent-brand-700"> Only the employees I tick</label>
            </div>
        @endif
        <div x-show="mode === 'selected'" x-cloak>
            <div class="flex flex-wrap items-end gap-3 border-b border-slate-200 p-4">
                <input type="search" x-model="q" placeholder="Find an employee" aria-label="Find an employee" class="{{ $field }} w-64">
                <select x-model="dept" aria-label="Department" class="{{ $field }} w-56">
                    <option value="">All departments</option>
                    <template x-for="d in departments" :key="d"><option :value="d" x-text="d"></option></template>
                </select>
                <p class="ml-auto pb-2 text-sm text-slate-500" x-text="filtered.length + ' shown, ' + selectedCount + ' selected'"></p>
            </div>
            <x-table>
                <x-slot:head>
                    <tr>
                        <th class="w-10 px-5 py-3"><input type="checkbox" :checked="allShown" @change="toggleShown($event.target.checked)" class="size-4 accent-brand-700" aria-label="Select all shown employees"></th>
                        <th class="px-5 py-3 font-medium">Employee</th><th class="px-5 py-3 font-medium">Department</th><th class="px-5 py-3 font-medium">In this period</th>
                    </tr>
                </x-slot:head>
                <template x-for="r in filtered" :key="r.id">
                    <tr>
                        <td class="px-5 py-2.5"><input type="checkbox" x-model="r.selected" class="size-4 accent-brand-700" :aria-label="'Select ' + r.name"></td>
                        <td class="px-5 py-2.5"><span class="font-medium text-slate-900" x-text="r.name"></span><p class="text-xs text-slate-500" x-text="r.no"></p></td>
                        <td class="px-5 py-2.5 text-sm text-slate-600" x-text="r.dept || '—'"></td>
                        <td class="px-5 py-2.5 text-sm text-slate-600" x-text="r.note || 'Whole period'"></td>
                    </tr>
                </template>
                <tr x-show="filtered.length === 0" x-cloak><td colspan="4" class="px-5 py-10 text-center text-slate-500">No employee matches.</td></tr>
            </x-table>
        </div>
        <p x-show="mode === 'all'" class="px-5 py-4 text-sm text-slate-500">Every employee listed as available is put in the run. You can add or remove employees later while the run is not approved.</p>
    </x-card>
    <div class="flex items-center justify-end gap-4">
        <p class="text-sm text-slate-500" x-text="mode === 'all' ? rows.length + ' employee(s) will be added' : selectedCount + ' employee(s) selected'"></p>
        <x-button type="submit" x-bind:disabled="!ready">{{ $submit }}</x-button>
    </div>
</div>
<script>
    document.addEventListener('alpine:init', () => {
        Alpine.data('payRunPicker', (cfg) => ({
            mode: cfg.mode, q: '', dept: '',
            rows: cfg.rows.map((r) => Object.assign({}, r, { selected: false, s: (r.no + ' ' + r.name + ' ' + r.dept).toLowerCase() })),
            get departments() { return Array.from(new Set(this.rows.map((r) => r.dept).filter(Boolean))).sort(); },
            get filtered() {
                const q = this.q.trim().toLowerCase();
                return this.rows.filter((r) => (!q || r.s.includes(q)) && (!this.dept || r.dept === this.dept));
            },
            get selectedCount() { return this.rows.filter((r) => r.selected).length; },
            get allShown() { const f = this.filtered; return f.length > 0 && f.every((r) => r.selected); },
            toggleShown(on) { this.filtered.forEach((r) => { r.selected = on; }); },
            get idsJson() { return this.mode === 'selected' ? JSON.stringify(this.rows.filter((r) => r.selected).map((r) => r.id)) : '[]'; },
            get ready() { return this.mode === 'all' ? this.rows.length > 0 : this.selectedCount > 0; },
        }));
    });
</script>

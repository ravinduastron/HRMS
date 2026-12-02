@extends('layouts.app')
@section('title', 'Cost center tree')

@section('content')
@php
    $user = auth()->user();
    $canManage = $user->can('cost-centers.manage') && $user->can('schemes.all');
    $max = config('costcenters.max_level');
    $groupMax = \App\Payroll\CostCenterTree::groupMaxLevel($max);
    $field = 'block w-full rounded-md border border-slate-300 bg-white py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600';
    $levelName = fn ($l) => config('costcenters.levels.'.$l, 'Level '.$l);
    $parents = collect($flat)->filter(fn ($f) => $f['node']['is_active'] && $f['node']['level'] < $groupMax);
@endphp
<x-page-header title="Cost center tree" description="Groups ({{ $groupMax }} levels at most) with cost centers placed under them. A full path has at most {{ $max }} levels, for example 1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen.">
    <x-slot:actions>
        <x-button :href="route('cost-centers.index')" variant="secondary">Cost centers</x-button>
        @can('cost-centers.assign')<x-button :href="route('cost-centers.assign')" variant="secondary">Assign to employees</x-button>@endcan
    </x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @if ($unassigned > 0)
        <x-alert type="warning">{{ $unassigned }} payroll employee(s) have no cost center yet. A pay run cannot be made for them until one is assigned.</x-alert>
    @endif

    @if ($canManage)
        <x-card title="Add a group">
            <form method="POST" action="{{ route('cost-centers.nodes.store') }}" class="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @csrf
                <div class="space-y-1.5">
                    <label for="parent_id" class="block text-sm font-medium text-slate-700">Under</label>
                    <select id="parent_id" name="parent_id" class="{{ $field }}">
                        <option value="">Top level ({{ $levelName(1) }})</option>
                        @foreach ($parents as $f)
                            <option value="{{ $f['node']['id'] }}" @selected((string) old('parent_id') === (string) $f['node']['id'])>{{ str_repeat('— ', $f['depth']) }}{{ $f['node']['name'] }} (adds a {{ $levelName($f['node']['level'] + 1) }})</option>
                        @endforeach
                    </select>
                    @error('parent_id')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <x-input name="name" label="Name" :value="old('name')" required placeholder="e.g. 1-Field Force" />
                <div class="lg:pt-[1.625rem]"><x-button type="submit">Add group</x-button></div>
            </form>
            <p class="mt-3 text-xs text-slate-500">Then use "Place cost center" on a group to put a cost center under it. The same cost center can be placed under as many groups as needed.</p>
        </x-card>
    @endif

    <x-card :padding="false">
        <x-table>
            <x-slot:head>
                <tr>
                    <th class="px-5 py-3 font-medium">Group / cost center</th><th class="px-5 py-3 font-medium">Level</th>
                    <th class="px-5 py-3 text-right font-medium">Employees on it</th><th class="px-5 py-3 text-right font-medium">Employees incl. below</th>
                    <th class="px-5 py-3 font-medium">Status</th><th class="px-5 py-3 text-right font-medium">Actions</th>
                </tr>
            </x-slot:head>
            @forelse ($flat as $f)
                @php $n = $f['node']; $t = $totals[$n['id']] ?? ['direct' => 0, 'total' => 0]; @endphp
                <tr class="bg-slate-50/60">
                    <td class="py-3 pr-5 font-semibold text-slate-900" style="padding-left: {{ 1.25 + $f['depth'] * 1.75 }}rem">{{ $f['depth'] ? '└ ' : '' }}{{ $n['name'] }}</td>
                    <td class="px-5 py-3 text-slate-600">{{ $levelName($n['level']) }}</td>
                    <td class="px-5 py-3 text-right">{{ $t['direct'] }}</td>
                    <td class="px-5 py-3 text-right font-medium">{{ $t['total'] }}</td>
                    <td class="px-5 py-3"><x-badge :color="$n['is_active'] ? 'green' : 'slate'">{{ $n['is_active'] ? 'Active' : 'Inactive' }}</x-badge></td>
                    <td class="px-5 py-3">
                        @if ($canManage)
                            <div class="flex flex-wrap justify-end gap-1">
                                @if ($n['is_active'])
                                    <x-confirm-action :action="route('cost-centers.placements.store', $n['id'])" :title="'Place a cost center under '.$n['name']" confirm="Place" variant="primary">
                                        <x-slot:trigger><x-button variant="ghost" size="sm">Place cost center</x-button></x-slot:trigger>
                                        Choose the cost center. It can also be placed under other groups.
                                        <select name="cost_center_id" required class="{{ $field }} mt-3">
                                            <option value="">Choose…</option>
                                            @foreach ($costCenters as $c)<option value="{{ $c['id'] }}">{{ $c['name'] }} ({{ $c['code'] }})</option>@endforeach
                                        </select>
                                    </x-confirm-action>
                                @endif
                                <x-confirm-action :action="route('cost-centers.nodes.update', $n['id'])" method="PUT" :title="'Rename '.$n['name'].'?'" confirm="Rename" variant="primary">
                                    <x-slot:trigger><x-button variant="ghost" size="sm">Rename</x-button></x-slot:trigger>
                                    Finished pay runs keep the name they were calculated with.
                                    <input type="text" name="name" value="{{ $n['name'] }}" maxlength="100" required class="{{ $field }} mt-3">
                                </x-confirm-action>
                                <x-confirm-action :action="route('cost-centers.nodes.toggle', $n['id'])" method="PATCH" :title="($n['is_active'] ? 'Deactivate ' : 'Activate ').$n['name'].'?'"
                                    :confirm="$n['is_active'] ? 'Deactivate' : 'Activate'" :variant="$n['is_active'] ? 'danger' : 'primary'">
                                    <x-slot:trigger><x-button variant="ghost" size="sm">{{ $n['is_active'] ? 'Deactivate' : 'Activate' }}</x-button></x-slot:trigger>
                                    {{ $n['is_active'] ? 'Refused while it has active sub-groups or placed cost centers.' : 'It can be used again.' }}
                                </x-confirm-action>
                            </div>
                        @endif
                    </td>
                </tr>
                @foreach ($byNode[$n['id']] ?? [] as $p)
                    <tr>
                        <td class="py-2.5 pr-5 text-slate-800" style="padding-left: {{ 1.25 + ($f['depth'] + 1) * 1.75 }}rem">
                            <span class="{{ $p['is_active'] ? '' : 'text-slate-400 line-through' }}">• {{ $p['name'] }}</span> <span class="font-mono text-xs text-slate-500">{{ $p['code'] }}</span>
                        </td>
                        <td class="px-5 py-2.5 text-slate-500">Cost center</td>
                        <td class="px-5 py-2.5 text-right">{{ $p['count'] }}</td>
                        <td class="px-5 py-2.5"></td>
                        <td class="px-5 py-2.5"><x-badge :color="$p['is_active'] ? 'green' : 'slate'">{{ $p['is_active'] ? 'Active' : 'Removed' }}</x-badge></td>
                        <td class="px-5 py-2.5">
                            @if ($canManage)
                                <div class="flex justify-end">
                                    <x-confirm-action :action="route('cost-centers.placements.toggle', $p['id'])" method="PATCH" :title="($p['is_active'] ? 'Remove ' : 'Restore ').$p['name'].' from '.$n['name'].'?'"
                                        :confirm="$p['is_active'] ? 'Remove' : 'Restore'" :variant="$p['is_active'] ? 'danger' : 'primary'">
                                        <x-slot:trigger><x-button variant="ghost" size="sm">{{ $p['is_active'] ? 'Remove' : 'Restore' }}</x-button></x-slot:trigger>
                                        {{ $p['is_active'] ? 'Only this placement is removed; the cost center stays in its other places. Refused while employees are assigned here.' : 'It can be chosen for employees again.' }}
                                    </x-confirm-action>
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="6" class="px-5 py-10 text-center text-slate-500">No groups yet.@if ($canManage) Add the first one above.@endif</td></tr>
            @endforelse
        </x-table>
    </x-card>
</div>
@endsection

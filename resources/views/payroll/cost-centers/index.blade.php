@extends('layouts.app')
@section('title', 'Cost centers')

@section('content')
@php
    $user = auth()->user();
    $canManage = $user->can('cost-centers.manage') && $user->can('schemes.all');
    $field = 'block w-full rounded-md border border-slate-300 bg-white py-2 px-3 text-sm focus:outline-2 focus:-outline-offset-1 focus:outline-brand-600';
@endphp
<x-page-header title="Cost centers" description="The list of real cost centers, each with a unique code. A cost center can be placed under many groups of the tree; employees are assigned to one full path.">
    <x-slot:actions>
        <x-button :href="route('cost-centers.tree')" variant="secondary">Cost center tree</x-button>
        @can('cost-centers.assign')<x-button :href="route('cost-centers.assign')" variant="secondary">Assign to employees</x-button>@endcan
    </x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @if ($unassigned > 0)
        <x-alert type="warning">{{ $unassigned }} payroll employee(s) have no cost center yet. A pay run cannot be made for them until one is assigned.</x-alert>
    @endif

    @if ($canManage)
        <x-card title="Add a cost center">
            <form method="POST" action="{{ route('cost-centers.store') }}" class="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @csrf
                <x-input name="code" label="Code" :value="old('code')" required autocomplete="off" placeholder="e.g. DET-SAL" hint="Unique. Cannot be changed later." />
                <x-input name="name" label="Name" :value="old('name')" required placeholder="e.g. Detailmen & Salesmen" />
                <div class="lg:pt-[1.625rem]"><x-button type="submit">Add</x-button></div>
            </form>
            <p class="mt-3 text-xs text-slate-500">After adding, place it under one or more groups in the Cost center tree.</p>
        </x-card>
    @endif

    <x-card :padding="false">
        <x-table>
            <x-slot:head>
                <tr>
                    <th class="px-5 py-3 font-medium">Cost center</th><th class="px-5 py-3 font-medium">Code</th><th class="px-5 py-3 font-medium">Placed under</th>
                    <th class="px-5 py-3 text-right font-medium">Employees (all places)</th><th class="px-5 py-3 font-medium">Status</th><th class="px-5 py-3 text-right font-medium">Actions</th>
                </tr>
            </x-slot:head>
            @forelse ($costCenters as $c)
                @php $list = $paths[$c['id']] ?? []; $places = $totals[$c['id']]['places'] ?? 0; @endphp
                <tr>
                    <td class="px-5 py-3 align-top font-medium text-slate-900">{{ $c['name'] }}</td>
                    <td class="px-5 py-3 align-top font-mono text-xs">{{ $c['code'] }}</td>
                    <td class="px-5 py-3 align-top text-sm text-slate-600">
                        @if ($list)
                            <details>
                                <summary class="cursor-pointer">{{ $places }} {{ \Illuminate\Support\Str::plural('place', $places) }}</summary>
                                <ul class="mt-1 space-y-0.5 text-xs">
                                    @foreach ($list as $l)
                                        <li class="{{ $l['active'] ? '' : 'text-slate-400 line-through' }}">{{ $l['label'] }} <span class="text-slate-500">({{ $l['count'] }})</span></li>
                                    @endforeach
                                </ul>
                            </details>
                        @else
                            <span class="text-amber-700">Not placed yet</span>
                        @endif
                    </td>
                    <td class="px-5 py-3 text-right align-top">{{ $totals[$c['id']]['total'] ?? 0 }}</td>
                    <td class="px-5 py-3 align-top"><x-badge :color="$c['is_active'] ? 'green' : 'slate'">{{ $c['is_active'] ? 'Active' : 'Inactive' }}</x-badge></td>
                    <td class="px-5 py-3 align-top">
                        @if ($canManage)
                            <div class="flex justify-end gap-1">
                                <x-confirm-action :action="route('cost-centers.update', $c['id'])" method="PUT" :title="'Rename '.$c['name'].'?'" confirm="Rename" variant="primary">
                                    <x-slot:trigger><x-button variant="ghost" size="sm">Rename</x-button></x-slot:trigger>
                                    The code stays the same. Finished pay runs keep the name they were calculated with.
                                    <input type="text" name="name" value="{{ $c['name'] }}" maxlength="100" required class="{{ $field }} mt-3">
                                </x-confirm-action>
                                <x-confirm-action :action="route('cost-centers.toggle', $c['id'])" method="PATCH" :title="($c['is_active'] ? 'Deactivate ' : 'Activate ').$c['name'].'?'"
                                    :confirm="$c['is_active'] ? 'Deactivate' : 'Activate'" :variant="$c['is_active'] ? 'danger' : 'primary'">
                                    <x-slot:trigger><x-button variant="ghost" size="sm">{{ $c['is_active'] ? 'Deactivate' : 'Activate' }}</x-button></x-slot:trigger>
                                    {{ $c['is_active'] ? 'It can no longer be chosen. This is refused while it is still placed in the tree.' : 'It can be placed and chosen again.' }}
                                </x-confirm-action>
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-5 py-10 text-center text-slate-500">No cost centers yet.@if ($canManage) Add the first one above.@endif</td></tr>
            @endforelse
        </x-table>
    </x-card>
</div>
@endsection

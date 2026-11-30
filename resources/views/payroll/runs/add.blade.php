@extends('layouts.app')
@section('title', 'Add employees to '.$run->label())

@section('content')
<x-page-header :title="'Add employees to '.$run->label()" :description="$run->scheme->name.' · '.$run->period->label().'. Only employees who are not in another run of this period are listed.'">
    <x-slot:actions><x-button :href="route('pay-runs.show', $run)" variant="secondary">Back to the run</x-button></x-slot:actions>
</x-page-header>

<div class="space-y-6">
    @if ($run->status !== 'draft')
        <x-alert type="info">Adding employees makes the calculation out of date, so the run goes back to draft.</x-alert>
    @endif
    @if ($outside > 0)
        <x-alert type="info">{{ $outside }} payroll employee(s) were not employed in this period and are not listed.</x-alert>
    @endif
    @if (count($cfg['rows']) === 0)
        <x-alert type="warning">There is no employee left to add for this period.</x-alert>
    @else
        <form method="POST" action="{{ route('pay-runs.add.store', $run) }}">
            @csrf
            @include('payroll.runs._picker_list', ['submit' => 'Add to the run'])
        </form>
    @endif
</div>
@endsection

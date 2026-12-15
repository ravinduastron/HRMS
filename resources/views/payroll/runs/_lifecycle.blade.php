{{-- Review / approve / lock card. Vars: $run (with period, account). Included from payroll/runs/show.blade.php. --}}
@php
    $lcSvc = app(\App\Services\PayRunLifecycleService::class);
    $lcStep = \App\Payroll\PayRunStatus::STEP_FROM[$run->status] ?? null;
    $lcChk = $lcStep ? $lcSvc->checks($run, $lcStep, auth()->user()) : null;
    $lcPerm = ['review' => 'pay-runs.review', 'approve' => 'pay-runs.approve', 'lock' => 'pay-runs.lock'];
    $lcText = [
        'review' => ['Review this pay run?', 'Mark as reviewed', 'You confirm you have gone through the results, errors and warnings. Any later change sends the run back to draft.', 'REVIEW'],
        'approve' => ['Approve this pay run?', 'Approve', 'After approval the results cannot change and the run can no longer be cancelled. Only payment holds remain possible.', 'APPROVE'],
        'lock' => ['Lock this pay run?', 'Lock pay run', 'The loan and hire purchase installments of this run are recorded as deducted, the pay period is locked and the paying account is saved on the run. This cannot be undone.', 'LOCK'],
    ];
    $lcSteps = [['Calculated', $run->calculated_at, $run->calculated_by_name], ['Reviewed', $run->reviewed_at, $run->reviewed_by_name], ['Approved', $run->approved_at, $run->approved_by_name], ['Locked', $run->locked_at, $run->locked_by_name]];
@endphp
@if ($run->status !== 'cancelled' && $run->calculated_at)
<x-card title="Review, approval and lock">
    <ol class="grid gap-3 text-sm sm:grid-cols-4">
        @foreach ($lcSteps as [$name, $at, $who])
            <li class="rounded-md border px-3 py-2 {{ $at ? 'border-emerald-200 bg-emerald-50' : 'border-slate-200' }}">
                <p class="font-medium {{ $at ? 'text-emerald-800' : 'text-slate-500' }}">{{ $name }}</p>
                <p class="text-xs text-slate-500">{{ $at ? $at->format('d M Y H:i').' · '.($who ?? 'System') : 'Not yet' }}</p>
            </li>
        @endforeach
    </ol>

    @if ($run->status === 'draft')
        <p class="mt-4 text-sm text-slate-600">The run changed after it was calculated. Recalculate it to continue.</p>
    @elseif ($lcStep)
        <div class="mt-4 space-y-2 text-sm">
            @foreach ($lcChk['blocking'] as $b)<x-alert type="error">{{ $b }}</x-alert>@endforeach
            @foreach ($lcChk['notes'] as $n)<x-alert type="info">{{ $n }}</x-alert>@endforeach
            @if (! $lcChk['blocking'])<p class="text-emerald-700">Ready to {{ $lcStep }}.</p>@endif
        </div>
        @can($lcPerm[$lcStep])
            @if (! $lcChk['blocking'])
                <div class="mt-4">
                    <x-confirm-action :action="route('pay-runs.'.$lcStep, $run)" :title="$lcText[$lcStep][0]" :confirm="$lcText[$lcStep][1]" variant="primary" :phrase="$lcText[$lcStep][3]">
                        <x-slot:trigger><x-button>{{ $lcText[$lcStep][1] }}</x-button></x-slot:trigger>
                        {{ $lcText[$lcStep][2] }}
                    </x-confirm-action>
                </div>
            @endif
        @else
            <p class="mt-4 text-xs text-slate-500">You do not have the permission to {{ $lcStep }} a pay run.</p>
        @endcan
    @elseif ($run->status === 'locked')
        <p class="mt-4 text-sm text-slate-600">{{ $run->recorded_loan_installments }} loan and {{ $run->recorded_hp_installments }} hire purchase installment(s) were recorded as deducted.
            @if ($run->account_snapshot) Paying account: {{ $run->account_snapshot['name'] }} ({{ $run->account_snapshot['bank'] }}, {{ $run->account_snapshot['branch'] }}, ending {{ $run->account_snapshot['last4'] }}).@endif</p>
    @endif
</x-card>
@endif

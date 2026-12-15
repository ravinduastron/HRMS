<?php

return [
    // Variance check against the same employee's previous run: flagged when net pay changed by MORE than this percentage
    // AND by at least the minimum amount (so small pay does not flag on a few rupees).
    'variance_percent' => 10,
    'variance_min_amount' => '1000',

    // Only a run whose pay period ended within this many days before the current period started counts as "previous".
    'variance_lookback_days' => 120,

    // true = the person who approves a run must be a different person from the one who reviewed it.
    // false = the same person may review and approve (a user with both permissions can do both).
    'approver_differs_from_reviewer' => env('PAYRUN_SEPARATE_APPROVER', false),
];

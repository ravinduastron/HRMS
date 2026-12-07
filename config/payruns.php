<?php

return [
    // Variance check against the same employee's previous run: flagged when net pay changed by MORE than this percentage
    // AND by at least the minimum amount (so small pay does not flag on a few rupees).
    'variance_percent' => 10,
    'variance_min_amount' => '1000',

    // Only a run whose pay period ended within this many days before the current period started counts as "previous".
    'variance_lookback_days' => 120,
];

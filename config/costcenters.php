<?php

return [
    // Levels in a FULL path: the group levels plus the cost center on the end.
    // 3 = groups of up to 2 levels, then the cost center (1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen).
    'max_level' => 3,

    // Fixed names of the levels, shown on the screens and in reports. The last level is the cost center itself.
    'levels' => [1 => 'Division', 2 => 'Department', 3 => 'Cost center'],

    // Between the levels of a path: 1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen
    'separator' => ' > ',
];

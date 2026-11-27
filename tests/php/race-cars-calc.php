<?php
require_once __DIR__ . '/../../www/lib/race_cars_calc.php';

function raceCarsCalcNormalize($result) {
    ksort($result);
    return $result;
}

// race_cars_calc(array $cars, int $rate, bool $charge): [user_id => int]
$cases = [
    'two cars, everyone pays equal share, driver gets nothing' => [
        [
            ['driver_user' => 1, 'created_by' => 1, 'km' => 100, 'people' => [
                ['user' => 2, 'added_by' => 1],
                ['user' => 3, 'added_by' => 1],
            ]],
            ['driver_user' => 4, 'created_by' => 4, 'km' => 50, 'people' => [
                ['user' => 5, 'added_by' => 4],
            ]],
        ],
        4, true,
        // total = (100 + 50) * 4 = 600, N = 5, share = 120
        [1 => -120, 2 => -120, 3 => -120, 4 => -120, 5 => -120],
    ],
    'external passenger doubles the share of who added them' => [
        [['driver_user' => 1, 'created_by' => 1, 'km' => 90, 'people' => [
            ['user' => 2, 'added_by' => 2],
            ['user' => null, 'added_by' => 2],
        ]]],
        4, true,
        // total = 360, N = 3, share = 120
        [1 => -120, 2 => -240],
    ],
    'external driver is charged to the car creator' => [
        [['driver_user' => null, 'created_by' => 7, 'km' => 100, 'people' => [
            ['user' => 8, 'added_by' => 8],
        ]]],
        4, true,
        [7 => -200, 8 => -200],
    ],
    'car without km is left out, its people pay zero' => [
        [
            ['driver_user' => 1, 'created_by' => 1, 'km' => 100, 'people' => [
                ['user' => 2, 'added_by' => 1],
            ]],
            ['driver_user' => 4, 'created_by' => 4, 'km' => null, 'people' => [
                ['user' => 5, 'added_by' => 4],
            ]],
        ],
        4, true,
        [1 => -200, 2 => -200, 4 => 0, 5 => 0],
    ],
    'no charge (camp etc.) lists every member with zero' => [
        [['driver_user' => null, 'created_by' => 7, 'km' => 100, 'people' => [
            ['user' => 8, 'added_by' => 7],
            ['user' => null, 'added_by' => 9],
        ]]],
        4, false,
        [7 => 0, 8 => 0, 9 => 0],
    ],
    'zero km everywhere gives zeros' => [
        [['driver_user' => 1, 'created_by' => 1, 'km' => 0, 'people' => [
            ['user' => 2, 'added_by' => 1],
        ]]],
        4, true,
        [1 => 0, 2 => 0],
    ],
    'no cars' => [
        [],
        4, true,
        [],
    ],
];

foreach ($cases as $name => $case) {
    [$cars, $rate, $charge, $expected] = $case;
    $actual = race_cars_calc($cars, $rate, $charge);
    if (raceCarsCalcNormalize($actual) !== raceCarsCalcNormalize($expected)) {
        fwrite(STDERR, "FAIL: $name\n");
        fwrite(STDERR, 'expected: ' . json_encode($expected) . "\n");
        fwrite(STDERR, 'actual:   ' . json_encode($actual) . "\n");
        exit(1);
    }
}
echo count($cases) . " race cars cost cases passed\n";

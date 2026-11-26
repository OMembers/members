<?php
require_once __DIR__ . '/../../www/lib/race_cars_calc.php';

function raceCarsCalcNormalize($result) {
    ksort($result);
    return $result;
}

$cases = [
    'single member driver with two passengers' => [
        [['driver_user' => 1, 'created_by' => 1, 'people' => [
            ['user' => 2, 'added_by' => 1],
            ['user' => 3, 'added_by' => 1],
        ]]],
        100, 4,
        [1 => 267, 2 => -133, 3 => -133],
    ],
    'two cars with an external passenger' => [
        [
            ['driver_user' => 1, 'created_by' => 1, 'people' => [
                ['user' => 2, 'added_by' => 1],
                ['user' => 3, 'added_by' => 1],
            ]],
            ['driver_user' => 4, 'created_by' => 4, 'people' => [
                ['user' => 5, 'added_by' => 4],
                ['user' => null, 'added_by' => 2],
            ]],
        ],
        100, 4,
        [1 => 267, 4 => 267, 2 => -267, 3 => -133, 5 => -133],
    ],
    'external driver with member passenger' => [
        [['driver_user' => null, 'created_by' => 7, 'people' => [
            ['user' => 8, 'added_by' => 7],
        ]]],
        100, 4,
        [7 => 200, 8 => -200],
    ],
    'zero km' => [
        [['driver_user' => 1, 'created_by' => 1, 'people' => [
            ['user' => 2, 'added_by' => 1],
        ]]],
        0, 4,
        [],
    ],
    'no cars' => [
        [],
        100, 4,
        [],
    ],
];

foreach ($cases as $name => $case) {
    [$cars, $km, $rate, $expected] = $case;
    $actual = race_cars_calc($cars, $km, $rate);
    if (raceCarsCalcNormalize($actual) !== raceCarsCalcNormalize($expected)) {
        fwrite(STDERR, "FAIL: $name\n");
        fwrite(STDERR, 'expected: ' . json_encode($expected) . "\n");
        fwrite(STDERR, 'actual:   ' . json_encode($actual) . "\n");
        exit(1);
    }
}
echo count($cases) . " race cars cost cases passed\n";

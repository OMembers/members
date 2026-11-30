<?php
require_once __DIR__ . '/../../www/lib/race_cars_calc.php';

date_default_timezone_set('Europe/Prague');

function raceCarsDepartFail($name, $actual, $expected) {
    fwrite(STDERR, "FAIL: $name\nexpected: " . var_export($expected, true) . "\nactual:   " . var_export($actual, true) . "\n");
    exit(1);
}

// race_cars_parse_depart(date, time): int timestamp | null (no time given) | false (invalid)
$parse = [
    'empty time means no departure' => ['2026-03-14', '', null],
    'empty date and time' => ['', '', null],
    'valid date and time' => ['2026-03-14', '06:30', mktime(6, 30, 0, 3, 14, 2026)],
    'summer time' => ['2026-07-01', '17:05', mktime(17, 5, 0, 7, 1, 2026)],
    'time without date is invalid' => ['', '06:30', false],
    'bad date' => ['2026-02-30', '06:30', false],
    'bad time' => ['2026-03-14', '25:00', false],
    'garbage' => ['14.3.2026', '6:30', false],
    'time with seconds (some browsers)' => ['2026-03-14', '06:30:00', mktime(6, 30, 0, 3, 14, 2026)],
];
foreach ($parse as $name => [$date, $time, $expected]) {
    $actual = race_cars_parse_depart($date, $time);
    if ($actual !== $expected)
        raceCarsDepartFail($name, $actual, $expected);
}

// race_cars_format_depart(?int ts, string place): display text
$format = [
    'time and place' => [mktime(6, 30, 0, 3, 14, 2026), 'Brno Tesco', 'So 14.3. 6:30, Brno Tesco'],
    'time only' => [mktime(18, 0, 0, 3, 13, 2026), '', 'Pá 13.3. 18:00'],
    'place only' => [null, 'Brno', 'Brno'],
    'nothing' => [null, '', ''],
];
foreach ($format as $name => [$ts, $place, $expected]) {
    $actual = race_cars_format_depart($ts, $place);
    if ($actual !== $expected)
        raceCarsDepartFail($name, $actual, $expected);
}

echo (count($parse) + count($format)) . " race cars departure cases passed\n";

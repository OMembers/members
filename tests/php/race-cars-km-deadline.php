<?php
require_once __DIR__ . '/../../www/lib/race_cars_calc.php';

date_default_timezone_set('Europe/Prague');

// [datum, datum2, expected last day, expected deadline (first day without km entry)]
$cases = [
    'one-day event, DST starts during day 7' => [mktime(0, 0, 0, 3, 22, 2026), 0, '29.3.2026', '30.3.2026'],
    'multi-day event uses the end date' => [mktime(0, 0, 0, 7, 1, 2026), mktime(0, 0, 0, 7, 5, 2026), '12.7.2026', '13.7.2026'],
    'year rollover' => [mktime(0, 0, 0, 12, 28, 2026), 0, '4.1.2027', '5.1.2027'],
    'DST ends during day 7' => [mktime(0, 0, 0, 10, 20, 2026), 0, '27.10.2026', '28.10.2026'],
];

foreach ($cases as $name => [$datum, $datum2, $lastDay, $deadline]) {
    $actualLast = date('j.n.Y', race_cars_km_last_day($datum, $datum2));
    $actualDeadline = date('j.n.Y', race_cars_km_deadline_ts($datum, $datum2));
    if ($actualLast !== $lastDay || $actualDeadline !== $deadline) {
        fwrite(STDERR, "FAIL: $name: last $actualLast (want $lastDay), deadline $actualDeadline (want $deadline)\n");
        exit(1);
    }
}
echo count($cases) . " km deadline cases passed\n";

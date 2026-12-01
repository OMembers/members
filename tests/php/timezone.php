<?php
// Plain PHP check: app timezone helpers (#78). ORIS/members local times are parsed in
// $g_timezone (default Europe/Prague) regardless of the server's default timezone.
require __DIR__ . '/../../www/timezone.inc.php';

$applied = date_default_timezone_get();
date_default_timezone_set('UTC'); // a server running in UTC must not shift ORIS times
$cases = [
    'applied default' => [$applied, 'Europe/Prague'],
    'winter local' => [OrisLocalTimestamp('2026-12-20 23:59:59'), 1797807599],
    'summer local' => [OrisLocalTimestamp('2026-07-01 12:00:00'), 1782900000],
    'no seconds' => [OrisLocalTimestamp('2026-07-01 12:00'), 1782900000],
    'empty' => [OrisLocalTimestamp(''), false],
    'zero date' => [OrisLocalTimestamp('0000-00-00 00:00:00'), false],
    'garbage' => [OrisLocalTimestamp('not a date'), false],
    'format back' => [MembersLocalDateTime(1782900000), '2026-07-01 12:00:00'],
    'format d.m.Y H:i' => [MembersLocalDateTime(1797807599, 'd.m.Y H:i'), '20.12.2026 23:59'],
];
$g_timezone = 'UTC';
$cases['configured UTC'] = [OrisLocalTimestamp('2026-07-01 12:00:00'), 1782907200];
$g_timezone = 'Bad/Zone'; // invalid config: falls back to Europe/Prague (logged once)
$cases['invalid zone falls back'] = [OrisLocalTimestamp('2026-07-01 12:00:00'), 1782900000];
$cases['invalid zone name'] = [MembersTimezone()->getName(), 'Europe/Prague'];
foreach ($cases as $name => $case) {
    if ($case[0] !== $case[1]) {
        throw new RuntimeException('Failed: ' . $name . ' got ' . var_export($case[0], true));
    }
}
echo count($cases) . " timezone cases passed\n";

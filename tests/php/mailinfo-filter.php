<?php
require_once __DIR__.'/../../www/cfg/race_enums.php';
require_once __DIR__.'/../../www/lib/mailinfo_filter.php';
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
check(RaceType0Bit('T') === 2, 'T bit');
check(RaceType0Bit('') === 1, 'Empty is Z');
check(RaceType0Bit(null) === 1, 'Null is Z');
check(RaceType0Bit('X') === 1, 'Unknown is Z');
check(MatchRaceType0('T', 2|4) === true, 'T in T|S');
check(MatchRaceType0('Z', 2|4) === false, 'Z not in T|S');
check(MatchRaceType0('', 1) === true, 'Empty matches Z');
check(MatchRaceType0('S', 63) === true, 'All mask');
check(MAILINFO_TYP0_ALL === 63, 'All constant');
check(array_sum($g_racetype0_flag) === MAILINFO_TYP0_ALL, 'Flags sum to all');
check(PushDefaultsEnabled() === false, 'Push defaults off by default');
$GLOBALS['g_push_defaults_enabled'] = true;
check(PushDefaultsEnabled() === true, 'Push defaults on');
echo "OK\n";

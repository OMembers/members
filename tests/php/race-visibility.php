<?php
require_once __DIR__ . '/../../www/lib/race_visibility.php';

$club = ClubVisibilityProfile('JM');
$r = function ($level, $region, array $extra = []) {
    return $extra + ['ext_id' => '123', 'oris_level' => $level, 'oris_region' => $region, 'visibility' => 0, 'zebricek' => 0];
};
$ev = function ($sport, $level, $disc = null) {
    $e = ['Sport' => ['ID' => $sport], 'Level' => ['ID' => $level]];
    if ($disc !== null) $e['Discipline'] = ['ID' => $disc];
    return $e;
};

$cases = [
    'tokens' => [RaceRegionTokens('ČR, JM, M'), ['ČR', 'JM', 'M']],
    'tokens null' => [RaceRegionTokens(null), []],
    'OZ JM' => [IsRaceInDefaultView($r('4', 'JM'), false, $club), true],
    'OZ " JM"' => [IsRaceInDefaultView($r(4, ' JM'), false, $club), true],
    'OZ JMx' => [IsRaceInDefaultView($r(4, 'JMx'), false, $club), false],
    'OZ VY' => [IsRaceInDefaultView($r(4, 'VY'), false, $club), false],
    'OZ M, MSK' => [IsRaceInDefaultView($r(4, 'M, MSK'), false, $club), false],
    'OM JM, VA' => [IsRaceInDefaultView($r(11, 'JM, VA'), false, $club), true],
    'ZB M' => [IsRaceInDefaultView($r(3, 'M'), false, $club), true],
    'ZB C' => [IsRaceInDefaultView($r(3, 'Č'), false, $club), false],
    'ZB M, MSK' => [IsRaceInDefaultView($r(3, 'M, MSK'), false, $club), true],
    'ZB C, M' => [IsRaceInDefaultView($r(3, 'Č, M'), false, $club), true],
    'MCR' => [IsRaceInDefaultView($r(1, 'ČR'), false, $club), true],
    'ZA' => [IsRaceInDefaultView($r(2, 'ČR'), false, $club), true],
    'CP' => [IsRaceInDefaultView($r(8, 'ČR'), false, $club), true],
    'CPS' => [IsRaceInDefaultView($r(7, 'ČR'), false, $club), true],
    'CLK' => [IsRaceInDefaultView($r(9, 'ČR'), false, $club), true],
    'ET' => [IsRaceInDefaultView($r(16, 'P'), false, $club), true],
    'OF JM club' => [IsRaceInDefaultView($r(14, 'JM'), false, $club), false],
    'level 6' => [IsRaceInDefaultView($r(6, 'JM'), false, $club), false],
    'null level' => [IsRaceInDefaultView($r(null, 'P'), false, $club), true],
    'local race' => [IsRaceInDefaultView($r(14, 'JM', ['ext_id' => null]), false, $club), true],
    'local race empty ext' => [IsRaceInDefaultView($r(14, 'JM', ['ext_id' => '']), false, $club), true],
    'hide override' => [IsRaceInDefaultView($r(1, 'ČR', ['visibility' => '2']), false, $club), false],
    'show override OF' => [IsRaceInDefaultView($r(14, 'JM', ['visibility' => '1']), false, $club), true],
    'club entry' => [IsRaceInDefaultView($r(4, 'VY'), true, $club), true],
    'empty home region' => [IsRaceInDefaultView($r(4, 'JM'), false, ClubVisibilityProfile('')), false],
    'OF personal profile' => [IsRaceInDefaultView($r(14, 'JM'), false, ['regions' => ['JM'], 'zb' => 1, 'hide' => 0]), true],
    'OF personal other region' => [IsRaceInDefaultView($r(14, 'VY'), false, ['regions' => ['JM'], 'zb' => 1, 'hide' => 0]), false],
    'ET hide multiday' => [IsRaceInDefaultView($r(16, 'P'), false, ['regions' => ['JM'], 'zb' => 1, 'hide' => RV_HIDE_MULTIDAY]), false],
    'MCR relay hidden' => [IsRaceInDefaultView($r(1, 'ČR', ['zebricek' => '33']), false, ['regions' => ['JM'], 'zb' => 1, 'hide' => RV_HIDE_RELAYS]), false],
    'MCR relay not hidden w/o flag' => [IsRaceInDefaultView($r(1, 'ČR', ['zebricek' => 33]), false, $club), true],
    'import ok' => [IsOrisEventImportable($ev('1', '4', '2')), true],
    'import lvl 15' => [IsOrisEventImportable($ev('1', '15', '2')), false],
    'import lvl 19' => [IsOrisEventImportable($ev('1', '19', '2')), false],
    'import lvl 22' => [IsOrisEventImportable($ev('1', '22', '2')), false],
    'import lvl 5' => [IsOrisEventImportable($ev('1', '5', '2')), false],
    'import disc 10' => [IsOrisEventImportable($ev('1', '4', '10')), false],
    'import sport 2' => [IsOrisEventImportable($ev('2', '4', '2')), false],
    'import no discipline' => [IsOrisEventImportable($ev('1', '4')), true],
    'version key both' => [OrisSyncVersionKey(['Version' => '7', 'ClassesLastModifiedTimeStamp' => '2026-11-30 10:00:00']), '7|2026-11-30 10:00:00'],
    'version key no classes' => [OrisSyncVersionKey(['Version' => 7]), '7|'],
    'version key classes only' => [OrisSyncVersionKey(['ClassesLastModifiedTimeStamp' => '2026-11-30 10:00:00']), '|2026-11-30 10:00:00'],
    'version key none' => [OrisSyncVersionKey([]), ''],
    'version key long hashed' => [strlen(OrisSyncVersionKey(['Version' => str_repeat('9', 20), 'ClassesLastModifiedTimeStamp' => '2026-11-30 10:00:00'])), 32],
    'version key classes change' => [OrisSyncVersionKey(['Version' => '7', 'ClassesLastModifiedTimeStamp' => 'a']) !== OrisSyncVersionKey(['Version' => '7', 'ClassesLastModifiedTimeStamp' => 'b']), true],
    'region string regions' => [OrisRegionString(['Regions' => ['Region_ČR' => ['ID' => 'ČR'], 'Region_JM' => ['ID' => 'JM']]]), 'ČR, JM'],
    'region string fallback' => [OrisRegionString(['Region' => 'JM, VA']), 'JM, VA'],
    'defaults hidden multi' => [RaceInsertDefaults(false, true, 1, 1), ['transport' => 0, 'ubytovani' => 0]],
    'defaults visible single' => [RaceInsertDefaults(true, false, 1, 1), ['transport' => 1, 'ubytovani' => 0]],
    'defaults visible multi' => [RaceInsertDefaults(true, true, 1, 2), ['transport' => 1, 'ubytovani' => 2]],
];
foreach ($cases as $name => $case) {
    if ($case[0] !== $case[1]) {
        throw new RuntimeException('Failed: ' . $name . ' got ' . var_export($case[0], true));
    }
}
echo count($cases) . " visibility cases passed\n";

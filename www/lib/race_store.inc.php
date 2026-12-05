<?php
// Shared race store: insert/update of races from manual pages and ORIS sync.
require_once dirname(__DIR__) . '/timezone.inc.php';
require_once __DIR__ . '/race_deadlines.php';

/** Day-timestamp columns of TBL_RACE: compared by calendar day (MembersSameDay), not by int.
 *  Registration deadlines are exact timestamps (#72) and are compared exactly. */
const RACE_DAY_COLUMNS = ['datum', 'datum2'];

/** ORIS deadline timestamp -> DB value, by the external deadline policy (RegistrationDeadline, #72). */
function OrisDeadlineToDb($ts): int
{
	return RegistrationDeadline($ts ?? 0);
}

function mapRaceTypeToDbEnum($typeValue, array $raceTypes): string
{
	foreach ($raceTypes as $raceType) {
		if ((string)$typeValue === (string)$raceType['id'] || (string)$typeValue === (string)$raceType['enum']) {
			return (string)$raceType['enum'];
		}
	}

	return (string)$typeValue;
}

/** Character widths of TBL_RACE varchar columns filled from ORIS (tst_zavod in the db_init dump). */
const RACE_FIELD_MAX_LENGTHS = [
	'ext_id' => 8,
	'nazev' => 70,
	'misto' => 50,
	'odkaz' => 100,
	'oddil' => 8,
	'oris_region' => 64,
];

/** Cut over-long ORIS strings to the column width so strict SQL mode does not reject the row. */
function RaceLimitFieldLengths(array $fields): array
{
	foreach (RACE_FIELD_MAX_LENGTHS as $column => $max) {
		if (isset($fields[$column]) && is_string($fields[$column]) && mb_strlen($fields[$column], 'UTF-8') > $max)
			$fields[$column] = mb_substr($fields[$column], 0, $max, 'UTF-8');
	}
	return $fields;
}

function createRaceUpdateMap(RaceDTO $raceInfo, array $raceRow, array $raceTypes): array
{
	$datum = (int)$raceInfo->datum;
	$vicedenni = ($raceInfo->vicedenni == 1) ? 1 : 0;
	$datum2 = $vicedenni ? (int)$raceInfo->datum2 : 0;
	$etap = $vicedenni ? max((int)$raceInfo->etap, 1) : 1;
	// Apply the external deadline policy and leave locally defined terms 4/5 unchanged.
	$prihlasky1 = OrisDeadlineToDb($raceInfo->prihlasky);
	$prihlasky2 = OrisDeadlineToDb($raceInfo->prihlasky1);
	$prihlasky3 = OrisDeadlineToDb($raceInfo->prihlasky2);
	$prihlasky4 = RaceDeadlineTimestamp($raceRow['prihlasky4']);
	$prihlasky5 = RaceDeadlineTimestamp($raceRow['prihlasky5']);

	$prihlasky = 0;
	if ($prihlasky1 != 0) $prihlasky++;
	if ($prihlasky2 != 0) $prihlasky++;
	if ($prihlasky3 != 0) $prihlasky++;
	if ($prihlasky4 != 0) $prihlasky++;
	if ($prihlasky5 != 0) $prihlasky++;

	$modify_flag = ($prihlasky != $raceRow['prihlasky']
		|| $prihlasky1 != $raceRow['prihlasky1']
		|| $prihlasky2 != $raceRow['prihlasky2']
		|| $prihlasky3 != $raceRow['prihlasky3']
		|| $prihlasky4 != $raceRow['prihlasky4']
		|| $prihlasky5 != $raceRow['prihlasky5']) ? $GLOBALS['g_modify_flag'][0]['id'] : 0;

	if (!MembersSameDay($datum, $raceRow['datum']) || !MembersSameDay($datum2, $raceRow['datum2']))
		$modify_flag += $GLOBALS['g_modify_flag'][2]['id'];

	$modify_flag = gen_modify_flag_v2b($raceRow['modify_flag'], $modify_flag);

	$odkaz = (string)$raceInfo->odkaz;
	if ($odkaz != '')
		$odkaz = cononize_url($odkaz, 1);
	$typ = mapRaceTypeToDbEnum($raceInfo->typ, $raceTypes);

	$update = [];
	$update['ext_id'] = (string)$raceInfo->ext_id;
	$update['datum'] = $datum;
	$update['datum2'] = $datum2;
	$update['nazev'] = (string)$raceInfo->nazev;
	$update['misto'] = (string)$raceInfo->misto;
	$update['typ0'] = 'Z';
	$update['typ'] = $typ;
	$update['zebricek'] = (int)$raceInfo->zebricek2;
	$update['ranking'] = (string)$raceInfo->ranking;
	$update['odkaz'] = $odkaz;
	$update['prihlasky'] = $prihlasky;
	$update['prihlasky1'] = $prihlasky1;
	$update['prihlasky2'] = $prihlasky2;
	$update['prihlasky3'] = $prihlasky3;
	$update['prihlasky4'] = $prihlasky4;
	$update['prihlasky5'] = $prihlasky5;
	$update['etap'] = $etap;
	$update['oddil'] = (string)$raceInfo->oddil;
	$update['kategorie'] = (string)$raceInfo->kategorie;
	$update['vicedenni'] = $vicedenni;
	$update['cancelled'] = ($raceInfo->cancelled === null) ? (int)$raceRow['cancelled'] : (int)$raceInfo->cancelled;
	$update['entry_start'] = $raceInfo->entry_start;
	$update['oris_level'] = $raceInfo->oris_level;
	$update['oris_region'] = $raceInfo->oris_region;
	$update['modify_flag'] = $modify_flag;

	return RaceLimitFieldLengths($update);
}

function getChangedUpdates(array $raceRow, array $update): array
{

	$changed = [];

	foreach ($update as $column => $value) {
		if (in_array($column, RACE_DAY_COLUMNS, true) && MembersSameDay($raceRow[$column], $value)) {
			continue; // same calendar day stored as midnight of another timezone: not a change
		}
		if ((string)$raceRow[$column] !== (string)$value) {
			$changed[$column] = $value;
		}
	}

	return $changed;
}

function getChangedLabels(array $changedUpdates): array
{
	$labels = [
		'ext_id' => 'ORIS ID',
		'datum' => 'datum',
		'datum2' => 'datum do',
		'nazev' => 'název',
		'misto' => 'místo',
		'typ0' => 'typ akce',
		'typ' => 'sport',
		'zebricek' => 'žebříček',
		'ranking' => 'ranking',
		'odkaz' => 'odkaz',
		'prihlasky' => 'počet termínů přihlášek',
		'prihlasky1' => '1. termín přihlášek',
		'prihlasky2' => '2. termín přihlášek',
		'prihlasky3' => '3. termín přihlášek',
		'prihlasky4' => '4. termín přihlášek',
		'prihlasky5' => '5. termín přihlášek',
		'etap' => 'počet etap',
		'oddil' => 'pořádající oddíl',
		'kategorie' => 'kategorie',
		'vicedenni' => 'vícedenní',
		'cancelled' => 'zrušení',
		'entry_start' => 'otevření přihlášek',
		'oris_level' => 'ORIS úroveň',
		'oris_region' => 'ORIS oblast',
		'modify_flag' => 'příznak změny'
	];
	$changedLabels = [];

	foreach (array_keys($changedUpdates) as $column) {
		$changedLabels[] = $labels[$column] ?? $column;
	}

	return $changedLabels;
}

function fetchRaceRow(int $raceId)
{
	$sql = "SELECT id, ext_id, datum, datum2, nazev, misto, typ0, typ, zebricek, ranking, odkaz, prihlasky, prihlasky1, prihlasky2, prihlasky3, prihlasky4, prihlasky5, transport_do, ubytovani_do, etap, oddil, kategorie, vicedenni, cancelled, entry_start, oris_level, oris_region, modify_flag"
		." FROM ".TBL_RACE." WHERE id=? LIMIT 1";
	$stmt = db_prepare($sql);
	if ($stmt === false)
		return false;

	$rows = db_select($stmt, 'i', [$raceId]);
	return !empty($rows) ? $rows[0] : false;
}

function executeRaceUpdate(int $raceId, array $changedUpdates): bool
{
	if (empty($changedUpdates))
		return true;

	$assignments = [];
	$types = '';
	$params = [];

	foreach ($changedUpdates as $column => $value) {
		$assignments[] = $column.'=?';
		$types .= is_int($value) ? 'i' : 's';
		$params[] = $value;
	}

	$types .= 'i';
	$params[] = $raceId;

	$sql = "UPDATE ".TBL_RACE." SET ".implode(', ', $assignments)." WHERE id=?";
	$stmt = db_prepare($sql);
	if ($stmt === false)
		return false;

	$result = db_exec($stmt, $types, $params);
	return ($result !== false);
}

/**
 * Insert column map built from ORIS race data. Caller adds transport/ubytovani.
 */
function RaceFieldsFromDto(RaceDTO $info): array
{
	$vicedenni = ($info->vicedenni == 1) ? 1 : 0;
	$prihlasky1 = OrisDeadlineToDb($info->prihlasky);
	$prihlasky2 = OrisDeadlineToDb($info->prihlasky1);
	$prihlasky3 = OrisDeadlineToDb($info->prihlasky2);
	$prihlasky = 0;
	foreach ([$prihlasky1, $prihlasky2, $prihlasky3] as $p) {
		if ($p != 0) $prihlasky++;
	}
	$odkaz = (string)$info->odkaz;
	if ($odkaz != '')
		$odkaz = cononize_url($odkaz, 1);

	return RaceLimitFieldLengths([
		'ext_id' => (string)$info->ext_id,
		'datum' => (int)$info->datum,
		'datum2' => $vicedenni ? (int)$info->datum2 : 0,
		'nazev' => (string)$info->nazev,
		'misto' => (string)$info->misto,
		'typ0' => 'Z',
		'typ' => mapRaceTypeToDbEnum($info->typ, $GLOBALS['g_racetype']),
		'zebricek' => (int)$info->zebricek2,
		'ranking' => (string)$info->ranking,
		'odkaz' => $odkaz,
		'prihlasky' => $prihlasky,
		'prihlasky1' => $prihlasky1,
		'prihlasky2' => $prihlasky2,
		'prihlasky3' => $prihlasky3,
		'prihlasky4' => 0,
		'prihlasky5' => 0,
		'etap' => $vicedenni ? max((int)$info->etap, 1) : 1,
		'poznamka' => '',
		'vicedenni' => $vicedenni,
		'oddil' => (string)$info->oddil,
		'modify_flag' => 0,
		'kapacita' => 0,
		'kategorie' => (string)$info->kategorie,
		'entry_start' => $info->entry_start,
		'cancelled' => ($info->cancelled === null) ? 0 : (int)$info->cancelled,
		'oris_level' => $info->oris_level,
		'oris_region' => $info->oris_region,
		'vedouci' => 0,
		'poslano' => 0,
	]);
}

/**
 * Insert a race. $fields is keyed by TBL_RACE column names. Returns new id or false.
 */
function RaceInsert(array $fields)
{
	global $db_conn;
	if (empty($fields))
		return false;

	$columns = [];
	$types = '';
	$params = [];
	foreach ($fields as $column => $value) {
		$columns[] = '`'.$column.'`';
		$types .= is_int($value) ? 'i' : 's';
		$params[] = $value;
	}

	$sql = "INSERT INTO ".TBL_RACE." (".implode(', ', $columns).") VALUES (".implode(', ', array_fill(0, count($columns), '?')).")";
	$stmt = db_prepare($sql);
	if ($stmt === false)
		return false;

	if (db_exec($stmt, $types, $params) === false)
		return false;

	$id = (int)mysqli_insert_id($db_conn);
	if ($id <= 0)
		return false;

	if ((int)($fields['transport'] ?? 0) == 4) {
		$carsFile = __DIR__.'/../common_race_cars.inc.php';
		if (file_exists($carsFile))
			require_once $carsFile;
		if (function_exists('race_cars_ensure_rate'))
			race_cars_ensure_rate($id);
	}

	return $id;
}

/**
 * Process PENDING_CREATE entries of a race (after entry start opened).
 * Returns ['ok' => int, 'failed' => int].
 */
function FlushPendingOrisEntries(int $raceId): array
{
	global $g_oris_club_key;
	$result = ['ok' => 0, 'failed' => 0];
	if (empty($g_oris_club_key))
		return $result;

	require_once __DIR__.'/oris_sync.inc.php';
	$service = OrisIntegrationServiceFactory::create();
	$pendingQuery = query_db("SELECT * FROM `" . TBL_ZAVXUS . "` WHERE `id_zavod` = " . (int)$raceId . " AND `sync_status` = 'PENDING_CREATE'");
	while ($pendingRow = mysqli_fetch_assoc($pendingQuery)) {
		$res = processEntry($pendingRow, 'create', $service);
		if ($res === true) {
			$result['ok']++;
		} elseif ($res !== null) {
			$result['failed']++;
		}
	}
	return $result;
}

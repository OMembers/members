<?php
if (!defined('__HIDE_TEST__')) exit;

/**
 * Automatic ORIS race sync (#78).
 *
 * Imports importable ORIS events as races, updates existing future races that
 * carry an ext_id and flushes pending ORIS entries when entries open.
 * Called from _cron_.php (before mail generation) and from race_imports_sync_exc.php.
 * Never deletes anything; never touches local-only races or races in the past;
 * never writes transport, ubytovani or visibility of an existing race.
 */

// connectors.php loads ./cfg/_cfg.php relative to cwd when the config is missing; load it cwd-safe first.
if (!isset($g_external_is_connector))
	require_once dirname(__FILE__) . '/cfg/_cfg.php';
require_once dirname(__FILE__) . '/connectors.php';
require_once dirname(__FILE__) . '/timezone.inc.php';
require_once dirname(__FILE__) . '/url.inc.php';
require_once dirname(__FILE__) . '/lib/race_visibility.php';
require_once dirname(__FILE__) . '/lib/race_store.inc.php';

function cron_oris_sync_log($msg) {
	$log_file = dirname(__FILE__) . '/logs/cron_oris_sync.txt';
	$timestamp = date('d.m.Y H:i:s');
	$line = "[$timestamp] $msg\n";
	@file_put_contents($log_file, $line, FILE_APPEND);
}

function cron_oris_sync_empty_result(): array {
	return [
		'added' => 0,
		'updated' => 0,
		'unchanged' => 0,
		'errors' => [],
		'seeded' => false,
		'aborted' => false,
		'seeding_completed' => false,
		'seeded_total' => 0,
		'pending' => ['ok' => 0, 'failed' => 0],
	];
}

/** Summary line used by the cron output, the log and the e2e tests. */
function cron_oris_sync_summary(array $result): string {
	return 'ORIS sync: added='.$result['added']
		.' updated='.$result['updated']
		.' unchanged='.$result['unchanged']
		.' errors='.count($result['errors'])
		.' seeded='.($result['seeded'] ? 1 : 0)
		.' aborted='.($result['aborted'] ? 1 : 0)
		.' pending_ok='.$result['pending']['ok']
		.' pending_failed='.$result['pending']['failed']
		.' seeding_completed='.($result['seeding_completed'] ? 1 : 0)
		.' seeded_total='.$result['seeded_total'];
}

/** Marker of an unfinished seeding (first) run; content = races added during seeding so far. */
function cron_oris_sync_seeding_file(): string {
	return dirname(__FILE__) . '/logs/oris_sync_seeding';
}

function cron_oris_sync_seeding_count(): int {
	$content = @file_get_contents(cron_oris_sync_seeding_file());
	return ($content === false) ? 0 : max(0, (int)trim($content));
}

/** Seeding = no race has oris_version yet (written only by this sync) or an unfinished seeding marker exists. */
function cron_oris_sync_is_seeding(): bool {
	if (file_exists(cron_oris_sync_seeding_file()))
		return true;
	$res = query_db('SELECT COUNT(*) AS cnt FROM '.TBL_RACE.' WHERE oris_version IS NOT NULL');
	if ($res === false)
		throw new RuntimeException('Cannot read race table.');
	$row = mysqli_fetch_assoc($res);
	return ((int)$row['cnt'] === 0);
}

/**
 * @param bool $fromCron true only for _cron_.php: a completed (not aborted) cron run ends seeding
 *                       and the caller then sends the seeding email (seeding_completed, seeded_total).
 */
function cron_oris_sync(bool $fromCron = false): array {
	global $g_oris_auto_sync;

	$result = cron_oris_sync_empty_result();
	if (empty($g_oris_auto_sync))
		return $result;

	// One run at a time (cron vs. button): a parallel run could insert the same race twice.
	$lockRes = query_db("SELECT GET_LOCK('members_oris_sync', 0) AS l");
	$lockRow = ($lockRes !== false) ? mysqli_fetch_assoc($lockRes) : null;
	if ($lockRow === null || (int)$lockRow['l'] !== 1) {
		$result['errors'][] = 'Synchronizace už běží';
		$result['aborted'] = true;
		cron_oris_sync_log('Another ORIS sync run holds the lock, skipping. '.cron_oris_sync_summary($result));
		return $result;
	}

	// lib/oris_sync.inc.php (pending entry flush) uses cwd-relative includes; cron may run from CLI elsewhere.
	$oldCwd = getcwd();
	$markerFailed = false;
	@chdir(dirname(__FILE__));
	try {
		try {
			$result['seeded'] = cron_oris_sync_is_seeding();
			if ($result['seeded'] && !file_exists(cron_oris_sync_seeding_file())) {
				// Without the marker a seeding aborted midway would not be resumed silently: insert nothing.
				if (@file_put_contents(cron_oris_sync_seeding_file(), '0') === false) {
					$result['errors'][] = 'Nelze zapsat značku první synchronizace do adresáře logs.';
					$result['aborted'] = true;
					$markerFailed = true;
					cron_oris_sync_log('Error: cannot create seeding marker '.cron_oris_sync_seeding_file().', nothing imported.');
				}
			}
			if (!$markerFailed)
				cron_oris_sync_run($result);
		} catch (Throwable $e) {
			$result['errors'][] = 'Neočekávaná chyba: '.$e->getMessage();
			$result['aborted'] = true;
			cron_oris_sync_log('Error: unexpected '.get_class($e).': '.$e->getMessage());
		}

		if ($result['seeded'] && !$markerFailed) {
			$total = cron_oris_sync_seeding_count() + $result['added'];
			$result['seeded_total'] = $total;
			if ($fromCron && !$result['aborted']) {
				@unlink(cron_oris_sync_seeding_file());
				$result['seeding_completed'] = true;
				cron_oris_sync_log('Seeding completed, '.$total.' races imported.');
			} elseif (@file_put_contents(cron_oris_sync_seeding_file(), (string)$total) === false) {
				$result['errors'][] = 'Nelze zapsat značku první synchronizace do adresáře logs.';
				cron_oris_sync_log('Error: cannot update seeding marker '.cron_oris_sync_seeding_file().' to '.$total.' races.');
			}
		}
	} finally {
		if ($oldCwd !== false)
			@chdir($oldCwd);
		query_db("SELECT RELEASE_LOCK('members_oris_sync')");
	}

	cron_oris_sync_log(cron_oris_sync_summary($result));
	return $result;
}

function cron_oris_sync_run(array &$result): void {
	global $g_oris_home_region, $g_oris_sync_days_ahead, $g_oris_sync_time_budget;
	global $g_racetype, $g_modify_flag;
	global $g_race_transport_default, $g_race_accommodation_default;
	global $g_external_race_transport_default, $g_external_race_accommodation_default;

	$startedAt = microtime(true);
	$budget = isset($g_oris_sync_time_budget) ? (int)$g_oris_sync_time_budget : 120;
	$daysAhead = isset($g_oris_sync_days_ahead) ? (int)$g_oris_sync_days_ahead : 365;

	// Give an HTTP-run cron enough time for the budget; CLI (limit 0 = unlimited) stays untouched.
	$currentLimit = (int)ini_get('max_execution_time');
	if ($currentLimit > 0 && function_exists('set_time_limit'))
		@set_time_limit(max($currentLimit, $budget + 120));

	cron_oris_sync_log('Starting ORIS sync run.');

	$connector = ConnectorFactory::create();
	if ($connector === null || !method_exists($connector, 'getImportableRaces')) {
		$result['errors'][] = 'Není nastaven ORIS connector.';
		$result['aborted'] = true;
		cron_oris_sync_log('Error: no ORIS connector configured.');
		return;
	}

	$today = GetCurrentDate();
	$from = date('Y-m-d', $today);
	$to = date('Y-m-d', strtotime('+'.$daysAhead.' days', $today));

	$list = $connector->getImportableRaces($from, $to);
	if ($list === null) {
		$result['errors'][] = 'ORIS je nedostupný (seznam závodů se nepodařilo načíst).';
		$result['aborted'] = true;
		cron_oris_sync_log('Error: getEventList failed, ORIS unavailable.');
		return;
	}

	// Local races with an ORIS id, keyed by ext_id.
	$local = [];
	$res = query_db('SELECT id, ext_id, datum, oris_version FROM '.TBL_RACE." WHERE ext_id IS NOT NULL AND ext_id <> ''");
	if ($res === false)
		throw new RuntimeException('Cannot read race table.');
	while ($row = mysqli_fetch_assoc($res))
		$local[trim((string)$row['ext_id'])][] = $row;

	$profile = ClubVisibilityProfile($g_oris_home_region ?? '');
	$transportDefault = $g_external_race_transport_default ?? $g_race_transport_default ?? 0;
	$accDefault = $g_external_race_accommodation_default ?? $g_race_accommodation_default ?? 0;
	$addedFlag = $result['seeded'] ? 0 : (int)$g_modify_flag[1]['id'];

	// Built from the full list so a budget abort does not report unreached races as missing.
	$listed = [];
	foreach ($list as $item)
		$listed[trim((string)$item['id'])] = true;

	foreach ($list as $item) {
		$extId = trim((string)$item['id']);
		$version = (string)$item['version'];
		if ($extId === '')
			continue;

		if (microtime(true) - $startedAt > $budget) {
			$result['aborted'] = true;
			cron_oris_sync_log('Time budget of '.$budget.' s exceeded, stopping.');
			break;
		}

		try {
			if (empty($local[$extId])) {
				cron_oris_sync_insert($extId, $version, $connector, $profile, $transportDefault, $accDefault, $addedFlag, $result);
				continue;
			}

			$info = null;
			foreach ($local[$extId] as $raceRow) {
				if ((int)$raceRow['datum'] < $today)
					continue; // races in the past are never touched
				if ($version !== '' && $raceRow['oris_version'] !== null && (string)$raceRow['oris_version'] === $version) {
					$result['unchanged']++;
					continue;
				}
				if ($info === null) {
					$info = $connector->getRaceInfo($extId);
					if ($info === null) {
						$result['errors'][] = 'ORIS ID '.$extId.': nepodařilo se načíst data z ORISu.';
						cron_oris_sync_log('Error: getRaceInfo failed for ORIS ID '.$extId.'.');
						break;
					}
				}
				cron_oris_sync_update((int)$raceRow['id'], $extId, $version, $info, $g_racetype, $result);
			}
		} catch (Throwable $e) {
			$result['errors'][] = 'ORIS ID '.$extId.': '.$e->getMessage();
			cron_oris_sync_log('Error: ORIS ID '.$extId.': '.get_class($e).': '.$e->getMessage());
		}
	}

	// Future races with an ORIS id outside the importable list (manually imported races of
	// excluded levels, unofficial or removed events): refresh from getRaceInfo, which has no
	// Version, so no skipping. Never inserted or deleted here.
	foreach ($local as $extId => $rows) {
		$extId = (string)$extId;
		if (isset($listed[$extId]))
			continue;
		$future = [];
		foreach ($rows as $raceRow) {
			if ((int)$raceRow['datum'] >= $today)
				$future[] = $raceRow;
		}
		if (empty($future))
			continue;

		if ($result['aborted'])
			break; // budget already exceeded in the list loop
		if (microtime(true) - $startedAt > $budget) {
			$result['aborted'] = true;
			cron_oris_sync_log('Time budget of '.$budget.' s exceeded, stopping.');
			break;
		}
		try {
			$info = $connector->getRaceInfo($extId);
		} catch (Throwable $e) {
			$info = null;
			cron_oris_sync_log('Error: ORIS ID '.$extId.': '.get_class($e).': '.$e->getMessage());
		}
		foreach ($future as $raceRow) {
			if ($info === null) {
				cron_oris_sync_log('Race id '.$raceRow['id'].' (ORIS ID '.$extId.') is not in the ORIS list.');
				continue;
			}
			try {
				cron_oris_sync_update((int)$raceRow['id'], $extId, null, $info, $g_racetype, $result);
			} catch (Throwable $e) {
				$result['errors'][] = 'ORIS ID '.$extId.': '.$e->getMessage();
				cron_oris_sync_log('Error: ORIS ID '.$extId.': '.get_class($e).': '.$e->getMessage());
			}
		}
	}
}

function cron_oris_sync_insert(string $extId, string $version, $connector, array $profile, $transportDefault, $accDefault, int $modifyFlag, array &$result): void {
	$info = $connector->getRaceInfo($extId);
	if ($info === null) {
		$result['errors'][] = 'ORIS ID '.$extId.': nepodařilo se načíst data z ORISu.';
		cron_oris_sync_log('Error: getRaceInfo failed for new ORIS ID '.$extId.'.');
		return;
	}

	$fields = RaceFieldsFromDto($info);
	$visible = IsRaceInDefaultView($fields + ['visibility' => RV_SHOW_AUTO], false, $profile);
	$defaults = RaceInsertDefaults($visible, (int)$fields['vicedenni'] === 1, (int)$transportDefault, (int)$accDefault);
	$fields['transport'] = $defaults['transport'];
	$fields['ubytovani'] = $defaults['ubytovani'];
	$fields['oris_version'] = $version;
	$fields['modify_flag'] = $modifyFlag;

	$newId = RaceInsert($fields);
	if ($newId === false) {
		$result['errors'][] = 'ORIS ID '.$extId.': nepodařilo se uložit závod.';
		cron_oris_sync_log('Error: insert failed for ORIS ID '.$extId.'.');
		return;
	}
	$result['added']++;
	cron_oris_sync_log('Added race id '.$newId.' (ORIS ID '.$extId.', version '.$version.', '.($visible ? 'shown' : 'hidden').').');
}

/** @param ?string $version list skip key to store; null = race not in the list, keep oris_version as is. */
function cron_oris_sync_update(int $raceId, string $extId, ?string $version, RaceDTO $info, array $raceTypes, array &$result): void {
	$raceRow = fetchRaceRow($raceId);
	if ($raceRow === false) {
		$result['errors'][] = 'ORIS ID '.$extId.': závod nebyl v databázi nalezen.';
		return;
	}

	$update = createRaceUpdateMap($info, $raceRow, $raceTypes);
	$changed = getChangedUpdates($raceRow, $update);
	if ($result['seeded'])
		unset($changed['modify_flag']); // seeding is silent: keep the existing flag

	$dataChanged = !empty($changed);
	$labels = getChangedLabels($changed);
	if ($version !== null)
		$changed['oris_version'] = $version;

	if (!executeRaceUpdate($raceId, $changed)) {
		$result['errors'][] = 'ORIS ID '.$extId.': nepodařilo se uložit změny.';
		cron_oris_sync_log('Error: update failed for race id '.$raceId.' (ORIS ID '.$extId.').');
		return;
	}

	if (!$dataChanged) {
		$result['unchanged']++;
		return;
	}

	$result['updated']++;
	cron_oris_sync_log('Updated race id '.$raceId.' (ORIS ID '.$extId.', version '.($version ?? 'unlisted').'): '.implode(', ', $labels).'.');

	if (array_key_exists('entry_start', $changed)) {
		$newEntryStart = $changed['entry_start'];
		$entryStartOpen = empty($newEntryStart) || OrisLocalTimestamp($newEntryStart) <= time();
		if ($entryStartOpen) {
			$flush = FlushPendingOrisEntries($raceId);
			$result['pending']['ok'] += $flush['ok'];
			$result['pending']['failed'] += $flush['failed'];
			if ($flush['ok'] > 0 || $flush['failed'] > 0)
				cron_oris_sync_log('Race id '.$raceId.': pending ORIS entries flushed, ok '.$flush['ok'].', failed '.$flush['failed'].'.');
		}
	}
}

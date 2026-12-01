<?php
/**
 * Automatic sending of waiting ORIS entries when ORIS entries open (#78).
 *
 * Members may sign up before ORIS entries open; such entries wait in members with
 * sync_status = 'PENDING_CREATE' (or PENDING_UPDATE after an edit made during a send).
 * This script sends them, one by one in sign-up order,
 * shortly after the race's ORIS entry start and keeps retrying for a while, because
 * popular races fill up within hours of opening.
 *
 * Cron setup (hosting scheduler), every 5 minutes, in addition to the daily _cron_.php:
 *   https://<members url>/cron_oris_entries.php?secret=<$g_cron_secret>
 * or from CLI:
 *   php /path/to/members/www/cron_oris_entries.php
 * A run never exceeds $g_oris_entry_run_budget seconds (default 290 = ~4:50), so it ends before
 * the next one starts: it waits only for openings it can still serve within its budget, retries
 * every $g_oris_entry_retry_interval seconds while the opening is less than
 * $g_oris_entry_retry_window seconds old, and leaves the rest to the next run.
 * Times: entry_start is Czech local time (ORIS), compared in $g_timezone, never the server default.
 *
 * Enabled only when $g_oris_auto_sync is true and $g_oris_club_key is set; otherwise
 * it exits quietly. Log: logs/cron_oris_entries.txt
 */
if (!defined('__HIDE_TEST__'))
	define('__HIDE_TEST__', '_KeAr_PHP_WEB_');

// lib/oris_sync.inc.php and connect.inc.php use cwd-relative includes; cron may run from CLI elsewhere.
chdir(dirname(__FILE__));

require_once(dirname(__FILE__) . '/cfg/_globals.php');
require_once(dirname(__FILE__) . '/connect.inc.php');

if (php_sapi_name() !== 'cli') {
	if (!isset($_GET['secret']) || $_GET['secret'] !== $g_cron_secret) {
		http_response_code(403);
		exit('Forbidden');
	}
}

require_once(dirname(__FILE__) . '/common.inc.php');
require_once(dirname(__FILE__) . '/version.inc.php');
require_once(dirname(__FILE__) . '/lib/oris_sync.inc.php');

if (!defined('EMAIL_ENDL'))
	define('EMAIL_ENDL', "\n");

function cron_oris_entries_log($msg) {
	$log_file = dirname(__FILE__) . '/logs/cron_oris_entries.txt';
	$timestamp = date('d.m.Y H:i:s');
	@file_put_contents($log_file, "[$timestamp] $msg\n", FILE_APPEND);
}

/** Summary line used by the cron output, the log and the e2e tests. */
function cron_oris_entries_summary(array $result): string {
	return 'ORIS entries: races='.$result['races']
		.' ok='.$result['ok']
		.' failed='.$result['failed']
		.' pending='.$result['pending']
		.' locked='.($result['locked'] ? 1 : 0)
		.' budget_hit='.($result['budget_hit'] ? 1 : 0)
		.' enabled='.($result['enabled'] ? 1 : 0);
}

/** Sleep until $until (unix time), at most 30 s; the caller re-selects races after each wait. */
function cron_oris_entries_sleep_until(int $until): void {
	$left = min((float)$until, microtime(true) + 30) - microtime(true);
	if ($left > 0)
		usleep((int)($left * 1000000));
}

/**
 * Races with waiting entries (PENDING_CREATE, or PENDING_UPDATE e.g. after an edit made while
 * the entry was being sent) whose ORIS entries are open or open at or before $latestStart
 * (unix time; relays never sync). The bound is passed as Czech local time (entry_start is stored
 * so), computed in PHP, so the MySQL session time zone does not matter.
 */
function cron_oris_entries_races(int $latestStart): array {
	$sql = 'SELECT z.id, z.ext_id, z.nazev, z.datum, z.entry_start FROM `'.TBL_RACE.'` z'
		." WHERE z.ext_id IS NOT NULL AND z.ext_id <> '' AND z.cancelled = 0 AND (z.zebricek & 32) = 0 AND z.datum >= ?"
		.' AND EXISTS (SELECT 1 FROM `'.TBL_ZAVXUS."` x WHERE x.id_zavod = z.id AND x.sync_status IN ('PENDING_CREATE', 'PENDING_UPDATE'))"
		.' AND (z.entry_start IS NULL OR z.entry_start <= ?)'
		.' ORDER BY z.entry_start, z.id';
	$stmt = db_prepare($sql);
	if ($stmt === false)
		throw new RuntimeException('Cannot read race table.');
	$res = db_execute(true, $stmt, 'is', [(int)GetCurrentDate(), MembersLocalDateTime($latestStart)]);
	if ($res === false)
		throw new RuntimeException('Cannot read race table.');
	return $res->fetch_all(MYSQLI_ASSOC);
}

function cron_oris_entries_pending_rows(int $raceId): array {
	$stmt = db_prepare('SELECT * FROM `'.TBL_ZAVXUS."` WHERE id_zavod = ? AND sync_status IN ('PENDING_CREATE', 'PENDING_UPDATE') ORDER BY id");
	if ($stmt === false)
		return [];
	return db_select($stmt, 'i', [$raceId]);
}

/**
 * One pass over a race: sends its waiting entries in sign-up order (id ASC).
 * Stops at the first "not open"/"queued" (ORIS unreachable) answer, since the rest would get
 * the same one; an entry locked by another request (its member is saving it) is skipped.
 */
function cron_oris_entries_pass(array $race, $service, bool $fromCron, array &$result, int $deadline): void {
	if (!empty($race['ext_id']))
		OrisClubEntries($service, $race['ext_id'], 'invalidate');
	foreach (cron_oris_entries_pending_rows((int)$race['id']) as $row) {
		if (time() >= $deadline - OrisIntegrationService::DEADLINE_MIN_CALL_SECONDS) {
			$result['budget_hit'] = true;
			return; // never start a send that could not finish within the run budget
		}
		$action = ($row['sync_status'] === 'PENDING_UPDATE') ? 'update' : 'create';
		$res = processEntry($row, $action, $service, $row['sync_status'], 'locked');
		if ($res === true) {
			$result['ok']++;
		} elseif ($res === false) {
			$result['failed']++;
			cron_oris_entries_failure((int)$row['id'], $race, $fromCron);
		} elseif ($res === 'locked') {
			cron_oris_entries_log('Race id '.$race['id'].': entry id '.$row['id'].' is being saved by another request, skipped.');
		} elseif ($res === 'not_open' || $res === 'queued') {
			cron_oris_entries_log('Race id '.$race['id'].': entry id '.$row['id'].' '.$res.', retrying later.');
			return;
		}
	}
}

/** Failure email to the member and the registrators, when the entry definitely failed. */
function cron_oris_entries_failure(int $entryId, array $race, bool $fromCron): void {
	global $g_fullname, $g_emailadr, $g_baseadr, $g_shortcut;

	$stmt = db_prepare('SELECT z.kat, z.sync_status, u.jmeno, u.prijmeni, u.email FROM `'.TBL_ZAVXUS.'` z'
		.' LEFT JOIN `'.TBL_USER.'` u ON u.id = z.id_user WHERE z.id = ?');
	$rows = ($stmt === false) ? [] : db_select($stmt, 'i', [$entryId]);
	if (empty($rows) || !in_array($rows[0]['sync_status'], ['FAILED_CREATE', 'FAILED_UPDATE'], true))
		return;
	$entry = $rows[0];
	$error = getOrisSyncError($entryId);
	cron_oris_entries_log('Race id '.$race['id'].': entry id '.$entryId.' failed: '.$error);
	if (!$fromCron)
		return;

	$recipients = [];
	foreach (GetAllEmails((string)($entry['email'] ?? '')) as $email)
		$recipients[strtolower($email)] = $email;
	$regs = query_db('SELECT u.email FROM `'.TBL_ACCOUNT.'` a JOIN `'.TBL_USER.'` u ON u.id = a.id_users'
		." WHERE a.policy_regs = 1 AND a.locked = 0 AND u.email IS NOT NULL AND u.email <> ''");
	while ($regs !== false && ($reg = mysqli_fetch_assoc($regs))) {
		foreach (GetAllEmails($reg['email']) as $email)
			$recipients[strtolower($email)] = $email;
	}
	if (empty($recipients))
		return;

	$subject = 'Přihláška do ORISu se nezdařila';
	$msg = 'Automatické odeslání přihlášky do ORISu se nezdařilo.'.EMAIL_ENDL.EMAIL_ENDL;
	$msg .= 'Závod: '.$race['nazev'].EMAIL_ENDL;
	$msg .= 'Datum: '.Date2String((int)$race['datum'], true).EMAIL_ENDL;
	$msg .= 'Člen: '.trim(($entry['prijmeni'] ?? '').' '.($entry['jmeno'] ?? '')).EMAIL_ENDL;
	$msg .= 'Kategorie: '.$entry['kat'].EMAIL_ENDL;
	$msg .= 'Chyba: '.$error.EMAIL_ENDL.EMAIL_ENDL;
	$msg .= 'Přihlášku je třeba upravit nebo vyřešit ručně v přihláškovém systému oddílu '.$g_shortcut.'.'.EMAIL_ENDL;
	$msg .= $g_baseadr.EMAIL_ENDL;

	foreach ($recipients as $email)
		SendEmail($g_fullname, $g_emailadr, '', $email, $msg, $subject);
	cron_oris_entries_log('Race id '.$race['id'].': failure email for entry id '.$entryId.' sent to '.count($recipients).' addresses.');
}

/**
 * @param bool $fromCron true for the scheduled run (HTTP with secret / CLI): sends failure emails.
 * @return array counts: races processed, entries sent ok / failed / still pending, budget_hit
 */
function cron_oris_entries(bool $fromCron): array {
	global $g_oris_auto_sync, $g_oris_club_key;
	global $g_oris_entry_open_delay, $g_oris_entry_retry_interval, $g_oris_entry_retry_window, $g_oris_entry_run_budget;

	// Counted from the request start (hosting cron jitter and the lock wait eat the same budget).
	$startedAt = (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
	$result = ['races' => 0, 'ok' => 0, 'failed' => 0, 'pending' => 0, 'locked' => false, 'enabled' => false, 'budget_hit' => false];
	if (empty($g_oris_auto_sync) || empty($g_oris_club_key))
		return $result;
	$result['enabled'] = true;

	$delay = isset($g_oris_entry_open_delay) ? (int)$g_oris_entry_open_delay : 61;
	$interval = max(1, isset($g_oris_entry_retry_interval) ? (int)$g_oris_entry_retry_interval : 30);
	$window = isset($g_oris_entry_retry_window) ? (int)$g_oris_entry_retry_window : 600;
	$budget = max(0, isset($g_oris_entry_run_budget) ? (int)$g_oris_entry_run_budget : 290);
	$deadline = (int)floor($startedAt + $budget);
	// Races already open are always taken; a future opening is waited for only when its target
	// leaves 30 s of the budget for sending (otherwise the next run takes it as already open).
	$latestStart = function () use ($deadline, $delay) { return max($deadline - 30, time()) - $delay; };

	// Wait briefly for a predecessor that is just finishing its last capped ORIS call, so an
	// overlap delays this run instead of skipping it; the wait counts against this run's budget.
	$lockRes = query_db("SELECT GET_LOCK('members_oris_entries', 20) AS l");
	$lockRow = ($lockRes !== false) ? mysqli_fetch_assoc($lockRes) : null;
	if ($lockRow === null || (int)$lockRow['l'] !== 1) {
		$result['locked'] = true;
		cron_oris_entries_log('Another run is already running, skipping.');
		return $result;
	}

	$races = [];
	try {
		$races = cron_oris_entries_races($latestStart());
		if (!empty($races)) {
			$service = OrisIntegrationServiceFactory::create();
			$service->setDeadline($deadline); // every ORIS call ends by the run deadline
			// Schedule: target = entry start + delay (unknown or past start -> now).
			// A race opening less than $window seconds ago is retried every $interval seconds until
			// the run deadline; older races and races without an entry start get one pass per run.
			// Races are re-selected after every pass and wait, so an opening that becomes servable
			// while this run is busy (it holds the run lock) is still sent at its target.
			$schedule = [];
			$seen = [];
			$addRaces = function (array $list) use (&$schedule, &$seen, $service, $delay, $deadline) {
				$now = time();
				foreach ($list as $race) {
					if (isset($seen[$race['id']]))
						continue;
					$seen[$race['id']] = true;
					$start = empty($race['entry_start']) ? false : OrisLocalTimestamp($race['entry_start']);
					$target = ($start === false) ? $now : $start + $delay;
					$schedule[] = ['race' => $race, 'target' => $target, 'retry' => $start !== false, 'next' => max($now, $target)];
					if ($target > $now)
						OrisPrewarmRace($service, (int)$race['id'], min($target, $deadline) - 2);
				}
			};
			$addRaces($races);
			$processed = [];
			cron_oris_entries_log('Starting run: '.count($races).' races with waiting entries, budget '.$budget.' s.');

			while (!empty($schedule)) {
				if (time() >= $deadline) {
					$result['budget_hit'] = true;
					break;
				}
				usort($schedule, function ($a, $b) { return $a['next'] <=> $b['next']; });
				if ($schedule[0]['next'] > time()) {
					if ($schedule[0]['next'] >= $deadline) {
						$result['budget_hit'] = true;
						break; // nothing more can start within the budget
					}
					cron_oris_entries_sleep_until(min($schedule[0]['next'], $deadline));
					$addRaces(cron_oris_entries_races($latestStart()));
					continue;
				}
				$item = array_shift($schedule);
				$race = $item['race'];

				$processed[$race['id']] = true;
				$result['races'] = count($processed);
				cron_oris_entries_pass($race, $service, $fromCron, $result, $deadline);

				$next = time() + $interval;
				if ($item['retry'] && $next - $item['target'] < $window
					&& count(cron_oris_entries_pending_rows((int)$race['id'])) > 0) {
					if ($next < $deadline) {
						$item['next'] = $next;
						$schedule[] = $item;
					} else {
						$result['budget_hit'] = true; // the next run continues retrying
					}
				}
				if (time() < $deadline)
					$addRaces(cron_oris_entries_races($latestStart()));
			}
		}
	} catch (Throwable $e) {
		cron_oris_entries_log('Error: unexpected '.get_class($e).': '.$e->getMessage());
	} finally {
		query_db("SELECT RELEASE_LOCK('members_oris_entries')");
	}
	try {
		foreach (array_keys($seen ?? []) as $raceId)
			$result['pending'] += count(cron_oris_entries_pending_rows((int)$raceId));
	} catch (Throwable $e) {
		// summary only
	}

	if (!empty($races)) // quiet when there is nothing to send (runs every few minutes)
		cron_oris_entries_log(cron_oris_entries_summary($result));
	return $result;
}

@set_time_limit(0);
ignore_user_abort(true);
db_Connect();
echo cron_oris_entries_summary(cron_oris_entries(true))."\n";

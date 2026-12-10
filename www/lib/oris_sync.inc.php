<?php
require_once("connect.inc.php");
require_once(dirname(__DIR__) . "/timezone.inc.php");
require_once("lib/OrisIntegrationService.php");
require_once __DIR__ . "/oris_entry_lookup.php";
require_once("oris_user.class.php");
require_once("common_race.inc.php");

/** Seconds a sync waits for the per-entry lock (another request is sending the same entry). */
function OrisEntryLockWait() {
    global $g_oris_entry_lock_wait;
    return isset($g_oris_entry_lock_wait) ? max(0, (int)$g_oris_entry_lock_wait) : 15;
}

function OrisEntryLock($id) {
    $res = query_db("SELECT GET_LOCK('members_oris_entry_" . (int)$id . "', " . OrisEntryLockWait() . ") AS l");
    $row = ($res !== false) ? mysqli_fetch_assoc($res) : null;
    return $row !== null && (int)$row['l'] === 1;
}

function OrisEntryUnlock($id) {
    query_db("SELECT RELEASE_LOCK('members_oris_entry_" . (int)$id . "')");
}

/**
 * Sends one TBL_ZAVXUS row to ORIS. Serialized per entry (GET_LOCK) so the cron and a
 * member's own edit never send the same entry twice; the row is re-read after locking.
 *
 * @param string|null $expectStatus skip (return null) when the fresh row no longer has this sync_status
 *                                  (entries cron: someone else already sent it meanwhile)
 * @param string $lockTimeoutResult returned when the lock cannot be taken ('queued' for UI callers)
 * @return true|false|null|'queued'|'not_open' (unchanged contract, see processEntryLocked)
 */
function processEntry($row, $action, $service, $expectStatus = null, $lockTimeoutResult = 'queued') {
    $id = (int)$row['id'];
    if (!OrisEntryLock($id)) {
        return $lockTimeoutResult;
    }
    try {
        $freshRes = query_db("SELECT * FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . $id);
        $fresh = ($freshRes !== false) ? mysqli_fetch_assoc($freshRes) : null;
        if (!$fresh) {
            // Removed meanwhile (e.g. the member signed off while the cron was sending).
            return ($action === 'delete') ? true : null;
        }
        if ($expectStatus !== null && $fresh['sync_status'] !== $expectStatus) {
            return null;
        }
        if ($action === 'create' && !empty($fresh['entry_id'])) {
            // Created by someone else meanwhile: push the current data as an update instead.
            $action = 'update';
        }
        return processEntryLocked($fresh, $action, $service);
    } finally {
        OrisEntryUnlock($id);
    }
}

/**
 * Local removal of a PENDING_CREATE entry (sign-off before it reached ORIS), serialized
 * with a concurrent send by the per-entry lock.
 * @return array ['result' => 'deleted' (removed locally) | 'gone' (already removed) |
 *               'sync' (it has an ORIS entry by now: use the normal ORIS delete path) |
 *               'locked' (being sent right now, nothing done), 'status' => fresh sync_status]
 */
function OrisDeletePendingCreate($id) {
    $id = (int)$id;
    if (!OrisEntryLock($id)) {
        return ['result' => 'locked', 'status' => null];
    }
    try {
        $res = query_db("SELECT `sync_status`, `entry_id` FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . $id);
        $row = ($res !== false) ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return ['result' => 'gone', 'status' => null];
        }
        if (!empty($row['entry_id'])) {
            return ['result' => 'sync', 'status' => $row['sync_status']];
        }
        query_db("DELETE FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . $id);
        return ['result' => 'deleted', 'status' => $row['sync_status']];
    } finally {
        OrisEntryUnlock($id);
    }
}

/**
 * Club entries of an event (getEventEntries with clubid), cached for the current request.
 * The entries cron invalidates it at the start of every pass. Returns null when ORIS
 * could not be asked (callers then proceed without the duplicate check, as before).
 */
function OrisClubEntries($service, $comp, $op = 'get', $entry = null) {
    global $g_external_is_club_id;
    static $cache = [];
    $key = (string)$comp;
    if ($op === 'invalidate') {
        unset($cache[$key]);
        return null;
    }
    if ($op === 'add') {
        if (isset($cache[$key]) && is_array($entry)) {
            $cache[$key][] = $entry;
        }
        return null;
    }
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $entriesRes = $service->getEventEntries($comp, $g_external_is_club_id ?? null);
    } catch (Exception $e) {
        return null;
    }
    $cache[$key] = is_array($entriesRes) ? array_values(array_filter($entriesRes, 'is_array')) : [];
    return $cache[$key];
}

function OrisFindClubUserEntryId($entries, $clubuser) {
    if (!is_array($entries)) {
        return null;
    }
    foreach ($entries as $entry) {
        if (isset($entry['ClubUserID']) && $entry['ClubUserID'] == $clubuser) {
            return $entry['ID'] ?? null;
        }
    }
    return null;
}

/**
 * Success write after ORIS accepted the data read from $row: SYNCED only when the row still
 * holds that data (and status), since an edit made without the lock (e.g. the member's own
 * send timed out on the lock) would otherwise be marked as sent. Otherwise the new entry_id
 * is kept and the row stays to be sent as an update (PENDING_UPDATE; PENDING_DELETE kept).
 * A row removed meanwhile gets its new ORIS entry cancelled (no orphan entry).
 */
function OrisMarkSynced($row, $entryId, $service, $comp = null) {
    $id = (int)$row['id'];
    $entrySql = $entryId ? (int)$entryId : 'NULL';
    // the sent data (only columns present in this installation's table)
    $fields = array_values(array_filter(['sync_status', 'kat', 'si_chip', 'rent_si', 'pozn', 'etapy'],
        function ($field) use ($row) { return array_key_exists($field, $row); }));
    $where = [];
    $params = [];
    foreach ($fields as $field) {
        $where[] = '`' . $field . '` <=> ?';
        $params[] = isset($row[$field]) ? (string)$row[$field] : null;
    }
    $stmt = db_prepare("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = 'SYNCED', `entry_id` = " . $entrySql
        . ", `sync_timestamp` = NOW(), `sync_error_payload` = NULL WHERE `id` = " . $id . " AND " . implode(' AND ', $where));
    $affected = ($stmt === false) ? false : db_execute(false, $stmt, str_repeat('s', count($params)), $params);
    if ($affected !== false && $affected > 0) {
        return;
    }

    $res = query_db("SELECT * FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . $id);
    $current = ($res !== false) ? mysqli_fetch_assoc($res) : null;
    if (!$current) {
        if ($entryId && empty($row['entry_id'])) {
            try {
                $service->deleteEntry($entryId);
                if (!empty($comp)) {
                    OrisClubEntries($service, $comp, 'invalidate');
                }
            } catch (Exception $e) {
                // the local entry is gone either way; keep a trace for a manual cancel in ORIS
                @file_put_contents(dirname(__DIR__) . '/logs/cron_oris_entries.txt', '[' . date('d.m.Y H:i:s') . '] Error: ORIS entry '
                    . $entryId . ' of removed local entry id ' . $id . ' could not be cancelled: ' . $e->getMessage() . "\n", FILE_APPEND);
            }
        }
        return;
    }
    $same = ($current['sync_status'] === 'SYNCED') && ((string)$current['entry_id'] === (string)($entryId ?: ''));
    foreach (array_slice($fields, 1) as $field) {
        $same = $same && ((string)($current[$field] ?? "\0null") === (string)($row[$field] ?? "\0null"));
    }
    if ($same) {
        return; // matched, nothing changed (same second)
    }
    if ($current['sync_status'] === 'PENDING_DELETE') {
        query_db("UPDATE `" . TBL_ZAVXUS . "` SET `entry_id` = " . $entrySql . " WHERE `id` = " . $id);
    } else {
        query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = 'PENDING_UPDATE', `entry_id` = " . $entrySql
            . ", `sync_error_payload` = NULL WHERE `id` = " . $id);
    }
}

/**
 * SET fragment for an edit of an ORIS-linked entry: decided at write time (not from an earlier
 * read), so an entry the cron sent in between becomes PENDING_UPDATE instead of keeping the
 * new data unsent; an entry never sent stays PENDING_CREATE.
 */
function OrisEditSyncStatusSql() {
    return ", `sync_status` = IF(`sync_status` = 'PENDING_CREATE' AND `entry_id` IS NULL, 'PENDING_CREATE', 'PENDING_UPDATE')";
}

/** ORIS refused an entry because the entry window is closed ("Mimo termín přihlášek"). */
function OrisIsClosedRegistrationError($e) {
    if (!($e instanceof OrisApiException)) {
        return false;
    }
    return stripos((string)$e->getApiStatus(), 'Mimo term') !== false
        || strpos($e->getMessage(), 'Mimo termín přihlášek') !== false;
}

function OrisIsTransientError($e) {
    return $e instanceof OrisNetworkException
        || ($e instanceof OrisApiException && strpos($e->getMessage(), 'API Error or HTTP 5') !== false);
}

/**
 * ORIS event (getEvent), cached for the current request (the entries cron pre-warms it
 * before an opening so that only createEntry calls go out at the opening time).
 * Exceptions from getEvent propagate; only successful responses are cached.
 */
function OrisEventCached($service, $comp, $refresh = false) {
    static $cache = [];
    $key = (string)$comp;
    if (!$refresh && array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $eventRes = $service->getEvent($comp);
    if (!is_array($eventRes)) {
        return [];
    }
    $cache[$key] = $eventRes;
    return $eventRes;
}

function OrisEventClassesCached($service, $comp, $refresh = false) {
    $event = OrisEventCached($service, $comp, $refresh);
    return (isset($event['Classes']) && is_array($event['Classes'])) ? $event['Classes'] : [];
}

/**
 * After ORIS refused an entry as "Mimo termín přihlášek": true when the entry window has
 * not opened yet (or cannot be verified), false when its last deadline has already passed.
 */
function OrisEntriesNotOpenYet($service, $comp) {
    try {
        $event = OrisEventCached($service, $comp, true);
    } catch (Exception $e) {
        return true; // unverifiable: keep the sign-up waiting rather than dropping it
    }
    $start = !empty($event['EntryStart']) ? OrisLocalTimestamp($event['EntryStart']) : false; // ORIS: Czech local time
    if ($start !== false && $start > time()) {
        return true;
    }
    $deadlines = [];
    foreach (['EntryDate1', 'EntryDate2', 'EntryDate3'] as $field) {
        $ts = !empty($event[$field]) ? OrisLocalTimestamp($event[$field]) : false;
        if ($ts !== false) {
            $deadlines[] = $ts;
        }
    }
    return empty($deadlines) || max($deadlines) > time();
}

function OrisFindClassId(array $classes, $katName) {
    foreach ($classes as $cls) {
        if (!is_array($cls)) continue;
        if (trim($cls['Name'] ?? '') === trim($katName)) {
            return $cls['ID'] ?? null;
        }
    }
    return null;
}

/**
 * ORIS club user ID for a registration number, cached for the current request.
 * @return array ['id' => clubuser|null, 'queued' => true when ORIS was unreachable]
 */
function OrisClubUserCached($service, $rgnum) {
    global $g_external_is_club_id;
    static $cache = [];
    $key = (string)$rgnum;
    if (isset($cache[$key])) {
        return ['id' => $cache[$key], 'queued' => false];
    }

    $clubuser = null;
    try {
        $userApiRes = $service->getUser($rgnum);
        if (is_array($userApiRes) && isset($userApiRes['ID'])) {
            $globalUserId = $userApiRes['ID'];

            try {
                $clubUsersRes = $service->getClubUsers($globalUserId);
                if (is_array($clubUsersRes)) {
                    $clubUsers = $clubUsersRes;
                    if (isset($clubUsers['ID'])) {
                        $clubUsers = [$clubUsers];
                    }

                    $clubId = $g_external_is_club_id ?? null;

                    foreach ($clubUsers as $cu) {
                        if (isset($cu['ID'])) {
                            if ($clubId && isset($cu['ClubID']) && $cu['ClubID'] == $clubId) {
                                $clubuser = $cu['ID'];
                                break;
                            }
                            if (empty($clubuser)) {
                                $clubuser = $cu['ID'];
                            }
                        }
                    }
                }
            } catch (Exception $e) {
                if (OrisIsTransientError($e)) {
                    return ['id' => null, 'queued' => true];
                }
            }
        }
    } catch (Exception $e) {
        if (OrisIsTransientError($e)) {
            return ['id' => null, 'queued' => true];
        }
    }

    if (!empty($clubuser)) {
        $cache[$key] = $clubuser;
    }
    return ['id' => $clubuser, 'queued' => false];
}

/** ORIS registration number of a members user row (club shortcut + 4 digits). */
function OrisUserRegNumber($userRow) {
    global $g_shortcut;
    $rgnum = $userRow['reg'] ?? null;
    if (!empty($rgnum) && !preg_match('/^[A-Z]{3}/', $rgnum)) {
        $rgnum = $g_shortcut . str_pad($rgnum, 4, '0', STR_PAD_LEFT);
    }
    return $rgnum;
}

/**
 * Pre-warm the per-request caches for a race (event classes and the club users of its
 * pending entries) so that at the opening only createEntry calls go out. Errors are ignored:
 * processEntry repeats the lookups if a cache stayed empty.
 */
function OrisPrewarmRace($service, $raceId, $until = null) {
    $raceRes = query_db("SELECT `ext_id` FROM `" . TBL_RACE . "` WHERE `id` = " . (int)$raceId);
    $raceRow = ($raceRes !== false) ? mysqli_fetch_assoc($raceRes) : null;
    if (!$raceRow || empty($raceRow['ext_id'])) {
        return;
    }
    try {
        OrisEventClassesCached($service, $raceRow['ext_id']);
    } catch (Exception $e) {
        // processEntry fetches again
    }
    // Pending creates and updates (PENDING_UPDATE without entry_id may create too).
    $usersRes = query_db("SELECT DISTINCT u.* FROM `" . TBL_ZAVXUS . "` z JOIN `" . TBL_USER . "` u ON u.`id` = z.`id_user`"
        . " WHERE z.`id_zavod` = " . (int)$raceId . " AND z.`sync_status` IN ('PENDING_CREATE', 'PENDING_UPDATE')");
    while ($usersRes !== false && ($userRow = mysqli_fetch_assoc($usersRes))) {
        if ($until !== null && time() >= $until) {
            break; // never delay the opening (or the run deadline) for pre-warming
        }
        if (!empty($userRow['oris_id'])) {
            continue;
        }
        $rgnum = OrisUserRegNumber($userRow);
        if (!empty($rgnum)) {
            OrisClubUserCached($service, $rgnum);
        }
    }
}

/** processEntry body; the caller holds the per-entry lock and passes a freshly read row. */
function processEntryLocked($row, $action, $service) {
    $id = $row['id'];
    $userId = $row['id_user'];
    $raceId = $row['id_zavod'];

    // Get Race ORIS ID
    $raceQuery = "SELECT * FROM `" . TBL_RACE . "` WHERE `id` = " . (int)$raceId;
    $raceRes = query_db($raceQuery);
    $raceRow = mysqli_fetch_assoc($raceRes);

    $comp = $raceRow['ext_id'] ?? null;
    if (empty($comp)) {
        query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = 'LOCAL_ONLY' WHERE `id` = " . (int)$id);
        return;
    }

    // Relay races (zebricek flag 32 = Štafety) use a completely different ORIS entry
    // process (team/leg registration) - always skip, don't persist any sync_status so
    // the entry resumes normal syncing automatically if the flag is ever corrected.
    // Checked before any ORIS API call (user lookup included) so relay races never
    // contact ORIS at all. A delete still has to complete locally (the entry may have been
    // SYNCED before the flag was set), otherwise callers would report a sync error and
    // leave the row stuck in PENDING_DELETE.
    if (((int)($raceRow['zebricek'] ?? 0) & 32) !== 0) {
        if ($action === 'delete') {
            query_db("DELETE FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . (int)$id);
            return true;
        }
        return;
    }

    // Local-only category (e.g. a coach travelling with the club without running) -
    // the entry lives only in members. An ORIS entry left over from a previous
    // category is cancelled; otherwise ORIS is never contacted.
    if (IsLocalOnlyCategory($row['kat'] ?? '')) {
        $staleEntryId = $row['entry_id'] ?? null;
        if (!empty($staleEntryId)) {
            try {
                try {
                    $service->deleteEntry($staleEntryId);
                } catch (OrisApiException $e) {
                    // An organiser may already have removed the previous entry.
                    // Only confirmed absence allows the local-only change to proceed.
                    if (strpos($e->getMessage(), 'API Error or HTTP 5') !== false
                        || orisEntryExists($service, $comp, $staleEntryId)) {
                        throw $e;
                    }
                }
            } catch (Exception $e) {
                $errMsg = $e->getMessage();
                if ($e instanceof OrisNetworkException || ($e instanceof OrisApiException && strpos($errMsg, 'API Error or HTTP 5') !== false)) {
                    return 'queued';
                }
                $errorPayload = correct_sql_string(json_encode(['status' => 'error', 'message' => $errMsg]));
                $failedStatus = 'FAILED_' . strtoupper($action);
                $res = query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = '$failedStatus', `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
                if (!$res) {
                    query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
                }
                return false;
            }
        }
        if ($action === 'delete') {
            query_db("DELETE FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . (int)$id);
        } else {
            query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = 'LOCAL_ONLY', `entry_id` = NULL, `sync_error_payload` = NULL WHERE `id` = " . (int)$id);
        }
        return true;
    }

    // Get ORIS user ID
    $userQuery = "SELECT * FROM `" . TBL_USER . "` WHERE `id` = " . (int)$userId;
    $userRes = query_db($userQuery);
    $userRow = mysqli_fetch_assoc($userRes);

    $clubuser = null;
    $rgnum = null;
    if ($userRow && isset($userRow['reg'])) {
        $rgnum = OrisUserRegNumber($userRow);

        if (isset($userRow['oris_id']) && !empty($userRow['oris_id'])) {
            $clubuser = $userRow['oris_id'];
        }

        if (empty($clubuser) && !empty($rgnum)) {
            $lookup = OrisClubUserCached($service, $rgnum);
            if ($lookup['queued']) {
                return 'queued';
            }
            $clubuser = $lookup['id'];
        }
    }

    // Check if ORIS entries are open yet
    $entryStart = $raceRow['entry_start'] ?? null;
    if (!empty($entryStart)) {
        $entryStartTs = OrisLocalTimestamp($entryStart); // stored ORIS local time
        if ($entryStartTs !== false && $entryStartTs > time()) {
            return 'not_open';
        }
    }

    // Map category name to ORIS class ID
    $classId = null;
    $katName = $row['kat'];
    if (!empty($comp)) {
        try {
            $classId = OrisFindClassId(OrisEventClassesCached($service, $comp), $katName);
            if (empty($classId)) {
                // The cached class list may predate a change in ORIS: check once more uncached.
                $classId = OrisFindClassId(OrisEventClassesCached($service, $comp, true), $katName);
            }
        } catch (Exception $e) {
            if (OrisIsTransientError($e)) {
                return 'queued';
            }
        }
    }

    if (empty($classId)) {
        $errorPayload = correct_sql_string(json_encode(['status' => 'error', 'message' => "Nelze spárovat kategorii '$katName' s ORISem."]));
        $failedStatus = 'FAILED_' . strtoupper($action);
        $res = query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = '$failedStatus', `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        if (!$res) {
            // FAILED_* not yet in ENUM (migration pending) — save at least the error payload
            query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        }
        return false;
    }

    $si = $row['si_chip'];
    if (empty($si) && !empty($userRow['si_chip'])) {
        $si = $userRow['si_chip'];
    }
    $rentSi = $row['rent_si'] ?? 0;
    $note = $row['pozn'] ?? '';

    $etapCount = IsMultiEtapaRace($raceRow) ? (int)$raceRow['etap'] : 0;
    $selectedEtapy = $etapCount > 0 ? ParseEtapyString($row['etapy'] ?? null) : [];

    if ($etapCount > 0 && $action !== 'delete' && empty($selectedEtapy)) {
        $errorPayload = correct_sql_string(json_encode(['status' => 'error', 'message' => 'Je třeba vybrat alespoň jednu etapu.']));
        $failedStatus = 'FAILED_' . strtoupper($action);
        $res = query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = '$failedStatus', `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        if (!$res) {
            query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        }
        return false;
    }

    if (empty($clubuser)) {
        $errorPayload = correct_sql_string(json_encode(['status' => 'error', 'message' => 'Chybí ORIS ID uživatele v klubu (clubuser).']));
        $failedStatus = 'FAILED_' . strtoupper($action);
        $res = query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = '$failedStatus', `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        if (!$res) {
            query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        }
        return false;
    }

    $calledCreate = false;
    try {
        $response = [];

        if ($action === 'create') {
            // Duplicate check: one club-filtered getEventEntries per request / cron pass.
            $existingEntryId = null;
            if (!empty($comp) && !empty($clubuser)) {
                $existingEntryId = OrisFindClubUserEntryId(OrisClubEntries($service, $comp), $clubuser);
            }

            if (!empty($existingEntryId)) {
                $updateDto = new OrisEntryRequestDTO($clubuser, $classId, $si, (bool)$rentSi, $note, $existingEntryId, $etapCount, $selectedEtapy);
                $response = $service->updateEntry($updateDto);
                $action = 'update';
            } else {
                $createDto = new OrisEntryRequestDTO($clubuser, $classId, $si, (bool)$rentSi, $note, null, $etapCount, $selectedEtapy);
                $calledCreate = true;
                $response = $service->createEntry($createDto);
            }
        } elseif ($action === 'update') {
            $entryIdToUpdate = $row['entry_id'] ?? null;

            if (empty($entryIdToUpdate) && !empty($comp) && !empty($clubuser)) {
                try {
                    global $g_external_is_club_id;
                    $entriesRes = $service->getEventEntries($comp, $g_external_is_club_id ?? null);
                    if (is_array($entriesRes)) {
                        foreach ($entriesRes as $entry) {
                            if (isset($entry['ClubUserID']) && $entry['ClubUserID'] == $clubuser) {
                                $entryIdToUpdate = $entry['ID'];
                                break;
                            }
                        }
                    }
                } catch (Exception $e) {
                    // ignore
                }
            }

            if (empty($entryIdToUpdate)) {
                // Fall back to create if no existing entry found
                $createDto = new OrisEntryRequestDTO($clubuser, $classId, $si, (bool)$rentSi, $note, null, $etapCount, $selectedEtapy);
                $calledCreate = true;
                $response = $service->createEntry($createDto);
            } else {
                $updateDto = new OrisEntryRequestDTO($clubuser, $classId, $si, (bool)$rentSi, $note, $entryIdToUpdate, $etapCount, $selectedEtapy);
                $response = $service->updateEntry($updateDto);
            }
        } elseif ($action === 'delete') {
            $entryIdToDelete = $row['entry_id'] ?? null;

            if (empty($entryIdToDelete) && !empty($comp) && !empty($clubuser)) {
                try {
                    global $g_external_is_club_id;
                    $entriesRes = $service->getEventEntries($comp, $g_external_is_club_id ?? null);
                    if (is_array($entriesRes)) {
                        foreach ($entriesRes as $entry) {
                            if (isset($entry['ClubUserID']) && $entry['ClubUserID'] == $clubuser) {
                                $entryIdToDelete = $entry['ID'];
                                break;
                            }
                        }
                    }
                } catch (Exception $e) {
                    // ignore
                }
            }

            if (empty($entryIdToDelete)) {
                $response = ['ID' => null];
            } else {
                try {
                    $response = $service->deleteEntry($entryIdToDelete);
                } catch (OrisApiException $e) {
                    // The entry may already be gone from ORIS (e.g. removed by the organiser),
                    // in which case ORIS refuses the delete. Then only the local entry is left
                    // to remove; any other refusal (or a 5xx) is a real failure.
                    if (strpos($e->getMessage(), 'API Error or HTTP 5') !== false
                        || orisEntryExists($service, $comp, $entryIdToDelete)) {
                        throw $e;
                    }
                    $response = ['ID' => null];
                }
            }
        }

        $entryId = $response['Entry']['ID'] ?? $response['ID'] ?? null;
        if (empty($entryId)) {
            if ($action === 'update' && !empty($entryIdToUpdate)) {
                $entryId = $entryIdToUpdate;
            } elseif ($action === 'update' && !empty($existingEntryId)) {
                $entryId = $existingEntryId;
            } else {
                $entryId = $row['entry_id'];
            }
        }

        if ($action === 'delete') {
            OrisClubEntries($service, $comp, 'invalidate');
            query_db("DELETE FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . (int)$id);
        } else {
            if ($calledCreate && $entryId && !empty($comp)) {
                OrisClubEntries($service, $comp, 'add', ['ID' => $entryId, 'ClubUserID' => $clubuser]);
            }
            OrisMarkSynced($row, $entryId, $service, $comp);
        }
        return true;

    } catch (Exception $e) {
        $errMsg = $e->getMessage();

        if ($e instanceof OrisNetworkException || ($e instanceof OrisApiException && strpos($errMsg, 'API Error or HTTP 5') !== false)) {
            return 'queued';
        }

        // ORIS entries not open yet (local entry_start unknown or stale): keep the row
        // pending for the entries cron instead of failing (and rolling back) the sign-up.
        // After the last deadline the refusal stays a definite failure.
        if ($calledCreate && OrisIsClosedRegistrationError($e) && OrisEntriesNotOpenYet($service, $comp)) {
            return 'not_open';
        }

        $errorData = [
            'status'     => 'error',
            'message'    => $errMsg,
            'api_status' => ($e instanceof OrisApiException) ? $e->getApiStatus() : 'Exception',
            'api_data'   => ($e instanceof OrisApiException) ? $e->getApiData() : null,
        ];
        $errorPayload = correct_sql_string(json_encode($errorData));
        $failedStatus = 'FAILED_' . strtoupper($action);
        $res = query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = '$failedStatus', `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        if (!$res) {
            query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_error_payload` = '$errorPayload' WHERE `id` = " . (int)$id);
        }
        return false;
    }
}

/**
 * Member-facing message for an entry saved while ORIS entries are not open yet.
 * With automatic sync on, the entries cron sends it after the opening; otherwise $oldMessage.
 */
function OrisNotOpenMessage($raceId, $oldMessage) {
    global $g_oris_auto_sync;
    if (empty($g_oris_auto_sync)) {
        return $oldMessage;
    }
    $msg = 'Přihláška uložena. Do ORISu bude odeslána automaticky po otevření přihlášek';
    $res = query_db("SELECT `entry_start` FROM `" . TBL_RACE . "` WHERE `id` = " . (int)$raceId);
    $row = ($res !== false) ? mysqli_fetch_assoc($res) : null;
    $ts = !empty($row['entry_start']) ? OrisLocalTimestamp($row['entry_start']) : false;
    if ($ts !== false) {
        $msg .= ' (' . MembersLocalDateTime($ts, 'd.m.Y H:i') . ')';
    }
    return $msg . '.';
}

function OrisEntryWasSynced($prev) {
    return in_array($prev['sync_status'] ?? '', ['SYNCED', 'LOCAL_ONLY'], true);
}

// Did a field that ORIS receives change? Local-only fields (pozn_in, termin,
// transport, ...) do not count. $values = new unescaped values of the fields
// being saved; a field not given is unchanged.
function OrisEntryFieldsChanged($prev, array $values) {
    foreach (['kat', 'pozn', 'etapy', 'si_chip', 'rent_si'] as $field) {
        if (array_key_exists($field, $values) && (string)($prev[$field] ?? '') !== (string)($values[$field] ?? '')) {
            return true;
        }
    }
    return false;
}

// Does an edited entry have to be sent to ORIS? Entries not settled in ORIS
// (PENDING_* / FAILED_*) always, so the save retries the sync; settled ones only
// when a field ORIS receives changed.
function OrisEntryNeedsSync($prev, array $values) {
    return !OrisEntryWasSynced($prev) || OrisEntryFieldsChanged($prev, $values);
}

// Unescaped value of an etapy SQL literal ('NULL' or a quoted list). Etapy hold
// only stage numbers and commas, so escaping never changes them.
function OrisEtapyFromSql($etapy_sql) {
    return $etapy_sql === 'NULL' ? null : substr($etapy_sql, 1, -1);
}

function getOrisSyncError($id) {
    $q = query_db("SELECT sync_error_payload FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . (int)$id);
    if ($q && $r = mysqli_fetch_assoc($q)) {
        if (!empty($r['sync_error_payload'])) {
            $err = json_decode($r['sync_error_payload'], true);
            // Prefer a human-readable ORIS API string (e.g. "Neplatná kategorie")
            if (!empty($err['api_data']) && is_string($err['api_data'])) {
                return $err['api_data'];
            }
            // Fall back to the API status (also readable, e.g. "Neplatná kategorie")
            if (!empty($err['api_status']) && is_string($err['api_status'])
                && $err['api_status'] !== 'Exception') {
                return $err['api_status'];
            }
            return $err['message'] ?? 'Neznámá chyba';
        }
    }
    return 'Neznámá chyba';
}
?>

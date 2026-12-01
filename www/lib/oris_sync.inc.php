<?php
require_once("connect.inc.php");
require_once("lib/OrisIntegrationService.php");
require_once __DIR__ . "/oris_entry_lookup.php";
require_once("oris_user.class.php");
require_once("common_race.inc.php");

/**
 * Sends one TBL_ZAVXUS row to ORIS. Serialized per entry (GET_LOCK) so the cron and a
 * member's own edit never send the same entry twice; the row is re-read after locking.
 *
 * @return true|false|null|'queued'|'not_open' (unchanged contract, see processEntryLocked)
 */
function processEntry($row, $action, $service) {
    $id = (int)$row['id'];
    $lockName = 'members_oris_entry_' . $id;
    $lockRes = query_db("SELECT GET_LOCK('" . $lockName . "', 15) AS l");
    $lockRow = ($lockRes !== false) ? mysqli_fetch_assoc($lockRes) : null;
    if ($lockRow === null || (int)$lockRow['l'] !== 1) {
        return 'queued';
    }
    try {
        $freshRes = query_db("SELECT * FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . $id);
        $fresh = ($freshRes !== false) ? mysqli_fetch_assoc($freshRes) : null;
        if (!$fresh) {
            // Removed meanwhile (e.g. the member signed off while the cron was sending).
            return ($action === 'delete') ? true : null;
        }
        if ($action === 'create' && !empty($fresh['entry_id'])) {
            // Created by someone else meanwhile: push the current data as an update instead.
            $action = 'update';
        }
        return processEntryLocked($fresh, $action, $service);
    } finally {
        query_db("SELECT RELEASE_LOCK('" . $lockName . "')");
    }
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
    $start = !empty($event['EntryStart']) ? strtotime($event['EntryStart']) : false;
    if ($start !== false && $start > time()) {
        return true;
    }
    $deadlines = [];
    foreach (['EntryDate1', 'EntryDate2', 'EntryDate3'] as $field) {
        $ts = !empty($event[$field]) ? strtotime($event[$field]) : false;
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
function OrisPrewarmRace($service, $raceId) {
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
    $usersRes = query_db("SELECT DISTINCT u.* FROM `" . TBL_ZAVXUS . "` z JOIN `" . TBL_USER . "` u ON u.`id` = z.`id_user`"
        . " WHERE z.`id_zavod` = " . (int)$raceId . " AND z.`sync_status` = 'PENDING_CREATE'");
    while ($usersRes !== false && ($userRow = mysqli_fetch_assoc($usersRes))) {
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
        $entryStartTs = strtotime($entryStart);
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
            $existingEntryId = null;
            if (!empty($comp) && !empty($clubuser)) {
                try {
                    $entriesRes = $service->getEventEntries($comp);
                    if (is_array($entriesRes)) {
                        foreach ($entriesRes as $entry) {
                            if (isset($entry['ClubUserID']) && $entry['ClubUserID'] == $clubuser) {
                                $existingEntryId = $entry['ID'];
                                break;
                            }
                        }
                    }
                } catch (Exception $e) {
                    // proceed with create
                }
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
                    $entriesRes = $service->getEventEntries($comp);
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
                    $entriesRes = $service->getEventEntries($comp);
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
            query_db("DELETE FROM `" . TBL_ZAVXUS . "` WHERE `id` = " . (int)$id);
        } else {
            query_db("UPDATE `" . TBL_ZAVXUS . "` SET `sync_status` = 'SYNCED', `entry_id` = " . ($entryId ? (int)$entryId : "NULL") . ", `sync_timestamp` = NOW(), `sync_error_payload` = NULL WHERE `id` = " . (int)$id);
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
    $ts = !empty($row['entry_start']) ? strtotime($row['entry_start']) : false;
    if ($ts !== false) {
        $msg .= ' (' . date('d.m.Y H:i', $ts) . ')';
    }
    return $msg . '.';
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

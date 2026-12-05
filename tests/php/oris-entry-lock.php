<?php
// Per-entry lock and concurrency guarantees of processEntry (#78), driven with a stub ORIS
// service. Needs the autotest database (www/cfg/_cfg.php), so run it in the web container:
//   docker compose -p members-oris-sync -f docker-compose.autotest.yml exec web php tests/php/oris-entry-lock.php
// A second DB connection plays the other request (member edit / sign-off / cron holding the lock).
define('__HIDE_TEST__', '_KeAr_PHP_WEB_');
chdir(__DIR__ . '/../../www');
require_once 'cfg/_globals.php';
require_once 'connect.inc.php';
require_once 'common.inc.php';
require_once 'lib/oris_sync.inc.php';

$g_oris_entry_lock_wait = 1;
db_Connect();
$other = new mysqli($g_dbserver, $g_dbuser, $g_dbpass, $g_dbname, $g_dbport);
$other->query('SET CHARACTER SET UTF8');

class StubOris {
    public $calls = [];
    public $onCreate = null;
    private $nextId = 9000;
    public function getUser($rgnum) { $this->calls[] = "getUser $rgnum"; return ['ID' => '2' . substr($rgnum, -4)]; }
    public function getClubUsers($user) { return [['ID' => '3' . substr($user, 1), 'ClubID' => '205']]; }
    public function getEvent($id) {
        $this->calls[] = "getEvent $id";
        return ['ID' => $id, 'EntryStart' => '', 'EntryDate1' => date('Y-m-d H:i:s', time() + 86400),
            'Classes' => [['ID' => '1', 'Name' => 'H21C'], ['ID' => '2', 'Name' => 'D21C']]];
    }
    public function getEventEntries($id, $club = null) { $this->calls[] = "getEventEntries $id club=$club"; return []; }
    public function createEntry($dto) {
        $this->calls[] = "createEntry {$dto->clubuser} class={$dto->classId}";
        $id = ++$this->nextId;
        if ($this->onCreate) { ($this->onCreate)($id); }
        return ['ID' => $id];
    }
    public function updateEntry($dto) { $this->calls[] = "updateEntry {$dto->entryId} class={$dto->classId}"; return ['ID' => $dto->entryId]; }
    public function deleteEntry($id) { $this->calls[] = "deleteEntry $id"; return ['ID' => null]; }
    public function only($prefix) { return array_values(array_filter($this->calls, fn($c) => strpos($c, $prefix) === 0)); }
}

$checks = 0;
function check($name, $actual, $expected) {
    global $checks;
    if ($actual !== $expected) {
        throw new RuntimeException("Failed: $name\n  expected " . var_export($expected, true) . "\n  got      " . var_export($actual, true));
    }
    $checks++;
}
function row($id) {
    $res = query_db('SELECT * FROM `' . TBL_ZAVXUS . '` WHERE id = ' . (int)$id);
    return $res ? mysqli_fetch_assoc($res) : null;
}
function addRow($userId, $status = 'PENDING_CREATE', $entryId = 'NULL', $kat = 'H21C') {
    global $raceId, $db_conn;
    query_db('INSERT INTO `' . TBL_ZAVXUS . "` (id_user, id_zavod, kat, sync_status, entry_id) VALUES ($userId, $raceId, '$kat', '$status', $entryId)");
    return (int)mysqli_insert_id($db_conn);
}
function dropRow($id) { query_db('DELETE FROM `' . TBL_ZAVXUS . '` WHERE id = ' . (int)$id); }

$marker = 'php-oris-entry-lock-78';
query_db('DELETE FROM `' . TBL_ZAVXUS . '` WHERE id_user IN (SELECT id FROM `' . TBL_USER . "` WHERE sort_name = '$marker')");
query_db('DELETE FROM `' . TBL_USER . "` WHERE sort_name = '$marker'");
query_db('DELETE FROM `' . TBL_RACE . "` WHERE nazev = '$marker'");
query_db('INSERT INTO `' . TBL_RACE . "` (ext_id, datum, nazev, misto, typ, typ0, kategorie, poznamka, vedouci, poslano, modify_flag, transport, ubytovani)
    VALUES ('987654', " . (time() + 30 * 86400) . ", '$marker', 'x', 'ob', 'Z', 'H21C;D21C', '', 0, 0, 0, 0, 0)");
$raceId = (int)mysqli_insert_id($db_conn);
$users = [];
foreach (['9971', '9972'] as $reg) {
    query_db('INSERT INTO `' . TBL_USER . "` (prijmeni, jmeno, reg, sort_name, hidden, mesto, psc, rc) VALUES ('Lock', 'Test', '$reg', '$marker', 1, '', '', '')");
    $users[$reg] = (int)mysqli_insert_id($db_conn);
}
$u1 = $users['9971'];
$u2 = $users['9972'];

try {
    // create -> update: the row got an entry_id while this request waited (stale $row without it).
    $id = addRow($u1, 'PENDING_CREATE', 777);
    $svc = new StubOris();
    $res = processEntry(['id' => $id, 'entry_id' => null, 'sync_status' => 'PENDING_CREATE'], 'create', $svc);
    check('switch: result', $res, true);
    check('switch: no createEntry', $svc->only('createEntry'), []);
    check('switch: updateEntry of the existing entry', $svc->only('updateEntry'), ['updateEntry 777 class=1']);
    check('switch: synced', [row($id)['sync_status'], row($id)['entry_id']], ['SYNCED', '777']);
    dropRow($id);

    // Row deleted (sign-off) before the lock was taken.
    $id = addRow($u1);
    dropRow($id);
    $svc = new StubOris();
    check('deleted: create -> null', processEntry(['id' => $id], 'create', $svc), null);
    check('deleted: delete -> true', processEntry(['id' => $id], 'delete', $svc), true);
    check('deleted: no ORIS calls', $svc->calls, []);

    // Lock held by another request: 'queued' (UI) / 'locked' (cron), row untouched, no ORIS call.
    $id = addRow($u1);
    $other->query("SELECT GET_LOCK('members_oris_entry_$id', 0)");
    $svc = new StubOris();
    check('locked: queued', processEntry(row($id), 'create', $svc), 'queued');
    check('locked: cron result', processEntry(row($id), 'create', $svc, 'PENDING_CREATE', 'locked'), 'locked');
    check('locked: row untouched', [row($id)['sync_status'], row($id)['entry_id']], ['PENDING_CREATE', null]);
    check('locked: no ORIS calls', $svc->calls, []);
    check('locked: sign-off refused', OrisDeletePendingCreate($id)['result'], 'locked');
    check('locked: row kept', row($id) !== null, true);
    // Sign-off of a row the cron is sending (e.g. PENDING_UPDATE): 'locked', nothing deleted.
    query_db('UPDATE `' . TBL_ZAVXUS . "` SET sync_status = 'PENDING_DELETE', entry_id = 4242 WHERE id = $id");
    check('locked delete: locked', processEntry(row($id), 'delete', $svc, null, 'locked'), 'locked');
    check('locked delete: row kept', [row($id)['sync_status'], row($id)['entry_id']], ['PENDING_DELETE', '4242']);
    check('locked delete: no ORIS calls', $svc->calls, []);
    query_db('UPDATE `' . TBL_ZAVXUS . "` SET sync_status = 'PENDING_CREATE', entry_id = NULL WHERE id = $id");
    $other->query("SELECT RELEASE_LOCK('members_oris_entry_$id')");

    // C-1: the member edits the row (their own send timed out on the lock) while the cron's
    // createEntry is in flight -> not SYNCED but PENDING_UPDATE with the new entry_id.
    $svc = new StubOris();
    $svc->onCreate = function () use ($other, $id) {
        $other->query('UPDATE `' . TBL_ZAVXUS . "` SET kat = 'D21C' WHERE id = $id");
    };
    check('edit during send: result', processEntry(row($id), 'create', $svc, 'PENDING_CREATE', 'locked'), true);
    $r = row($id);
    check('edit during send: pending update keeps entry', [$r['sync_status'], $r['kat'], $r['entry_id'] !== null], ['PENDING_UPDATE', 'D21C', true]);
    $entryId = $r['entry_id'];
    // The next cron pass sends the edit as an update.
    $svc = new StubOris();
    check('edit during send: update sent', processEntry($r, 'update', $svc, 'PENDING_UPDATE', 'locked'), true);
    check('edit during send: updateEntry with new class', $svc->only('updateEntry'), ["updateEntry $entryId class=2"]);
    check('edit during send: synced', row($id)['sync_status'], 'SYNCED');

    // Cron skips a row someone else already sent (status changed since the pass selected it).
    $svc = new StubOris();
    check('expect status: skipped', processEntry(row($id), 'update', $svc, 'PENDING_UPDATE', 'locked'), null);
    check('expect status: no ORIS calls', $svc->calls, []);
    dropRow($id);

    // Sign-off during the send: the local row disappears while createEntry is in flight ->
    // the new ORIS entry is cancelled (no orphan).
    OrisClubEntries(null, '987654', 'invalidate'); // the stub keeps no entries
    $id = addRow($u1);
    $svc = new StubOris();
    $svc->onCreate = function () use ($other, $id) {
        $other->query('DELETE FROM `' . TBL_ZAVXUS . "` WHERE id = $id");
    };
    processEntry(row($id), 'create', $svc);
    check('orphan: deleteEntry of the new entry', $svc->only('deleteEntry'), ['deleteEntry 9001']);

    // I-1 sign-off helper: not in ORIS -> local delete; already in ORIS -> normal delete path.
    $id = addRow($u1);
    check('sign-off pending: deleted', OrisDeletePendingCreate($id)['result'], 'deleted');
    check('sign-off pending: row gone', row($id), null);
    check('sign-off gone: gone', OrisDeletePendingCreate($id)['result'], 'gone');
    $id = addRow($u1, 'SYNCED', 555);
    check('sign-off after send: sync', OrisDeletePendingCreate($id), ['result' => 'sync', 'status' => 'SYNCED']);
    check('sign-off after send: row kept', row($id)['entry_id'], '555');
    dropRow($id);

    // Edit status decided at write time (m-1): sent meanwhile -> PENDING_UPDATE, never sent -> PENDING_CREATE.
    $id = addRow($u1);
    query_db('UPDATE `' . TBL_ZAVXUS . "` SET kat = 'D21C'" . OrisEditSyncStatusSql() . " WHERE id = $id");
    check('edit status: still waiting', row($id)['sync_status'], 'PENDING_CREATE');
    query_db('UPDATE `' . TBL_ZAVXUS . "` SET entry_id = 321 WHERE id = $id");
    query_db('UPDATE `' . TBL_ZAVXUS . "` SET kat = 'H21C'" . OrisEditSyncStatusSql() . " WHERE id = $id");
    check('edit status: sent meanwhile', row($id)['sync_status'], 'PENDING_UPDATE');
    query_db('UPDATE `' . TBL_ZAVXUS . "` SET sync_status = 'SYNCED' WHERE id = $id");
    query_db('UPDATE `' . TBL_ZAVXUS . "` SET kat = 'D21C'" . OrisEditSyncStatusSql() . " WHERE id = $id");
    check('edit status: synced row', row($id)['sync_status'], 'PENDING_UPDATE');
    dropRow($id);

    // Duplicate check: one club-filtered getEventEntries per pass, not per entry.
    OrisClubEntries(null, '987654', 'invalidate');
    $a = addRow($u1);
    $b = addRow($u2);
    $svc = new StubOris();
    processEntry(row($a), 'create', $svc);
    processEntry(row($b), 'create', $svc);
    check('club entries: fetched once with clubid', $svc->only('getEventEntries'), ['getEventEntries 987654 club=205']);
    check('club entries: both created', count($svc->only('createEntry')), 2);
} finally {
    query_db('DELETE FROM `' . TBL_ZAVXUS . "` WHERE id_zavod = $raceId");
    query_db('DELETE FROM `' . TBL_RACE . "` WHERE id = $raceId");
    query_db('DELETE FROM `' . TBL_USER . "` WHERE sort_name = '$marker'");
}
echo "$checks entry lock cases passed\n";

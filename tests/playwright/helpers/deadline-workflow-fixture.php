<?php
// Dev/test-only fixture for the complete local race deadline workflow.
chdir(__DIR__.'/../../../www');
define('__HIDE_TEST__', true);
require 'connect.inc.php';
db_Connect();

if (!preg_match('/dev|test/i', $g_dbname)) throw new RuntimeException('A development/test database is required');

$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$id = 0;
$name = 'PW deadline workflow';
$action = $input['action'] ?? 'read';

function workflowAccountId(string $login): int
{
    global $db_conn;
    $login = $db_conn->real_escape_string($login);
    $row = $db_conn->query("SELECT id_users FROM ".TBL_ACCOUNT." WHERE login='$login'")->fetch_assoc();
    if (!$row) throw new RuntimeException("Missing test account: $login");
    return (int)$row['id_users'];
}

function workflowCleanup(string $name): void
{
    global $db_conn;
    $escapedName = $db_conn->real_escape_string($name);
    $ids = [];
    $result = $db_conn->query("SELECT id FROM ".TBL_RACE." WHERE nazev='$escapedName'");
    while ($row = $result->fetch_assoc()) $ids[] = (int)$row['id'];
    $ids = array_values(array_unique($ids));
    if (!$ids) return;
    $idList = implode(',', $ids);
    $db_conn->query('DELETE FROM '.TBL_ZAVXUS.' WHERE id_zavod IN ('.$idList.')');
    $db_conn->query("DELETE FROM ".TBL_RACE." WHERE id IN ($idList) OR nazev='$escapedName'");
}

$escapedName = $db_conn->real_escape_string($name);
$owned = $db_conn->query("SELECT id FROM ".TBL_RACE." WHERE nazev='$escapedName' ORDER BY id DESC LIMIT 1")->fetch_assoc();
$id = (int)($owned['id'] ?? 0);

if ($action === 'cleanup') {
    workflowCleanup($name);
    $id = 0;
} elseif ($action === 'prepare') {
    workflowCleanup($name);
    $id = 0;
} elseif ($action === 'claim_created') {
    if (!$id) throw new RuntimeException('The registrar-created workflow race was not found');
} elseif ($action === 'patch') {
    if (!$id) throw new RuntimeException('The workflow race was not found');
    $allowed = ['prihlasky', 'prihlasky1', 'prihlasky2', 'prihlasky3', 'prihlasky4', 'prihlasky5',
        'transport_do', 'ubytovani_do', 'transport', 'ubytovani', 'ext_id'];
    foreach (($input['fields'] ?? []) as $field => $value) {
        if (!in_array($field, $allowed, true)) throw new RuntimeException('Invalid fixture field: '.$field);
        $sqlValue = $value === null ? 'NULL' : "'".$db_conn->real_escape_string((string)$value)."'";
        if (!$db_conn->query('UPDATE '.TBL_RACE.' SET `'.$field.'`='.$sqlValue.' WHERE id='.$id)) {
            throw new RuntimeException('Could not patch '.$field);
        }
    }
} elseif ($action === 'patch_entry') {
    if (!$id) throw new RuntimeException('The workflow race was not found');
    $member = workflowAccountId('tnov_5');
    $allowed = ['sync_status'];
    foreach (($input['fields'] ?? []) as $field => $value) {
        if (!in_array($field, $allowed, true)) throw new RuntimeException('Invalid entry fixture field: '.$field);
        $sqlValue = $value === null ? 'NULL' : "'".$db_conn->real_escape_string((string)$value)."'";
        if (!$db_conn->query('UPDATE '.TBL_ZAVXUS.' SET `'.$field.'`='.$sqlValue.' WHERE id_zavod='.$id.' AND id_user='.$member)) {
            throw new RuntimeException('Could not patch entry '.$field);
        }
    }
}

$member = workflowAccountId('tnov_5');
$secondMember = workflowAccountId('tnov_5_2');
$smallManager = workflowAccountId('tnov_4');
$secondMemberRow = $db_conn->query('SELECT chief_id FROM '.TBL_USER.' WHERE id='.$secondMember)->fetch_assoc();
if (!$secondMemberRow || (int)$secondMemberRow['chief_id'] !== $smallManager) {
    throw new RuntimeException('The second workflow member must be assigned to the seeded small manager');
}
$race = $db_conn->query('SELECT * FROM '.TBL_RACE.' WHERE id='.$id)->fetch_assoc();
$entry = $db_conn->query('SELECT * FROM '.TBL_ZAVXUS.' WHERE id_zavod='.$id.' AND id_user='.$member)->fetch_assoc();
echo json_encode(['id' => $id, 'name' => $name, 'race' => $race, 'entry' => $entry,
    'member' => $member, 'secondMember' => $secondMember]);

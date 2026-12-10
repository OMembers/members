<?php
// Dev/test-only fixture for mailinfo-event-types.spec.js. Owns races/mailinfo rows tagged 'PWMI <tag>'.
chdir(__DIR__.'/../../../www');
define('__HIDE_TEST__', true);
require 'connect.inc.php';
db_Connect();
if (!preg_match('/dev|test/i', $g_dbname)) throw new RuntimeException('A development/test database is required');
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$tag = preg_replace('/[^a-z0-9]/', '', strtolower($input['tag']));
$prefix = 'PWMI '.$tag;
$email = 'pwmi'.$tag.'@example.test';
$cleanup = function () use ($db_conn, $prefix, $email) {
    $db_conn->query("DELETE FROM ".TBL_RACE." WHERE nazev LIKE '".$prefix." %'");
    $db_conn->query("DELETE FROM ".TBL_MAILINFO." WHERE email='".$email."'");
};
$memberId = (int)$db_conn->query("SELECT id_users FROM ".TBL_ACCOUNT." WHERE login='tnov_5'")->fetch_assoc()['id_users'];
// read: current mailinfo row of the test member (form tests); clear: remove it so the form shows defaults
if ($input['action'] === 'read') { echo json_encode($db_conn->query("SELECT * FROM ".TBL_MAILINFO." WHERE id_user=".$memberId)->fetch_assoc()); exit; }
if ($input['action'] === 'clear') { $db_conn->query("DELETE FROM ".TBL_MAILINFO." WHERE id_user=".$memberId); echo json_encode(['ok'=>true]); exit; }
$cleanup();
if ($input['action'] === 'cleanup') { echo json_encode(['ok'=>true]); exit; }

// seed: races T (training) and Z (race), both with a registration deadline in daysbefore days and modify_flag=2 (added)
$daysbefore = (int)($input['daysbefore'] ?? 3);
$template = $db_conn->query('SELECT * FROM '.TBL_RACE.' ORDER BY id LIMIT 1')->fetch_assoc();
$names = [];
foreach (['T', 'Z'] as $typ0) {
    $name = $prefix.' '.$typ0;
    $race = array_merge($template, ['nazev'=>$name, 'ext_id'=>null, 'typ0'=>$typ0, 'typ'=>'ob', 'datum'=>strtotime('+14 days midnight'),
        'datum2'=>0, 'vicedenni'=>0, 'etap'=>1, 'prihlasky'=>1, 'prihlasky1'=>strtotime('+'.$daysbefore.' days midnight'),
        'prihlasky2'=>0, 'prihlasky3'=>0, 'prihlasky4'=>0, 'prihlasky5'=>0, 'modify_flag'=>2, 'cancelled'=>0, 'prihlasenych'=>0, 'entry_start'=>null]);
    unset($race['id']);
    $fields = implode(',', array_map(fn($x)=>'`'.$x.'`', array_keys($race)));
    $values = implode(',', array_map(fn($x)=>$x===null?'NULL':"'".$db_conn->real_escape_string((string)$x)."'", $race));
    if (!$db_conn->query('INSERT INTO '.TBL_RACE.' ('.$fields.') VALUES ('.$values.')')) throw new RuntimeException($db_conn->error);
    $names[$typ0] = $name;
}
$m = $input['mailinfo'];
$userId = (int)$db_conn->query("SELECT id_users FROM ".TBL_ACCOUNT." WHERE login='tnov_5'")->fetch_assoc()['id_users'];
$cols = ['id_user'=>$userId, 'email'=>$email, 'active_tf'=>$m['active_tf'] ?? 0, 'active_ch'=>$m['active_ch'] ?? 0, 'active_rg'=>0,
    'daysbefore'=>$daysbefore, 'type'=>$m['type'] ?? 63, 'sub_type'=>0, 'ch_data'=>$m['ch_data'] ?? 0, 'active_fin'=>0, 'active_finf'=>0,
    'fin_type'=>0, 'fin_limit'=>0, 'active_news'=>$m['active_news'] ?? 0, 'notify_type'=>$m['notify_type'] ?? 1, 'typ0'=>$m['typ0'] ?? 63];
$fields = implode(',', array_map(fn($x)=>'`'.$x.'`', array_keys($cols)));
$values = implode(',', array_map(fn($x)=>"'".$db_conn->real_escape_string((string)$x)."'", $cols));
if (!$db_conn->query('INSERT INTO '.TBL_MAILINFO.' ('.$fields.') VALUES ('.$values.')')) throw new RuntimeException($db_conn->error);
echo json_encode(['email'=>$email, 'names'=>$names]);

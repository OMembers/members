<? define("__HIDE_TEST__", "_KeAr_PHP_WEB_"); ?>
<?
$rtype = $_REQUEST['rtype'] ?? null;
$datum = $_REQUEST['datum'] ?? null;
$datum2 = $_REQUEST['datum2'] ?? null;
$etap = $_REQUEST['etap'] ?? null;
$zebricek = $_REQUEST['zebricek'] ?? null;
$prihlasky1 = $_REQUEST['prihlasky1'] ?? null;
$prihlasky2 = $_REQUEST['prihlasky2'] ?? null;
$prihlasky3 = $_REQUEST['prihlasky3'] ?? null;
$prihlasky4 = $_REQUEST['prihlasky4'] ?? null;
$prihlasky5 = $_REQUEST['prihlasky5'] ?? null;
$odkaz = $_REQUEST['odkaz'] ?? null;
$nazev = $_REQUEST['nazev'] ?? null;
$ext_id = $_REQUEST['ext_id'] ?? null;
$misto = $_REQUEST['misto'] ?? null;
$typ0 = $_REQUEST['typ0'] ?? null;
$typ = $_REQUEST['typ'] ?? null;
$ranking = $_REQUEST['ranking'] ?? null;
$oddil = $_REQUEST['oddil'] ?? null;
$kategorie = $_REQUEST['kategorie'] ?? null;
$poznamka = $_REQUEST['poznamka'] ?? null;
$transport = $_REQUEST['transport'] ?? null;
$accommodation = $_REQUEST['accommodation'] ?? null;
$kapacita = $_REQUEST['kapacita'] ?? null;
$entryStart = $_REQUEST['entryStart'] ?? null;

require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
require_once ("./common.inc.php");
require_once ('./url.inc.php');
require_once ('./common_race.inc.php');
require_once ('./lib/race_store.inc.php');

if (!IsLoggedRegistrator())
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

db_Connect();
$rtype= (IsSet($rtype) && is_numeric($rtype)) ? (int)$rtype: 0;

$datum = String2DateDMY($datum);

if( $rtype == 1)
{	// vicedenni
	$datum2 = String2DateDMY($datum2);
	$vicedenni = 1;
}
else
{	// jednodenni
	$datum2 = 0;
	$vicedenni = 0;
	$etap = 1;
}

$zebricek2 = CreateZebricekNumber($zebricek);
$modify_flag = $g_modify_flag [1]['id'];

$deadlineValues = RaceDeadlineFormValues($_POST);
foreach ($deadlineValues as $field => $value) $$field = $value;
$prihlasky = 0;
if($prihlasky1 != 0) $prihlasky++;
if($prihlasky2 != 0) $prihlasky++;
if($prihlasky3 != 0) $prihlasky++;
if($prihlasky4 != 0) $prihlasky++;
if($prihlasky5 != 0) $prihlasky++;

if ($odkaz != '')
	$odkaz = cononize_url ($odkaz);

if ($datum=='' || ($datum2=='' && $rtype == 1) || $nazev=='')
{
	header("location: ".$g_baseadr."error.php?code=42");
	exit;
}
else
{
	
	if (!isset($transport))
		$transport=0;
	if (!isset($accommodation))
		$accommodation=0;

	$transport=(int)$transport;
	$accommodation=(int)$accommodation;

	$kapacita= (IsSet($kapacita) && is_numeric($kapacita)) ? (int)$kapacita: 0;
	$entryStart = EntryStart2Sql($entryStart);

	$newId = RaceInsert([
		'ext_id' => (string)$ext_id,
		'datum' => $datum,
		'datum2' => $datum2,
		'nazev' => (string)$nazev,
		'misto' => (string)$misto,
		'typ0' => (string)$typ0,
		'typ' => (string)$typ,
		'zebricek' => (string)$zebricek2,
		'ranking' => (string)$ranking,
		'odkaz' => (string)$odkaz,
		'prihlasky' => $prihlasky,
		'prihlasky1' => $prihlasky1,
		'prihlasky2' => $prihlasky2,
		'prihlasky3' => $prihlasky3,
		'prihlasky4' => $prihlasky4,
		'prihlasky5' => $prihlasky5,
		'etap' => (string)$etap,
		'poznamka' => (string)$poznamka,
		'vicedenni' => $vicedenni,
		'oddil' => (string)$oddil,
		'modify_flag' => $modify_flag,
		'transport' => $transport,
		'ubytovani' => $accommodation,
		'kapacita' => $kapacita,
		'kategorie' => (string)$kategorie,
		'entry_start' => ($entryStart !== '') ? $entryStart : null,
		'transport_do' => ($transport_do === 'NULL') ? null : (int)$transport_do,
		'ubytovani_do' => ($ubytovani_do === 'NULL') ? null : (int)$ubytovani_do,
		'vedouci' => 0,
		'poslano' => 0,
	]);
	if ($newId === false)
		die("Nepodařilo se vložit údaje o závodě.");
}
?>
<SCRIPT LANGUAGE="JavaScript">
	window.opener.location.reload();
	window.opener.focus();
	window.close();
</SCRIPT>

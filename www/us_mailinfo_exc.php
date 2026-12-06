<? define("__HIDE_TEST__", "_KeAr_PHP_WEB_"); ?>
<?
$id = $_REQUEST['id'] ?? null;
$notify_type = $_REQUEST['notify_type'] ?? null;
$racetype = $_REQUEST['racetype'] ?? null;
$zebricek = $_REQUEST['zebricek'] ?? null;
$typ0 = $_REQUEST['typ0'] ?? null;
$typ0_present = isset($_REQUEST['typ0_present']);
$daysbefore = $_REQUEST['daysbefore'] ?? null;
$ch_data = $_REQUEST['ch_data'] ?? null;
$active_tf = $_REQUEST['active_tf'] ?? null;
$active_ch = $_REQUEST['active_ch'] ?? null;
$active_rg = $_REQUEST['active_rg'] ?? null;
$active_fin = $_REQUEST['active_fin'] ?? null;
$active_finf = $_REQUEST['active_finf'] ?? null;
$active_news = $_REQUEST['active_news'] ?? null;
$fin_limit = $_REQUEST['fin_limit'] ?? null;
$fin_type = $_REQUEST['fin_type'] ?? null;
$email = $_REQUEST['email'] ?? null;

require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
require_once ("./common.inc.php");
require_once ("./common_race.inc.php");
require_once ('./url.inc.php');
require_once ('common_fin.inc.php');

if (!IsLoggedUser())
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}
$id = (IsSet($id) && is_numeric($id)) ? (int)$id : 0;

db_Connect();

$notify_type2 = CreateNotifyTypeNumber($notify_type);
$racetype2 = CreateRaceTypeNumber($racetype);
$zebricek2 = CreateZebricekNumber($zebricek);
$typ0_mask = 0;
if (is_array($typ0))
{
	foreach ($g_racetype0_idx as $ii => $letter)
	{
		if (isset($typ0[$ii]) && $typ0[$ii] == 1)
			$typ0_mask |= $g_racetype0_flag[$letter];
	}
}
// old open form without typ0 fields: keep stored value on update, all types on insert
if (!$typ0_present)
	$typ0_mask = MAILINFO_TYP0_ALL;
$typ0_mask = (int)$typ0_mask;
$daysbefore = (int) $daysbefore;
$daysbefore = ($daysbefore > $g_mailinfo_maximal_daysbefore) ? $g_mailinfo_maximal_daysbefore : (($daysbefore < $g_mailinfo_minimal_daysbefore) ? $g_mailinfo_minimal_daysbefore : $daysbefore);

$ch_data2 = CreateModifyFlag($ch_data);

$active_tf = isset($active_tf) ? (int)$active_tf : 0;
$active_ch = isset($active_ch) ? (int)$active_ch : 0;
$active_rg = isset($active_rg) ? (int)$active_rg : 0;
$active_fin = isset($active_fin) ? (int)$active_fin : 0;
$active_finf = isset($active_finf) ? (int)$active_finf : 0;
$active_news = isset($active_news) ? (int)$active_news : 0;

$fin_limit = isset($fin_limit) ? (int)$fin_limit : 0;
$fin_type2 = CreateFinMailFlag($fin_type);
if ($email=='')
{
	header("location: ".$g_baseadr."error.php?code=52");
	exit;
}
else
{
	$email=correct_sql_string($email);

	$result=query_db("SELECT id FROM ".TBL_MAILINFO." WHERE id_user = '$id' LIMIT 1");
	$zaznam=mysqli_fetch_array($result);
	if ($zaznam != NULL)
	{	// update
		$dbid = $zaznam['id'];
		$result=query_db("UPDATE ".TBL_MAILINFO." SET email='$email', daysbefore='$daysbefore', type='$racetype2', sub_type='$zebricek2', active_tf='$active_tf', active_ch='$active_ch', active_rg='$active_rg', ch_data='$ch_data2', active_fin='$active_fin', active_finf='$active_finf', fin_type='$fin_type2', fin_limit='$fin_limit', active_news='$active_news', notify_type='$notify_type2'".($typ0_present ? ", typ0='$typ0_mask'" : "")." WHERE id='$dbid'")
			or die("Chyba při provádění dotazu do databáze. (update)");
		if ($result == FALSE)
			die ("Nepodařilo se změnit údaje o upozorňování.");
	}
	else
	{	// insert
		$query = "INSERT INTO ".TBL_MAILINFO." (email, daysbefore, type, sub_type, id_user, active_tf, active_ch, active_rg, ch_data, active_fin, active_finf, fin_type, fin_limit, active_news, notify_type, typ0) VALUES ('$email', '$daysbefore', '$racetype2', '$zebricek2', '$id', '$active_tf', '$active_ch', '$active_rg', '$ch_data2', '$active_fin', '$active_finf', '$fin_type2', '$fin_limit', '$active_news', '$notify_type2', '$typ0_mask')";
		$result=query_db($query)
			or die("Chyba při provádění dotazu do databáze. (insert)");
		if ($result == FALSE)
			die ("Nepodařilo se vytvořit údaje o upozorňování.");
	}
	header("location: ".$g_baseadr."index.php?id=200&subid=4");
	exit;
}

?>

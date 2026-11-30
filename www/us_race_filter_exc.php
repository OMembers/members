<? define("__HIDE_TEST__", "_KeAr_PHP_WEB_"); ?>
<?
require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
require_once ("./common.inc.php");
require_once ('./url.inc.php');
require_once ('./race_view.inc.php');

if (!IsLoggedUser() || empty($g_oris_auto_sync) || !defined('TBL_RACE_FILTER'))
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

db_Connect();

// Own row only: the user id always comes from the session.
$userId = (int)$usr->user_id;

if (isset($_POST['reset']))
{
	$stmt = db_prepare('DELETE FROM '.TBL_RACE_FILTER.' WHERE id_user = ?');
	if ($stmt === false || db_exec($stmt, 'i', [$userId]) === false)
		die("Nepodařilo se obnovit výchozí nastavení.");
	header("location: ".$g_baseadr."index.php?id=200&subid=5&saved=reset");
	exit;
}

$regions = [];
$postedRegions = isset($_POST['regions']) && is_array($_POST['regions']) ? $_POST['regions'] : [];
foreach (array_keys(ORIS_REGION_NAMES) as $code)
{
	if (in_array((string)$code, $postedRegions, true))
		$regions[] = $code;
}
$regions = implode(',', $regions);

$zb = (int)($_POST['zb'] ?? 0);
if ($zb < 0 || $zb > (RV_ZB_MORAVA | RV_ZB_CECHY))
	$zb = 0;

$hide = 0;
$postedHide = isset($_POST['hide']) && is_array($_POST['hide']) ? $_POST['hide'] : [];
foreach ([RV_HIDE_MULTIDAY, RV_HIDE_RELAYS, RV_HIDE_PUBLIC] as $bit)
{
	if (in_array((string)$bit, $postedHide, true))
		$hide |= $bit;
}

$stmt = db_prepare('INSERT INTO '.TBL_RACE_FILTER.' (id_user, regions, zb, hide_mask) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE regions = VALUES(regions), zb = VALUES(zb), hide_mask = VALUES(hide_mask)');
if ($stmt === false || db_exec($stmt, 'isii', [$userId, $regions, $zb, $hide]) === false)
	die("Nepodařilo se uložit nastavení.");

header("location: ".$g_baseadr."index.php?id=200&subid=5&saved=1");
exit;
?>

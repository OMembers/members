<? define("__HIDE_TEST__", "_KeAr_PHP_WEB_"); ?>
<?php /* finance - nastaveni (sazba za km) */
require_once ('connect.inc.php');
require_once ('sess.inc.php');
require_once ('common.inc.php');
require_once ('./cfg/_globals.php');
require_once ('./common_race_cars.inc.php');

if (!(IsLoggedFinance() || IsLoggedAdmin()))
{
	header('location: '.$g_baseadr.'error.php?code=21');
	exit;
}

db_Connect();

$rate = $_POST['fin_km_rate'] ?? '';
$back = $g_baseadr.'index.php?id='._FINANCE_GROUP_ID_.'&subid=8';

if (!is_string($rate) || !preg_match('/^\d{1,3}$/', trim($rate)) || (int)trim($rate) > 100)
{
	header('location: '.$back.'&msg=invalid');
	exit;
}

settings_set('fin_km_rate', (string)(int)trim($rate));
header('location: '.$back.'&msg=saved');
exit;
?>

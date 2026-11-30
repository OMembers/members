<? define("__HIDE_TEST__", "_KeAr_PHP_WEB_"); ?>
<?
$id = $_REQUEST['id'] ?? null;

require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
require_once ("./payment.inc.php");

if (IsLoggedRegistrator())
{
	db_Connect();
	$id = (isset($id) && is_numeric($id)) ? (int)$id : 0;

	if ($id > 0)
	{
		// 1. storno payments of the race (kept for accounting history, they stop counting in balances)
		$race_name = '';
		$vysl_race = query_db("SELECT nazev FROM ".TBL_RACE." WHERE id=".$id);
		if ($vysl_race && ($zaznam_race = mysqli_fetch_array($vysl_race)))
			$race_name = $zaznam_race['nazev'];
		$storno_note = mb_substr('smazání akce: '.$race_name, 0, 255);
		$vysl_fin = query_db("SELECT id FROM ".TBL_FINANCE." WHERE id_zavod=".$id." AND storno IS NULL");
		while ($vysl_fin && ($zaznam_fin = mysqli_fetch_array($vysl_fin)))
			stornoPayment($usr->user_id, (int)$zaznam_fin['id'], $storno_note);

		// 2. cars of the race
		query_db("DELETE FROM ".TBL_RACE_CAR_PEOPLE." WHERE id_car IN (SELECT id FROM ".TBL_RACE_CARS." WHERE id_zavod=".$id.")");
		query_db("DELETE FROM ".TBL_RACE_CARS." WHERE id_zavod=".$id);

		// 3. registrations and the race itself
		$query = "SELECT id FROM ".TBL_ZAVXUS." WHERE id_zavod='$id'";
		@$vysledek=query_db($query);
		while ($zaznam=mysqli_fetch_array($vysledek))
		{
			$query = "DELETE FROM ".TBL_ZAVXUS." WHERE id='".$zaznam['id']."'";
			query_db($query);
		}
	
		$query = "DELETE FROM ".TBL_RACE." WHERE id='$id'";
		@$vysledek=query_db($query);
	}

	if (IsLoggedAdmin())
		header("location: ".$g_baseadr."index.php?id=300&subid=5");
	else	// registrator
		header("location: ".$g_baseadr."index.php?id=400&subid=4");
}
else
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}
?>

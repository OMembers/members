<?php /* maly trener - zobrazeni detailu financi pro clena */
define("__HIDE_TEST__", "_KeAr_PHP_WEB_");

$race_id = $_REQUEST['race_id'] ?? null;
$payment = $_REQUEST['payment'] ?? null;
$msg = $_REQUEST['msg'] ?? null;

require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
if (!IsLoggedFinance())
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

$race_id = (IsSet($race_id) && is_numeric($race_id)) ? (int)$race_id : 0;

db_Connect();

ob_start(); // at the very start of race_finance_view.php

require_once './functions.php';
require_once './payment.inc.php'; // pomocne funkce a javascript pro finance
require_once './member.class.php'; // pomocne funkce pro uzivatele

if (IsSet($payment))
{

	try {

		$editor_id = $usr->user_id;
		$id_zavod = $race_id;
		$datum = null;
		if ($payment == "cars")
		{
			// prefill transport from cars: ensure every member in the calculation has a zavxus row,
			// snapshot the km rate; amounts are filled client side (nothing written to finance here)
			require_once ('./common_race_cars.inc.php');
			$res = query_db('SELECT * FROM '.TBL_RACE.' WHERE id='.$race_id.' LIMIT 1');
			$race = $res ? mysqli_fetch_assoc($res) : null;
			$is_post = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
			if ($is_post && $g_enable_race_transport && $race && (int)$race['transport'] === 4)
			{
				$km = ($race['doprava_km'] !== null) ? (int)$race['doprava_km'] : 0;
				if ($km > 0)
				{
					if ($race['doprava_sazba'] !== null)
						$rate = (int)$race['doprava_sazba'];
					else
					{
						$rate = (int)settings_get('fin_km_rate', '4');
						query_db('UPDATE '.TBL_RACE.' SET doprava_sazba='.$rate.' WHERE id='.$race_id.' AND doprava_sazba IS NULL');
					}
					$amounts = race_cars_calc(race_cars_load($race_id), $km, $rate);
					foreach (array_keys($amounts) as $car_user_id)
					{
						$car_user_id = (int)$car_user_id;
						$res = query_db('SELECT id FROM '.TBL_ZAVXUS.' WHERE id_zavod='.$race_id.' AND id_user='.$car_user_id.' LIMIT 1');
						if ($res && mysqli_num_rows($res) > 0)
							continue;
						// same as api_race_entry.php entryByFin
						$result = query_db('INSERT INTO '.TBL_ZAVXUS.' (id_user, id_zavod, kat, pozn, pozn_in, termin, transport, ubytovani, participated, add_by_fin)'
							. " SELECT id, '$race_id', '', '', 'vlozeno financnikem z aut', '0', '0', '0', '1', '1' FROM ".TBL_USER.' WHERE id='.$car_user_id);
						if ($result !== false && mysqli_affected_rows($db_conn) > 0)
							query_db('UPDATE '.TBL_RACE.' SET prihlasenych = prihlasenych + 1 WHERE id='.$race_id);
					}
				}
			}
			$_SESSION['flash_message'] = ob_get_clean();
			$_SESSION['flash_message_type'] = 'success';
			header("Location: ?race_id=" . $race_id . ($is_post ? "&carfill=1" : ""));
			exit;
		}
		if ($payment == "pay")
		{
			foreach ($_REQUEST as $var => $user_id)
			{
				if (!preg_match('/^userid(.+)$/', $var, $matches)) {
					continue;
				}

				$i = $matches[1];
				$payment_id = $_REQUEST["paymentid".$i] ?? null;
				$amount = $_REQUEST["am".$i] ?? '';
				$note = $_REQUEST["nt".$i] ?? '';

				if ($amount != "")
				{
					if ($payment_id)
					{
						updatePayment($editor_id, $payment_id, $id_zavod, $amount, $note);
					} else {
						createPayment($editor_id, $user_id, $amount, $note, $datum, $id_zavod);
					}
				}

				$var = "cat".$i;
				if (array_key_exists($var, $_REQUEST)) {
					$cat = $_REQUEST[$var];
					$user = new Member($user_id);
					$user->updateCategoryOnRace($race_id, $cat);
				}
			}
		}
	} catch (Exception $e) {
		$_SESSION['flash_message'] = ob_get_clean();  // stops buffering and stores content
		$_SESSION['flash_message_type'] = 'error';
		header("Location: ?race_id=" . $race_id . "&status=error&msg=".urlencode($e->getMessage()));
		exit;
	}

	// capture all buffer content
	$_SESSION['flash_message'] = ob_get_clean();  // stops buffering and stores content
	$_SESSION['flash_message_type'] = 'success';

	//Redirect to the same page (GET) → clears POST data
	header("Location: ?race_id=" . $race_id . "&status=ok");
	exit;
}

ob_end_flush(); // at the very start

if (!isset($head_addons)) $head_addons = '';
$head_addons .="\t".'<script src="finance.js" type="text/javascript"></script>'."\n";
require_once ("./header.inc.php"); // header obsahuje uvod html a konci <BODY>
require_once ("./common.inc.php");
require_once ("./common_user.inc.php");
require_once ("./ctable.inc.php");
DrawPageTitle('Finance závodu');

if ( isset($msg) ) {
	echo '<div class="error">Chyba: '.htmlspecialchars($msg).'</div>';
}


if (!empty($_SESSION['flash_message'])) {
	echo $_SESSION['flash_message'];  // display buffered output
	unset($_SESSION['flash_message']);
}
?>
<CENTER>
<script language="javascript">
<!--
	javascript:set_default_size(800,800);
//-->
</script>
<?

require_once ("./race_finance.inc.php");

?>
<hr>
<br>
<BUTTON onclick="javascript:close_popup();">Zavři okno</BUTTON><BR>
</CENTER>
<?
HTML_Footer();
?>

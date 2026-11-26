<? define("__HIDE_TEST__", "_KeAr_PHP_WEB_"); ?>
<?php
$id_zav = $_REQUEST['id_zav'] ?? null;
$msg = $_REQUEST['msg'] ?? '';

require_once("./cfg/_colors.php");
require_once ("./connect.inc.php");
require_once ("./sess.inc.php");

if (!IsLogged())
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

require_once ("./header.inc.php"); // header obsahuje uvod html a konci <BODY>
require_once ("./common.inc.php");
require_once ("./common_race.inc.php");
require_once ("./common_race_cars.inc.php");

$id_zav = (IsSet($id_zav) && is_numeric($id_zav)) ? (int)$id_zav : 0;

$cars_messages = [
	'ok_add_car' => 'Auto bylo vypsáno.',
	'ok_edit_car' => 'Auto bylo upraveno.',
	'ok_del_car' => 'Auto bylo smazáno.',
	'ok_enrol' => 'Zápis do auta proběhl.',
	'ok_unenrol' => 'Zápis byl odebrán.',
	'ok_km' => 'Počet km byl uložen.',
	'err_closed' => 'Přihlášky jsou uzavřeny, auta už nelze měnit.',
	'err_perm' => 'Na tuto akci nemáte oprávnění.',
	'err_dup' => 'Člen už je na této akci v některém autě.',
	'err_full' => 'Auto je plné.',
	'err_input' => 'Neplatné údaje.',
];

function race_cars_h($s)
{
	return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

DrawPageTitle('Auta na akci');

db_Connect();

$race = null;
if ($id_zav > 0)
{
	$res = query_db('SELECT * FROM '.TBL_RACE.' WHERE id='.$id_zav.' LIMIT 1');
	if ($res)
		$race = mysqli_fetch_assoc($res);
}

if (!$g_enable_race_transport || !$race || (int)$race['transport'] !== 4)
{
	echo '<p>Akce nemá dopravu typu „Auta“.</p>';
	echo '<BUTTON onclick="javascript:close_popup();">Zavři</BUTTON>';
	HTML_Footer();
	exit;
}

$is_admin = race_cars_is_admin($race);
$is_open = race_cars_is_open($race);
$can_write = IsLoggedUser() && ($is_open || $is_admin);
$cars = race_cars_load($id_zav);
$self_id = (int)$usr->user_id;

$members = [];
if ($can_write)
{
	$res = query_db('SELECT id, sort_name FROM '.TBL_USER.' WHERE hidden=0 ORDER BY sort_name ASC');
	if ($res)
		while ($row = mysqli_fetch_assoc($res))
			$members[] = $row;
}

function member_options(array $members)
{
	$out = '';
	foreach ($members as $m)
		$out .= '<option value="'.(int)$m['id'].'">'.race_cars_h($m['sort_name']).'</option>';
	return $out;
}

function hidden_fields(string $action, int $id_zav)
{
	return '<input type="hidden" name="action" value="'.race_cars_h($action).'"><input type="hidden" name="id_zav" value="'.$id_zav.'">';
}

echo '<h3>'.race_cars_h($race['nazev']).' ('.Date2String($race['datum']).')</h3>';
?>
<BUTTON onclick="javascript:close_popup();">Zavři</BUTTON>
<BR><BR>
<?
if ($msg !== '' && isset($cars_messages[$msg]))
{
	$cls = (strpos($msg, 'err_') === 0) ? 'TextAlert' : 'TextCheckOk';
	echo '<div id="cars-msg" data-msg="'.race_cars_h($msg).'" class="'.$cls.'"><b>'.race_cars_h($cars_messages[$msg]).'</b></div><BR>';
}

if (!$is_open)
	echo '<p>Přihlášky jsou uzavřeny'.($is_admin ? ' – úpravy jsou možné jen pro správce.' : ', stránka je jen ke čtení.').'</p>';

// km + indicative share
$km = ($race['doprava_km'] !== null) ? (int)$race['doprava_km'] : null;
$rate = ($race['doprava_sazba'] !== null) ? (int)$race['doprava_sazba'] : (int)settings_get('fin_km_rate', '4');

if (race_cars_can_set_km($race))
{
	echo '<form id="set-km" method="post" action="race_cars_exc.php">'.hidden_fields('set_km', $id_zav);
	echo 'Vzdálenost (km): <input type="number" name="km" min="0" value="'.($km !== null ? $km : '').'" size="6"> ';
	echo '<button type="submit">Uložit km</button></form>';
}
else
{
	echo '<p>Vzdálenost (km): <span id="cars-km">'.($km !== null ? $km : '–').'</span></p>';
}

if ($km !== null && $km > 0)
{
	$calc = race_cars_calc($cars, $km, $rate);
	echo '<p>Sazba: '.$rate.' Kč/km';
	if (isset($calc[$self_id]))
	{
		$amount = $calc[$self_id];
		echo ' · Orientační podíl pro tebe: <b id="cars-share">'.$amount.' Kč</b> '
			.($amount >= 0 ? '(připsání)' : '(platba)');
	}
	echo '</p>';
}

DrawPageSubTitle('Auta');

if (count($cars) == 0)
	echo '<p>Zatím není vypsané žádné auto.</p>';
else
{
	echo '<table id="cars" class="ctmc" cellspacing="0" cellpadding="3" border="1">';
	echo '<tr><th>Řidič</th><th>Obsazeno</th><th>Poznámka</th><th>Lidé</th>'.($can_write ? '<th>Zápis</th>' : '').'</tr>';
	foreach ($cars as $car)
	{
		$occupied = count($car['people']);
		echo '<tr class="car" data-car-id="'.$car['id'].'">';
		echo '<td class="car-driver">'.race_cars_h($car['driver_label']).($car['driver_user'] === null ? ' <i>(host)</i>' : '');
		if ($can_write && race_cars_can_edit_car($race, $car))
		{
			echo '<form class="edit-car" method="post" action="race_cars_exc.php">'.hidden_fields('edit_car', $id_zav)
				.'<input type="hidden" name="id_car" value="'.$car['id'].'">'
				.'Míst: <input type="number" name="seats" min="1" max="8" value="'.$car['seats'].'" style="width:3em"> '
				.'Pozn.: <input type="text" name="note" maxlength="255" value="'.race_cars_h($car['note']).'" size="12"> '
				.'<button type="submit">Upravit</button></form>';
			echo '<form class="del-car" method="post" action="race_cars_exc.php" onsubmit="return confirm(\'Smazat auto i se zápisy?\');">'
				.hidden_fields('del_car', $id_zav).'<input type="hidden" name="id_car" value="'.$car['id'].'">'
				.'<button type="submit">Smazat auto</button></form>';
		}
		echo '</td>';
		echo '<td class="car-occupancy">'.$occupied.'/'.$car['seats'].'</td>';
		echo '<td class="car-note">'.race_cars_h($car['note']).'</td>';
		echo '<td><ul class="car-people">';
		foreach ($car['people'] as $person)
		{
			echo '<li data-person-id="'.$person['id'].'">'.race_cars_h($person['label']).($person['user'] === null ? ' <i>(host)</i>' : '');
			if ($can_write && race_cars_can_remove_person($race, $car, $person))
			{
				echo ' <form class="unenrol" method="post" action="race_cars_exc.php" style="display:inline">'
					.hidden_fields('unenrol', $id_zav).'<input type="hidden" name="id_person" value="'.$person['id'].'">'
					.'<button type="submit" title="Odepsat">&#x2716;</button></form>';
			}
			echo '</li>';
		}
		echo '</ul></td>';
		if ($can_write)
		{
			echo '<td>';
			if ($occupied < $car['seats'])
			{
				$car_field = '<input type="hidden" name="id_car" value="'.$car['id'].'">';
				echo '<form class="enrol-self" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
					.'<input type="hidden" name="who" value="self"><button type="submit">Zapsat se</button></form>';
				echo '<form class="enrol-member" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
					.'<input type="hidden" name="who" value="member"><select name="id_user">'.member_options($members).'</select> '
					.'<button type="submit">Zapsat člena</button></form>';
				echo '<form class="enrol-ext" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
					.'<input type="hidden" name="who" value="ext"><input type="text" name="name" maxlength="100" placeholder="Jméno hosta" size="14"> '
					.'<button type="submit">Zapsat hosta</button></form>';
			}
			else
				echo 'Plné';
			echo '</td>';
		}
		echo '</tr>';
	}
	echo '</table>';
}

if ($can_write)
{
	DrawPageSubTitle('Vypsat auto');
?>
<form id="add-car" method="post" action="race_cars_exc.php">
<?=hidden_fields('add_car', $id_zav)?>
<table>
<tr><td>Řidič:</td><td><select name="id_driver">
	<option value="self">Já</option>
	<option value="0">Host (vyplň jméno)</option>
	<?=member_options($members)?>
</select> <input type="text" name="driver_name" maxlength="100" placeholder="Jméno hosta" size="16"></td></tr>
<tr><td>Volných míst (bez řidiče):</td><td><input type="number" name="seats" min="1" max="8" value="4"></td></tr>
<tr><td>Poznámka:</td><td><input type="text" name="note" maxlength="255" size="30"></td></tr>
</table>
<button type="submit">Vypsat auto</button>
</form>
<?
}
?>
<BR>
<?
HTML_Footer();
?>

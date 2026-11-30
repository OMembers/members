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
	'ok_rate' => 'Sazba byla uložena.',
	'ok_person_note' => 'Poznámka byla uložena.',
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

if ($race['doprava_sazba'] === null)
{
	race_cars_ensure_rate($id_zav);
	$race['doprava_sazba'] = (string)race_cars_rate($race);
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

// Departure inputs (place, date, time) for the add/edit car forms.
function depart_fields(string $place, ?int $time, int $race_date)
{
	$date = date('Y-m-d', ($time !== null) ? $time : $race_date);
	return 'Odjezd odkud: <input type="text" name="depart_place" maxlength="100" value="'.race_cars_h($place).'" size="14"> '
		.'kdy: <input type="date" name="depart_date" value="'.$date.'"> '
		.'<input type="time" name="depart_time" value="'.(($time !== null) ? date('H:i', $time) : '').'">';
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

// rate + indicative share
$rate = race_cars_rate($race);
$charges = race_cars_charges($race);

if (race_cars_can_set_rate())
{
	echo '<form id="set-rate" method="post" action="race_cars_exc.php">'.hidden_fields('set_rate', $id_zav);
	echo 'Sazba (Kč/km): <input type="number" name="rate" min="0" max="100" value="'.$rate.'" style="width:4em"> ';
	echo '<button type="submit">Uložit sazbu</button></form>';
}
else
	echo '<p>Sazba: <span id="cars-rate">'.$rate.'</span> Kč/km</p>';

if (!$charges)
	echo '<p id="cars-no-charge">U tohoto typu akce se doprava auty nepočítá (0 Kč).</p>';
else
{
	echo '<p>Náklady = km auta × sazba, sečtené za všechna auta a rozdělené rovným dílem mezi všechny v autech (i řidiče). Řidiči se km proplácí cestovním příkazem.</p>';
	$missing = 0;
	foreach ($cars as $car)
		if ($car['km'] === null)
			$missing++;
	if ($missing > 0)
		echo '<p id="cars-missing-km" class="TextAlert">U '.$missing.' aut chybí km – do výpočtu se nepočítají.</p>';
	$calc = race_cars_calc($cars, $rate, true);
	if (isset($calc[$self_id]) && $calc[$self_id] != 0)
		echo '<p>Orientační podíl pro tebe: <b id="cars-share">'.$calc[$self_id].' Kč</b> (platba)</p>';
}
echo '<p>Km k autu zadává řidič (u hosta ten, kdo auto vypsal) do '.Date2String(race_cars_km_last_day((int)$race['datum'], (int)($race['datum2'] ?? 0))).'.</p>';

DrawPageSubTitle('Auta');

if (count($cars) == 0)
	echo '<p>Zatím není vypsané žádné auto.</p>';
else
{
	echo '<table id="cars" class="ctmc" cellspacing="0" cellpadding="3" border="1">';
	echo '<tr><th>Řidič</th><th>Odjezd</th><th>Obsazeno</th><th>Km</th><th>Poznámka</th><th>Lidé</th>'.($can_write ? '<th>Zápis</th>' : '').'</tr>';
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
				.'Pozn.: <input type="text" name="note" maxlength="255" value="'.race_cars_h($car['note']).'" size="12"><br>'
				.depart_fields($car['depart_place'], $car['depart_time'], (int)$race['datum']).' '
				.'<button type="submit">Upravit</button></form>';
			echo '<form class="del-car" method="post" action="race_cars_exc.php" onsubmit="return confirm(\'Smazat auto i se zápisy?\');">'
				.hidden_fields('del_car', $id_zav).'<input type="hidden" name="id_car" value="'.$car['id'].'">'
				.'<button type="submit">Smazat auto</button></form>';
		}
		echo '</td>';
		echo '<td class="car-depart">'.race_cars_h(race_cars_format_depart($car['depart_time'], $car['depart_place'])).'</td>';
		echo '<td class="car-occupancy">'.$occupied.'/'.$car['seats'].'</td>';
		echo '<td class="car-km">';
		if (race_cars_can_set_car_km($race, $car))
			echo '<form class="set-car-km" method="post" action="race_cars_exc.php">'.hidden_fields('set_car_km', $id_zav)
				.'<input type="hidden" name="id_car" value="'.$car['id'].'">'
				.'<input type="number" name="km" min="0" max="10000" value="'.($car['km'] !== null ? $car['km'] : '').'" style="width:5em"> '
				.'<button type="submit">Uložit km</button></form>';
		else
			echo ($car['km'] !== null ? $car['km'] : '–');
		echo '</td>';
		echo '<td class="car-note">'.race_cars_h($car['note']).'</td>';
		echo '<td><ul class="car-people">';
		foreach ($car['people'] as $person)
		{
			echo '<li data-person-id="'.$person['id'].'">'.race_cars_h($person['label']).($person['user'] === null ? ' <i>(host)</i>' : '');
			if ($person['note'] !== '')
				echo ' – <i class="person-note">'.race_cars_h($person['note']).'</i>';
			if ($can_write && race_cars_can_remove_person($race, $car, $person))
			{
				echo ' <form class="set-person-note" method="post" action="race_cars_exc.php" style="display:inline">'
					.hidden_fields('set_person_note', $id_zav).'<input type="hidden" name="id_person" value="'.$person['id'].'">'
					.'<input type="text" name="note" maxlength="255" value="'.race_cars_h($person['note']).'" placeholder="Poznámka" size="10">'
					.'<button type="submit" title="Uložit poznámku">&#x2714;</button></form>';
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
					.'<input type="hidden" name="who" value="self"><input type="text" name="note" maxlength="255" placeholder="Poznámka" size="10"> <button type="submit">Zapsat se</button></form>';
				echo '<form class="enrol-member" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
					.'<input type="hidden" name="who" value="member"><select name="id_user">'.member_options($members).'</select> '
					.'<input type="text" name="note" maxlength="255" placeholder="Poznámka" size="10"> <button type="submit">Zapsat člena</button></form>';
				echo '<form class="enrol-ext" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
					.'<input type="hidden" name="who" value="ext"><input type="text" name="name" maxlength="100" placeholder="Jméno hosta" size="14"> '
					.'<input type="text" name="note" maxlength="255" placeholder="Poznámka" size="10"> <button type="submit">Zapsat hosta</button></form>';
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
<tr><td>Odjezd odkud:</td><td><input type="text" name="depart_place" maxlength="100" size="30"></td></tr>
<tr><td>Odjezd kdy:</td><td><input type="date" name="depart_date" value="<?=date('Y-m-d', (int)$race['datum'])?>"> <input type="time" name="depart_time"> <small>(bez času se neuloží)</small></td></tr>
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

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

$head_addons = "\t".'<meta name="viewport" content="width=device-width, initial-scale=1">'."\n"
	."\t".'<link href="race_cars.css.php" rel="StyleSheet" type="text/css" />'."\n";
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

// Departure inputs (place, date, time) as form rows for the add/edit car forms.
function depart_rows(string $place, ?int $time, int $race_date)
{
	$date = date('Y-m-d', ($time !== null) ? $time : $race_date);
	return '<label>Odjezd odkud</label><input type="text" name="depart_place" maxlength="100" value="'.race_cars_h($place).'" placeholder="např. Brno, Tesco Lesná">'
		.'<label>Kdy</label><div class="row"><input type="date" name="depart_date" value="'.$date.'">'
		.'<input type="time" name="depart_time" value="'.(($time !== null) ? date('H:i', $time) : '').'"></div>';
}

// "Zapsat někoho" forms: a member, or an external person; each with an optional note.
function enrol_other_forms(int $id_zav, int $id_car, array $members)
{
	$car_field = '<input type="hidden" name="id_car" value="'.$id_car.'">';
	$note = '<label>Poznámka</label><input type="text" name="note" maxlength="255" placeholder="nepovinné">';
	return '<form class="enrol-member form-rows" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
		.'<input type="hidden" name="who" value="member">'
		.'<label>Člen</label><select name="id_user">'.member_options($members).'</select>'.$note
		.'<div class="wide"><button type="submit" class="btn primary">Zapsat člena</button></div></form>'
		.'<form class="enrol-ext form-rows" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
		.'<input type="hidden" name="who" value="ext">'
		.'<label>Host</label><input type="text" name="name" maxlength="100" placeholder="Jméno hosta">'.$note
		.'<div class="wide"><button type="submit" class="btn primary">Zapsat hosta</button></div></form>';
}

echo '<div class="cars-page">';
echo '<p class="race">'.race_cars_h($race['nazev']).' <small>· '.Date2String($race['datum']).'</small></p>';
echo '<div class="topbar"><button type="button" class="btn" onclick="javascript:close_popup();">Zavřít</button></div>';

if ($msg !== '' && isset($cars_messages[$msg]))
{
	$is_err = (strpos($msg, 'err_') === 0);
	echo '<div id="cars-msg" data-msg="'.race_cars_h($msg).'" class="msg'.($is_err ? ' err' : '').'">'.race_cars_h($cars_messages[$msg]).'</div>';
}

if (!$is_open)
	echo '<p class="closed">Přihlášky jsou uzavřeny'.($is_admin ? ' – úpravy jsou možné jen pro správce.' : ', stránka je jen ke čtení.').'</p>';

// rate + indicative share
$rate = race_cars_rate($race);
$charges = race_cars_charges($race);
$km_last_day = Date2String(race_cars_km_last_day((int)$race['datum'], (int)($race['datum2'] ?? 0)));

echo '<div class="info"><div class="main">';
if (race_cars_can_set_rate())
{
	echo '<form id="set-rate" method="post" action="race_cars_exc.php">'.hidden_fields('set_rate', $id_zav);
	echo '<label>Sazba</label> <input type="number" name="rate" min="0" max="100" value="'.$rate.'" class="num" style="width:4.5em"> Kč/km ';
	echo '<button type="submit">Uložit sazbu</button></form>';
}
else
	echo '<span class="rate"><span id="cars-rate">'.$rate.'</span> Kč/km</span>';

$share_html = '';
if (!$charges)
	echo '<div id="cars-no-charge">U tohoto typu akce se doprava auty nepočítá (0 Kč).</div>';
else
{
	$missing = 0;
	foreach ($cars as $car)
		if ($car['km'] === null)
			$missing++;
	if ($missing > 0)
		echo '<div id="cars-missing-km" class="warn">⚠ U '.$missing.($missing == 1 ? ' auta' : ' aut').' chybí km – do výpočtu se nepočítají.</div>';
	echo '<details><summary>Jak se to počítá?</summary>'
		.'<p>Km všech aut × sazba, rozděleno rovným dílem mezi všechny v autech (i řidiče). Řidiči se km proplácí cestovním příkazem.</p>'
		.'</details>';
	$calc = race_cars_calc($cars, $rate, true);
	if (isset($calc[$self_id]) && $calc[$self_id] != 0)
		$share_html = '<div class="share">Tvůj podíl (orientačně)<br><b id="cars-share">'.$calc[$self_id].' Kč</b></div>';
}
echo '<div class="none">Km k autu zadává řidič (u hosta ten, kdo auto vypsal) do '.$km_last_day.'.</div>';
echo '</div>'.$share_html.'</div>';

if (count($cars) == 0)
	echo '<p class="empty">Zatím není vypsané žádné auto.</p>';
else
{
	$self_in_race = race_cars_member_in_race($id_zav, $self_id);
	echo '<div id="cars" class="grid">';
	foreach ($cars as $car)
	{
		$occupied = count($car['people']);
		$full = ($occupied >= $car['seats']);
		$can_edit = $can_write && race_cars_can_edit_car($race, $car);
		$can_km = race_cars_can_set_car_km($race, $car);
		$car_field = '<input type="hidden" name="id_car" value="'.$car['id'].'">';

		echo '<div class="car'.($full ? ' full' : '').'" data-car-id="'.$car['id'].'">';
		echo '<div class="car-head"><span class="car-driver">'.race_cars_h($car['driver_label']).($car['driver_user'] === null ? ' <span class="host">(host)</span>' : '').'</span>';
		echo '<span class="badge'.($full ? ' full' : '').'">'.($full ? 'Plné ' : '').'<span class="car-occupancy">'.$occupied.'/'.$car['seats'].'</span></span></div>';

		echo '<div class="seats" aria-hidden="true">';
		for ($i = 0; $i < $car['seats']; $i++)
			echo '<span class="seat'.($i < $occupied ? ' taken' : '').'"></span>';
		echo '</div>';

		$depart = race_cars_format_depart($car['depart_time'], $car['depart_place']);
		echo '<div class="line">'.($car['depart_time'] !== null ? '🕒' : '📍').' <span class="car-depart">'
			.($depart !== '' ? race_cars_h($depart) : '<span class="none">odjezd zatím není</span>').'</span></div>';
		if ($car['note'] !== '')
			echo '<div class="line">💬 <span class="car-note">'.race_cars_h($car['note']).'</span></div>';
		if ($charges)
			echo '<div class="line">📏 <span class="car-km">'.($car['km'] !== null ? $car['km'].' km' : '<span class="none">km zatím nezadány</span>').'</span></div>';

		echo '<ul class="car-people">';
		foreach ($car['people'] as $person)
		{
			echo '<li data-person-id="'.$person['id'].'"><span class="who">'.race_cars_h($person['label']).($person['user'] === null ? ' <span class="host">(host)</span>' : '');
			if ($person['note'] !== '')
				echo '<span class="person-note">'.race_cars_h($person['note']).'</span>';
			echo '</span>';
			if ($can_write && race_cars_can_remove_person($race, $car, $person))
			{
				echo '<span class="person-tools"><details class="person-edit"><summary class="icon-btn" title="Poznámka">✎</summary>'
					.'<form class="set-person-note" method="post" action="race_cars_exc.php">'
					.hidden_fields('set_person_note', $id_zav).'<input type="hidden" name="id_person" value="'.$person['id'].'">'
					.'<input type="text" name="note" maxlength="255" value="'.race_cars_h($person['note']).'" placeholder="Poznámka">'
					.'<button type="submit">Uložit</button></form></details>';
				echo '<form class="unenrol" method="post" action="race_cars_exc.php">'
					.hidden_fields('unenrol', $id_zav).'<input type="hidden" name="id_person" value="'.$person['id'].'">'
					.'<button type="submit" class="icon-btn" title="Odepsat">&#x2716;</button></form></span>';
			}
			echo '</li>';
		}
		echo '</ul>';
		if ($occupied == 0)
			echo '<div class="empty">Zatím nikdo.</div>';

		if ($can_write && !$full)
		{
			if (!$self_in_race)
				echo '<form class="enrol-self" method="post" action="race_cars_exc.php">'.hidden_fields('enrol', $id_zav).$car_field
				.'<input type="hidden" name="who" value="self">'
				.'<input type="text" name="note" maxlength="255" placeholder="Poznámka (nepovinné)">'
				.'<button type="submit" class="btn primary">Zapsat se</button></form>';
			echo '<details class="more"><summary>➕ Zapsat někoho jiného</summary>'.enrol_other_forms($id_zav, $car['id'], $members).'</details>';
		}

		if ($can_edit || $can_km)
		{
			$title = $can_edit ? ($can_km ? '✏️ Upravit auto, km' : '✏️ Upravit auto') : '📏 Zadat km';
			echo '<details class="more"><summary>'.$title.'</summary>';
			if ($can_edit)
			{
				echo '<form class="edit-car form-rows" method="post" action="race_cars_exc.php">'.hidden_fields('edit_car', $id_zav).$car_field
					.'<label>Volných míst</label><input type="number" name="seats" min="1" max="8" value="'.$car['seats'].'" class="num">'
					.depart_rows($car['depart_place'], $car['depart_time'], (int)$race['datum'])
					.'<label>Poznámka</label><input type="text" name="note" maxlength="255" value="'.race_cars_h($car['note']).'">'
					.'<div class="wide"><button type="submit" class="btn primary">Uložit</button></div></form>';
			}
			if ($can_km)
			{
				echo '<form class="set-car-km form-rows" method="post" action="race_cars_exc.php">'.hidden_fields('set_car_km', $id_zav).$car_field
					.'<label>Km (tam i zpět)</label><div class="row"><input type="number" name="km" min="0" max="10000" value="'.($car['km'] !== null ? $car['km'] : '').'" class="num">'
					.'<button type="submit">Uložit km</button></div></form>';
			}
			if ($can_edit)
			{
				echo '<form class="del-car" method="post" action="race_cars_exc.php" onsubmit="return confirm(\'Smazat auto i se zápisy?\');">'
					.hidden_fields('del_car', $id_zav).$car_field
					.'<button type="submit" class="btn danger">Smazat auto</button></form>';
			}
			echo '</details>';
		}
		echo '</div>';
	}
	echo '</div>';
}

if ($can_write)
{
?>
<details class="add-car"><summary>🚗 Vypsat auto</summary>
<form id="add-car" class="form-rows" method="post" action="race_cars_exc.php">
<?=hidden_fields('add_car', $id_zav)?>
<label>Řidič</label><div class="row"><select name="id_driver">
	<option value="self">Já</option>
	<option value="0">Host (vyplň jméno)</option>
	<?=member_options($members)?>
</select><input type="text" name="driver_name" maxlength="100" placeholder="Jméno hosta"></div>
<label>Volných míst (bez řidiče)</label><input type="number" name="seats" min="1" max="8" value="4" class="num">
<?=depart_rows('', null, (int)$race['datum'])?>
<label></label><small class="none">Bez času se odjezd neuloží, stačí vyplnit později.</small>
<label>Poznámka</label><input type="text" name="note" maxlength="255">
<div class="wide"><button type="submit" class="btn primary">Vypsat auto</button></div>
</form>
</details>
<?
}
echo '</div>';
?>
<BR>
<?
HTML_Footer();
?>

<? define("__HIDE_TEST__", "_KeAr_PHP_WEB_"); ?>
<?php
$action = $_POST['action'] ?? '';
$id_zav = $_POST['id_zav'] ?? null;

require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
require_once ("./common.inc.php");
require_once ("./common_race.inc.php");
require_once ("./common_race_cars.inc.php");

if (!IsLoggedUser())
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

$id_zav = (IsSet($id_zav) && is_numeric($id_zav)) ? (int)$id_zav : 0;
$uid = (int)$usr->user_id;

function race_cars_back(int $id_zav, string $msg)
{
	global $g_baseadr;
	header("location: ".$g_baseadr."race_cars.php?id_zav=".$id_zav."&msg=".urlencode($msg));
	exit;
}

// Resolves "self" / member id / external name. Returns [?int user, ?string name] or null on invalid input.
function race_cars_resolve_who(string $who, $id_user, $name)
{
	global $uid;
	if ($who === 'self')
		return [$uid, null];
	if ($who === 'member')
	{
		$id = is_numeric($id_user) ? (int)$id_user : 0;
		if ($id <= 0)
			return null;
		$res = query_db('SELECT id FROM '.TBL_USER.' WHERE id='.$id.' AND hidden=0 LIMIT 1');
		if (!$res || mysqli_num_rows($res) == 0)
			return null;
		return [$id, null];
	}
	if ($who === 'ext')
	{
		$name = trim((string)$name);
		if ($name === '')
			return null;
		return [null, mb_substr($name, 0, 100)];
	}
	return null;
}

function race_cars_find_car(array $cars, int $id_car)
{
	foreach ($cars as $car)
		if ($car['id'] === $id_car)
			return $car;
	return null;
}

function race_cars_valid_seats($seats)
{
	if (!is_numeric($seats))
		return 0;
	$seats = (int)$seats;
	return ($seats >= 1 && $seats <= 8) ? $seats : 0;
}

// Departure fields of the car forms -> SQL values [place, time], or null on invalid input.
function race_cars_depart_sql()
{
	$place = mb_substr(trim((string)($_POST['depart_place'] ?? '')), 0, 100);
	$time = race_cars_parse_depart((string)($_POST['depart_date'] ?? ''), (string)($_POST['depart_time'] ?? ''));
	if ($time === false)
		return null;
	return [($place !== '') ? "'".correct_sql_string($place)."'" : 'NULL', ($time !== null) ? (string)$time : 'NULL'];
}

function race_cars_person_note()
{
	return mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);
}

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
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

$is_admin = race_cars_is_admin($race);
$is_open = race_cars_is_open($race);

if (!in_array($action, ['set_car_km', 'set_rate'], true) && !$is_open && !$is_admin)
	race_cars_back($id_zav, 'err_closed');

$cars = race_cars_load($id_zav);

switch ($action)
{
	case 'add_car':
		$id_driver = $_POST['id_driver'] ?? '';
		if ($id_driver === 'self')
			$who = race_cars_resolve_who('self', null, null);
		else if (is_numeric($id_driver) && (int)$id_driver > 0)
			$who = race_cars_resolve_who('member', $id_driver, null);
		else
			$who = race_cars_resolve_who('ext', null, $_POST['driver_name'] ?? '');
		$seats = race_cars_valid_seats($_POST['seats'] ?? '');
		$depart = race_cars_depart_sql();
		if ($who === null || $seats == 0 || $depart === null)
			race_cars_back($id_zav, 'err_input');
		if ($who[0] !== null && race_cars_member_in_race($id_zav, $who[0]))
			race_cars_back($id_zav, 'err_dup');
		$note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);
		$driver_sql = ($who[0] !== null) ? (string)$who[0] : 'NULL';
		$name_sql = ($who[1] !== null) ? "'".correct_sql_string($who[1])."'" : 'NULL';
		query_db('INSERT INTO '.TBL_RACE_CARS.' (id_zavod, id_driver, driver_name, seats, note, depart_place, depart_time, id_created_by) VALUES ('
			.$id_zav.', '.$driver_sql.', '.$name_sql.', '.$seats.", '".correct_sql_string($note)."', ".$depart[0].', '.$depart[1].', '.$uid.')');
		race_cars_back($id_zav, 'ok_add_car');

	case 'edit_car':
		$car = race_cars_find_car($cars, (int)($_POST['id_car'] ?? 0));
		if ($car === null)
			race_cars_back($id_zav, 'err_input');
		if (!race_cars_can_edit_car($race, $car))
			race_cars_back($id_zav, 'err_perm');
		$seats = race_cars_valid_seats($_POST['seats'] ?? '');
		$depart = race_cars_depart_sql();
		if ($seats == 0 || $depart === null)
			race_cars_back($id_zav, 'err_input');
		if ($seats < count($car['people']))
			race_cars_back($id_zav, 'err_full');
		$note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);
		query_db('UPDATE '.TBL_RACE_CARS.' SET seats='.$seats.", note='".correct_sql_string($note)."', depart_place=".$depart[0].', depart_time='.$depart[1].' WHERE id='.$car['id']);
		race_cars_back($id_zav, 'ok_edit_car');

	case 'del_car':
		$car = race_cars_find_car($cars, (int)($_POST['id_car'] ?? 0));
		if ($car === null)
			race_cars_back($id_zav, 'err_input');
		if (!race_cars_can_edit_car($race, $car))
			race_cars_back($id_zav, 'err_perm');
		query_db('DELETE FROM '.TBL_RACE_CAR_PEOPLE.' WHERE id_car='.$car['id']);
		query_db('DELETE FROM '.TBL_RACE_CARS.' WHERE id='.$car['id']);
		race_cars_back($id_zav, 'ok_del_car');

	case 'enrol':
		$car = race_cars_find_car($cars, (int)($_POST['id_car'] ?? 0));
		if ($car === null)
			race_cars_back($id_zav, 'err_input');
		$who = race_cars_resolve_who((string)($_POST['who'] ?? ''), $_POST['id_user'] ?? null, $_POST['name'] ?? '');
		if ($who === null)
			race_cars_back($id_zav, 'err_input');
		if (count($car['people']) >= $car['seats'])
			race_cars_back($id_zav, 'err_full');
		if ($who[0] !== null && race_cars_member_in_race($id_zav, $who[0]))
			race_cars_back($id_zav, 'err_dup');
		$user_sql = ($who[0] !== null) ? (string)$who[0] : 'NULL';
		$name_sql = ($who[1] !== null) ? "'".correct_sql_string($who[1])."'" : 'NULL';
		$note = race_cars_person_note();
		query_db('INSERT INTO '.TBL_RACE_CAR_PEOPLE.' (id_car, id_user, name, note, id_added_by) VALUES ('
			.$car['id'].', '.$user_sql.', '.$name_sql.", '".correct_sql_string($note)."', ".$uid.')');
		race_cars_back($id_zav, 'ok_enrol');

	case 'unenrol':
		$id_person = (int)($_POST['id_person'] ?? 0);
		foreach ($cars as $car)
		{
			foreach ($car['people'] as $person)
			{
				if ($person['id'] === $id_person)
				{
					if (!race_cars_can_remove_person($race, $car, $person))
						race_cars_back($id_zav, 'err_perm');
					query_db('DELETE FROM '.TBL_RACE_CAR_PEOPLE.' WHERE id='.$id_person);
					race_cars_back($id_zav, 'ok_unenrol');
				}
			}
		}
		race_cars_back($id_zav, 'err_input');

	case 'set_person_note':
		$id_person = (int)($_POST['id_person'] ?? 0);
		foreach ($cars as $car)
		{
			foreach ($car['people'] as $person)
			{
				if ($person['id'] === $id_person)
				{
					if (!race_cars_can_remove_person($race, $car, $person))
						race_cars_back($id_zav, 'err_perm');
					query_db('UPDATE '.TBL_RACE_CAR_PEOPLE." SET note='".correct_sql_string(race_cars_person_note())."' WHERE id=".$id_person);
					race_cars_back($id_zav, 'ok_person_note');
				}
			}
		}
		race_cars_back($id_zav, 'err_input');

	case 'set_car_km':
		$car = race_cars_find_car($cars, (int)($_POST['id_car'] ?? 0));
		if ($car === null)
			race_cars_back($id_zav, 'err_input');
		if (!race_cars_can_set_car_km($race, $car))
			race_cars_back($id_zav, 'err_perm');
		$km = trim((string)($_POST['km'] ?? ''));
		if ($km === '')
			$km_sql = 'NULL';
		else if (ctype_digit($km) && strlen($km) <= 5 && (int)$km <= 10000)
			$km_sql = (string)(int)$km;
		else
			race_cars_back($id_zav, 'err_input');
		query_db('UPDATE '.TBL_RACE_CARS.' SET km='.$km_sql.' WHERE id='.$car['id']);
		race_cars_back($id_zav, 'ok_km');

	case 'set_rate':
		if (!race_cars_can_set_rate())
			race_cars_back($id_zav, 'err_perm');
		$rate = trim((string)($_POST['rate'] ?? ''));
		if (!ctype_digit($rate) || strlen($rate) > 3 || (int)$rate > 100)
			race_cars_back($id_zav, 'err_input');
		query_db('UPDATE '.TBL_RACE.' SET doprava_sazba='.(int)$rate.' WHERE id='.$id_zav);
		race_cars_back($id_zav, 'ok_rate');
}

race_cars_back($id_zav, 'err_input');
?>

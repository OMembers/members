<?php
// Per-event cars (transport type 4): data loading, permissions, settings.
// Requires connect.inc.php, sess.inc.php, common.inc.php, common_race.inc.php loaded and db_Connect() called.

require_once (__DIR__.'/lib/race_cars_calc.php');

function settings_get(string $name, ?string $default = null): ?string
{
	$res = query_db("SELECT `value` FROM ".TBL_SETTINGS." WHERE `name`='".correct_sql_string($name)."' LIMIT 1");
	if ($res && ($row = mysqli_fetch_assoc($res)) && $row['value'] !== null)
		return (string)$row['value'];
	return $default;
}

function settings_set(string $name, string $value): void
{
	query_db("INSERT INTO ".TBL_SETTINGS." (`name`,`value`) VALUES ('".correct_sql_string($name)."','".correct_sql_string($value)."')"
		." ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)");
}

// Cars of a race in the shape accepted by race_cars_calc() plus display fields.
function race_cars_load(int $race_id): array
{
	$cars = [];
	$res = query_db('SELECT c.*, u.sort_name AS driver_sort_name FROM '.TBL_RACE_CARS.' c LEFT JOIN '.TBL_USER.' u ON u.id = c.id_driver'
		.' WHERE c.id_zavod='.$race_id.' ORDER BY c.id ASC');
	if ($res)
	{
		while ($row = mysqli_fetch_assoc($res))
		{
			$driver_user = ($row['id_driver'] !== null && (int)$row['id_driver'] > 0) ? (int)$row['id_driver'] : null;
			$cars[(int)$row['id']] = [
				'id' => (int)$row['id'],
				'driver_user' => $driver_user,
				'driver_label' => ($driver_user !== null) ? (string)$row['driver_sort_name'] : (string)$row['driver_name'],
				'created_by' => (int)$row['id_created_by'],
				'seats' => (int)$row['seats'],
				'note' => (string)($row['note'] ?? ''),
				'km' => ($row['km'] !== null) ? (int)$row['km'] : null,
				'depart_place' => (string)($row['depart_place'] ?? ''),
				'depart_time' => ($row['depart_time'] !== null) ? (int)$row['depart_time'] : null,
				'people' => [],
			];
		}
	}
	if (count($cars) > 0)
	{
		$res = query_db('SELECT p.*, u.sort_name, u.chief_id FROM '.TBL_RACE_CAR_PEOPLE.' p LEFT JOIN '.TBL_USER.' u ON u.id = p.id_user'
			.' WHERE p.id_car IN ('.implode(',', array_keys($cars)).') ORDER BY p.id ASC');
		if ($res)
		{
			while ($row = mysqli_fetch_assoc($res))
			{
				$user = ($row['id_user'] !== null && (int)$row['id_user'] > 0) ? (int)$row['id_user'] : null;
				$cars[(int)$row['id_car']]['people'][] = [
					'id' => (int)$row['id'],
					'user' => $user,
					'label' => ($user !== null) ? (string)$row['sort_name'] : (string)$row['name'],
					'added_by' => (int)$row['id_added_by'],
					'chief_id' => ($user !== null) ? (int)$row['chief_id'] : 0,
					'note' => (string)($row['note'] ?? ''),
				];
			}
		}
	}
	return array_values($cars);
}

// Open = registration of the race not finished (same rule as ActivityRenderer).
function race_cars_is_open(array $race): bool
{
	$d = raceterms::GetActiveRegDateArr($race);
	$t = GetTimeToReg($d[0]);
	$finished = ($t == -1 && $d[0] != 0) || ($d[0] == 0 && $race['datum'] <= GetCurrentDate());
	return !$finished;
}

function race_cars_is_admin(array $race): bool
{
	global $usr;
	return IsLoggedAdmin() || IsLoggedRegistrator() || IsLoggedFinance() || IsLoggedManager()
		|| ($usr->user_id > 0 && (int)($race['vedouci'] ?? 0) == $usr->user_id);
}

// Car cost sharing applies to races and trainings only; other event types get transport 0.
function race_cars_charges(array $race): bool
{
	return in_array((string)($race['typ0'] ?? ''), ['Z', 'T'], true);
}

// Drivers may set km of their car until the end of the 7th day after the event (last day for multi-day events).
function race_cars_km_deadline(array $race): int
{
	return race_cars_km_deadline_ts((int)$race['datum'], (int)($race['datum2'] ?? 0));
}

// Car km: finance, admin and the race leader always; registrator, the member driver
// (or the creator of a car with an external driver) until race_cars_km_deadline().
function race_cars_can_set_car_km(array $race, array $car): bool
{
	global $usr;
	if (!IsLoggedUser())
		return false;
	$uid = (int)$usr->user_id;
	if (IsLoggedAdmin() || IsLoggedFinance() || ($uid > 0 && (int)($race['vedouci'] ?? 0) == $uid))
		return true;
	if (GetCurrentDate() >= race_cars_km_deadline($race))
		return false;
	if (IsLoggedRegistrator())
		return true;
	if ($car['driver_user'] !== null)
		return $car['driver_user'] === $uid;
	return $car['created_by'] == $uid;
}

// Rate (CZK/km) of the race may be changed by finance and admin only.
function race_cars_can_set_rate(): bool
{
	return IsLoggedFinance() || IsLoggedAdmin();
}

// Car transport rate of the race: stored rate, or the global setting when not stored yet.
function race_cars_rate(array $race): int
{
	return ($race['doprava_sazba'] ?? null) !== null ? (int)$race['doprava_sazba'] : (int)settings_get('fin_km_rate', '4');
}

// Stores the global rate on a type-4 race that has none yet (race create/edit, first cars page load).
function race_cars_ensure_rate(int $race_id): void
{
	$rate = (int)settings_get('fin_km_rate', '4');
	query_db('UPDATE '.TBL_RACE.' SET doprava_sazba='.$rate.' WHERE id='.$race_id.' AND transport=4 AND doprava_sazba IS NULL');
}

function race_cars_can_edit_car(array $race, array $car): bool
{
	global $usr;
	if (race_cars_is_admin($race))
		return true;
	if (!IsLoggedUser() || !race_cars_is_open($race))
		return false;
	$uid = (int)$usr->user_id;
	return $car['driver_user'] === $uid || $car['created_by'] == $uid;
}

function race_cars_can_remove_person(array $race, array $car, array $person): bool
{
	global $usr;
	if (race_cars_is_admin($race))
		return true;
	if (!IsLoggedUser())
		return false;
	if (IsLoggedSmallManager() && $person['user'] !== null && (int)($person['chief_id'] ?? 0) == $usr->user_id)
		return true;
	if (!race_cars_is_open($race))
		return false;
	$uid = (int)$usr->user_id;
	return $person['user'] === $uid || $person['added_by'] == $uid
		|| $car['driver_user'] === $uid || $car['created_by'] == $uid;
}

// Is the member already in some car of the race (as driver or passenger)?
function race_cars_member_in_race(int $race_id, int $user_id): bool
{
	$res = query_db('SELECT 1 FROM '.TBL_RACE_CARS.' WHERE id_zavod='.$race_id.' AND id_driver='.$user_id
		.' UNION SELECT 1 FROM '.TBL_RACE_CAR_PEOPLE.' p JOIN '.TBL_RACE_CARS.' c ON c.id = p.id_car'
		.' WHERE c.id_zavod='.$race_id.' AND p.id_user='.$user_id.' LIMIT 1');
	return $res && mysqli_num_rows($res) > 0;
}
?>

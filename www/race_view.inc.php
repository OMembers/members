<?php
// "Naše závody" default view for race lists (#78).
// Rows must contain id, ext_id, oris_level, oris_region, visibility, zebricek.

require_once __DIR__ . '/lib/race_visibility.php';

// Set [raceId => true] of the given races that have at least one club entry.
function LoadRaceIdsWithEntries(array $raceIds): array
{
	// per-request cache keyed by the normalised id list (the cron filters once per subscriber)
	static $cache = [];
	$ids = [];
	foreach ($raceIds as $raceId)
	{
		$raceId = (int)$raceId;
		if ($raceId > 0)
			$ids[$raceId] = $raceId;
	}
	if (!$ids)
		return [];
	ksort($ids);
	$cacheKey = implode(',', $ids);
	if (isset($cache[$cacheKey]))
		return $cache[$cacheKey];

	$result = [];
	$vysledek = query_db('SELECT DISTINCT id_zavod FROM '.TBL_ZAVXUS.' WHERE id_zavod IN ('.implode(',', $ids).')');
	if ($vysledek)
	{
		while ($zaznam = mysqli_fetch_assoc($vysledek))
			$result[(int)$zaznam['id_zavod']] = true;
	}
	$cache[$cacheKey] = $result;
	return $result;
}

// Personal race filter of a user as a visibility profile; null when the user has none (use the club profile).
function LoadUserVisibilityProfile(int $userId): ?array
{
	if (!defined('TBL_RACE_FILTER'))
		return null; // cfg/_tables.php of an older install: no personal filters
	$stmt = db_prepare('SELECT regions, zb, hide_mask FROM '.TBL_RACE_FILTER.' WHERE id_user = ? LIMIT 1');
	if ($stmt === false)
		return null;
	$rows = db_select($stmt, 'i', [$userId]);
	if (!$rows)
		return null;

	$regions = [];
	foreach (explode(',', (string)$rows[0]['regions']) as $region)
	{
		$region = trim($region);
		if ($region !== '')
			$regions[] = $region;
	}
	return [
		'regions' => $regions,
		'zb' => (int)$rows[0]['zb'],
		'hide' => (int)$rows[0]['hide_mask'],
	];
}

// Visibility profile for the default view: the user's personal filter, else the club profile.
// No user (login-less endpoints, user id 0) always gets the club profile. Cached per request.
function CurrentVisibilityProfile(?int $userId): array
{
	global $g_oris_home_region;
	static $cache = [];
	$key = ($userId !== null && $userId > 0) ? $userId : 0;
	if (!isset($cache[$key]))
	{
		$profile = $key > 0 ? LoadUserVisibilityProfile($key) : null;
		$cache[$key] = $profile ?? ClubVisibilityProfile($g_oris_home_region ?? '');
	}
	return $cache[$key];
}

// Keeps only rows in the default view; untouched when the ORIS auto sync is off.
function RaceDefaultViewFilter(array $rows, ?int $userId): array
{
	global $g_oris_auto_sync;
	if (empty($g_oris_auto_sync))
		return $rows;
	if (!$rows)
		return [];

	$withEntries = LoadRaceIdsWithEntries(array_column($rows, 'id'));
	$profile = CurrentVisibilityProfile($userId);

	$filtered = [];
	foreach ($rows as $row)
	{
		if (IsRaceInDefaultView($row, isset($withEntries[(int)$row['id']]), $profile))
			$filtered[] = $row;
	}
	return $filtered;
}

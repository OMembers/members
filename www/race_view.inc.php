<?php
// "Naše závody" default view for race lists (#78).
// Rows must contain id, ext_id, oris_level, oris_region, visibility, zebricek.

require_once __DIR__ . '/lib/race_visibility.php';

// Set [raceId => true] of the given races that have at least one club entry.
function LoadRaceIdsWithEntries(array $raceIds): array
{
	$ids = [];
	foreach ($raceIds as $raceId)
	{
		$raceId = (int)$raceId;
		if ($raceId > 0)
			$ids[$raceId] = $raceId;
	}
	if (!$ids)
		return [];

	$result = [];
	$vysledek = query_db('SELECT DISTINCT id_zavod FROM '.TBL_ZAVXUS.' WHERE id_zavod IN ('.implode(',', $ids).')');
	if ($vysledek)
	{
		while ($zaznam = mysqli_fetch_assoc($vysledek))
			$result[(int)$zaznam['id_zavod']] = true;
	}
	return $result;
}

// Personal race filter of a user as a visibility profile; null when the user has none (use the club profile).
function LoadUserVisibilityProfile(int $userId): ?array
{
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

// Visibility profile for the default view. Phase 1: the club profile for everyone.
function CurrentVisibilityProfile(?int $userId): array
{
	global $g_oris_home_region;
	return ClubVisibilityProfile($g_oris_home_region ?? '');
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

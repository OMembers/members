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

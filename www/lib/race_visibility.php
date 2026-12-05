<?php
// Pure race visibility / ORIS import rules. No requires, no DB, no globals.

const RV_SHOW_AUTO = 0;
const RV_SHOW_ALWAYS = 1;
const RV_HIDE_ALWAYS = 2;

const RV_ZB_MORAVA = 1;
const RV_ZB_CECHY = 2;

const RV_HIDE_MULTIDAY = 1;
const RV_HIDE_RELAYS = 2;
const RV_HIDE_PUBLIC = 4;

const RV_ZEBRICEK_RELAY = 32;

const ORIS_LEVEL_MCR = 1;
const ORIS_LEVEL_ZA = 2;
const ORIS_LEVEL_ZB = 3;
const ORIS_LEVEL_OZ = 4;
const ORIS_LEVEL_E = 5;
const ORIS_LEVEL_CPS = 7;
const ORIS_LEVEL_CP = 8;
const ORIS_LEVEL_CLK = 9;
const ORIS_LEVEL_OM = 11;
const ORIS_LEVEL_OF = 14;
const ORIS_LEVEL_SEM = 15;
const ORIS_LEVEL_ET = 16;
const ORIS_LEVEL_STK = 19;
const ORIS_LEVEL_REPRE = 22;

const ORIS_SPORT_OB = 1;
const ORIS_DISCIPLINE_EXCLUDED = 10;

function RaceRegionTokens($region) {
    if ($region === null || $region === '') return [];
    $tokens = [];
    foreach (explode(',', (string)$region) as $t) {
        $t = trim($t);
        if ($t !== '') $tokens[] = $t;
    }
    return $tokens;
}

function OrisRegionString(array $event) {
    if (!empty($event['Regions']) && is_array($event['Regions'])) {
        $ids = [];
        foreach ($event['Regions'] as $reg) {
            if (is_array($reg) && isset($reg['ID']) && $reg['ID'] !== '') $ids[] = (string)$reg['ID'];
        }
        if ($ids) return implode(', ', $ids);
    }
    return isset($event['Region']) && is_string($event['Region']) ? $event['Region'] : '';
}

function IsOrisEventImportable(array $event) {
    $sport = isset($event['Sport']['ID']) ? (int)$event['Sport']['ID'] : 0;
    if ($sport !== ORIS_SPORT_OB) return false;
    $level = isset($event['Level']['ID']) ? (int)$event['Level']['ID'] : 0;
    if (in_array($level, [ORIS_LEVEL_SEM, ORIS_LEVEL_STK, ORIS_LEVEL_REPRE, ORIS_LEVEL_E], true)) return false;
    if (isset($event['Discipline']['ID']) && (int)$event['Discipline']['ID'] === ORIS_DISCIPLINE_EXCLUDED) return false;
    return true;
}

/**
 * Skip key of an ORIS getEventList item, stored in TBL_RACE.oris_version (VARCHAR(32)).
 * Version alone misses class changes, so ClassesLastModifiedTimeStamp is part of the key.
 * '' when ORIS sends neither (no skipping possible); hashed when longer than the column.
 */
function OrisSyncVersionKey(array $event) {
    $version = isset($event['Version']) ? trim((string)$event['Version']) : '';
    $classes = isset($event['ClassesLastModifiedTimeStamp']) ? trim((string)$event['ClassesLastModifiedTimeStamp']) : '';
    if ($version === '' && $classes === '') return '';
    $key = $version . '|' . $classes;
    return strlen($key) > 32 ? md5($key) : $key;
}

function ClubVisibilityProfile($homeRegion) {
    $homeRegion = (string)$homeRegion;
    return [
        'regions' => $homeRegion !== '' ? [$homeRegion] : [],
        'zb' => RV_ZB_MORAVA,
        'hide' => RV_HIDE_PUBLIC,
    ];
}

function IsRaceInDefaultView(array $race, $hasClubEntry, array $profile) {
    // 1. manual override
    $visibility = (int)($race['visibility'] ?? RV_SHOW_AUTO);
    if ($visibility === RV_SHOW_ALWAYS) return true;
    if ($visibility === RV_HIDE_ALWAYS) return false;
    // 2. local race (no ORIS id)
    $extId = $race['ext_id'] ?? null;
    if ($extId === null || $extId === '' || $extId === 0 || $extId === '0') return true;
    // 3. club has an entry
    if ($hasClubEntry) return true;
    // 4. level rule
    $hide = (int)($profile['hide'] ?? 0);
    $regions = $profile['regions'] ?? [];
    $zb = (int)($profile['zb'] ?? 0);
    if (($hide & RV_HIDE_RELAYS) && ((int)($race['zebricek'] ?? 0) & RV_ZEBRICEK_RELAY)) return false;

    $level = $race['oris_level'] ?? null;
    if ($level === null || $level === '') return true;
    $level = (int)$level;
    $tokens = RaceRegionTokens($race['oris_region'] ?? null);
    $inRegion = count(array_intersect($tokens, $regions)) > 0;

    switch ($level) {
        case ORIS_LEVEL_MCR:
        case ORIS_LEVEL_ZA:
        case ORIS_LEVEL_CP:
        case ORIS_LEVEL_CPS:
        case ORIS_LEVEL_CLK:
            return true;
        case ORIS_LEVEL_ZB:
            $morava = in_array('M', $tokens, true);
            $cechy = in_array('Č', $tokens, true);
            if (!$morava && !$cechy) return true;
            return ($morava && ($zb & RV_ZB_MORAVA)) || ($cechy && ($zb & RV_ZB_CECHY));
        case ORIS_LEVEL_OZ:
        case ORIS_LEVEL_OM:
            return $inRegion;
        case ORIS_LEVEL_ET:
            return !($hide & RV_HIDE_MULTIDAY);
        case ORIS_LEVEL_OF:
            return !($hide & RV_HIDE_PUBLIC) && $inRegion;
        default:
            return false;
    }
}

function RaceInsertDefaults($visible, $multiDay, $transportDefault, $accommodationDefault) {
    return [
        'transport' => $visible ? (int)$transportDefault : 0,
        'ubytovani' => ($visible && $multiDay) ? (int)$accommodationDefault : 0,
    ];
}

// ORIS region codes offered in the personal race filter (code => display name).
const ORIS_REGION_NAMES = [
    'Č' => 'Čechy',
    'ČR' => 'ČR',
    'HA' => 'Hanácká',
    'JČ' => 'Jihočeská',
    'JE' => 'Ještědská',
    'JM' => 'Jihomoravská',
    'M' => 'Morava',
    'MSK' => 'MS kraj',
    'P' => 'Pražská',
    'StČ' => 'Středočeská',
    'VA' => 'Valašská',
    'VČ' => 'Východočeská',
    'VY' => 'Vysočina',
    'ZČ' => 'Západočeská',
];

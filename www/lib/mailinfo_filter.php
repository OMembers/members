<?php
// Helpers for filtering notifications (mailinfo) by race type (typ0).
// Requires cfg/race_enums.php ($g_racetype0_flag, MAILINFO_TYP0_ALL).

// Bit of the race type; empty or unknown type counts as Z (race).
function RaceType0Bit(?string $typ0): int
{
    global $g_racetype0_flag;
    return $g_racetype0_flag[$typ0 ?? ''] ?? $g_racetype0_flag['Z'];
}

function MatchRaceType0(?string $race_typ0, int $mask): bool
{
    return (RaceType0Bit($race_typ0) & $mask) !== 0;
}

function PushDefaultsEnabled(): bool
{
    global $g_push_defaults_enabled;
    return (bool)($g_push_defaults_enabled ?? false);
}
?>

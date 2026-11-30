<?php
// Per-user car transport amounts for one race. Pure function: no app bootstrap, no DB.
// $cars: [ ['driver_user' => ?int, 'created_by' => int, 'km' => ?int,
//           'people' => [ ['user' => ?int, 'added_by' => int], ... ] ], ... ]
// $charge: false for event types without car cost sharing (camps etc.) -> everyone 0.
// Returns [user_id => int amount] for every member responsible for someone in a car (negative = payment).
// Drivers get no credit (reimbursed by travel order outside members); they pay a share like everyone.
// External drivers are booked to created_by, external passengers to added_by.
// Cars without km are left out of the total and their people pay 0.
function race_cars_calc(array $cars, int $rate, bool $charge): array {
    $total = 0;
    $n = 0;
    foreach ($cars as $car) {
        if ($charge && ($car['km'] ?? null) !== null && $car['km'] > 0) {
            $total += $car['km'] * $rate;
            $n += 1 + count($car['people']);
        }
    }
    $share = ($n > 0) ? $total / $n : 0;

    $acc = [];
    foreach ($cars as $car) {
        $counted = $charge && ($car['km'] ?? null) !== null && $car['km'] > 0;
        $amount = $counted ? -$share : 0;
        $payer = $car['driver_user'] ?? $car['created_by'];
        $acc[$payer] = ($acc[$payer] ?? 0) + $amount;
        foreach ($car['people'] as $person) {
            $payer = $person['user'] ?? $person['added_by'];
            $acc[$payer] = ($acc[$payer] ?? 0) + $amount;
        }
    }

    $result = [];
    foreach ($acc as $userId => $amount) {
        $result[$userId] = (int) round($amount);
    }
    return $result;
}

// Last day a driver may enter km of their car: the 7th day after the event end ($datum2, or $datum
// for one-day events). Midnight timestamp in the server timezone.
function race_cars_km_last_day(int $datum, int $datum2): int {
    $end = ($datum2 > 0) ? $datum2 : $datum;
    return (int) mktime(0, 0, 0, (int) date('n', $end), (int) date('j', $end) + 7, (int) date('Y', $end));
}

// First midnight after race_cars_km_last_day(): from then on drivers can no longer enter km.
function race_cars_km_deadline_ts(int $datum, int $datum2): int {
    $end = ($datum2 > 0) ? $datum2 : $datum;
    return (int) mktime(0, 0, 0, (int) date('n', $end), (int) date('j', $end) + 8, (int) date('Y', $end));
}

// Car departure from form fields: date 'Y-m-d' + time 'H:i' (or 'H:i:s') in the server timezone.
// Returns the timestamp, null when no time was given (departure time unknown), false on invalid input.
function race_cars_parse_depart(string $date, string $time) {
    $date = trim($date);
    $time = trim($time);
    if ($time === '')
        return null;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^(\d{2}):(\d{2})(:\d{2})?$/', $time, $m))
        return false;
    [$y, $mo, $d] = array_map('intval', explode('-', $date));
    $h = (int) $m[1];
    $mi = (int) $m[2];
    if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59)
        return false;
    return (int) mktime($h, $mi, 0, $mo, $d, $y);
}

// Departure for display, e.g. 'So 14.3. 6:30, Brno Tesco'; either part may be missing.
function race_cars_format_depart(?int $ts, string $place): string {
    static $days = ['Ne', 'Po', 'Út', 'St', 'Čt', 'Pá', 'So'];
    $parts = [];
    if ($ts !== null)
        $parts[] = $days[(int) date('w', $ts)] . ' ' . date('j.n. G:i', $ts);
    if (trim($place) !== '')
        $parts[] = trim($place);
    return implode(', ', $parts);
}

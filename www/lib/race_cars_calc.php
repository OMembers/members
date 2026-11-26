<?php
// Per-user car transport balance for one race. Pure function: no app bootstrap, no DB.
// $cars: [ ['driver_user' => ?int, 'created_by' => int, 'people' => [ ['user' => ?int, 'added_by' => int], ... ] ], ... ]
// Returns [user_id => int amount]. Positive = credit (driver), negative = debit (passenger).
// External drivers and external passengers are booked to created_by / added_by.
function race_cars_calc(array $cars, int $km, int $rate): array {
    $count = count($cars);
    $people = 0;
    foreach ($cars as $car) {
        $people += count($car['people']);
    }
    $n = $count + $people;
    if ($km <= 0 || $n === 0) {
        return [];
    }

    $total = $km * $rate * $count;
    $share = $total / $n;

    $acc = [];
    foreach ($cars as $car) {
        $payer = $car['driver_user'] ?? $car['created_by'];
        $acc[$payer] = ($acc[$payer] ?? 0) + ($km * $rate - $share);
        foreach ($car['people'] as $person) {
            $payer = $person['user'] ?? $person['added_by'];
            $acc[$payer] = ($acc[$payer] ?? 0) - $share;
        }
    }

    $result = [];
    foreach ($acc as $userId => $amount) {
        $result[$userId] = (int) round($amount);
    }
    return $result;
}

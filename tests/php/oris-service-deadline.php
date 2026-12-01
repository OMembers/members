<?php
// Entries cron run budget (#78): with a deadline set, OrisIntegrationService does not start a
// call that could not finish in time (fewer than DEADLINE_MIN_CALL_SECONDS left) and caps the
// curl timeout to the time left; without a deadline nothing changes. No network is used.
require_once __DIR__ . '/../../www/lib/OrisIntegrationService.php';

$service = new OrisIntegrationService('key', 'http://127.0.0.1:9/API/');
$cases = [];

$service->setDeadline(time() + 2);
$started = microtime(true);
try {
    $service->getEvent(1);
    $cases['refused near deadline'] = [false, true];
} catch (OrisNetworkException $e) {
    $cases['refused near deadline'] = [strpos($e->getMessage(), 'Run budget exhausted') !== false, true];
}
$cases['refused without waiting'] = [microtime(true) - $started < 1, true];

// Deadline far away / none: the call is attempted (port 9 refuses -> cURL error, not the budget).
foreach (['far deadline' => time() + 600, 'no deadline' => null] as $name => $deadline) {
    $service->setDeadline($deadline);
    try {
        $service->getEvent(1);
        $cases[$name] = ['no exception', 'cURL error'];
    } catch (OrisNetworkException $e) {
        $cases[$name] = [strpos($e->getMessage(), 'cURL Error') === 0 ? 'cURL error' : $e->getMessage(), 'cURL error'];
    }
}
foreach ($cases as $name => $case) {
    if ($case[0] !== $case[1]) {
        throw new RuntimeException('Failed: ' . $name . ' got ' . var_export($case[0], true));
    }
}
echo count($cases) . " ORIS service deadline cases passed\n";

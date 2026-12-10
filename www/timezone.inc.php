<?php
// Application timezone (#78). Members and ORIS times are Czech local time; never rely on the
// server's PHP default timezone. Applied by connect.inc.php and common.inc.php (after cfg).

/** Configured application timezone ($g_timezone, default Europe/Prague). */
function MembersTimezoneName(): string
{
	global $g_timezone;
	return !empty($g_timezone) ? (string)$g_timezone : 'Europe/Prague';
}

function MembersTimezone(): DateTimeZone
{
	static $cache = [];
	$name = MembersTimezoneName();
	if (!isset($cache[$name])) {
		try {
			$cache[$name] = new DateTimeZone($name);
		} catch (Exception $e) {
			error_log('members: invalid $g_timezone '.var_export($name, true).', using Europe/Prague');
			$cache[$name] = new DateTimeZone('Europe/Prague');
		}
	}
	return $cache[$name];
}

/** Sets the PHP default timezone to the configured one (idempotent). */
function MembersApplyTimezone(): void
{
	$name = MembersTimezone()->getName();
	if (date_default_timezone_get() !== $name)
		date_default_timezone_set($name);
}

/**
 * ORIS / stored local datetime string ('Y-m-d H:i[:s]', Czech local time) -> unix timestamp,
 * independent of the PHP default timezone. False when empty or unparsable.
 */
function OrisLocalTimestamp($value)
{
	$value = trim((string)$value);
	if ($value === '' || strpos($value, '0000-00-00') === 0)
		return false;
	try {
		return (new DateTimeImmutable($value, MembersTimezone()))->getTimestamp();
	} catch (Exception $e) {
		return false;
	}
}

/**
 * Day timestamps (race dates, deadlines: midnight of a day) denote the same calendar day in the
 * app timezone. A value written as midnight in another timezone (e.g. UTC on a server that ran
 * in UTC) is the same day, not a change. Empty/0 equals only empty/0.
 */
function MembersSameDay($a, $b): bool
{
	$a = (int)$a;
	$b = (int)$b;
	if ($a === 0 || $b === 0)
		return $a === $b;
	return MembersLocalDateTime($a, 'Y-m-d') === MembersLocalDateTime($b, 'Y-m-d');
}

/** Unix timestamp -> local datetime string in the application timezone (default 'Y-m-d H:i:s'). */
function MembersLocalDateTime(int $ts, string $format = 'Y-m-d H:i:s'): string
{
	return (new DateTimeImmutable('@'.$ts))->setTimezone(MembersTimezone())->format($format);
}

MembersApplyTimezone();

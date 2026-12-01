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
	try {
		return new DateTimeZone(MembersTimezoneName());
	} catch (Exception $e) {
		return new DateTimeZone('Europe/Prague');
	}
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

/** Unix timestamp -> local datetime string in the application timezone (default 'Y-m-d H:i:s'). */
function MembersLocalDateTime(int $ts, string $format = 'Y-m-d H:i:s'): string
{
	return (new DateTimeImmutable('@'.$ts))->setTimezone(MembersTimezone())->format($format);
}

MembersApplyTimezone();

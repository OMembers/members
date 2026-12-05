const fs = require('node:fs');
const path = require('node:path');
const mysql = require('mysql2/promise');

// Unfinished-seeding marker written by www/cron_oris_sync.php (www/logs is shared with PHP in the container).
const SEEDING_MARKER = path.join(__dirname, '../../../www/logs/oris_sync_seeding');
const MAILPIT_BASE_URL = process.env.MAILPIT_URL || 'http://mailpit:8025';
const CFG_FILE = path.join(__dirname, '../../../www/cfg/_cfg.php');

function cfgSetting(name) {
  const config = fs.readFileSync(CFG_FILE, 'utf8');
  return config.match(new RegExp(`\\$${name}\\s*=\\s*['"]([^'"]*)['"]`))?.[1];
}

// Same local dev/autotest database as PHP, with optional remote-run overrides.
async function connectMembersDb() {
  return mysql.createConnection({
    host: process.env.PLAYWRIGHT_DB_HOST || cfgSetting('g_dbserver'),
    port: Number(process.env.PLAYWRIGHT_DB_PORT || cfgSetting('g_dbport') || 3306),
    user: process.env.PLAYWRIGHT_DB_USER || cfgSetting('g_dbuser'),
    password: process.env.PLAYWRIGHT_DB_PASSWORD || cfgSetting('g_dbpass'),
    database: process.env.PLAYWRIGHT_DB_NAME || cfgSetting('g_dbname'),
  });
}

const SYNC_LINE = /ORIS sync: added=(\d+) updated=(\d+) unchanged=(\d+) errors=(\d+) seeded=([01]) aborted=([01])/;

function parseSyncLine(text) {
  const match = String(text).match(SYNC_LINE);
  if (!match) {
    return null;
  }
  return {
    added: Number(match[1]),
    updated: Number(match[2]),
    unchanged: Number(match[3]),
    errors: Number(match[4]),
    seeded: match[5] === '1',
    aborted: match[6] === '1',
    seedingCompleted: /seeding_completed=1/.test(match.input),
    seededTotal: Number((String(match.input).match(/seeded_total=(\d+)/) || [0, 0])[1]),
  };
}

// Runs the daily cron over HTTP, the way a hosting scheduler does.
async function runCron(request) {
  const secret = process.env.PLAYWRIGHT_CRON_SECRET || cfgSetting('g_cron_secret');
  const response = await request.get(`_cron_.php?secret=${encodeURIComponent(secret)}`, { timeout: 240000 });
  const text = await response.text();
  if (!response.ok()) {
    throw new Error(`_cron_.php failed with HTTP ${response.status()}: ${text.slice(0, 500)}`);
  }
  return { text, sync: parseSyncLine(text) };
}

const ENTRIES_LINE = /ORIS entries: races=(\d+) ok=(\d+) failed=(\d+) pending=(\d+) locked=([01]) budget_hit=([01]) enabled=([01])/;

// Runs the ORIS entries cron (www/cron_oris_entries.php) over HTTP like the hosting scheduler.
// headers: autotest overrides, e.g. X-Members-Autotest-Oris-Entry-Run-Budget.
async function runEntriesCron(request, headers = {}) {
  const secret = process.env.PLAYWRIGHT_CRON_SECRET || cfgSetting('g_cron_secret');
  const response = await request.get(`cron_oris_entries.php?secret=${encodeURIComponent(secret)}`, { headers, timeout: 240000 });
  const text = await response.text();
  if (!response.ok()) {
    throw new Error(`cron_oris_entries.php failed with HTTP ${response.status()}: ${text.slice(0, 500)}`);
  }
  const match = text.match(ENTRIES_LINE);
  if (!match) {
    throw new Error(`cron_oris_entries.php output has no summary line:\n${text.slice(0, 2000)}`);
  }
  return {
    text,
    races: Number(match[1]),
    ok: Number(match[2]),
    failed: Number(match[3]),
    pending: Number(match[4]),
    locked: match[5] === '1',
    budgetHit: match[6] === '1',
    enabled: match[7] === '1',
  };
}

async function mailpitMessagesTo(request, recipient) {
  const response = await request.get(`${MAILPIT_BASE_URL}/api/v1/messages?limit=1000`);
  if (!response.ok()) {
    throw new Error(`Failed to list mailpit messages: HTTP ${response.status()}`);
  }
  const { messages } = await response.json();
  const own = (messages || []).filter((message) => (message.To || [])
    .some((addr) => String(addr.Address).toLowerCase() === recipient.toLowerCase()));

  return Promise.all(own.map(async (summary) => {
    const full = await request.get(`${MAILPIT_BASE_URL}/api/v1/message/${summary.ID}`);
    if (!full.ok()) {
      throw new Error(`Failed to load mailpit message ${summary.ID}: HTTP ${full.status()}`);
    }
    const message = await full.json();
    return { id: summary.ID, subject: message.Subject, text: message.Text || '' };
  }));
}

async function waitForMailTo(request, recipient, predicate, timeoutMs = 10000) {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const found = (await mailpitMessagesTo(request, recipient)).find(predicate);
    if (found) {
      return found;
    }
    await new Promise((resolve) => setTimeout(resolve, 250));
  }
  throw new Error(`No matching email to '${recipient}' arrived within ${timeoutMs}ms`);
}

async function insertMailSubscriber(db, email, overrides = {}) {
  const row = {
    id_user: 0,
    email,
    active_tf: 0,
    active_ch: 0,
    active_rg: 0,
    daysbefore: 3,
    type: 31,
    sub_type: 0,
    ch_data: 0,
    active_fin: 0,
    active_finf: 0,
    fin_type: 0,
    fin_limit: 0,
    active_news: 0,
    ...overrides,
  };
  const columns = Object.keys(row);
  await db.execute(
    `INSERT INTO tst_xmailinfo (${columns.join(', ')}) VALUES (${columns.map(() => '?').join(', ')})`,
    columns.map((column) => row[column]),
  );
}

// Application timezone ($g_timezone): the PHP app and ORIS use Czech local time, while the
// containers and MySQL run in UTC.
const APP_TIMEZONE = process.env.MEMBERS_TIMEZONE || 'Europe/Prague';

function appParts(epochMs) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: APP_TIMEZONE, hourCycle: 'h23',
    year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit',
  }).formatToParts(new Date(epochMs));
  return Object.fromEntries(parts.filter((p) => p.type !== 'literal').map((p) => [p.type, Number(p.value)]));
}

/** Offset of the app timezone from UTC at the given moment, in ms. */
function appOffsetMs(epochMs) {
  const p = appParts(epochMs);
  return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - Math.floor(epochMs / 1000) * 1000;
}

/** 'YYYY-MM-DD HH:MM:SS' in the app timezone (how ORIS and members store entry_start). */
function appDateTime(epochMs) {
  const p = appParts(epochMs);
  const pad = (n) => String(n).padStart(2, '0');
  return `${p.year}-${pad(p.month)}-${pad(p.day)} ${pad(p.hour)}:${pad(p.minute)}:${pad(p.second)}`;
}

/** App-timezone datetime string 'whole seconds from now'. */
function appDateTimeIn(seconds) {
  return appDateTime(Math.floor(Date.now() / 1000) * 1000 + seconds * 1000);
}

/** Midnight of today in the app timezone as a unix timestamp (what PHP GetCurrentDate() returns). */
function todayUnix() {
  const p = appParts(Date.now());
  const localMidnight = Date.UTC(p.year, p.month - 1, p.day);
  return Math.floor((localMidnight - appOffsetMs(localMidnight - appOffsetMs(localMidnight))) / 1000);
}

module.exports = {
  APP_TIMEZONE,
  appDateTime,
  appDateTimeIn,
  SEEDING_MARKER,
  connectMembersDb,
  insertMailSubscriber,
  mailpitMessagesTo,
  parseSyncLine,
  runCron,
  runEntriesCron,
  todayUnix,
  waitForMailTo,
};

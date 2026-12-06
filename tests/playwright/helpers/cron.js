const CRON_SECRET = process.env.CRON_SECRET || 'CHANGE_ME_TO_A_RANDOM_STRING';

// Runs www/_cron_.php through the web server (same as the production cron hit).
async function runCron(request) {
  const response = await request.get('./_cron_.php', { params: { secret: CRON_SECRET }, timeout: 60000 });

  if (!response.ok()) {
    throw new Error(`Cron failed: HTTP ${response.status()}`);
  }

  return response.text();
}

module.exports = { runCron };

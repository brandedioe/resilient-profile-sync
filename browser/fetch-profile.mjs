import { chromium } from 'playwright';

const username = process.argv[2] ?? '';
const base = process.env.UPSTREAM_BASE_URL || 'https://upstream.com';
const timeout = Number(process.env.FETCH_TIMEOUT_MS || 12000);
const print = (data) => process.stdout.write(JSON.stringify(data));

if (!/^[A-Za-z0-9_.-]+$/.test(username)) {
  print({ status: 400 });
  process.exit(0);
}

let browser;
try {
  browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
  const page = await browser.newPage();
  // Keep memory and bandwidth down: only documents, scripts and data are needed.
  await page.route('**/*', (route) =>
    ['image', 'media', 'font', 'stylesheet'].includes(route.request().resourceType())
      ? route.abort()
      : route.continue());

  const wanted = `/api2/v2/users/${username}`.toLowerCase();
  const answer = page.waitForResponse(
    (r) => new URL(r.url()).pathname.toLowerCase() === wanted && r.request().method() === 'GET',
    { timeout });
  answer.catch(() => {});

  await page.goto(`${base}/${username}`, { waitUntil: 'domcontentloaded', timeout });
  const response = await answer;
  const text = await response.text();
  let body = null;
  if (text.length <= 262144) {
    try { body = JSON.parse(text); } catch { body = null; }
  }
  print({ status: response.status(), retryAfter: response.headers()['retry-after'] ?? null, body });
} catch (error) {
  process.stderr.write(String(error.message).split('\n')[0]);
  print({ status: error.name === 'TimeoutError' ? 0 : -1 });
} finally {
  await browser?.close();
}

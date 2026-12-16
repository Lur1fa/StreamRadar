// End-to-end watch check. Run by hand, not in CI. Playwright is not a project dependency; install it once:
//   npm i --no-save playwright && npx playwright install chromium
// Usage: node scripts/smoke/watch.mjs <baseUrl> <email> <password> <login>
import { chromium } from 'playwright';

const [baseUrl, email, password, login] = process.argv.slice(2);
if (!baseUrl || !email || !password || !login) {
    console.error('Usage: node scripts/smoke/watch.mjs <baseUrl> <email> <password> <login>');
    process.exit(2);
}

const origin = new URL(baseUrl);
const requests = [];
const consoleMessages = [];
const failures = [];

const browser = await chromium.launch();
try {
    const page = await browser.newPage();
    page.on('request', (r) => requests.push(r.url()));
    page.on('websocket', (ws) => requests.push(ws.url()));
    page.on('console', (m) => consoleMessages.push(`[${m.type()}] ${m.text()}`));
    page.on('pageerror', (e) => consoleMessages.push(`[pageerror] ${e.message}`));

    await page.goto(new URL('/login', origin).href);
    await page.fill('input[type="email"], input[name="email"]', email);
    await page.fill('input[type="password"]', password);
    await Promise.all([
        page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30000 }),
        page.click('button[type="submit"]'),
    ]);

    await page.goto(new URL(`/channel/${encodeURIComponent(login)}`, origin).href);

    let currentTime = 0;
    try {
        await page.waitForFunction(() => (document.querySelector('video')?.currentTime ?? 0) > 5, null, { timeout: 30000 });
    } catch {
        failures.push('video.currentTime did not exceed 5 within 30 s');
    }
    currentTime = await page.evaluate(() => document.querySelector('video')?.currentTime ?? 0);

    let chatLines = 0;
    const deadline = Date.now() + 30000;
    while (Date.now() < deadline) {
        chatLines = await page.evaluate(() => document.querySelectorAll('[data-chat-line]').length);
        if (chatLines >= 1) break;
        await page.waitForTimeout(500);
    }
    if (chatLines < 1) failures.push('no chat line appeared within 30 s');

    console.log(`video.currentTime: ${currentTime.toFixed(1)}`);
    console.log(`chat lines: ${chatLines}`);
} finally {
    await browser.close();
}

const schemes = ['http:', 'https:', 'ws:', 'wss:'];
const hosts = new Set();
for (const url of requests) {
    let u;
    try {
        u = new URL(url);
    } catch {
        continue;
    }
    if (!schemes.includes(u.protocol)) continue; // blob:, data:
    hosts.add(u.host);
    if (u.host !== origin.host) failures.push(`request to foreign host: ${url}`);
}
for (const m of consoleMessages) {
    if (m.includes('Content-Security-Policy')) failures.push(`CSP message: ${m}`);
}

console.log(`hosts contacted: ${[...hosts].join(', ')}`);
console.log(`requests: ${requests.length}, console messages: ${consoleMessages.length}`);
for (const m of consoleMessages) console.log(`  ${m}`);

if (failures.length) {
    for (const f of failures) console.error(`FAIL: ${f}`);
    process.exit(1);
}
console.log('OK');

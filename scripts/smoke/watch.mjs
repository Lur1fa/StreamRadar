// End-to-end watch check. Run by hand, not in CI. Playwright is not a project dependency; install it once:
//   npm i --no-save playwright && npx playwright install chromium
// Usage: node scripts/smoke/watch.mjs <baseUrl> <email> <password> <login> [--browse] [--extra-host host:port]
//   --browse      also open /browse, one category page and /search?q=minecraft (same host and CSP checks)
//   --extra-host  additionally allow this host:port in the host check (repeatable; default none), e.g.
//                 127.0.0.1:8080 for a Reverb server used by chat in a dev setup
import { chromium } from 'playwright';

const args = process.argv.slice(2);
const browse = args.includes('--browse');
const extraHosts = [];
const positional = [];
for (let i = 0; i < args.length; i++) {
    if (args[i] === '--browse') continue;
    if (args[i] === '--extra-host') extraHosts.push(args[++i]);
    else positional.push(args[i]);
}
const [baseUrl, email, password, login] = positional;
if (!baseUrl || !email || !password || !login) {
    console.error('Usage: node scripts/smoke/watch.mjs <baseUrl> <email> <password> <login> [--browse] [--extra-host host:port]');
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

    if (browse) {
        const visit = async (path, ready, label) => {
            await page.goto(new URL(path, origin).href);
            try {
                await page.waitForSelector(ready, { timeout: 30000 });
            } catch {
                failures.push(`${label}: nothing rendered within 30 s`);
            }
        };
        await visit('/browse', 'a[href^="/category/"]', 'browse');
        const href = await page.getAttribute('a[href^="/category/"]', 'href');
        if (href) {
            await visit(href, 'a[href^="/channel/"]', 'category page');
        }
        await visit('/search?q=minecraft', 'a[href^="/channel/"], a[href^="/category/"]', 'search');
        console.log(`browse pages checked: /browse, ${href}, /search?q=minecraft`);
    }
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
    if (u.host !== origin.host && !extraHosts.includes(u.host)) failures.push(`request to foreign host: ${url}`);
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

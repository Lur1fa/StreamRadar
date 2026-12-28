// End-to-end watch check. Run by hand, not in CI. Playwright is not a project dependency; install it once:
//   npm i --no-save playwright && npx playwright install chromium
// Usage: node scripts/smoke/watch.mjs <baseUrl> <email> <password> <login> [--browse] [--vod] [--mini] [--rewind] [--extra-host host:port]
//   --browse      also open /browse, one category page and /search?q=minecraft (same host and CSP checks)
//   --vod         also open the channel's Videos tab and its first VOD (play 10 s, seek to 50%, chat replay lines),
//                 then the Clips tab and its first clip (play 5 s). The channel needs VODs and clips
//   --mini        also leave the channel page and come back: the same video must play on in the miniplayer.
//                 Turns the account's miniplayer option on for the check and puts it back afterwards
//   --rewind      also rewind the live stream to halfway (the chat follows), step back 10 s and go live again.
//                 The channel needs a recording that is open to everyone
//   --extra-host  additionally allow this host:port in the host check (repeatable; default none), e.g.
//                 127.0.0.1:8080 for a Reverb server used by chat in a dev setup
import { chromium } from 'playwright';

const args = process.argv.slice(2);
const browse = args.includes('--browse');
const vod = args.includes('--vod');
const mini = args.includes('--mini');
const rewind = args.includes('--rewind');
const extraHosts = [];
const positional = [];
for (let i = 0; i < args.length; i++) {
    if (['--browse', '--vod', '--mini', '--rewind'].includes(args[i])) continue;
    if (args[i] === '--extra-host') extraHosts.push(args[++i]);
    else positional.push(args[i]);
}
const [baseUrl, email, password, login] = positional;
if (!baseUrl || !email || !password || !login) {
    console.error('Usage: node scripts/smoke/watch.mjs <baseUrl> <email> <password> <login> [--browse] [--vod] [--mini] [--rewind] [--extra-host host:port]');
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

    if (rewind) {
        const now = () => page.evaluate(() => document.querySelector('video').currentTime);
        // The recording's times are hours long, the live stream's start near 0.
        const plays = async (label, from, to) => {
            await page.waitForFunction(([a, b]) => {
                const v = document.querySelector('video');
                return v.currentTime > a && v.currentTime < b && !v.seeking && v.readyState >= 3;
            }, [from, to], { timeout: 30000 });
            const start = await now();
            await page.waitForTimeout(3000);
            const played = (await now()) - start;
            if (played < 1.5) failures.push(`rewind: ${label} played ${played.toFixed(1)} s of 3 s`);
            console.log(`rewind: ${label} played ${played.toFixed(1)} s from ${start.toFixed(1)}`);
        };
        try {
            const bar = page.locator('[data-seek-bar]');
            await bar.waitFor({ timeout: 15000 });
            const box = await bar.boundingBox();
            const half = (await bar.locator('input').evaluate((el) => Number(el.max))) / 2;
            await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
            await plays('halfway', half - 30, half + 30);
            await page.waitForSelector('[data-replay-scroller] [data-chat-line]', { timeout: 15000 });
            const before = await now();
            await page.keyboard.press('ArrowLeft');
            await plays('10 s back', before - 11, before);
            const after = await bar.boundingBox();
            if (after.x !== box.x || after.width !== box.width) failures.push('rewind: the bar moved');
            await page.click('[data-go-live]');
            await plays('live again', 1, 120);
        } catch (e) {
            failures.push(`rewind: ${e.message.split('\n')[0]}`);
        }
    }

    if (mini) {
        // Sets the option in Settings and gives what it was.
        const setMini = async (on) => {
            await page.goto(new URL('/settings#section-player', origin).href);
            const toggle = page.locator('#player-miniplayer');
            const was = await toggle.isChecked();
            if (was !== on) {
                await toggle.click();
                await page.click('text="Save settings"');
                await page.waitForSelector('text="Settings saved."', { timeout: 10000 });
            }
            return was;
        };
        const before = await setMini(true);
        try {
            await page.goto(new URL(`/channel/${encodeURIComponent(login)}`, origin).href);
            await page.waitForFunction(() => (document.querySelector('video')?.currentTime ?? 0) > 1, null, { timeout: 30000 });
            await page.evaluate(() => {
                const video = document.querySelector('video');
                window.smoke = { video, pauses: 0 };
                video.addEventListener('pause', () => window.smoke.pauses++);
            });
            const look = (place) => page.evaluate((selector) => {
                const video = document.querySelector(`${selector} video`);
                return { same: video !== null && video === window.smoke?.video, time: video?.currentTime ?? 0, pauses: window.smoke?.pauses };
            }, place);

            await page.click('button[aria-label="Menu"]');
            await page.click('nav[aria-label="Main"] a[href="/following"]');
            await page.waitForURL((u) => u.pathname === '/following', { timeout: 30000 });
            const from = await look('[data-miniplayer]');
            await page.waitForTimeout(5000);
            const to = await look('[data-miniplayer]');
            if (!to.same) failures.push('mini: the video did not move to the miniplayer');
            else if (to.time - from.time < 3) failures.push(`mini: played ${(to.time - from.time).toFixed(1)} s of 5 s`);

            await page.click('[data-miniplayer] a', { timeout: 5000 });
            await page.waitForURL((u) => u.pathname.startsWith('/channel/'), { timeout: 30000 });
            await page.waitForTimeout(1000);
            const back = await look('[data-player-slot]');
            if (!back.same) failures.push('mini: the video did not move back to its page');
            if (back.pauses !== 0) failures.push(`mini: paused ${back.pauses} times while moving`);
            console.log(`mini: played ${(to.time - from.time).toFixed(1)} s, back at ${back.time.toFixed(1)}, pauses ${back.pauses}`);
        } catch (e) {
            failures.push(`mini: ${e.message.split('\n')[0]}`);
        } finally {
            if (!before) await setMini(false);
        }
    }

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
    if (vod) {
        const channelPath = `/channel/${encodeURIComponent(login)}`;
        const playFor = async (label, seconds) => {
            // `main`: the miniplayer may hold a video of its own.
            // Clips do not autoplay; start playback the way a click on play would.
            await page.waitForSelector('main video', { timeout: 30000 }).catch(() => {});
            await page.evaluate(() => document.querySelector('main video')?.play().catch(() => {}));
            try {
                await page.waitForFunction(() => (document.querySelector('main video')?.currentTime ?? 0) > 1, null, { timeout: 45000 });
            } catch {
                failures.push(`${label}: video did not start within 45 s`);
                return false;
            }
            const from = await page.evaluate(() => document.querySelector('main video').currentTime);
            await page.waitForTimeout(seconds * 1000);
            const to = await page.evaluate(() => document.querySelector('main video').currentTime);
            if (to - from < seconds * 0.6) failures.push(`${label}: played ${(to - from).toFixed(1)} s of ${seconds} s`);
            console.log(`${label}: played ${(to - from).toFixed(1)} s (currentTime ${to.toFixed(1)})`);
            return true;
        };

        // VOD: Videos tab, first video, play, seek, chat replay
        await page.goto(new URL(`${channelPath}?tab=videos`, origin).href);
        let vodHref = null;
        try {
            await page.waitForSelector('a[href^="/videos/"]', { timeout: 30000 });
            vodHref = await page.getAttribute('a[href^="/videos/"]', 'href');
        } catch {
            failures.push('videos tab: no video tile within 30 s');
        }
        if (vodHref) {
            await Promise.all([page.waitForURL((u) => u.pathname === vodHref, { timeout: 30000 }), page.click(`a[href="${vodHref}"]`)]);
            const started = await playFor('vod', 10);
            // A failed start already failed the run; the seek and replay checks would only add noise.
            if (started) {
                const duration = await page.evaluate(() => document.querySelector('main video').duration);
                if (!Number.isFinite(duration) || duration < 60) {
                    failures.push(`vod: unusable duration ${duration}`);
                } else {
                    const target = duration / 2;
                    await page.evaluate((t) => { document.querySelector('main video').currentTime = t; }, target);
                    try {
                        await page.waitForFunction((t) => {
                            const v = document.querySelector('main video');
                            return Math.abs(v.currentTime - t) < 30 && !v.seeking && v.readyState >= 3;
                        }, target, { timeout: 45000 });
                    } catch {
                        failures.push(`vod: no playback after seeking to ${target.toFixed(0)} s`);
                    }
                    const afterSeek = await page.evaluate(() => document.querySelector('main video').currentTime);
                    await page.waitForTimeout(3000);
                    const later = await page.evaluate(() => document.querySelector('main video').currentTime);
                    if (later <= afterSeek) failures.push('vod: time did not advance after the seek');
                    console.log(`vod seek: target ${target.toFixed(0)} s, after ${afterSeek.toFixed(1)} s, later ${later.toFixed(1)} s`);
                }
                let replayLines = 0;
                const replayDeadline = Date.now() + 30000;
                while (Date.now() < replayDeadline) {
                    replayLines = await page.evaluate(() => document.querySelectorAll('[data-chat-line]').length);
                    if (replayLines >= 1) break;
                    await page.waitForTimeout(500);
                }
                if (replayLines < 1) failures.push('vod: no chat replay line within 30 s');
                console.log(`vod chat replay lines: ${replayLines}`);
            }
        }

        // Clip: Clips tab, first clip, play
        await page.goto(new URL(`${channelPath}?tab=clips`, origin).href);
        let clipHref = null;
        try {
            await page.waitForSelector('a[href^="/clip/"]', { timeout: 30000 });
            clipHref = await page.getAttribute('a[href^="/clip/"]', 'href');
        } catch {
            failures.push('clips tab: no clip tile within 30 s');
        }
        if (clipHref) {
            await Promise.all([page.waitForURL((u) => u.pathname === clipHref, { timeout: 30000 }), page.click(`a[href="${clipHref}"]`)]);
            await playFor('clip', 5);
        }
        console.log(`vod pages checked: ${vodHref}, ${clipHref}`);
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
    // Chromium has written it with hyphens and with spaces.
    if (/content.security.policy/i.test(m)) failures.push(`CSP message: ${m}`);
}

console.log(`hosts contacted: ${[...hosts].join(', ')}`);
console.log(`requests: ${requests.length}, console messages: ${consoleMessages.length}`);
for (const m of consoleMessages) console.log(`  ${m}`);

if (failures.length) {
    for (const f of failures) console.error(`FAIL: ${f}`);
    process.exit(1);
}
console.log('OK');

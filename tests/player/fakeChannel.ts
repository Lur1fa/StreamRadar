import { readFileSync } from 'node:fs';
import type { Page, Route } from '@playwright/test';

const SEGMENT_S = 2;
const LIVE_SEGMENTS = 8;
const media = (name: string) => readFileSync(new URL(`./media/${name}`, import.meta.url));
const init = media('init.mp4');
const segment = media('segment.m4s');
/** From `ffprobe media/init.mp4`. */
const TIMESCALE = 10240;

/** The one recorded segment, moved to its place in the stream. */
function segmentAt(index: number): Buffer {
    const moved = Buffer.from(segment);
    const time = moved.indexOf('tfdt') + 8; // after the name, version and flags
    moved.writeBigUInt64BE(BigInt(index * SEGMENT_S * TIMESCALE), time);
    return moved;
}

/** Answers the player's requests as StreamRadar does for a channel that has been live for a while. */
export class FakeChannel {
    online = true;
    signedIn = true;
    /** What a quality's playlist answers. */
    playlistStatus = 200;
    /** Whether the video files can be decoded. */
    broken = false;
    /** How many times the player asked for the stream's qualities. */
    masterRequests = 0;
    /** The segments the player asked for, by number. */
    requested: number[] = [];
    /** Seconds between the newest picture and the first segment the player asked for. */
    startedBehind = 0;
    readonly startedAt: number;

    constructor(uptimeSeconds = 120) {
        this.startedAt = Date.now() - uptimeSeconds * 1000;
    }

    private get uptime(): number {
        return (Date.now() - this.startedAt) / 1000;
    }

    async serve(page: Page): Promise<void> {
        await page.route('**/watch/live/test/*', (route) => this.live(route));
        await page.route('**/watch/video/1/*', (route) => this.recording(route));
        await page.route('**/video/*', (route) => this.video(route));
    }

    private live(route: Route) {
        switch (route.request().url().split('/').pop()) {
            case 'master.m3u8':
                this.masterRequests++;
                if (!this.signedIn) return this.signInPage(route);
                return this.online ? this.master(route) : route.fulfill({ status: 404 });
            case '720p30.m3u8':
                return this.playlistStatus === 200
                    ? this.playlist(route, Math.max(0, this.segments() - LIVE_SEGMENTS), this.online ? '' : '#EXT-X-ENDLIST')
                    : route.fulfill({ status: this.playlistStatus });
            case 'rewind':
                return route.fulfill({ json: { video_id: '1', uptime: Math.floor(this.uptime) } });
            case 'state':
                if (!this.signedIn) return this.signInPage(route);
                return route.fulfill({ json: { ad_break: null, source: null, switching: false } });
            default:
                return route.fulfill({ status: 404 });
        }
    }

    private signInPage(route: Route) {
        return route.request().headers()['accept'] === 'application/json'
            ? route.fulfill({ status: 401 })
            : route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Sign in</title>' });
    }

    /** The running recording: everything since the start. */
    private recording(route: Route) {
        switch (route.request().url().split('/').pop()) {
            case 'master.m3u8':
                return this.master(route);
            case '720p30.m3u8':
                return this.playlist(route, 0);
            default:
                return route.fulfill({ status: 404 });
        }
    }

    private video(route: Route) {
        const name = route.request().url().split('/').pop()!;
        if (this.broken) return route.fulfill({ contentType: 'video/mp4', body: Buffer.alloc(2000) });
        if (name === 'init.mp4') return route.fulfill({ contentType: 'video/mp4', body: init });
        if (this.requested.length === 0) this.startedBehind = this.uptime - parseInt(name) * SEGMENT_S;
        this.requested.push(parseInt(name));
        return route.fulfill({ contentType: 'video/mp4', body: segmentAt(parseInt(name)) });
    }

    private segments(): number {
        return Math.floor(this.uptime / SEGMENT_S);
    }

    private master(route: Route) {
        return this.m3u8(route, [
            '#EXT-X-STREAM-INF:BANDWIDTH=400000,CODECS="avc1.42D00B",RESOLUTION=160x90,FRAME-RATE=30.000',
            '720p30.m3u8',
        ]);
    }

    private playlist(route: Route, from: number, end = '') {
        const lines = [`#EXT-X-TARGETDURATION:${SEGMENT_S}`, `#EXT-X-MEDIA-SEQUENCE:${from}`, '#EXT-X-MAP:URI="/video/init.mp4"'];
        for (let i = from; i < this.segments(); i++) {
            lines.push(
                `#EXT-X-PROGRAM-DATE-TIME:${new Date(this.startedAt + i * SEGMENT_S * 1000).toISOString()}`,
                `#EXTINF:${SEGMENT_S}.000,`,
                `/video/${i}.m4s`,
            );
        }
        return this.m3u8(route, [...lines, end]);
    }

    private m3u8(route: Route, lines: string[]) {
        return route.fulfill({ contentType: 'application/vnd.apple.mpegurl', body: ['#EXTM3U', '#EXT-X-VERSION:7', ...lines, ''].join('\n') });
    }
}

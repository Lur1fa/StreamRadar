import type { Page, Route } from '@playwright/test';
import { init, m3u8, master, playlist, SEGMENT_S, segmentAt, soundFile } from './fakeVideo';

const LIVE_SEGMENTS = 8;

/** Answers the player's requests as StreamRadar does for a channel that has been live for a while. */
export class FakeChannel {
    online = true;
    signedIn = true;
    /** What the list of qualities answers. */
    masterStatus = 200;
    /** What a quality's playlist answers. */
    playlistStatus = 200;
    /** Whether it also has the sound alone, live and in its recording. */
    sound = false;
    /** Whether the video files can be decoded. */
    broken = false;
    /** How many times the player asked for the stream's qualities. */
    masterRequests = 0;
    /** The segments the player asked for, by number. */
    requested: number[] = [];
    /** Seconds between the newest picture and the first segment the player asked for. */
    startedBehind = 0;
    /** Which ad of the break is running, if Twitch says so. */
    ad: { ad: number; ads: number } | null = null;
    /** The segments that were ads; `to` is not one any more. */
    private ads: { from: number; to: number } | null = null;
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
        await page.route('**/sound/*', soundFile);
    }

    private live(route: Route) {
        switch (new URL(route.request().url()).pathname.split('/').pop()) {
            case 'master.m3u8':
                this.masterRequests++;
                if (!this.signedIn) return this.signInPage(route);
                if (this.masterStatus !== 200) return route.fulfill({ status: this.masterStatus });
                return this.online ? master(route, undefined, undefined, this.sound) : route.fulfill({ status: 404 });
            case '720p30.m3u8':
            case 'audio_only.m3u8':
                return this.playlistStatus === 200
                    ? this.livePlaylist(route)
                    : route.fulfill({ status: this.playlistStatus });
            case 'rewind':
                return route.fulfill({ json: { video_id: '1', uptime: Math.floor(this.uptime) } });
            case 'state':
                if (!this.signedIn) return this.signInPage(route);
                return route.fulfill({ json: { ad_break: this.ads?.to === Infinity ? { remaining: 15, ...this.ad } : null, source: null } });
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
        switch (new URL(route.request().url()).pathname.split('/').pop()) {
            case 'master.m3u8':
                return master(route, undefined, undefined, this.sound);
            case '720p30.m3u8':
            case 'audio_only.m3u8':
                return playlist(route, 0, Array.from({ length: this.segments() }, (_, i) => this.segmentLines(i)).flat());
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

    /** As the relay does: the ads are left out, and the stream goes on after them under the next number. */
    private livePlaylist(route: Route) {
        const { from, to } = this.ads ?? { from: 0, to: 0 };
        const listed = Array.from({ length: this.segments() }, (_, i) => i).filter((i) => i < from || i >= to);
        const first = Math.max(0, listed.length - LIVE_SEGMENTS);
        const lines = listed.slice(first).flatMap((i) => [...(this.ads && i === to && i > 0 ? ['#EXT-X-DISCONTINUITY'] : []), ...this.segmentLines(i)]);
        const passed = this.ads !== null && listed[first] > to ? 1 : 0;
        return playlist(route, first, [`#EXT-X-DISCONTINUITY-SEQUENCE:${passed}`, ...lines], !this.online);
    }

    private segmentLines(i: number): string[] {
        return [
            `#EXT-X-PROGRAM-DATE-TIME:${new Date(this.startedAt + i * SEGMENT_S * 1000).toISOString()}`,
            `#EXTINF:${SEGMENT_S}.000,`,
            `/video/${i}.m4s`,
        ];
    }

    startAds(): void {
        this.ads = { from: this.segments(), to: Infinity };
    }

    endAds(): void {
        this.ads!.to = this.segments();
    }
}

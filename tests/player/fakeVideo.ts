import { readFileSync } from 'node:fs';
import type { Page, Route } from '@playwright/test';

export const SEGMENT_S = 2;
const media = (name: string) => readFileSync(new URL(`./media/${name}`, import.meta.url));
export const init = media('init.mp4');
const segment = media('segment.m4s');
const soundInit = media('sound-init.mp4');
const sound = media('sound.m4s');
/** From `ffprobe media/init.mp4` and `media/sound-init.mp4`. */
const TIMESCALE = 10240;
const SOUND_TIMESCALE = 48000;

/** The one recorded segment, moved to its place in the stream. */
export const segmentAt = (index: number) => moved(segment, index * SEGMENT_S * TIMESCALE);
const soundAt = (index: number) => moved(sound, index * SEGMENT_S * SOUND_TIMESCALE);

function moved(recorded: Buffer, to: number): Buffer {
    const copy = Buffer.from(recorded);
    const time = copy.indexOf('tfdt') + 8; // after the name, version and flags
    copy.writeBigUInt64BE(BigInt(to), time);
    return copy;
}

export function soundFile(route: Route) {
    const name = route.request().url().split('/').pop()!;
    return route.fulfill({ contentType: 'audio/mp4', body: name === 'init.mp4' ? soundInit : soundAt(parseInt(name)) });
}

export function m3u8(route: Route, lines: string[]) {
    return route.fulfill({ contentType: 'application/vnd.apple.mpegurl', body: ['#EXTM3U', '#EXT-X-VERSION:7', ...lines, ''].join('\n') });
}

/** Qualities of the given heights, whose playlist is always 720p30.m3u8, and with `sound` the sound alone. */
export function master(route: Route, bandwidth = 400_000, heights = [90], sound = false) {
    const folder = new URL(route.request().url()).pathname.replace(/[^/]*$/, '');
    return m3u8(route, [
        ...heights.flatMap((height, i) => [
            `#EXT-X-STREAM-INF:BANDWIDTH=${bandwidth - i},CODECS="avc1.42D00B",RESOLUTION=${height * 16 / 9}x${height},FRAME-RATE=30.000`,
            `${folder}720p30.m3u8?${height}`,
        ]),
        ...(sound ? ['#EXT-X-STREAM-INF:BANDWIDTH=160000,CODECS="mp4a.40.2",NAME="audio_only"', `${folder}audio_only.m3u8`] : []),
    ]);
}

export function playlist(route: Route, first: number, lines: string[], ended = false) {
    const files = route.request().url().includes('audio_only') ? '/sound/' : '/video/';
    return m3u8(route, [
        `#EXT-X-TARGETDURATION:${SEGMENT_S}`,
        `#EXT-X-MEDIA-SEQUENCE:${first}`,
        `#EXT-X-MAP:URI="${files}init.mp4"`,
        ...lines.map((line) => line.replace(/^\/video\//, files)),
        ...(ended ? ['#EXT-X-ENDLIST'] : []),
    ]);
}

/** Answers the player's requests as StreamRadar does for a finished past broadcast of two minutes. */
export class FakeRecording {
    static readonly SEGMENTS = 60;
    /** The heights of its qualities. */
    qualities = [90];
    /** Whether it also has the sound alone. */
    sound = false;
    chapters = [{ start: 0, title: 'Warm-up' }, { start: 80, title: 'Final' }];
    /** The parts that Twitch muted. */
    muted: { start: number; end: number }[] = [];
    /** What the player gets instead of the recording. */
    refusal: { status: number; json?: object } | null = null;
    /** Whether the relay refuses the video files, as it does once their addresses have expired. */
    refused = false;

    async serve(page: Page): Promise<void> {
        await page.route('**/watch/video/1/*', (route) => this.recording(route));
        await page.route('**/video/*', (route) => this.video(route));
        await page.route('**/sound/*', soundFile);
    }

    private recording(route: Route) {
        switch (new URL(route.request().url()).pathname.split('/').pop()) {
            case 'master.m3u8':
                // At this bandwidth the player loads only half a minute ahead.
                return this.refusal ? route.fulfill(this.refusal) : master(route, 20_000_000, this.qualities, this.sound);
            case '720p30.m3u8':
            case 'audio_only.m3u8':
                return playlist(route, 0, Array.from({ length: FakeRecording.SEGMENTS }, (_, i) => [`#EXTINF:${SEGMENT_S}.000,`, `/video/${i}.m4s`]).flat(), true);
            case 'extras':
                return route.fulfill({ json: { chapters: this.chapters, muted: this.muted, previews: null } });
            default:
                return route.fulfill({ status: 404 });
        }
    }

    private video(route: Route) {
        const name = route.request().url().split('/').pop()!;
        if (this.refused) return route.fulfill({ status: 403 });
        return route.fulfill({ contentType: 'video/mp4', body: name === 'init.mp4' ? init : segmentAt(parseInt(name)) });
    }
}

/** Answers the player's requests as StreamRadar does for a clip of 30 seconds in two qualities. */
export class FakeClip {
    gone = false;
    /** How many times addresses were given out, and up to which time they no longer work. */
    private given = 0;
    private expired = 0;
    /** The files the player asked for. */
    files: string[] = [];

    expire(): void {
        this.expired = this.given;
    }

    async serve(page: Page): Promise<void> {
        await page.route('**/watch/clip/test', (route) => {
            this.given++;
            return this.gone
                ? route.fulfill({ status: 404 })
                : route.fulfill({ json: { qualities: ['720', '360'].map((quality) => ({ quality, frame_rate: 30, url: `/clip-file/${quality}?given=${this.given}` })) } });
        });
        await page.route('**/clip-file/*', (route) => {
            const url = new URL(route.request().url());
            this.files.push(url.pathname.split('/').pop()!);
            return Number(url.searchParams.get('given')) <= this.expired
                ? route.fulfill({ status: 403 })
                : this.file(route);
        });
    }

    /** With ranges, which a browser needs to jump in a file. */
    private file(route: Route) {
        const whole = Buffer.concat([init, ...Array.from({ length: 15 }, (_, i) => segmentAt(i))]);
        const start = Number(/bytes=(\d+)-/.exec(route.request().headers().range ?? '')?.[1] ?? 0);
        return route.fulfill({
            status: 206,
            contentType: 'video/mp4',
            headers: { 'Accept-Ranges': 'bytes', 'Content-Range': `bytes ${start}-${whole.length - 1}/${whole.length}` },
            body: whole.subarray(start),
        });
    }
}

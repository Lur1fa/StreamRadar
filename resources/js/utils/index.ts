/**
 * Shared, framework-free helpers. Vue-specific helpers (anything that needs
 * refs or lifecycle hooks) live in composables/.
 */

import { atLeastViewers } from './format.ts';
import type { DestinationType, DestinationTypeInfo, StreamFilterSet } from '@/types';

// ── Twitch ──────────────────────────────────────────────────────────────

/** In-app channel page. */
export function channelUrl(login: string): string {
    return `/channel/${encodeURIComponent(login.toLowerCase())}`;
}

function categorySlug(name: string): string {
    return name.toLowerCase().replace(/&/g, 'and').replace(/[^a-z0-9\s-]/g, '').replace(/\s+/g, '-').replace(/-+/g, '-');
}

/** A slug the in-app route accepts ([a-z0-9-]{1,100}); '-' when the name has no ASCII letters, the server then finds it by name. */
function routeSlug(name: string): string {
    return categorySlug(name).slice(0, 100) || '-';
}

/** In-app category page; the name lets the server find categories whose Twitch slug differs. */
export function categoryUrl(name: string, slug?: string): string {
    return `/category/${encodeURIComponent(slug || routeSlug(name))}?name=${encodeURIComponent(name)}`;
}

/** The video types Twitch lists, as filter options. */
export const videoTypes = [
    { value: 'archive', label: 'Past broadcasts' },
    { value: 'highlight', label: 'Highlights' },
    { value: 'upload', label: 'Uploads' },
];

/** The periods Twitch ranks clips over, as filter options. */
export const clipPeriods = [
    { value: 'day', label: 'Last 24 hours' },
    { value: 'week', label: 'Last 7 days' },
    { value: 'month', label: 'Last 30 days' },
    { value: 'all', label: 'All time' },
];

/**
 * Fill a Twitch `{width}` / `{height}` image template; '' when there is none. An already sized URL
 * (`…-52x72.jpg`) is resized too, since the relay and Twitch's CDN serve any size of the same image.
 */
export function sizedImage(template: string | null | undefined, width: number, height: number): string {
    if (!template) return '';
    const size = `${width}x${height}`;
    if (template.includes('{width}')) return template.replace('{width}', String(width)).replace('{height}', String(height));
    return template.replace(/-\d+x\d+(\.[A-Za-z0-9]+)$/, `-${size}$1`);
}

/** "1 viewer", "1,234 viewers": a count with its noun, singular for one. */
export function countLabel(count: number, noun: string, plural = `${noun}s`): string {
    return `${count.toLocaleString()} ${count === 1 ? noun : plural}`;
}

/** Seconds as "H:MM:SS", or "M:SS" under an hour. */
export function formatDuration(totalSeconds: number): string {
    const total = Math.max(0, Math.floor(totalSeconds));
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(total % 60).padStart(2, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

/** "3h 51m left", "24m left". */
export function timeLeft(seconds: number): string {
    const minutes = Math.max(1, Math.round(seconds / 60));
    return minutes >= 60 ? `${Math.floor(minutes / 60)}h ${minutes % 60}m left` : `${minutes}m left`;
}

// ── Dates ───────────────────────────────────────────────────────────────

/**
 * "Just now", "5m ago", "3h ago", then a date formatted with `olderFormat`.
 * Pass `useNow().value` as `now` so the label refreshes on its own.
 */
export function relativeTime(
    iso: string | null | undefined,
    now: number = Date.now(),
    olderFormat: Intl.DateTimeFormatOptions = {},
    empty = 'Never',
): string {
    if (!iso) return empty;
    const date = new Date(iso);
    const minutes = Math.floor((now - date.getTime()) / 60000);
    if (minutes < 1) return 'Just now';
    if (minutes < 60) return `${minutes}m ago`;
    const hours = Math.floor(minutes / 60);
    if (hours < 24) return `${hours}h ago`;
    return date.toLocaleDateString(undefined, olderFormat);
}

/** A timestamp in the viewer's locale (date and time unless `options` narrow it); `empty` when there is none. */
export function formatDate(iso: string | null | undefined, options?: Intl.DateTimeFormatOptions, empty = ''): string {
    return iso ? new Date(iso).toLocaleString(undefined, options) : empty;
}

// ── JSON and browser storage ────────────────────────────────────────────

export function parseJson<T>(raw: string | null | undefined, fallback: T): T {
    if (raw == null || raw === '') return fallback;
    try {
        return JSON.parse(raw) as T;
    } catch {
        return fallback;
    }
}

/**
 * A JSON value from localStorage (sp_pinned, sp_collapsed). Keys that hold a
 * plain string (sp_density, sp_group, sr_tracking_sort, theme) are not JSON:
 * keep reading those with localStorage.getItem().
 */
export function readStored<T>(key: string, fallback: T): T {
    try {
        return parseJson(localStorage.getItem(key), fallback);
    } catch {
        return fallback;
    }
}

export function writeStored(key: string, value: unknown): void {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Storage full or blocked (private mode): the preference is simply not kept.
    }
}

// ── HTTP ────────────────────────────────────────────────────────────────

interface HttpErrorLike {
    response?: { status?: number; data?: { message?: unknown; error?: unknown } };
    message?: unknown;
}

/** The message to show for a failed axios request. */
export function requestErrorMessage(
    error: unknown,
    fallback = 'Request failed.',
    tooManyRequests = 'Too many requests. Wait a minute and try again.',
): string {
    const e = (error ?? {}) as HttpErrorLike;
    if (e.response?.status === 429) return tooManyRequests;
    if (e.response?.data?.error === 'unavailable') return 'Twitch is not answering. Try again in a moment.';
    for (const candidate of [e.response?.data?.message, e.response?.data?.error, e.message]) {
        if (typeof candidate === 'string' && candidate !== '') return candidate;
    }
    return fallback;
}

// ── Lists ───────────────────────────────────────────────────────────────

/** A copy of `list` with `value` added at the end, unless it is already there. */
export function withItem<T>(list: readonly T[], value: T): T[] {
    return list.includes(value) ? [...list] : [...list, value];
}

/** A copy of `list` without `value`. */
export function withoutItem<T>(list: readonly T[], value: T): T[] {
    return list.filter(item => item !== value);
}

/** Every distinct tag of the given categories, sorted. */
export function distinctTags(categories: readonly { tags?: string[] | null }[]): string[] {
    const tags = new Set<string>();
    categories.forEach(c => c.tags?.forEach(t => tags.add(t)));
    return Array.from(tags).sort();
}

// ── Alert destinations ──────────────────────────────────────────────────

/** How alert rules show each destination type, in the order they list them. */
const DESTINATION_COLORS: Record<DestinationType, { on: string; text: string }> = {
    discord: { on: 'bg-indigo-50 dark:bg-indigo-500/10 text-indigo-700 dark:text-indigo-300 border-current', text: 'text-indigo-700 dark:text-indigo-400' },
    email: { on: 'bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-300 border-current', text: 'text-blue-700 dark:text-blue-400' },
    telegram: { on: 'bg-sky-50 dark:bg-sky-500/10 text-sky-700 dark:text-sky-300 border-current', text: 'text-sky-700 dark:text-sky-400' },
    ntfy: { on: 'bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-current', text: 'text-emerald-700 dark:text-emerald-400' },
    webhook: { on: 'bg-orange-50 dark:bg-orange-500/10 text-orange-700 dark:text-orange-300 border-current', text: 'text-orange-700 dark:text-orange-400' },
};

/** The server's destination types with their colours, in display order. */
export function destinationChannels(types: readonly DestinationTypeInfo[]) {
    const order = Object.keys(DESTINATION_COLORS);
    return [...types]
        .sort((a, b) => order.indexOf(a.value) - order.indexOf(b.value))
        .map(type => ({ ...type, ...DESTINATION_COLORS[type.value] }));
}

/** "100+ viewers · 50+ on average · en, de · speedrun", or `empty` when nothing is set. */
export function describeFilters(f: StreamFilterSet | null | undefined, empty: string): string {
    const parts: string[] = [];
    if (f?.min_viewers) parts.push(atLeastViewers(f.min_viewers));
    if (f?.min_avg_viewers) parts.push(`${f.min_avg_viewers.toLocaleString()}+ on average`);
    if (f?.languages?.length) parts.push(f.languages.join(', '));
    if (f?.keywords?.length) parts.push(f.keywords.join(', '));
    return parts.length ? parts.join(' · ') : empty;
}

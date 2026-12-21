/**
 * How chat shows times and names. Tested with Node (chatFormat.test.ts), so this file only
 * uses type imports.
 */

export type TimestampFormat = 'locale' | '12' | '24';
export type LocalizedNames = 'display' | 'both' | 'login';

/** A message's send time (ms since the epoch) as a clock time in the browser's time zone. */
export function formatTimestamp(ts: number, format: TimestampFormat, seconds: boolean, locale?: string): string {
    return new Intl.DateTimeFormat(locale, {
        hour: format === '24' ? '2-digit' : 'numeric',
        minute: '2-digit',
        second: seconds ? '2-digit' : undefined,
        hour12: format === 'locale' ? undefined : format === '12',
    }).format(ts);
}

/**
 * The name to show. Only a display name in another script (not just the login with other
 * capitals) is affected by the mode.
 */
export function chatName(name: string, login: string, mode: LocalizedNames): string {
    return nameParts(name, login, mode, 'localized').map((p) => p.text).join('');
}

/** The name in parts; with both names shown, `paint` says which of them gets the 7TV paint. */
export function nameParts(name: string, login: string, mode: LocalizedNames, paint: 'localized' | 'login'): { text: string; painted: boolean }[] {
    if (login === '' || name.toLowerCase() === login || mode === 'display') return [{ text: name, painted: true }];
    if (mode === 'login') return [{ text: login, painted: true }];
    return [
        { text: name, painted: paint === 'localized' },
        { text: ` (${login})`, painted: paint === 'login' },
    ];
}

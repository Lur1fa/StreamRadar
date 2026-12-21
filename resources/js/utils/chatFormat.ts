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
    if (login === '' || name.toLowerCase() === login) return name;
    if (mode === 'both') return `${name} (${login})`;
    if (mode === 'login') return login;
    return name;
}

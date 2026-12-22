/** The languages Twitch has (Twitch::LANGUAGES on the server; a test compares the two). */
export const LANGUAGES = [
    'ar', 'asl', 'bg', 'ca', 'cs', 'da', 'de', 'el', 'en', 'es', 'fi', 'fr', 'hi', 'hu', 'id', 'it', 'ja', 'ko',
    'ms', 'nl', 'no', 'pl', 'pt', 'ro', 'ru', 'sk', 'sv', 'th', 'tl', 'tr', 'uk', 'vi', 'zh',
];

let names: Intl.DisplayNames | null = null;
try { names = new Intl.DisplayNames(undefined, { type: 'language' }); } catch { names = null; }

/** "German" for "de", in the browser's language. */
export function languageName(code: string): string {
    if (code === 'asl') return 'American Sign Language'; // Twitch's own code.
    try { return names?.of(code) ?? code.toUpperCase(); } catch { return code.toUpperCase(); }
}

export const byLanguageName = (a: string, b: string) => languageName(a).localeCompare(languageName(b));

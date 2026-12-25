/**
 * The locale for dates with words in them: English like the rest of the interface, with the clock and, where
 * English has one for it, the order of the viewer's region.
 */
export function dateLocaleFor(locale: string): string {
    const region = new Intl.Locale(locale).maximize().region;
    const { hourCycle } = new Intl.DateTimeFormat(locale, { hour: 'numeric' }).resolvedOptions();
    return `en${region ? `-${region}` : ''}-u-hc-${hourCycle}`;
}

export const dateLocale = dateLocaleFor(new Intl.DateTimeFormat().resolvedOptions().locale);

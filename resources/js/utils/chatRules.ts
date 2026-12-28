import type { ChatPrefs } from '@/types';

/** Hide and highlight rules for chat. Only type imports: tested with Node. */

export type PhraseRule = { pattern: string; regex: boolean; case: boolean; whole_word: boolean };

export const DROPS = /^\s*!(drops?|claim)\s*$/i;
export const CHAOS = /^\s*[1-8]\s*$/;

type Badge = { set: string; version: string };

function source(rule: PhraseRule): string {
    const body = rule.regex ? rule.pattern : rule.pattern.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return rule.whole_word ? `(?<![\\p{L}\\p{N}_])(?:${body})(?![\\p{L}\\p{N}_])` : body;
}

/** The rule as a RegExp; null when its regex does not compile. */
export function compileRule(rule: PhraseRule): RegExp | null {
    try {
        return new RegExp(source(rule), rule.case ? 'u' : 'iu');
    } catch {
        return null;
    }
}

/** Why the rule's regex does not compile, for Settings; null when it does. */
export function ruleError(rule: PhraseRule): string | null {
    try {
        new RegExp(source(rule), 'u');
        return null;
    } catch (e) {
        return e instanceof Error ? e.message : 'Invalid pattern';
    }
}

/** Returns true for a message that must be hidden. */
export function makeHideFilter(prefs: ChatPrefs): (text: string) => boolean {
    if (!prefs.phrase_hiding) return () => false;
    const patterns = prefs.phrase_rules
        .filter((r) => r.enabled)
        .map(compileRule)
        .filter((r): r is RegExp => r !== null);
    if (prefs.preset_drops) patterns.push(DROPS);
    if (prefs.preset_chaos) patterns.push(CHAOS);
    if (patterns.length === 0) return () => false;
    return (text) => patterns.some((p) => p.test(text));
}

/** The color of the first matching highlight rule: users, then badges, then phrases. */
export function makeHighlighter(prefs: ChatPrefs): (m: { login: string; text: string; badges: Badge[] }) => string | null {
    if (!prefs.highlights) return () => null;
    const users = new Map(prefs.highlight_users.map((u) => [u.login, u.color]));
    const badges = new Map(prefs.highlight_badges.map((b) => [b.badge, b.color]));
    const phrases = prefs.highlight_phrases
        .map((p) => ({ re: compileRule(p), color: p.color }))
        .filter((p): p is { re: RegExp; color: string } => p.re !== null);
    if (users.size + badges.size + phrases.length === 0) return () => null;

    return (m) => {
        const user = users.get(m.login);
        if (user) return user;
        for (const b of m.badges) {
            const color = badges.get(`${b.set}/${b.version}`);
            if (color) return color;
        }
        return phrases.find((p) => p.re.test(m.text))?.color ?? null;
    };
}

/**
 * How a highlighted message looks. The color is a rule's, whose alpha is left out, or the variable
 * of the open card's mark, which is paler so that small text on it can be read in every color.
 */
export function highlightStyle(color: string) {
    const opaque = color.replace(/^(#.{6}).*/, '$1');
    const share = color.startsWith('#') ? 20 : 15;
    return { borderLeft: `3px solid ${opaque}`, backgroundColor: `color-mix(in srgb, ${opaque} ${share}%, transparent)` };
}

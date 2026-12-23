import { atLeastViewers } from './format.ts';
import { phraseText } from './titleMatch.ts';
import type { AlertRule, AlertRuleFields, Category, TitlePhrase } from '@/types';

/** Sentences for the list of alert rules. No imports by alias: tested with Node. */

type When = Pick<AlertRule, 'notify_on_stream_start' | 'notify_on_category_change' | 'category_tags' | 'category_ids'> & { category_id?: number | null; lost_category?: string | null };
type OnlyIf = Pick<AlertRule, 'min_viewers' | 'min_avg_viewers' | 'language' | 'keywords'>;

export function quoteAll(words: readonly (string | TitlePhrase)[]): string {
    return words.map((w) => `“${phraseText(w)}”`).join(', ');
}

/** The ids a rule is limited to; rules from before several categories were possible have a single `category_id`. */
export function ruleCategoryIds(rule: Pick<When, 'category_ids' | 'category_id'>): number[] {
    if (rule.category_ids?.length) return [...rule.category_ids];
    return rule.category_id ? [rule.category_id] : [];
}

/** "goes live or changes category" */
export function describeTrigger(rule: When): string {
    return [rule.notify_on_stream_start && 'goes live', rule.notify_on_category_change && 'changes category'].filter(Boolean).join(' or ');
}

const GONE = 'a category you no longer follow';

/** "Chess, Retro", "speedrun categories" or "any category" */
export function describeWhere(rule: When, categories: readonly Pick<Category, 'id' | 'name'>[]): string {
    if (typeof rule.lost_category === 'string') return rule.lost_category ? `${rule.lost_category} (no longer followed)` : GONE;
    if (rule.category_tags?.length) return `${rule.category_tags.join(', ')} categories`;
    const ids = ruleCategoryIds(rule);
    const names = ids.map((id) => categories.find((c) => c.id === id)?.name).filter(Boolean);
    return names.join(', ') || (ids.length ? GONE : 'any category');
}

/** What the form still needs, by field: "a specific channel" without one would be saved as anyone, no categories as any category. */
export function missingChoices(
    fields: Pick<AlertRuleFields, 'streamer_login' | 'category_ids' | 'category_tags'>,
    channelMode: 'anyone' | 'specific',
    categoryMode: 'any' | 'specific' | 'tagged',
    categoryIds: readonly number[],
): Partial<Record<'streamer_login' | 'category_ids' | 'category_tags', string>> {
    return {
        ...(channelMode === 'specific' && !fields.streamer_login.trim() && { streamer_login: 'Enter a channel, or choose “anyone”.' }),
        ...(categoryMode === 'specific' && !fields.category_ids.some((id) => categoryIds.includes(id)) && { category_ids: 'Choose at least one category, or “any category”.' }),
        ...(categoryMode === 'tagged' && !fields.category_tags.length && { category_tags: 'Choose at least one tag, or “any category”.' }),
    };
}

/** "100+ viewers · en · title has “any%”"; '' when there is no condition. */
export function describeOnlyIf(rule: OnlyIf): string {
    return [
        rule.min_viewers && atLeastViewers(rule.min_viewers),
        rule.min_avg_viewers && `${rule.min_avg_viewers.toLocaleString()}+ on average`,
        rule.language,
        rule.keywords?.length && `title has ${quoteAll(rule.keywords)}`,
    ].filter(Boolean).join(' · ');
}

/** "title has “rerun” · tagged Rerun · channel is @replays"; '' when nothing keeps the rule quiet. */
export function describeExclude(exclude: AlertRule['exclude']): string {
    return [
        exclude?.titles?.length && `title has ${quoteAll(exclude.titles)}`,
        exclude?.tags?.length && `tagged ${exclude.tags.join(', ')}`,
        exclude?.channels?.length && `channel is ${exclude.channels.map((c) => `@${c}`).join(', ')}`,
    ].filter(Boolean).join(' · ');
}

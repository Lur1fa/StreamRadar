import type { AlertExclusions, AlertPreset, AlertPresetPart, AlertRuleFields, TitlePhrase } from '@/types';
import { sameWord, toPhrase } from './titleMatch.ts';

/** Presets in the alert rule form. The server does the same for saved rules (App\Models\AlertPreset). Tested with Node. */

export const PRESET_PARTS: { key: AlertPresetPart; label: string }[] = [
    { key: 'when', label: 'When' },
    { key: 'only_if', label: 'Only if' },
    { key: 'dont_alert', label: 'Don’t alert if' },
    { key: 'send_to', label: 'Send to' },
    { key: 'notification', label: 'Notification' },
];

export const ALL_PARTS = PRESET_PARTS.map((p) => p.key);

export const RERUN_WORDS = ['rerun', 'reruns', 're-run'];

type Field = keyof AlertRuleFields;
type Settings = Partial<AlertRuleFields>;

const FIELDS: Record<Exclude<AlertPresetPart, 'send_to'>, Field[]> = {
    when: ['notify_on_stream_start', 'notify_on_category_change', 'category_ids', 'category_tags'],
    only_if: ['min_viewers', 'min_avg_viewers', 'language', 'keywords'],
    dont_alert: ['exclude'],
    notification: ['notification_template'],
};

/** What the form has where the server stores null. */
const EMPTY: Settings = { category_ids: [], category_tags: [], language: '', keywords: [] };

const copy = <T>(value: T): T => (value === undefined ? value : JSON.parse(JSON.stringify(value)));

function fieldsOf(part: AlertPresetPart, form: object): Field[] {
    if (part !== 'send_to') return FIELDS[part];
    return (Object.keys(form) as Field[]).filter((key) => key.startsWith('notify_') && !FIELDS.when.includes(key));
}

/** The settings of the given parts, as a preset stores them. */
export function partsFrom(form: AlertRuleFields, parts: readonly AlertPresetPart[]): Partial<Record<AlertPresetPart, Settings>> {
    return Object.fromEntries(parts.map((part) => [part, Object.fromEntries(fieldsOf(part, form).map((key) => [key, copy(form[key])]))]));
}

/** The parts that say something other than a blank rule. */
export function filledParts(form: AlertRuleFields, blank: AlertRuleFields): AlertPresetPart[] {
    // A cleared number is '' in the form.
    const text = (fields: AlertRuleFields, part: AlertPresetPart) => JSON.stringify(partsFrom(fields, [part]), (_, value) => (value === '' || value === 0 ? null : value));
    return ALL_PARTS.filter((part) => text(form, part) !== text(blank, part));
}

export function mergeExclusions(first: AlertExclusions, second: Partial<AlertExclusions> | null | undefined): AlertExclusions {
    const add = <T>(mine: T[], more: T[] | undefined, text: (item: T) => string) =>
        (more ?? []).reduce((list, item) => (list.some((i) => sameWord(text(i), text(item))) ? list : [...list, copy(item)]), mine);

    return {
        titles: add(first.titles, second?.titles, (p: TitlePhrase) => p.text),
        tags: add(first.tags, second?.tags, String),
        channels: add(first.channels, second?.channels, String),
    };
}

/** Copy a preset into the form: "don't alert" entries are added, everything else is replaced. */
export function applyPreset(form: AlertRuleFields, preset: Pick<AlertPreset, 'parts'>, categoryIds: readonly number[]): void {
    for (const part of ALL_PARTS) {
        const stored = preset.parts[part];
        if (!stored) continue;
        if (part === 'dont_alert') {
            form.exclude = mergeExclusions(form.exclude, stored.exclude);
            continue;
        }

        const settings = Object.fromEntries(fieldsOf(part, form).filter((key) => key in stored).map((key) => [key, copy(stored[key as keyof typeof stored] ?? EMPTY[key] ?? null)])) as Settings;
        if (stored.keywords) settings.keywords = stored.keywords.map(toPhrase);
        if (settings.category_ids?.length) {
            settings.category_ids = settings.category_ids.filter((id) => categoryIds.includes(id));
            // Its categories are all gone: keep the rule's own rather than widen it to any category.
            if (!settings.category_ids.length) {
                delete settings.category_ids;
                delete settings.category_tags;
            }
        }
        Object.assign(form, settings);
    }
}

import { computed } from 'vue';
import { openSectionOf } from '@/composables/useSettingsSection';
import { scrollBehavior } from '@/utils/motion';

/** `chat.font_size` as "Chat: font size". */
function prefLabel(path: string): string {
    const [kind, key] = path.split('.');
    return key ? `${kind[0].toUpperCase()}${kind.slice(1)}: ${key.replaceAll('_', ' ')}` : path;
}

/** The field for `chat.phrase_rules.0.pattern`, else for its entry, else for its list. In an entry or a list it is the first control. */
function fieldOf(path: string): HTMLElement | null {
    const parts = path.split('.');
    for (let length = parts.length; length > 0; length--) {
        const el = document.querySelector<HTMLElement>(`[data-field="${parts.slice(0, length).join('.')}"]`);
        if (el) return el.matches('div, li') ? el.querySelector<HTMLElement>(':is(input, select, button):not(:disabled)') : el;
    }
    return null;
}

/**
 * Validation errors come back per field. They are shown under the field and
 * summarised in the save bar, so a rejected value is never silently dropped.
 */
export function useSettingsErrors(errors: () => object, labels: Record<string, string>) {
    const errorList = computed(() => Object.entries(errors() as Record<string, string>)
        .map(([key, message]) => ({ key, label: labels[key] ?? prefLabel(key), message })));

    async function scrollToFirstError() {
        const first = errorList.value[0];
        if (!first) return;
        const [kind, key] = first.key.split('.');
        const el = fieldOf(first.key)
            ?? document.getElementById(`${kind}-${key?.replaceAll('_', '-')}`)
            ?? document.getElementById(`section-${kind}`);
        if (!el) return;
        await openSectionOf(el);
        el.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
        el.focus({ preventScroll: true });
    }

    return { errorList, scrollToFirstError };
}

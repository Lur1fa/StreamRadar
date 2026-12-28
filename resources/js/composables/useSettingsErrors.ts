import { computed } from 'vue';
import { openSectionOf } from '@/composables/useSettingsSection';
import { scrollBehavior } from '@/utils/motion';

/** `chat.font_size` as "Chat: font size". */
function prefLabel(path: string): string {
    const [kind, key] = path.split('.');
    return key ? `${kind[0].toUpperCase()}${kind.slice(1)}: ${key.replaceAll('_', ' ')}` : path;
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
        const el = document.querySelector<HTMLElement>(`[data-field="${first.key}"]`)
            ?? document.getElementById(`${kind}-${key?.replaceAll('_', '-')}`)
            ?? document.getElementById(`section-${kind}`);
        if (!el) return;
        await openSectionOf(el);
        el.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
        el.focus({ preventScroll: true });
    }

    return { errorList, scrollToFirstError };
}

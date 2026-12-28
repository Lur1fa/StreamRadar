import { nextTick, ref } from 'vue';
import { addressChanged } from '@/composables/useLeaveGuard';

/** The section of Settings or Admin settings that shows. The others are only hidden, so they keep what was typed. */
export const currentSection = ref('');

/** Show a section, and put it into the address for a reload. */
export function openSection(id: string) {
    currentSection.value = id;
    keepInAddress();
    window.scrollTo({ top: 0 });
}

/** The state belongs to Inertia, which needs it for Back. */
export function keepInAddress() {
    history.replaceState(history.state, '', `#section-${currentSection.value}`);
    addressChanged();
}

/** Show what `el` is in, so that it can be scrolled to and focused. */
export async function openSectionOf(el: Element) {
    el.closest('details')?.setAttribute('open', '');
    const id = el.closest('[id^="section-"]')?.id.slice('section-'.length);
    if (id && id !== currentSection.value) openSection(id);
    await nextTick();
}

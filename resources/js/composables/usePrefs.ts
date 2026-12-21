import { computed, readonly, ref, watch, type Ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { notify } from '@/composables/useNotice';
import { xsrfToken } from '@/csrf';
import type { ChatPrefs, PlayerPrefs, Prefs } from '@/types';

type Kind = keyof Prefs;

const SAVE_DELAY_MS = 400;
const LABELS: Record<Kind, string> = { chat: 'Chat', player: 'Player' };

// One copy for every component, so a change in Settings is seen by a chat open in the same tab.
const state = ref<Prefs | null>(null);
const errors = ref<Record<string, string>>({});
const pending: Partial<Record<Kind, Record<string, unknown>>> = {};
let timer: ReturnType<typeof setTimeout> | undefined;
let saving = 0;
let watching = false;

// Page props are reactive proxies, which structuredClone refuses; the values are plain JSON.
const copy = (prefs: Prefs): Prefs => JSON.parse(JSON.stringify(prefs));

function saveFailed() {
    const message = 'Could not save. Check your connection and try again.';
    errors.value = { _: message };
    notify('error', message);
}

async function flush() {
    timer = undefined;
    const body = { ...pending };
    for (const kind of Object.keys(pending) as Kind[]) delete pending[kind];
    if (Object.keys(body).length === 0) return;

    saving++;
    try {
        const res = await fetch('/preferences', {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            credentials: 'same-origin',
            // Saving must survive leaving the page right after a change.
            keepalive: true,
            body: JSON.stringify(body),
        });
        const data = await res.json().catch(() => null);
        if (res.ok && data) {
            errors.value = {};
            // A newer change made while this one was in flight stays on screen; the next save sends it.
            if (!timer) state.value = data as Prefs;
            notify('success', `${Object.keys(body).map((kind) => LABELS[kind as Kind]).join(' and ')} settings saved.`);
        } else if (res.status === 422 && data?.errors) {
            errors.value = Object.fromEntries(Object.entries(data.errors as Record<string, string[]>).map(([k, v]) => [k, v[0]]));
            notify('error', `Not saved: ${Object.values(errors.value)[0]}`);
        } else {
            saveFailed();
        }
    } catch {
        saveFailed();
    } finally {
        saving--;
    }
}

/**
 * The account's chat and player options. `save` shows a change at once and stores it shortly
 * after; field errors from the server appear in `errors`, keyed like `chat.font_size`.
 */
export function usePrefs(): {
    chat: Readonly<Ref<ChatPrefs | null>>;
    player: Readonly<Ref<PlayerPrefs | null>>;
    errors: Readonly<Ref<Record<string, string>>>;
    save(kind: 'chat', patch: Partial<ChatPrefs>): void;
    save(kind: 'player', patch: Partial<PlayerPrefs>): void;
} {
    const page = usePage();
    if (state.value === null && page.props.prefs) state.value = copy(page.props.prefs);
    if (!watching) {
        watching = true;
        // A page load brings the stored values; take them unless a change is still on its way.
        watch(
            () => page.props.prefs,
            (prefs) => {
                if (prefs && !timer && saving === 0) state.value = copy(prefs);
            },
        );
    }

    const chat = computed(() => state.value?.chat ?? null);
    const player = computed(() => state.value?.player ?? null);

    function save(kind: Kind, patch: Record<string, unknown>) {
        if (!state.value) return;
        state.value = { ...state.value, [kind]: { ...state.value[kind], ...patch } };
        pending[kind] = { ...pending[kind], ...patch };
        for (const key of Object.keys(patch)) delete errors.value[`${kind}.${key}`];
        if (timer) clearTimeout(timer);
        timer = setTimeout(flush, SAVE_DELAY_MS);
    }

    return { chat, player, errors: readonly(errors), save } as ReturnType<typeof usePrefs>;
}

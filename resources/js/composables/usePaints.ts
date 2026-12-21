import { shallowRef } from 'vue';
import type { Paint } from '@/types';

const BATCH = 50;
const DELAY_MS = 100;

// One copy for every chat in the tab: paints are the same everywhere.
const paints = shallowRef<Map<string, Paint>>(new Map());
const asked = new Set<string>();
let queue: string[] = [];
let timer: ReturnType<typeof setTimeout> | undefined;

async function flush() {
    timer = undefined;
    const ids = queue.slice(0, BATCH);
    queue = queue.slice(BATCH);
    if (queue.length > 0) timer = setTimeout(flush, DELAY_MS);
    try {
        const res = await fetch(`/chat/paints?ids=${ids.join(',')}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (!res.ok) throw new Error(`paints ${res.status}`);
        paints.value = new Map([...paints.value, ...Object.entries((await res.json()) as Record<string, Paint>)]);
    } catch {
        // Asked again with the next message that uses them.
        ids.forEach((id) => asked.delete(id));
    }
}

/** The definition of a 7TV paint; asks the server for it (in batches) the first time it is needed. */
export function paintById(id: string | null | undefined): Paint | null {
    if (!id) return null;
    const known = paints.value.get(id);
    if (known) return known;
    if (!asked.has(id)) {
        asked.add(id);
        queue.push(id);
        timer ??= setTimeout(flush, DELAY_MS);
    }
    return null;
}

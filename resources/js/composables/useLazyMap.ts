import { shallowRef } from 'vue';

const BATCH = 50;
const DELAY_MS = 100;

/** Definitions by id, asked from the server in batches the first time each is needed. */
export function lazyMap<T, R = T>(url: (ids: string) => string, convert: (value: R) => T = (v) => v as unknown as T): (id: string | null | undefined) => T | null {
    const values = shallowRef<Map<string, T>>(new Map());
    const asked = new Set<string>();
    let queue: string[] = [];
    let timer: ReturnType<typeof setTimeout> | undefined;

    async function flush() {
        timer = undefined;
        const ids = queue.slice(0, BATCH);
        queue = queue.slice(BATCH);
        if (queue.length > 0) timer = setTimeout(flush, DELAY_MS);
        try {
            const res = await fetch(url(ids.join(',')), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!res.ok) throw new Error(`${res.status}`);
            const found = Object.entries((await res.json()) as Record<string, R>).map(([id, v]) => [id, convert(v)] as const);
            values.value = new Map([...values.value, ...found]);
        } catch {
            // Asked again with the next message that uses them.
            ids.forEach((id) => asked.delete(id));
        }
    }

    return (id) => {
        if (!id) return null;
        const known = values.value.get(id);
        if (known) return known;
        if (!asked.has(id)) {
            asked.add(id);
            queue.push(id);
            timer ??= setTimeout(flush, DELAY_MS);
        }
        return null;
    };
}

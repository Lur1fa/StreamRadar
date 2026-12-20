import { computed, ref, watch, type Ref } from 'vue';
import type { Paged } from '@/types';
import { SignedOutError } from '@/utils/getJson';

/**
 * A list that grows page by page. `initial` is the server-rendered first page
 * (a new value starts the list over); `fetchMore` loads the page after a cursor.
 * Items already shown (same id) are not added again, as live listings shift
 * between requests.
 */
function unique<T extends { id: string | number }>(list: T[], seen = new Set<string | number>()): T[] {
    return list.filter((item) => !seen.has(item.id) && !!seen.add(item.id));
}

export function usePagedList<T extends { id: string | number }>(
    initial: () => Paged<T>,
    fetchMore: (cursor: string) => Promise<Paged<T>>,
) {
    const items = ref<T[]>(unique(initial().items)) as Ref<T[]>;
    const cursor = ref<string | null>(initial().cursor);
    const loading = ref(false);
    const failed = ref(false);
    // Bumped on every reset so a response that arrives after one is ignored.
    let generation = 0;

    watch(initial, (page) => {
        generation++;
        items.value = unique(page.items);
        cursor.value = page.cursor;
        loading.value = false;
        failed.value = false;
    });

    async function loadMore() {
        if (loading.value || !cursor.value) return;
        const started = generation;
        loading.value = true;
        failed.value = false;
        try {
            const page = await fetchMore(cursor.value);
            if (started !== generation) return;
            items.value.push(...unique(page.items, new Set(items.value.map((item) => item.id))));
            cursor.value = page.cursor;
        } catch (e) {
            // Signed out: the page is reloading to the sign-in page, so keep the list as it is.
            if (e instanceof SignedOutError) return;
            if (started === generation) failed.value = true;
        }
        if (started === generation) loading.value = false;
    }

    return { items, cursor, loading, failed, done: computed(() => !cursor.value), loadMore };
}

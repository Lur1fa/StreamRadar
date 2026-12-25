<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';

/** The button below a list. It stands right after the element whose children are the entries. */
const props = defineProps<{
    loading: boolean;
    failed: boolean;
    done: boolean;
}>();

const emit = defineEmits<{ more: [] }>();

const root = ref<HTMLElement | null>(null);
let list: Element | null = null;
let shown = 0;

function more() {
    if (props.loading) return;
    list = root.value?.previousElementSibling ?? null;
    shown = list?.children.length ?? 0;
    emit('more');
}

/** With the last page the button goes away: the keyboard goes on at the first new entry, not at the top of the page. */
watch(() => props.done, async (done) => {
    if (!done || !list || !root.value?.contains(document.activeElement)) return;
    await nextTick();
    (list.children[shown] ?? list.lastElementChild)?.querySelector<HTMLElement>('a[href], button')?.focus();
});
</script>

<template>
    <div v-if="!done" ref="root" class="flex flex-col items-center gap-3 py-4">
        <p v-if="failed" role="alert" class="text-sm text-red-600 dark:text-red-400">Could not load more. Try again.</p>
        <!-- Not `disabled`, which would drop the keyboard focus. -->
        <button
            type="button"
            :aria-disabled="loading"
            class="px-4 py-2 text-sm font-medium rounded-lg text-gray-700 bg-gray-100 hover:bg-gray-200 dark:text-zinc-200 dark:bg-zinc-800 dark:hover:bg-zinc-700 aria-disabled:opacity-50 aria-disabled:cursor-not-allowed transition-colors"
            @click="more"
        >
            {{ loading ? 'Loading…' : 'Load more' }}
        </button>
    </div>
</template>

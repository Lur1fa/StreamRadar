<script setup lang="ts">
import { ref, watch } from 'vue';
import { Search, Loader2, Plus, Check } from 'lucide-vue-next';
import { followCategory } from '@/composables/useFollow';
import { useDebouncedFn } from '@/composables/useDebouncedFn';
import { requestErrorMessage, sizedImage } from '@/utils';
import { getJson } from '@/utils/getJson';
import FormDialog from '@/components/FormDialog.vue';
import SmartImage from '@/components/SmartImage.vue';

interface SearchResult {
    id: string;
    name: string;
    box_art_url: string | null;
    is_tracked: boolean;
}

const props = defineProps<{ show: boolean }>();
const emit = defineEmits<{ close: [] }>();

const searchQuery = ref('');
const searchResults = ref<SearchResult[]>([]);
const searching = ref(false);
const searchError = ref('');
const highlightedIndex = ref(-1);
const following = ref<string | null>(null);

const runSearch = useDebouncedFn(async () => {
    searching.value = true;
    try {
        searchResults.value = await getJson<SearchResult[]>(`/tracking/search?query=${encodeURIComponent(searchQuery.value)}`);
    } catch (e) {
        searchError.value = requestErrorMessage(e, 'Search failed');
    } finally {
        searching.value = false;
    }
}, 400);

function onSearch() {
    runSearch.cancel();
    searchError.value = '';
    highlightedIndex.value = -1;
    if (searchQuery.value.length < 2) { searchResults.value = []; return; }
    runSearch();
}

function onKeydown(e: KeyboardEvent) {
    if (searchResults.value.length === 0) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); highlightedIndex.value = Math.min(highlightedIndex.value + 1, searchResults.value.length - 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); highlightedIndex.value = Math.max(highlightedIndex.value - 1, 0); }
    else if (e.key === 'Enter') {
        e.preventDefault();
        const result = searchResults.value[highlightedIndex.value >= 0 ? highlightedIndex.value : 0];
        if (result && !result.is_tracked) follow(result);
    }
}

function follow(cat: SearchResult) {
    following.value = cat.id;
    followCategory(cat, {
        onSuccess: () => { searchResults.value = searchResults.value.map(r => r.id === cat.id ? { ...r, is_tracked: true } : r); },
        onError: (errors) => { searchError.value = Object.values(errors)[0] ?? 'Could not follow this category'; },
        onFinish: () => { following.value = null; },
    });
}

watch(() => props.show, (shown) => {
    if (!shown) return;
    searchQuery.value = '';
    searchResults.value = [];
    searchError.value = '';
    highlightedIndex.value = -1;
}, { immediate: true });
</script>

<template>
    <FormDialog :show="show" title="Follow a category" top @close="emit('close')">
        <div class="relative">
            <Search class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
            <input v-model="searchQuery" aria-label="Search Twitch categories" autocomplete="off" type="text" placeholder="Search Twitch categories…"
                class="w-full pl-9 pr-10 py-2.5 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white placeholder-gray-500 dark:placeholder-zinc-400 focus:ring-2 focus:ring-purple-500 outline-none"
                @input="onSearch" @keydown="onKeydown" />
            <Loader2 v-if="searching" class="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 text-purple-500 animate-spin" />
        </div>
        <div v-if="searchError" role="alert" class="text-sm text-red-600 dark:text-red-400">{{ searchError }}</div>
        <div v-if="searchResults.length > 0" class="space-y-1 max-h-96 overflow-y-auto">
            <div v-for="(result, idx) in searchResults" :key="result.id"
                :class="['flex items-center gap-3 p-2.5 rounded-lg transition-colors', idx === highlightedIndex ? 'bg-purple-50 dark:bg-purple-500/10' : 'hover:bg-gray-50 dark:hover:bg-zinc-800/60']"
                @mouseenter="highlightedIndex = idx">
                <SmartImage :src="sizedImage(result.box_art_url, 40, 54)" kind="category" alt="" class="w-8 h-10 rounded object-cover shrink-0" />
                <span class="flex-1 text-sm font-medium text-gray-900 dark:text-white truncate">{{ result.name }}</span>
                <button v-if="!result.is_tracked" type="button" :disabled="following === result.id"
                    class="shrink-0 px-3 py-1 text-xs font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition-colors flex items-center gap-1 disabled:opacity-50"
                    @click="follow(result)">
                    <Loader2 v-if="following === result.id" class="w-3 h-3 animate-spin" />
                    <Plus v-else class="w-3 h-3" /> Follow
                </button>
                <span v-else class="shrink-0 px-3 py-1 text-xs font-medium text-green-700 dark:text-green-400 flex items-center gap-1"><Check class="w-3 h-3" /> Following</span>
            </div>
        </div>
        <div v-else-if="searchQuery.length >= 2 && !searching && !searchError" class="text-center text-sm text-gray-500 dark:text-zinc-400">No categories found.</div>
        <p v-if="searchResults.length > 0" class="text-[11px] text-gray-500 dark:text-zinc-400">
            <kbd class="px-1 py-0.5 rounded bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 text-[10px]">↑↓</kbd> navigate, <kbd class="px-1 py-0.5 rounded bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 text-[10px]">Enter</kbd> follow
        </p>
    </FormDialog>
</template>

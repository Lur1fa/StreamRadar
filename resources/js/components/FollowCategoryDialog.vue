<script setup lang="ts">
import { ref, watch } from 'vue';
import { Search, Loader2, Plus, Check } from '@/icons';
import FieldError from '@/components/FieldError.vue';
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
            <Search class="absolute left-3 top-1/2 -translate-y-1/2 h-5 w-5 text-on-surface-variant" />
            <input v-model="searchQuery" aria-label="Search Twitch categories" autocomplete="off" type="text" placeholder="Search Twitch categories…"
                class="field w-full pr-10 pl-10"
                @input="onSearch" @keydown="onKeydown" />
            <Loader2 v-if="searching" class="absolute right-3 top-1/2 -translate-y-1/2 h-5 w-5 animate-spin text-primary" />
        </div>
        <FieldError large :message="searchError" />
        <div v-if="searchResults.length > 0" class="space-y-1 max-h-96 overflow-y-auto">
            <div v-for="(result, idx) in searchResults" :key="result.id"
                :class="['flex items-center gap-3 rounded-2xl p-2.5 transition-colors', idx === highlightedIndex && 'bg-surface-container-highest']"
                @mouseenter="highlightedIndex = idx">
                <SmartImage :src="sizedImage(result.box_art_url, 40, 54)" kind="category" alt="" class="h-12 w-9 shrink-0 rounded-lg object-cover" />
                <span class="flex-1 truncate text-sm font-semibold">{{ result.name }}</span>
                <button v-if="!result.is_tracked" type="button" :disabled="following === result.id"
                    class="btn btn-filled"
                    @click="follow(result)">
                    <Loader2 v-if="following === result.id" class="h-5 w-5 animate-spin" />
                    <Plus v-else class="h-5 w-5" /> Follow
                </button>
                <span v-else class="flex shrink-0 items-center gap-1 px-3 py-1 text-sm font-medium text-ok"><Check class="h-4 w-4" /> Following</span>
            </div>
        </div>
        <div v-else-if="searchQuery.length >= 2 && !searching && !searchError" class="text-center text-sm text-on-surface-variant">No categories found.</div>
        <p v-if="searchResults.length > 0" class="text-xs text-on-surface-variant">
            <kbd class="rounded bg-surface-container-highest px-1 py-0.5">↑↓</kbd> navigate, <kbd class="rounded bg-surface-container-highest px-1 py-0.5">Enter</kbd> follow
        </p>
    </FormDialog>
</template>

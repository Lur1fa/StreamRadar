<script setup lang="ts">
import { computed, ref, watch, onMounted } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ShieldBan, Type, Tag, Trash2, Plus } from 'lucide-vue-next';
import WordSwitches from '@/components/alerts/WordSwitches.vue';
import TabRow from '@/components/TabRow.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatDate, channelUrl } from '@/utils';
import { phraseText } from '@/utils/titleMatch';
import type { BlacklistRule, TitlePhrase } from '@/types';
import FieldError from '@/components/FieldError.vue';
import SmartImage from '@/components/SmartImage.vue';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    channels: BlacklistRule[];
    keywords: BlacklistRule[];
    tags: BlacklistRule[];
    tab: string;
}>();

const inputValue = ref('');
const error = ref('');
const inputEl = ref<HTMLInputElement | null>(null);

// Not on touch screens: focus would open the keyboard over the list.
function focusInput() {
    if (window.matchMedia('(pointer: fine)').matches) inputEl.value?.focus();
}
watch(() => props.tab, () => {
    inputValue.value = '';
    error.value = '';
    setTimeout(focusInput, 50);
});
onMounted(() => setTimeout(focusInput, 100));

const tabConfig = [
    { key: 'channels', label: 'Channels', placeholder: 'Channel name or twitch.tv link', type: 'channel' },
    { key: 'keywords', label: 'Keywords', placeholder: 'Keyword to block…', type: 'keyword' },
    { key: 'tags', label: 'Tags', placeholder: 'Tag to block…', type: 'tag' },
];

function currentType(): string {
    return tabConfig.find(t => t.key === props.tab)?.type || 'channel';
}

function currentPlaceholder(): string {
    return tabConfig.find(t => t.key === props.tab)?.placeholder || '';
}

const tabs = computed(() => tabConfig.map(({ key, label }) => ({ label, href: `/blacklist?tab=${key}`, active: props.tab === key, count: itemsFor(key).length })));

function itemsFor(key: string): BlacklistRule[] {
    if (key === 'channels') return props.channels;
    if (key === 'keywords') return props.keywords;
    return props.tags;
}

function addRule() {
    const value = inputValue.value.trim();
    if (!value) return;
    const type = currentType();
    const regex = type === 'keyword' ? /^\/(.+)\/$/.exec(value)?.[1] : undefined;
    router.post('/blacklist', regex ? { type, value: regex, regex: true } : { type, value }, {
        preserveScroll: true,
        onStart: () => { error.value = ''; },
        onSuccess: () => { inputValue.value = ''; },
        onError: (errors) => { error.value = errors.value ?? ''; },
    });
}

const phraseOf = ({ value, whole_word, case: matchCase, regex }: BlacklistRule): TitlePhrase => ({ text: value, whole_word, case: matchCase, regex });
const nameOf = (rule: BlacklistRule) => phraseText(phraseOf(rule));

function toggleOption(rule: BlacklistRule, option: 'whole_word' | 'case') {
    const { text: value, ...options } = phraseOf(rule);
    router.post('/blacklist', { type: rule.type, value, ...options, [option]: !rule[option] }, { preserveScroll: true });
}

function removeRule(rule: BlacklistRule) {
    router.delete(`/blacklist/${rule.id}`, { preserveScroll: true });
}
</script>

<template>
    <Head title="Blocked" />

    <h1 class="text-lg font-semibold text-gray-900 dark:text-white mb-3">Blocked</h1>

    <TabRow label="Blocked" :tabs="tabs" same-page class="mb-6" />

    <!-- Single form, changes placeholder per tab -->
    <form @submit.prevent="addRule" class="mb-6" autocomplete="off" data-bwignore>
        <div class="flex gap-2">
            <input
                ref="inputEl"
                v-model="inputValue"
                type="text"
                name="blacklist-entry"
                autocomplete="off"
                data-1p-ignore
                data-lpignore="true"
                data-bwignore
                data-form-type="other"
                :placeholder="currentPlaceholder()"
                :aria-label="currentPlaceholder().replace('…', '')"
                :aria-invalid="!!error"
                aria-describedby="blocked-entry-error"
                class="flex-1 min-w-0 px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-900 dark:text-white placeholder-gray-500 dark:placeholder-zinc-400 outline-none focus:ring-2 focus:ring-purple-500"
            />
            <button type="submit" :disabled="!inputValue.trim()"
                class="px-4 py-2 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors flex items-center gap-1.5">
                <Plus class="w-4 h-4" /> Block
            </button>
        </div>
        <FieldError id="blocked-entry-error" :message="error" />
        <p v-if="tab === 'keywords'" class="mt-2 text-xs text-gray-500 dark:text-zinc-400">Capitals are ignored, and longer words count too. In the list, <b class="font-semibold">ab</b> finds whole words only and <b class="font-semibold">Aa</b> makes capitals count. For a regular expression, write it between slashes: /^re-?run/.</p>
    </form>

    <EmptyState v-if="itemsFor(tab).length === 0" :icon="ShieldBan" :title="`No ${tab} blocked`">
        {{ tab === 'channels' ? 'Blocked channels won\'t appear in stream results.' :
           tab === 'keywords' ? 'Streams with blocked keywords in title will be hidden.' :
           'Streams with blocked tags will be hidden.' }}
    </EmptyState>

    <!-- Items list -->
    <TransitionGroup v-else name="list" tag="div" class="bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none overflow-hidden divide-y divide-gray-100/60 dark:divide-zinc-800/60">
        <div v-for="item in itemsFor(tab)" :key="`${item.type}:${item.value}`"
            class="flex items-center gap-3 px-4 py-3 hover:bg-gray-50 dark:hover:bg-zinc-800/60 transition-colors">
            <SmartImage v-if="item.type === 'channel'" :src="item.profile_image_url" kind="avatar" alt="" :label="item.value" class="w-8 h-8 rounded-full shrink-0" />
            <div v-else class="w-8 h-8 rounded-lg bg-gray-100 dark:bg-zinc-800 flex items-center justify-center shrink-0">
                <Type v-if="item.type === 'keyword'" class="w-4 h-4 text-gray-400" />
                <Tag v-else class="w-4 h-4 text-gray-400" />
            </div>

            <div class="flex-1 min-w-0">
                <Link v-if="item.type === 'channel'" :href="channelUrl(item.value)" class="text-sm font-medium text-gray-900 dark:text-white hover:text-purple-600 dark:hover:text-purple-400 transition-colors">{{ item.value }}</Link>
                <p v-else :class="['text-sm font-medium text-gray-900 dark:text-white break-words', item.regex && 'font-mono']">{{ nameOf(item) }}</p>
            </div>
            <div v-if="item.type === 'keyword'" class="flex shrink-0 gap-0.5 rounded-lg bg-gray-100 dark:bg-zinc-800 p-0.5 text-gray-700 dark:text-zinc-300">
                <WordSwitches :phrase="phraseOf(item)" @toggle="toggleOption(item, $event)" />
            </div>
            <span class="text-xs text-gray-500 dark:text-zinc-400 shrink-0 hidden sm:block">{{ formatDate(item.created_at, { year: 'numeric', month: 'short', day: 'numeric' }) }}</span>
            <button type="button" :aria-label="`Unblock ${nameOf(item)}`" @click="removeRule(item)" class="shrink-0 p-1.5 text-gray-500 dark:text-zinc-400 hover:text-red-500 dark:hover:text-red-400 rounded-lg hover:bg-gray-100 dark:hover:bg-zinc-800 transition-colors">
                <Trash2 class="w-4 h-4" />
            </button>
        </div>
    </TransitionGroup>
</template>

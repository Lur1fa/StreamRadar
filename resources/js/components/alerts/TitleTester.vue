<script setup lang="ts">
import { computed, ref } from 'vue';
import { BellOff, BellRing } from 'lucide-vue-next';
import { field } from '@/components/alerts/styles';
import { quoteAll } from '@/utils/alertRules';
import { phraseText, titleContains } from '@/utils/titleMatch';
import type { TitlePhrase } from '@/types';

/** Shows whether a title would get past a rule's title words. */
const props = defineProps<{ id: string; keywords: TitlePhrase[]; excluded: TitlePhrase[] }>();

const title = ref('');
const verdict = computed(() => {
    if (!title.value.trim()) return null;
    const stop = props.excluded.find((p) => titleContains(title.value, p));
    if (stop) return { ok: false, text: `No alert: the title contains “${phraseText(stop)}”.` };
    if (props.keywords.length && !props.keywords.some((p) => titleContains(title.value, p))) {
        return { ok: false, text: `No alert: the title has none of ${quoteAll(props.keywords)}.` };
    }
    return { ok: true, text: 'This title would alert.' };
});
</script>

<template>
    <div class="space-y-2">
        <input :id="id" v-model="title" type="text" autocomplete="off" placeholder="[RERUN] Finals, day 2" :class="[field, 'w-full']" @keydown.enter.prevent />
        <p role="status" :class="['flex items-center gap-1.5 text-sm font-medium', !verdict && 'sr-only', verdict?.ok ? 'text-green-700 dark:text-green-400' : 'text-red-700 dark:text-red-400']">
            <template v-if="verdict"><component :is="verdict.ok ? BellRing : BellOff" aria-hidden="true" class="h-4 w-4 shrink-0" />{{ verdict.text }}</template>
        </p>
        <p class="text-xs text-gray-500 dark:text-zinc-400">
            Capitals and fancy letters are ignored: “rerun” also finds RERUN and 𝗥𝗘𝗥𝗨𝗡. On each word, <b class="font-semibold">Aa</b> makes capitals count and <b class="font-semibold">ab</b> skips longer words like “prerunning”. For a regular expression, write it between slashes: /^re-?run/.
        </p>
    </div>
</template>

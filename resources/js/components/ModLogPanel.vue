<script setup lang="ts">
import { usePrefs } from '@/composables/usePrefs';
import { formatTimestamp } from '@/utils/chatFormat';
import { describe, type ModEntry } from '@/utils/userHistory';

/** What moderators did while this chat was open, newest first. Twitch does not say which moderator acted. */
defineProps<{ entries: ModEntry[] }>();

const { chat } = usePrefs();
const time = (ts: number) => (ts ? formatTimestamp(ts, chat.value?.timestamp_format ?? 'locale', false) : '');
</script>

<template>
    <!-- Up and Down scroll it, and don't change the player's volume meanwhile. -->
    <section data-mod-log aria-label="Mod log" tabindex="0" class="absolute inset-0 z-10 overflow-y-auto bg-surface-container-low px-3 roomy:px-4 py-2 text-sm text-on-surface focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-secondary" @keydown.up.stop @keydown.down.stop>
        <h3 class="text-xs font-semibold text-on-surface-variant">Mod log of this session</h3>
        <p v-if="!entries.length" class="mt-2 text-on-surface-variant">Nothing yet. Timeouts, bans, deletions and moderator messages show up here.</p>
        <ul v-else class="mt-2 space-y-1.5">
            <li v-for="(e, i) in entries" :key="entries.length - i" class="break-words"><span class="mr-1.5 text-xs tabular-nums text-on-surface-variant">{{ time(e.ts) }}</span>{{ describe(e) }}</li>
        </ul>
    </section>
</template>

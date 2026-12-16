<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Clock, ExternalLink, UserMinus, UserPlus, Users } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import VideoPlayer from '@/components/VideoPlayer.vue';
import ChatPanel from '@/components/ChatPanel.vue';
import { useNow } from '@/composables/useNow';
import { relativeTime, categoryUrl } from '@/utils';
import type { Channel } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    channel: Channel;
    tracked: boolean;
    twitchUrl: string;
    blacklistRuleId: number | null;
}>();

const now = useNow(1000);
const theatre = ref(false);
// The player found the channel offline although the page was rendered live.
const wentOffline = ref(false);

const stream = computed(() => (wentOffline.value ? null : props.channel.stream));

const uptime = computed(() => {
    const started = stream.value?.started_at;
    if (!started) return '';
    const diff = Math.max(0, Math.floor((now.value - new Date(started).getTime()) / 1000));
    const h = Math.floor(diff / 3600);
    const m = Math.floor((diff % 3600) / 60);
    const s = diff % 60;
    return h > 0 ? `${h}h ${String(m).padStart(2, '0')}m` : `${m}m ${String(s).padStart(2, '0')}s`;
});

const removing = ref(false);

// The endpoint redirects back to this page; the partial reload then refreshes only the rule id.
function removeFromBlacklist() {
    if (props.blacklistRuleId === null || removing.value) return;
    router.delete(`/blacklist/${props.blacklistRuleId}`, {
        preserveScroll: true,
        only: ['blacklistRuleId'],
        onStart: () => (removing.value = true),
        onFinish: () => (removing.value = false),
    });
}

function toggleTrack() {
    const login = props.channel.login;
    if (props.tracked) {
        router.delete(`/tracking/channels/by-login/${encodeURIComponent(login)}`, { preserveScroll: true });
    } else {
        router.post('/tracking/channels', { user_login: login }, { preserveScroll: true });
    }
}
</script>

<template>
    <Head :title="channel.display_name" />

    <div class="space-y-4">
        <header class="flex flex-wrap items-center gap-3">
            <img v-if="channel.profile_image_url" :src="channel.profile_image_url" :alt="channel.display_name" class="w-12 h-12 rounded-full" />
            <div v-else class="w-12 h-12 rounded-full bg-purple-100 dark:bg-purple-500/10"></div>

            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-lg font-semibold text-gray-900 dark:text-white">{{ channel.display_name }}</h1>
                    <span v-if="stream" class="px-2 py-0.5 text-xs font-bold bg-red-600 text-white rounded">LIVE</span>
                    <span v-if="stream?.is_mature" class="px-2 py-0.5 text-xs font-bold bg-red-900 text-red-200 rounded">Mature</span>
                </div>
                <p v-if="stream" class="text-sm text-gray-700 dark:text-zinc-300 truncate" :title="stream.title">{{ stream.title }}</p>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-0.5 text-xs text-gray-500 dark:text-zinc-400">
                    <Link v-if="stream?.category" :href="categoryUrl(stream.category.name)" class="text-purple-600 dark:text-purple-400 hover:underline">{{ stream.category.name }}</Link>
                    <span v-if="stream" class="inline-flex items-center gap-1 font-semibold text-red-500"><Eye class="w-3.5 h-3.5" />{{ stream.viewers.toLocaleString() }}</span>
                    <span v-if="stream" class="inline-flex items-center gap-1"><Clock class="w-3.5 h-3.5" />{{ uptime }}</span>
                    <span class="inline-flex items-center gap-1"><Users class="w-3.5 h-3.5" />{{ channel.followers.toLocaleString() }} followers</span>
                </div>
                <div v-if="stream?.tags.length" class="flex flex-wrap gap-1 mt-1.5">
                    <span v-for="tag in stream.tags" :key="tag" class="px-1.5 py-0.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 rounded">{{ tag }}</span>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <button
                    type="button"
                    :class="['flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg transition-colors',
                        tracked
                            ? 'text-gray-600 bg-gray-100 hover:bg-gray-200 dark:text-zinc-300 dark:bg-zinc-800 dark:hover:bg-zinc-700'
                            : 'text-white bg-purple-600 hover:bg-purple-500']"
                    @click="toggleTrack"
                >
                    <UserMinus v-if="tracked" class="w-4 h-4" />
                    <UserPlus v-else class="w-4 h-4" />
                    {{ tracked ? 'Untrack' : 'Track' }}
                </button>
                <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
                    <ExternalLink class="w-4 h-4" />
                    Open on Twitch
                </a>
            </div>
        </header>

        <div v-if="blacklistRuleId !== null" class="flex flex-wrap items-center gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-300">
            <p class="min-w-0 flex-1">You have blacklisted this channel. It is hidden from browsing and search.</p>
            <button
                type="button"
                :disabled="removing"
                class="shrink-0 px-3 py-1.5 text-sm font-medium rounded-lg bg-amber-600 text-white hover:bg-amber-500 disabled:opacity-50 transition-colors"
                @click="removeFromBlacklist"
            >
                Remove from blacklist
            </button>
        </div>

        <div v-if="stream" class="flex flex-col lg:flex-row gap-4">
            <div class="min-w-0 flex-1">
                <VideoPlayer :key="channel.login" :src="`/watch/live/${encodeURIComponent(channel.login.toLowerCase())}/master.m3u8`" :live="true" @offline="wentOffline = true" @theatre="theatre = $event" />
            </div>
            <aside v-show="!theatre" data-chat-slot class="lg:w-[340px] lg:shrink-0">
                <ChatPanel :key="channel.login" :src="`/watch/live/${encodeURIComponent(channel.login.toLowerCase())}/master.m3u8`" :live="true" />
            </aside>
        </div>

        <div v-else class="bg-white dark:bg-zinc-900 rounded-xl p-6 text-sm text-gray-600 dark:text-zinc-400 shadow-sm dark:shadow-none">
            <template v-if="channel.last_broadcast">
                {{ channel.display_name }} is offline. Last live {{ relativeTime(channel.last_broadcast.started_at, now) }}: {{ channel.last_broadcast.title }}
            </template>
            <template v-else>{{ channel.display_name }} is offline.</template>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Bell, LayoutGrid, Loader2, Plus, UserMinus, UserPlus } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import StreamCard from '@/components/StreamCard.vue';
import ContinueWatching from '@/components/ContinueWatching.vue';
import SmartImage from '@/components/SmartImage.vue';
import FieldError from '@/components/FieldError.vue';
import { channelUrl } from '@/utils';
import type { ContinueItem, FollowingChannel, FollowingChannelRow, Flash, LiveStream } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    tab: 'live' | 'channels';
    live?: LiveStream[];
    offline?: FollowingChannel[];
    continueWatching?: ContinueItem[];
    /** Neither a channel nor a category yet. */
    followsNothing?: boolean;
    channels?: FollowingChannelRow[];
    unavailable: boolean;
}>();

function retry() {
    router.reload();
}

const page = usePage();
const loginError = computed(() => (page.props.errors as Record<string, string> | undefined)?.user_login ?? null);
const loginInput = ref('');
const adding = ref(false);

function followChannel() {
    const login = loginInput.value.trim();
    if (!login) return;
    adding.value = true;
    router.post('/tracking/channels', { user_login: login }, {
        preserveScroll: true,
        onSuccess: ({ props: { flash } }) => { if (!(flash as Flash).error) loginInput.value = ''; },
        onFinish: () => { adding.value = false; },
    });
}

const firstSteps = [
    { href: '/following/categories', icon: LayoutGrid, title: 'Follow a category', text: 'See its live streams that pass your filters.' },
    { href: '/following/channels', icon: UserPlus, title: 'Follow a channel', text: 'See it here when it goes live.' },
    { href: '/alerts', icon: Bell, title: 'Set up an alert', text: 'Get a message when something you want to watch starts.' },
];

function unfollow(channel: FollowingChannelRow) {
    router.delete(`/tracking/channels/${channel.id}`, { preserveScroll: true });
}
</script>

<template>
    <Head :title="props.tab === 'channels' ? 'Following: Channels' : 'Following: Live'" />

    <div class="space-y-6">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Following</h1>

        <FollowingTabs />

        <div v-if="unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
            Twitch is not answering right now, so live status is unknown.
            <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
        </div>

        <!-- ==================== LIVE ==================== -->
        <template v-if="props.tab === 'live'">
            <section v-if="followsNothing" aria-labelledby="first-steps" class="p-6 rounded-xl bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none">
                <h2 id="first-steps" class="text-base font-semibold text-gray-900 dark:text-white">Get started</h2>
                <ol class="mt-4 grid gap-4 sm:grid-cols-3">
                    <li v-for="step in firstSteps" :key="step.href" class="flex flex-col items-start gap-1 rounded-lg bg-gray-50 dark:bg-zinc-800/50 p-4">
                        <component :is="step.icon" class="w-5 h-5 text-purple-500" aria-hidden="true" />
                        <Link :href="step.href" class="mt-1 text-sm font-medium text-purple-600 dark:text-purple-400 hover:underline">{{ step.title }}</Link>
                        <p class="text-xs text-gray-600 dark:text-zinc-400">{{ step.text }}</p>
                    </li>
                </ol>
                <p class="mt-4 text-sm text-gray-600 dark:text-zinc-400">Or look around first: <Link href="/browse" class="font-medium text-purple-600 dark:text-purple-400 hover:underline">Browse</Link> shows what is live on Twitch.</p>
            </section>
            <div v-else-if="!live?.length && !offline?.length && !unavailable" class="p-6 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 text-center">
                You don't follow any channels yet.
                <Link href="/following/channels" class="font-medium text-purple-600 dark:text-purple-400 hover:underline">Follow a channel</Link>
                to see it here when it goes live.
            </div>
            <div v-else-if="!live?.length && !unavailable" class="p-6 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 text-center">
                None of the channels you follow are live.
                <Link href="/browse" class="font-medium text-purple-600 dark:text-purple-400 hover:underline">Browse live channels</Link>
                to find some.
            </div>

            <section v-if="live?.length" class="space-y-3" aria-label="Live now">
                <h2 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide">Live now ({{ live.length }})</h2>
                <div class="grid grid-cards gap-4">
                    <StreamCard v-for="stream in live" :key="stream.id" :stream="stream" is-tracked-channel />
                </div>
            </section>

            <ContinueWatching v-if="continueWatching?.length" :items="continueWatching" />

            <section v-if="offline?.length" class="space-y-3" aria-label="Offline">
                <h2 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide">{{ unavailable ? 'Channels' : 'Offline' }} ({{ offline.length }})</h2>
                <ul class="grid grid-cards gap-2">
                    <li v-for="channel in offline" :key="channel.login">
                        <Link :href="channelUrl(channel.login)" class="flex items-center gap-3 p-2 rounded-lg hover:bg-gray-50 dark:hover:bg-zinc-800 transition-colors">
                            <SmartImage :src="channel.profile_image_url" kind="avatar" alt="" :label="channel.display_name" class="w-9 h-9 rounded-full grayscale" />
                            <span class="text-sm font-medium text-gray-700 dark:text-zinc-300 truncate">{{ channel.display_name }}</span>
                        </Link>
                    </li>
                </ul>
            </section>
        </template>

        <!-- ==================== CHANNELS ==================== -->
        <template v-else>
            <form @submit.prevent="followChannel">
                <div class="flex gap-2">
                    <label for="follow-channel-login" class="sr-only">Channel name or twitch.tv link</label>
                    <input
                        id="follow-channel-login"
                        v-model="loginInput"
                        autocomplete="off"
                        data-1p-ignore
                        data-lpignore="true"
                        data-bwignore
                        data-form-type="other"
                        type="text"
                        :aria-invalid="loginError ? 'true' : undefined"
                        aria-describedby="follow-channel-error"
                        placeholder="Channel name or twitch.tv link"
                        class="flex-1 min-w-0 max-w-sm px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-900 dark:text-white placeholder-gray-500 dark:placeholder-zinc-400 outline-none focus:ring-2 focus:ring-purple-500"
                    />
                    <button
                        type="submit"
                        :disabled="adding || !loginInput.trim()"
                        class="px-4 py-2 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors flex items-center gap-1.5"
                    >
                        <Loader2 v-if="adding" class="w-4 h-4 animate-spin" aria-hidden="true" />
                        <Plus v-else class="w-4 h-4" aria-hidden="true" />
                        Follow
                    </button>
                </div>
                <FieldError id="follow-channel-error" :message="loginError" />
            </form>

            <div v-if="!channels?.length" class="p-6 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 text-center">
                You don't follow any channels yet. Enter a channel name above, or find some in
                <Link href="/browse" class="font-medium text-purple-600 dark:text-purple-400 hover:underline">Browse</Link>.
            </div>

            <ul v-else class="bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none overflow-hidden divide-y divide-gray-100/60 dark:divide-zinc-800/60">
                <li v-for="channel in channels" :key="channel.id" class="flex items-center gap-3 px-4 py-3 hover:bg-gray-50 dark:hover:bg-zinc-800/60 transition-colors">
                    <Link :href="channelUrl(channel.login)" class="shrink-0" aria-hidden="true" tabindex="-1">
                        <SmartImage :src="channel.profile_image_url" kind="avatar" alt="" :label="channel.display_name" :class="channel.is_live ? 'w-9 h-9 rounded-full' : 'w-9 h-9 rounded-full grayscale'" />
                    </Link>
                    <div class="flex-1 min-w-0">
                        <Link :href="channelUrl(channel.login)" class="text-sm font-medium text-gray-900 dark:text-white hover:text-purple-600 dark:hover:text-purple-400 truncate">{{ channel.display_name }}</Link>
                        <p class="text-xs text-gray-600 dark:text-zinc-400">
                            <span v-if="channel.is_live" class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-bold uppercase rounded bg-red-700 text-white">Live</span>
                            <span v-else>Offline</span>
                        </p>
                    </div>
                    <button
                        type="button"
                        class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-medium text-gray-600 dark:text-zinc-400 hover:text-red-600 dark:hover:text-red-400 rounded-lg hover:bg-gray-100 dark:hover:bg-zinc-800 transition-colors"
                        :aria-label="`Unfollow ${channel.display_name}`"
                        @click="unfollow(channel)"
                    >
                        <UserMinus class="w-4 h-4" aria-hidden="true" /> Unfollow
                    </button>
                </li>
            </ul>
        </template>
    </div>
</template>

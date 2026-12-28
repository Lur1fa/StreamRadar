<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Bell, LayoutGrid, Loader2, Plus, UserPlus, Users } from '@/icons';
import PageHeader from '@/components/PageHeader.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import FollowButton from '@/components/FollowButton.vue';
import StreamCard from '@/components/StreamCard.vue';
import ContinueWatching from '@/components/ContinueWatching.vue';
import SmartImage from '@/components/SmartImage.vue';
import FieldError from '@/components/FieldError.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';
import { followChannel } from '@/composables/useFollow';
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

function submitChannel() {
    const login = loginInput.value.trim();
    if (!login) return;
    adding.value = true;
    followChannel(login, {
        onSuccess: ({ props: { flash } }) => { if (!(flash as Flash).error) loginInput.value = ''; },
        onFinish: () => { adding.value = false; },
    });
}

const firstSteps = [
    { href: '/following/categories', icon: LayoutGrid, title: 'Follow a category', text: 'See its live streams that pass your filters.' },
    { href: '/following/channels', icon: UserPlus, title: 'Follow a channel', text: 'See it here when it goes live.' },
    { href: '/alerts', icon: Bell, title: 'Set up an alert', text: 'Get a message when something you want to watch starts.' },
];
</script>

<template>
    <Head :title="props.tab === 'channels' ? 'Following: Channels' : 'Following: Live'" />

    <div class="space-y-6">
        <PageHeader title="Following" />

        <FollowingTabs />

        <UnavailableNotice v-if="unavailable" @retry="retry">Twitch is not answering right now, so live status is unknown.</UnavailableNotice>

        <!-- ==================== LIVE ==================== -->
        <template v-if="props.tab === 'live'">
            <section v-if="followsNothing" aria-labelledby="first-steps" class="card p-6">
                <h2 id="first-steps" class="type-section">Get started</h2>
                <ol class="mt-4 grid gap-4 sm:grid-cols-3">
                    <li v-for="step in firstSteps" :key="step.href" class="flex flex-col items-start gap-1 rounded-2xl bg-surface-container p-4">
                        <component :is="step.icon" class="h-6 w-6 text-primary" aria-hidden="true" />
                        <Link :href="step.href" class="mt-1 text-sm font-medium text-primary hover:underline">{{ step.title }}</Link>
                        <p class="text-sm text-on-surface-variant">{{ step.text }}</p>
                    </li>
                </ol>
                <p class="mt-4 text-sm text-on-surface-variant">Or look around first: <Link href="/browse" class="font-medium text-primary hover:underline">Browse</Link> shows what is live on Twitch.</p>
            </section>
            <EmptyState v-else-if="!live?.length && !offline?.length && !unavailable" :icon="Users" title="You don't follow any channels yet">
                <Link href="/following/channels" class="font-medium text-primary hover:underline">Follow a channel</Link>
                to see it here when it goes live.
            </EmptyState>
            <EmptyState v-else-if="!live?.length && !unavailable">
                None of the channels you follow are live.
                <Link href="/browse" class="font-medium text-primary hover:underline">Browse live channels</Link>
                to find some.
            </EmptyState>

            <section v-if="live?.length" class="space-y-3" aria-label="Live now">
                <h2 class="type-section">Live now ({{ live.length }})</h2>
                <div class="grid grid-cards gap-x-4 gap-y-6">
                    <StreamCard v-for="stream in live" :key="stream.id" :stream="stream" is-tracked-channel />
                </div>
            </section>

            <ContinueWatching v-if="continueWatching?.length" :items="continueWatching" />

            <section v-if="offline?.length" class="space-y-3" aria-label="Offline">
                <h2 class="type-section">{{ unavailable ? 'Channels' : 'Offline' }} ({{ offline.length }})</h2>
                <ul class="grid grid-cards gap-2">
                    <li v-for="channel in offline" :key="channel.login">
                        <Link :href="channelUrl(channel.login)" class="flex items-center gap-3 rounded-2xl p-2 transition-colors hover:bg-surface-container">
                            <SmartImage :src="channel.profile_image_url" kind="avatar" alt="" :label="channel.display_name" class="h-10 w-10 rounded-full grayscale" />
                            <span class="truncate text-sm font-semibold">{{ channel.display_name }}</span>
                        </Link>
                    </li>
                </ul>
            </section>
        </template>

        <!-- ==================== CHANNELS ==================== -->
        <template v-else>
            <form @submit.prevent="submitChannel">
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
                        :aria-invalid="!!loginError"
                        aria-describedby="follow-channel-error"
                        placeholder="Channel name or twitch.tv link"
                        class="field flex-1 min-w-0 max-w-sm"
                    />
                    <button
                        type="submit"
                        :disabled="adding || !loginInput.trim()"
                        class="btn btn-filled"
                    >
                        <Loader2 v-if="adding" class="h-5 w-5 animate-spin" aria-hidden="true" />
                        <Plus v-else class="h-5 w-5" aria-hidden="true" />
                        Follow
                    </button>
                </div>
                <FieldError id="follow-channel-error" :message="loginError" />
            </form>

            <EmptyState v-if="!channels?.length" :icon="Users" title="You don't follow any channels yet">
                Enter a channel name above, or find some in
                <Link href="/browse" class="font-medium text-primary hover:underline">Browse</Link>.
            </EmptyState>

            <ul v-else class="rows">
                <li v-for="channel in channels" :key="channel.id" class="flex flex-wrap items-center gap-x-3 px-4 py-3 transition-colors hover:bg-surface-container">
                    <Link :href="channelUrl(channel.login)" class="shrink-0" aria-hidden="true" tabindex="-1">
                        <SmartImage :src="channel.profile_image_url" kind="avatar" alt="" :label="channel.display_name" :class="`h-10 w-10 rounded-full ${channel.is_live ? '' : 'grayscale'}`" />
                    </Link>
                    <div class="min-w-16 flex-1">
                        <Link :href="channelUrl(channel.login)" class="block w-fit max-w-full truncate text-sm font-semibold hover:text-primary">{{ channel.display_name }}</Link>
                        <p class="text-sm text-on-surface-variant">
                            <span v-if="channel.is_live" class="badge bg-live text-on-live">Live</span>
                            <span v-else>Offline</span>
                        </p>
                    </div>
                    <FollowButton :channel="{ login: channel.login, name: channel.display_name }" followed quiet />
                </li>
            </ul>
        </template>
    </div>
</template>

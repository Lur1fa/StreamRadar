<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Eye, Pin } from '@/icons';
import LanguageBadge from '@/components/LanguageBadge.vue';
import StreamActions from '@/components/StreamActions.vue';
import SmartImage from '@/components/SmartImage.vue';
import { useNow } from '@/composables/useNow';
import { formatUptime } from '@/utils/format';
import { countLabel, sizedImage, categoryUrl, channelUrl } from '@/utils';
import type { LiveStream } from '@/types';

/**
 * The one stream card of every list: a stream the radar keeps (Your matches, All categories) or a Twitch
 * listing (All live, Browse, Search, Following › Live). Lists differ only in which badges and actions it shows.
 */
const props = defineProps<{
    stream: LiveStream;
    compact?: boolean;
    isNew?: boolean;
    isPinned?: boolean;
    /** Offers Pin; only the radar's lists keep pins. */
    pinnable?: boolean;
    isTrackedChannel?: boolean;
    /** Leaves out the category line (on that category's own page). */
    hideCategory?: boolean;
}>();

const emit = defineEmits<{ togglePin: [login: string] }>();

const now = useNow();
const href = computed(() => channelUrl(props.stream.login));
const category = computed(() => (props.hideCategory ? '' : props.stream.category ?? ''));
const allTags = ref(false);
const shownTags = computed(() => (allTags.value ? props.stream.tags : props.stream.tags.slice(0, 3)));
const moreTags = computed(() => props.stream.tags.length - 3);

const uptime = computed(() => (props.stream.started_at ? formatUptime(props.stream.started_at, now.value) : ''));

/** What the picture shows, for the title link: screen readers skip the picture. */
const spokenBadges = computed(() => [
    '', 'live', countLabel(props.stream.viewers, 'viewer'), uptime.value && `for ${uptime.value}`,
    props.isNew && 'new', props.stream.is_mature && 'mature', props.isPinned && 'pinned',
].filter((part) => part === '' || part).join(', '));
</script>

<template>
    <!-- List view: one row -->
    <div v-if="compact" :class="['flex min-h-16 flex-wrap items-center gap-x-3 px-4 py-2 transition-colors hover:bg-surface-container', isPinned && 'outline-2 -outline-offset-2 outline-tertiary']">
        <Link :href="href" class="shrink-0" aria-hidden="true" tabindex="-1">
            <SmartImage :src="stream.profile_image_url" kind="avatar" alt="" :label="stream.name" class="h-10 w-10 rounded-full" />
        </Link>
        <!-- With very large text, the count and the menu go below. -->
        <div class="min-w-16 flex-1">
            <div class="flex min-w-0 items-center gap-2">
                <Pin v-if="isPinned" class="h-4 w-4 shrink-0 text-tertiary" aria-label="Pinned" />
                <Link :href="href" class="truncate text-sm font-semibold hover:text-primary">{{ stream.name }}</Link>
                <LanguageBadge v-if="stream.language" :code="stream.language" />
                <Link v-if="category" :href="categoryUrl(category)" class="truncate text-sm leading-6 font-medium text-primary max-sm:hidden hover:underline">{{ category }}</Link>
            </div>
            <!-- The title goes below when badges and category leave it no room. -->
            <div class="flex flex-wrap items-center gap-x-2 overflow-x-clip text-sm">
                <span v-if="isNew" class="badge shrink-0 bg-tertiary-container text-on-tertiary-container">New</span>
                <span v-if="stream.is_mature" class="badge shrink-0 bg-error-container text-on-error-container">Mature</span>
                <!-- Beside the name there is no room for it on phones. -->
                <Link v-if="category" :href="categoryUrl(category)" class="max-w-2/5 shrink-0 truncate leading-6 font-medium text-primary sm:hidden hover:underline">{{ category }}</Link>
                <Link :href="href" class="max-w-fit grow basis-16 truncate leading-6 text-on-surface-variant sm:leading-5" :title="stream.title">{{ stream.title }}</Link>
            </div>
        </div>
        <span class="ml-auto inline-flex shrink-0 items-center gap-1.5 text-sm font-semibold tabular-nums">
            <span class="h-2 w-2 rounded-full bg-live" aria-hidden="true"></span><span aria-hidden="true">{{ stream.viewers.toLocaleString() }}</span><span class="sr-only">{{ countLabel(stream.viewers, 'viewer') }}</span>
        </span>
        <span class="hidden w-16 shrink-0 text-right text-sm text-on-surface-variant md:block">{{ uptime }}</span>
        <StreamActions class="-mr-2" :login="stream.login" :name="stream.name" :is-pinned="isPinned" :pinnable="pinnable" :is-tracked-channel="isTrackedChannel" @toggle-pin="emit('togglePin', $event)" />
    </div>

    <!-- Card view -->
    <article v-else class="group flex min-w-0 flex-col gap-2.5">
        <!-- The title links to the same page. -->
        <Link :href="href" tabindex="-1" aria-hidden="true" :class="['thumb aspect-video', isPinned && 'outline-3 outline-offset-2 outline-tertiary']">
            <SmartImage :src="sizedImage(stream.thumbnail_url, 440, 248)" kind="thumbnail" alt="" class="h-full w-full object-cover" />
            <span class="absolute inset-x-2.5 top-2.5 flex flex-wrap justify-end gap-1">
                <span class="badge bg-live text-on-live">Live</span>
                <span class="badge mr-auto"><Eye class="h-3.5 w-3.5" aria-hidden="true" />{{ stream.viewers.toLocaleString() }}</span>
                <span v-if="isNew" class="badge bg-tertiary-container text-on-tertiary-container">New</span>
                <span v-if="stream.is_mature" class="badge bg-error-container text-on-error-container">Mature</span>
                <span v-if="isPinned" class="badge bg-tertiary-container text-on-tertiary-container">Pinned</span>
            </span>
            <span v-if="uptime" class="badge absolute right-2.5 bottom-2.5">{{ uptime }}</span>
        </Link>

        <div class="flex min-w-0 gap-3">
            <Link :href="href" class="shrink-0" aria-hidden="true" tabindex="-1">
                <SmartImage :src="stream.profile_image_url" kind="avatar" alt="" :label="stream.name" class="h-10 w-10 rounded-full" />
            </Link>
            <div class="min-w-0 flex-1 text-sm">
                <Link :href="href" class="relative block truncate type-title hover:text-primary" :title="stream.title">{{ stream.title }}<span class="sr-only">{{ spokenBadges }}</span></Link>
                <p class="flex min-w-0 items-center gap-2 text-on-surface-variant">
                    <span class="truncate">{{ stream.name }}</span>
                    <LanguageBadge v-if="stream.language" :code="stream.language" />
                </p>
                <Link v-if="category" :href="categoryUrl(category)" class="block w-fit max-w-full truncate leading-6 font-medium text-primary hover:underline">{{ category }}</Link>
                <div v-if="shownTags.length" class="mt-1.5 flex flex-wrap gap-1">
                    <span v-for="tag in shownTags" :key="tag" class="tag">{{ tag }}</span>
                    <button v-if="moreTags > 0" type="button" class="min-h-6 rounded-md px-1 text-xs font-medium text-on-surface-variant hover:underline" :aria-label="allTags ? 'Fewer tags' : `${moreTags} more tags`" :aria-expanded="allTags" @click="allTags = !allTags">{{ allTags ? 'Fewer' : `+${moreTags} more` }}</button>
                </div>
            </div>
            <StreamActions class="-mt-1 -mr-2 self-start" :login="stream.login" :name="stream.name" :is-pinned="isPinned" :pinnable="pinnable" :is-tracked-channel="isTrackedChannel" @toggle-pin="emit('togglePin', $event)" />
        </div>
    </article>
</template>

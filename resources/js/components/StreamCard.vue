<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Eye, Clock, Pin } from 'lucide-vue-next';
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
    <div v-if="compact" :class="['group flex items-center gap-3 px-4 py-2.5 bg-white dark:bg-zinc-900 hover:bg-gray-50 dark:hover:bg-zinc-800/60 transition-colors', isPinned && 'bg-amber-50/50 dark:bg-amber-500/[0.03]']">
        <Link :href="href" class="shrink-0" aria-hidden="true" tabindex="-1">
            <SmartImage :src="stream.profile_image_url" kind="avatar" alt="" :label="stream.name" class="w-8 h-8 rounded-full" />
        </Link>
        <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2 min-w-0">
                <Pin v-if="isPinned" class="w-3 h-3 text-amber-500 shrink-0" aria-label="Pinned" />
                <span v-if="isNew" class="px-1.5 py-0.5 text-[9px] font-bold bg-green-700 text-white rounded uppercase leading-none">New</span>
                <span v-if="stream.is_mature" class="px-1.5 py-0.5 text-[9px] font-bold bg-red-900 text-red-200 rounded uppercase leading-none">Mature</span>
                <Link :href="href" class="font-semibold text-sm text-gray-900 dark:text-white truncate hover:text-purple-700 dark:hover:text-purple-300">{{ stream.name }}</Link>
                <LanguageBadge v-if="stream.language" :code="stream.language" />
                <Link v-if="category" :href="categoryUrl(category)" class="text-xs leading-6 font-medium text-purple-700 dark:text-purple-300 truncate hover:underline">{{ category }}</Link>
            </div>
            <Link :href="href" class="block text-xs text-gray-600 dark:text-zinc-400 truncate" :title="stream.title">{{ stream.title }}</Link>
        </div>
        <span class="shrink-0 inline-flex items-center gap-1 text-sm font-semibold text-red-600 dark:text-red-400">
            <span class="w-1.5 h-1.5 rounded-full bg-current" aria-hidden="true"></span><span aria-hidden="true">{{ stream.viewers.toLocaleString() }}</span><span class="sr-only">{{ countLabel(stream.viewers, 'viewer') }}</span>
        </span>
        <span class="shrink-0 w-16 text-right text-xs text-gray-600 dark:text-zinc-400 hidden md:block">{{ uptime }}</span>
        <StreamActions :login="stream.login" :name="stream.name" :is-pinned="isPinned" :pinnable="pinnable" :is-tracked-channel="isTrackedChannel" @toggle-pin="emit('togglePin', $event)" />
    </div>

    <!-- Card view -->
    <article v-else class="group relative min-w-0 flex flex-col gap-2 rounded-xl -m-2 p-2 transition-colors hover:bg-white has-focus-visible:bg-white hover:shadow-md has-focus-visible:shadow-md dark:hover:bg-zinc-900 dark:has-focus-visible:bg-zinc-900 dark:hover:shadow-none dark:has-focus-visible:shadow-none">
        <!-- The title links to the same page. -->
        <Link :href="href" tabindex="-1" aria-hidden="true" :class="['relative block aspect-video overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800', isPinned && 'ring-2 ring-amber-400']">
            <SmartImage :src="sizedImage(stream.thumbnail_url, 440, 248)" kind="thumbnail" alt="" class="w-full h-full object-cover transition-transform duration-300 group-hover:scale-[1.03]" />
            <span class="absolute top-2 left-2 flex gap-1">
                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 text-[11px] font-bold tracking-wide bg-red-600 text-white rounded">
                    <span class="w-1.5 h-1.5 rounded-full bg-white" aria-hidden="true"></span>LIVE
                </span>
                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 text-[11px] font-semibold bg-black/70 text-white rounded">
                    <Eye class="w-3 h-3" aria-hidden="true" /><span aria-hidden="true">{{ stream.viewers.toLocaleString() }}</span><span class="sr-only">{{ countLabel(stream.viewers, 'viewer') }}</span>
                </span>
            </span>
            <span class="absolute top-2 right-2 flex gap-1">
                <span v-if="isNew" class="px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide bg-green-700 text-white rounded">New</span>
                <span v-if="stream.is_mature" class="px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide bg-red-900 text-red-200 rounded">Mature</span>
                <span v-if="isPinned" class="px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide bg-amber-500 text-stone-900 rounded">Pinned</span>
            </span>
            <span v-if="uptime" class="absolute bottom-2 right-2 inline-flex items-center gap-1 px-1.5 py-0.5 text-[11px] bg-black/70 text-white rounded">
                <Clock class="w-3 h-3" aria-hidden="true" />{{ uptime }}
            </span>
        </Link>

        <div class="flex gap-2.5 min-w-0">
            <Link :href="href" class="shrink-0" aria-hidden="true" tabindex="-1">
                <SmartImage :src="stream.profile_image_url" kind="avatar" alt="" :label="stream.name" class="w-9 h-9 rounded-full" />
            </Link>
            <div class="min-w-0 flex-1">
                <Link :href="href" class="relative block text-sm font-semibold text-gray-900 dark:text-white truncate hover:text-purple-700 dark:hover:text-purple-300" :title="stream.title">{{ stream.title }}<span class="sr-only">{{ spokenBadges }}</span></Link>
                <p class="flex items-center gap-1.5 text-[13px] text-gray-600 dark:text-zinc-400 min-w-0">
                    <span class="truncate">{{ stream.name }}</span>
                    <LanguageBadge v-if="stream.language" :code="stream.language" />
                </p>
                <Link v-if="category" :href="categoryUrl(category)" class="block w-fit max-w-full -my-1 py-1 text-xs font-medium text-purple-700 dark:text-purple-300 truncate hover:underline">{{ category }}</Link>
                <div v-if="shownTags.length" class="flex flex-wrap gap-1 mt-1.5">
                    <span v-for="tag in shownTags" :key="tag" class="px-1.5 py-0.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 rounded">{{ tag }}</span>
                    <button v-if="moreTags > 0" type="button" class="-my-1 px-0.5 py-1.5 text-[10px] font-medium text-gray-600 dark:text-zinc-400 rounded hover:underline" :aria-label="allTags ? 'Fewer tags' : `${moreTags} more tags`" :aria-expanded="allTags" @click="allTags = !allTags">{{ allTags ? 'Fewer' : `+${moreTags} more` }}</button>
                </div>
            </div>
        </div>

        <StreamActions :login="stream.login" :name="stream.name" :is-pinned="isPinned" :pinnable="pinnable" :is-tracked-channel="isTrackedChannel" labelled @toggle-pin="emit('togglePin', $event)" />
    </article>
</template>

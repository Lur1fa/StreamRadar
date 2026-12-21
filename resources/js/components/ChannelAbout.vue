<script setup lang="ts">
import { computed } from 'vue';
import { ExternalLink } from 'lucide-vue-next';
import SmartImage from '@/components/SmartImage.vue';
import type { ChannelAboutData, ChannelSocial } from '@/types';

/**
 * The channel's About: description, panels and social links. Everything here is written by the
 * channel owner, so it is only ever shown as text ({{ }}), never as HTML.
 * `about` is undefined while the deferred prop loads and null when Twitch did not answer.
 */
const props = defineProps<{ about: ChannelAboutData | null | undefined; name: string }>();

const emit = defineEmits<{ retry: [] }>();

/** Known platforms by lowercased name; anything else shows its own title or its name. */
const PLATFORMS: Record<string, string> = {
    twitter: 'X (Twitter)',
    x: 'X',
    youtube: 'YouTube',
    instagram: 'Instagram',
    discord: 'Discord',
    tiktok: 'TikTok',
    facebook: 'Facebook',
    reddit: 'Reddit',
    patreon: 'Patreon',
    github: 'GitHub',
    kick: 'Kick',
    snapchat: 'Snapchat',
    linkedin: 'LinkedIn',
    threads: 'Threads',
    bluesky: 'Bluesky',
    twitch: 'Twitch',
    steam: 'Steam',
    spotify: 'Spotify',
    soundcloud: 'SoundCloud',
};

function capitalised(text: string): string {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

function socialLabel(social: ChannelSocial): { label: string; detail: string | null } {
    const name = social.name.toLowerCase();
    const platform = PLATFORMS[name];
    if (!platform) return { label: social.title ?? capitalised(name), detail: null };
    // Show the owner's title too when it says more than the platform name.
    const title = social.title && social.title.toLowerCase() !== name && social.title.toLowerCase() !== platform.toLowerCase() ? social.title : null;
    return { label: platform, detail: title };
}

function host(url: string): string {
    try {
        return new URL(url).host.replace(/^www\./, '');
    } catch {
        return url;
    }
}

const empty = computed(() => props.about != null && props.about.description === null && props.about.panels.length === 0);
</script>

<template>
    <section aria-labelledby="channel-about-heading" class="space-y-4">
        <h2 id="channel-about-heading" class="text-base font-semibold text-gray-900 dark:text-white">About {{ name }}</h2>

        <div v-if="about === undefined" role="status" class="space-y-4">
            <span class="sr-only">Loading About</span>
            <div class="space-y-2 animate-pulse" aria-hidden="true">
                <div class="h-3 w-2/3 rounded bg-gray-200 dark:bg-zinc-800"></div>
                <div class="h-3 w-1/2 rounded bg-gray-200 dark:bg-zinc-800"></div>
            </div>
            <div class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(240px,1fr))] animate-pulse" aria-hidden="true">
                <div v-for="i in 3" :key="i" class="h-40 rounded-lg bg-gray-200 dark:bg-zinc-800"></div>
            </div>
        </div>

        <div v-else-if="about === null" class="p-4 rounded-lg bg-white dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 shadow-sm dark:shadow-none">
            About is unavailable right now.
            <button type="button" class="ml-1 font-medium text-purple-700 dark:text-purple-400 hover:underline" @click="emit('retry')">Retry</button>
        </div>

        <template v-else>
            <p v-if="about.description" class="max-w-3xl text-sm text-gray-700 dark:text-zinc-300 whitespace-pre-line break-words">{{ about.description }}</p>

            <ul v-if="about.socials.length" class="flex flex-wrap gap-2" aria-label="Social links">
                <li v-for="social in about.socials" :key="social.url">
                    <a
                        :href="social.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        :title="social.url"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg bg-white text-gray-700 shadow-sm hover:text-purple-700 dark:bg-zinc-900 dark:text-zinc-200 dark:shadow-none dark:hover:text-purple-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500"
                    >
                        <ExternalLink class="w-3.5 h-3.5" aria-hidden="true" />
                        {{ socialLabel(social).label }}
                        <span v-if="socialLabel(social).detail" class="text-xs font-normal text-gray-600 dark:text-zinc-400">{{ socialLabel(social).detail }}</span>
                    </a>
                </li>
            </ul>

            <p v-if="empty" class="py-6 text-center text-sm text-gray-600 dark:text-zinc-400">{{ name }} hasn't written an About or added any panels.</p>

            <div v-if="about.panels.length" class="grid gap-4 items-start [grid-template-columns:repeat(auto-fill,minmax(240px,1fr))]">
                <article v-for="(panel, i) in about.panels" :key="i" class="space-y-2 min-w-0">
                    <h3 v-if="panel.title" class="text-sm font-semibold text-gray-900 dark:text-white break-words">{{ panel.title }}</h3>
                    <template v-if="panel.image_url">
                        <a v-if="panel.link_url" :href="panel.link_url" target="_blank" rel="noopener noreferrer" tabindex="-1" aria-hidden="true" class="block">
                            <SmartImage :src="panel.image_url" kind="thumbnail" alt="" class="w-full h-auto rounded-lg" />
                        </a>
                        <SmartImage v-else :src="panel.image_url" kind="thumbnail" :alt="panel.title ?? ''" class="w-full h-auto rounded-lg" />
                    </template>
                    <p v-if="panel.description" class="text-sm text-gray-700 dark:text-zinc-300 whitespace-pre-line break-words">{{ panel.description }}</p>
                    <a
                        v-if="panel.link_url"
                        :href="panel.link_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center gap-1 text-xs font-medium text-purple-700 dark:text-purple-400 hover:underline break-all focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500 rounded"
                    >
                        <ExternalLink class="w-3 h-3 shrink-0" aria-hidden="true" />
                        {{ host(panel.link_url) }}
                    </a>
                </article>
            </div>
        </template>
    </section>
</template>

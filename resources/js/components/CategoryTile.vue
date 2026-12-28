<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { BellOff, Eye } from '@/icons';
import { categoryUrl, countLabel, sizedImage } from '@/utils';
import type { CategoryItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

/**
 * `viewers` is optional. On a followed tile (with `matches`) it is the
 * viewers of the matching streams; elsewhere it is the category's viewers.
 */
const props = defineProps<{
    category: Pick<CategoryItem, 'name' | 'box_art_url'> & { slug?: string; viewers?: number };
    /** Streams passing the filters right now; shows a badge on the box art. */
    matches?: number;
    /** Shows a "Paused" badge instead of the match count. */
    paused?: boolean;
    /** Shows a "Notifications off" badge on the box art. */
    notificationsOff?: boolean;
    /** Overrides the default category page link. */
    href?: string;
}>();

/** "3 matches · 1,234 viewers" for a followed category. */
const matchLine = computed(() => {
    if (props.matches === undefined) return '';
    const count = countLabel(props.matches, 'match', 'matches');
    return props.category.viewers === undefined ? count : `${count} · ${countLabel(props.category.viewers, 'viewer')}`;
});
</script>

<template>
    <Link
        :href="href ?? categoryUrl(category.name, category.slug)"
        class="group block"
    >
        <div class="thumb aspect-[3/4]">
            <SmartImage
                :src="sizedImage(category.box_art_url, 285, 380)"
                kind="category"
                alt=""
                :class="`h-full w-full object-cover ${paused ? 'opacity-50 grayscale' : ''}`"
            />
            <span v-if="notificationsOff" class="badge absolute top-2.5 left-2.5" title="Notifications off">
                <BellOff class="w-3.5 h-3.5" aria-hidden="true" /><span class="sr-only">Notifications off</span>
            </span>
            <span v-if="paused" class="badge absolute top-2.5 right-2.5">Paused</span>
            <span v-else-if="matches !== undefined" class="badge absolute top-2.5 right-2.5 bg-tertiary-container text-on-tertiary-container">{{ matches }}</span>
        </div>
        <p class="mt-2.5 truncate type-title group-hover:text-primary" :title="category.name">{{ category.name }}</p>
        <template v-if="matches !== undefined">
            <p v-if="!paused" class="text-sm text-on-surface-variant">{{ matchLine }}</p>
        </template>
        <p v-else-if="category.viewers !== undefined" class="inline-flex max-w-full items-center gap-1 text-sm text-on-surface-variant">
            <Eye class="h-4 w-4 shrink-0" />{{ countLabel(category.viewers, 'viewer') }}
        </p>
    </Link>
</template>

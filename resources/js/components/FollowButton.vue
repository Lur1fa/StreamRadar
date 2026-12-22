<script setup lang="ts">
import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Minus, Plus, UserMinus, UserPlus } from 'lucide-vue-next';
import { followCategory, followChannel, unfollowCategory, unfollowChannel } from '@/composables/useFollow';

/** Follows or unfollows a channel or a category. `quiet` is the small one for lists. */
const props = defineProps<{
    channel?: { login: string; name: string };
    /** `followId` is the account's follow of it, null when it is not followed. */
    category?: { id: string; name: string; box_art_url: string | null; followId: number | null };
    /** For a channel. */
    followed?: boolean;
    quiet?: boolean;
}>();

const page = usePage();
const busy = ref(false);
const isFollowed = computed(() => props.category ? props.category.followId !== null : !!props.followed);
const icon = computed(() => props.category ? (isFollowed.value ? Minus : Plus) : (isFollowed.value ? UserMinus : UserPlus));

function toggle() {
    const { channel, category } = props;
    const options = {
        // A page with a player only needs `tracked` again: the rest of it is left alone.
        only: 'tracked' in page.props ? ['tracked', 'flash'] : [],
        onStart: () => { busy.value = true; },
        onFinish: () => { busy.value = false; },
    };
    if (category) {
        if (category.followId !== null) unfollowCategory(category.followId, category.name, options);
        else followCategory(category, options);
    } else if (channel) {
        if (isFollowed.value) unfollowChannel(channel.login, channel.name, options);
        else followChannel(channel.login, options);
    }
}
</script>

<template>
    <button
        type="button"
        :disabled="busy"
        :aria-label="`${isFollowed ? 'Unfollow' : 'Follow'} ${(category ?? channel)?.name}`"
        :class="['shrink-0 inline-flex items-center gap-1.5 font-medium rounded-lg transition-colors disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-zinc-950',
            quiet ? 'px-2.5 py-1.5 text-xs' : 'px-3 py-1.5 text-sm',
            quiet ? 'text-gray-600 dark:text-zinc-400 hover:text-red-600 dark:hover:text-red-400 hover:bg-gray-100 dark:hover:bg-zinc-800'
            : isFollowed ? 'text-gray-700 bg-gray-200 hover:bg-gray-300 dark:text-zinc-200 dark:bg-zinc-800 dark:hover:bg-zinc-700'
            : 'text-white bg-purple-600 hover:bg-purple-700']"
        @click="toggle"
    >
        <component :is="icon" class="w-4 h-4" aria-hidden="true" />
        {{ isFollowed ? 'Unfollow' : 'Follow' }}
    </button>
</template>

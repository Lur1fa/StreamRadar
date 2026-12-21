<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { UserMinus, UserPlus } from 'lucide-vue-next';

/** Follows or unfollows a channel. The page gets `tracked` from its controller. */
const props = defineProps<{
    login: string;
    tracked: boolean;
}>();

let busy = false;

// The endpoints redirect back to this page; the partial reload leaves the rest of it, and the player, alone.
function toggle() {
    if (busy) return;
    const options = {
        preserveScroll: true,
        only: ['tracked', 'flash'],
        onStart: () => { busy = true; },
        onFinish: () => { busy = false; },
    };
    if (props.tracked) router.delete(`/tracking/channels/by-login/${encodeURIComponent(props.login)}`, options);
    else router.post('/tracking/channels', { user_login: props.login }, options);
}
</script>

<template>
    <button
        type="button"
        :class="['flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-zinc-950',
            tracked
                ? 'text-gray-700 bg-gray-200 hover:bg-gray-300 dark:text-zinc-200 dark:bg-zinc-800 dark:hover:bg-zinc-700'
                : 'text-white bg-purple-600 hover:bg-purple-500']"
        @click="toggle"
    >
        <UserMinus v-if="tracked" class="w-4 h-4" />
        <UserPlus v-else class="w-4 h-4" />
        {{ tracked ? 'Unfollow' : 'Follow' }}
    </button>
</template>

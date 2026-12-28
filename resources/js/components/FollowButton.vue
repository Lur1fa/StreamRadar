<script setup lang="ts">
import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Minus, Plus, UserMinus, UserPlus } from '@/icons';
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
        :class="['btn', quiet ? 'btn-text' : isFollowed ? 'btn-tonal' : 'btn-filled']"
        @click="toggle"
    >
        <component :is="icon" class="h-5 w-5" aria-hidden="true" />
        {{ isFollowed ? 'Unfollow' : 'Follow' }}
    </button>
</template>

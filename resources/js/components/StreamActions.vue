<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { EllipsisVertical, Pin, PinOff, ShieldBan, UserMinus, UserPlus } from '@/icons';
import { followChannel, unfollowChannel } from '@/composables/useFollow';
import { useMenu } from '@/composables/useMenu';
import PopupTransition from '@/components/PopupTransition.vue';

/** The menu of a stream: pin, follow or unfollow, block. */
const props = defineProps<{
    login: string;
    name: string;
    isPinned?: boolean;
    /** Offers Pin; only the radar's lists keep pins. */
    pinnable?: boolean;
    isTrackedChannel?: boolean;
}>();

const emit = defineEmits<{ togglePin: [login: string] }>();

const { open, up, root, button, panel, toggle, pick, onButtonKey, onPanelKey } = useMenu();

const block = () => router.post('/blacklist', { type: 'channel', value: props.login }, { preserveScroll: true });
</script>

<template>
    <div ref="root" class="relative shrink-0">
        <button ref="button" type="button" class="icon-btn" v-tooltip="'More actions'" :aria-label="`More actions for ${name}`" aria-haspopup="menu" :aria-expanded="open" @click="toggle" @keydown="onButtonKey"><EllipsisVertical /></button>
        <PopupTransition>
            <div v-if="open" ref="panel" role="menu" :aria-label="`Actions for ${name}`" :class="['absolute right-0 z-20 menu w-48', up ? 'bottom-10 [--from:0.5rem]' : 'top-10']" @keydown="onPanelKey">
                <button v-if="pinnable" type="button" role="menuitem" class="menu-item" @click="pick(() => emit('togglePin', login))"><component :is="isPinned ? PinOff : Pin" />{{ isPinned ? 'Unpin' : 'Pin' }}</button>
                <button v-if="isTrackedChannel" type="button" role="menuitem" class="menu-item" @click="pick(() => unfollowChannel(login, name))"><UserMinus />Unfollow</button>
                <template v-else>
                    <button type="button" role="menuitem" class="menu-item" @click="pick(() => followChannel(login))"><UserPlus />Follow</button>
                    <button type="button" role="menuitem" class="menu-item text-error" @click="pick(block)"><ShieldBan />Block</button>
                </template>
            </div>
        </PopupTransition>
    </div>
</template>

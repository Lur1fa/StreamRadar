<script setup lang="ts">
import { nextTick, ref, useSlots } from 'vue';
import { ChevronsLeft } from '@/icons';
import ChatHeader from '@/components/ChatHeader.vue';
import CollapseChatButton from '@/components/CollapseChatButton.vue';
import { useTheatre } from '@/composables/useTheatre';
import { readStored, writeStored } from '@/utils/storage';

/** Player, chat and info of a page you watch something on. Theatre and the collapsed chat are remembered across them. */
const props = defineProps<{
    /** The player is up. Without it there is no theatre or chat, and its place is only as large as what is in it. */
    active: boolean;
    /** Read when the page opens: start in theatre whatever the remembered choice is. */
    forceTheatre?: boolean;
}>();

const { theatre, toggle: toggleTheatre } = useTheatre({
    available: () => props.active,
    focusFallback: () => document.querySelector<HTMLElement>('[data-theatre-toggle]'),
    forceOn: () => props.forceTheatre,
});

const collapsed = ref(readStored<boolean>('sr.chat.collapsed', false) === true);
const slots = useSlots();
// Functions: slots are not reactive, but the template reads them anew on every render.
const hasChat = () => props.active && slots.chat !== undefined;
const showChat = () => hasChat() && !collapsed.value;
/** Gaps and round corners, where the window has room for them. */
const roomy = () => showChat() && !theatre.value;

async function setCollapsed(value: boolean) {
    collapsed.value = value;
    writeStored('sr.chat.collapsed', value);
    // The button pressed is gone now: hand focus to its counterpart. Of the two that show the chat, the hidden one ignores it.
    await nextTick();
    document.querySelectorAll<HTMLElement>(value ? '[data-chat-expand]' : '[data-chat-collapse]').forEach((button) => button.focus());
}

const collapseChat = () => setCollapsed(true);
</script>

<template>
    <!--
        One grid for both layouts, so the player and chat are never remounted when theatre toggles.
        Beside (wide or landscape): player and content on the left, chat on the right (sticky below the top bar).
        The chat takes a third, which at 33.4vw reaches its full 340 px at about 1020 px. In roomy windows, three gaps of 8 px come out of it, not out of the player.
        Otherwise: player, then chat, then content. A collapsed chat leaves its header, so its button stays in place.
        Theatre: player and chat fill the window.
    -->
    <div
        :class="[
            'grid grid-cols-1',
            showChat() ? 'beside:grid-cols-[minmax(0,1fr)_clamp(15rem,33.4vw,340px)]' : '',
            roomy() ? 'roomy:grid-cols-[minmax(0,1fr)_clamp(15rem-24px,33.4vw-24px,316px)] roomy:gap-x-[8px] roomy:px-[8px]' : '',
            theatre ? 'h-dvh bg-black grid-rows-[auto_minmax(0,1fr)] beside:grid-rows-[minmax(0,1fr)]' : 'beside:grid-rows-[auto_1fr]',
        ]"
    >
        <section aria-label="Player" :class="['relative flex items-center justify-center beside:col-start-1 beside:row-start-1', active && 'bg-black', theatre ? 'beside:h-full' : '', roomy() && 'roomy:overflow-hidden roomy:rounded-panel']">
            <div :class="['w-full', theatre ? 'max-w-[calc(100dvh*16/9)]' : active && 'max-w-[calc((100dvh-var(--top-bar)-110px)*16/9)] short:max-w-[calc((100dvh-var(--top-bar))*16/9)]']">
                <slot name="player" :theatre="theatre" :toggle-theatre="toggleTheatre" />
            </div>

            <button
                v-if="hasChat() && collapsed"
                type="button"
                data-chat-expand
                v-tooltip="'Show chat'"
                aria-label="Show chat"
                class="icon-btn dark absolute top-2 right-2 hidden bg-black/72 text-[#fff] beside:inline-flex"
                @click="setCollapsed(false)"
            >
                <ChevronsLeft />
            </button>
        </section>

        <aside v-if="showChat()" data-chat-slot :class="['beside:col-start-2 beside:row-start-1', theatre ? 'min-h-0' : 'beside:row-span-2']">
            <div :class="['relative border-outline-variant beside:border-l', theatre ? 'h-full' : 'h-[420px] beside:sticky beside:top-(--top-bar) beside:h-[calc(100dvh-var(--top-bar))]', roomy() && 'roomy:h-[calc(100dvh-var(--top-bar)-8px)] roomy:overflow-hidden roomy:rounded-panel roomy:border-l-0 roomy:forced-colors:border']">
                <slot name="chat" :collapse="collapseChat" />
            </div>
        </aside>

        <div v-if="hasChat() && collapsed" :class="['beside:hidden', theatre ? 'dark min-h-0 overflow-hidden' : '']">
            <ChatHeader class="bg-surface-container-low">
                Chat
                <template #actions><CollapseChatButton collapsed @click="setCollapsed(false)" /></template>
            </ChatHeader>
        </div>

        <!-- A container: beside the chat, what is in it has much less room than the window. -->
        <div v-show="!theatre" :class="['@container min-w-0 px-4 sm:px-6 py-4 space-y-4 beside:col-start-1 beside:row-start-2', roomy() && 'roomy:px-4']">
            <slot />
        </div>
    </div>
</template>

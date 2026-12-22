<script setup lang="ts">
import { nextTick, ref, useSlots } from 'vue';
import { ChevronsLeft } from 'lucide-vue-next';
import { useTheatre } from '@/composables/useTheatre';
import { readStored, writeStored } from '@/utils/storage';

/** Player, chat and info of a page you watch something on. Theatre and the collapsed chat are remembered across them. */
const props = defineProps<{
    /** The player is up: theatre and chat only apply then. */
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

async function setCollapsed(value: boolean) {
    collapsed.value = value;
    writeStored('sr.chat.collapsed', value);
    // The button pressed is gone now: hand focus to its counterpart.
    await nextTick();
    document.querySelector<HTMLElement>(value ? '[data-chat-expand]' : '[data-chat-collapse]')?.focus();
}

const collapseChat = () => setCollapsed(true);
</script>

<template>
    <!--
        One grid for both layouts, so the player and chat are never remounted when theatre toggles.
        Wide: player and content on the left, chat on the right (sticky below the top bar).
        Narrow: player, then chat, then content. Theatre: player and chat fill the window.
    -->
    <div
        :class="[
            'grid grid-cols-1',
            showChat() ? 'lg:grid-cols-[minmax(0,1fr)_340px]' : '',
            theatre ? 'h-dvh bg-black grid-rows-[auto_minmax(0,1fr)] lg:grid-rows-[minmax(0,1fr)]' : 'lg:grid-rows-[auto_1fr]',
        ]"
    >
        <section aria-label="Player" :class="['relative flex items-center justify-center bg-black lg:col-start-1 lg:row-start-1', theatre ? 'lg:h-full' : '']">
            <div class="w-full" :style="{ maxWidth: theatre ? 'calc(100dvh * 16 / 9)' : 'calc((100dvh - 56px - 120px) * 16 / 9)' }">
                <slot name="player" :theatre="theatre" :toggle-theatre="toggleTheatre" />
            </div>

            <button
                v-if="hasChat() && collapsed"
                type="button"
                data-chat-expand
                aria-label="Show chat"
                class="absolute top-2 right-2 p-1.5 rounded-md bg-black/60 text-white hover:bg-black/80 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-400"
                @click="setCollapsed(false)"
            >
                <ChevronsLeft class="w-4 h-4" />
            </button>
        </section>

        <aside v-if="showChat()" data-chat-slot :class="['lg:col-start-2 lg:row-start-1', theatre ? 'min-h-0' : 'lg:row-span-2']">
            <div :class="['relative border-gray-200 dark:border-zinc-800 lg:border-l', theatre ? 'h-full' : 'h-[420px] lg:sticky lg:top-14 lg:h-[calc(100dvh-3.5rem)]']">
                <slot name="chat" :collapse="collapseChat" />
            </div>
        </aside>

        <div v-show="!theatre" class="min-w-0 px-4 sm:px-6 lg:px-8 py-4 space-y-4 lg:col-start-1 lg:row-start-2">
            <slot />
        </div>
    </div>
</template>

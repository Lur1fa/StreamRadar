<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { enterSlot, leaveSlot, updateSlot, type RewindState, type SlotEvents } from '@/composables/usePlayerHost';
import type { PlayerSession } from '@/utils/playerSession';

/** The player's place on a page. The player itself lives in AppPlayer and moves in here. */
const props = withDefaults(defineProps<{
    session: PlayerSession;
    /** Set by a page that owns theatre mode (channel and video pages). */
    theatre?: boolean;
}>(), { theatre: undefined });

const emit = defineEmits<{
    offline: [];
    theatre: [on: boolean];
    time: [seconds: number];
    seeked: [seconds: number];
    duration: [seconds: number];
    rewind: [state: RewindState | null];
}>();

const events: SlotEvents = {
    offline: () => emit('offline'),
    theatre: (on) => emit('theatre', on),
    time: (seconds) => emit('time', seconds),
    seeked: (seconds) => emit('seeked', seconds),
    duration: (seconds) => emit('duration', seconds),
    rewind: (state) => emit('rewind', state),
};

const el = ref<HTMLElement | null>(null);

function update() {
    if (el.value) updateSlot(el.value, props.session, props.theatre);
}

onMounted(() => {
    if (!el.value) return;
    enterSlot(el.value, props.session, events);
    update();
});
watch(() => [props.session.name, props.session.title, props.theatre], update);
onBeforeUnmount(() => {
    if (el.value) leaveSlot(el.value);
});
</script>

<template>
    <div ref="el" data-player-slot class="aspect-video"></div>
</template>

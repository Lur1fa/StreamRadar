<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';

const props = withDefaults(defineProps<{
    text: string;
    shortcut?: string;
    /** Keeps the tooltip away while something else (an open menu) is attached to the control. */
    disabled?: boolean;
    /** Under the control, for one at the top edge of the player. */
    below?: boolean;
}>(), { shortcut: undefined, disabled: false });

const HOVER_DELAY_MS = 400;
const EDGE_GAP = 4;

const id = `player-tip-${useId()}`;
const wrapper = ref<HTMLElement | null>(null);
const tip = ref<HTMLElement | null>(null);
const visible = ref(false);
const shift = ref(0);
let timer: number | undefined;

const label = computed(() => (props.shortcut ? `${props.text} (${props.shortcut})` : props.text));

function show() {
    clearTimeout(timer);
    if (!props.disabled) visible.value = true;
}

function hide() {
    clearTimeout(timer);
    visible.value = false;
}

function onEnter(e: PointerEvent) {
    if (e.pointerType === 'touch') return;
    clearTimeout(timer);
    timer = window.setTimeout(show, HOVER_DELAY_MS);
}

/** Only keyboard focus shows it at once; a mouse click that focuses the control does not. */
function onFocusIn(e: FocusEvent) {
    if ((e.target as HTMLElement).matches?.(':focus-visible')) show();
}

/** Never prevents the default, so an open menu and theatre still see Escape. */
function onEscape(e: KeyboardEvent) {
    if (e.key === 'Escape') hide();
}

/** Centre above the control, then slide back inside the player's bounds. */
function place() {
    const el = wrapper.value;
    const box = tip.value;
    const bounds = el?.closest('[data-player-container]');
    if (!el || !box || !bounds) return;
    const anchor = el.getBoundingClientRect();
    const area = bounds.getBoundingClientRect();
    const half = box.offsetWidth / 2;
    const centre = anchor.left + anchor.width / 2;
    const min = area.left + EDGE_GAP + half;
    const max = area.right - EDGE_GAP - half;
    const wanted = Math.max(min, Math.min(max, centre));
    shift.value = max < min ? 0 : Math.round(wanted - centre);
}

watch(visible, async (on) => {
    if (on) {
        document.addEventListener('keydown', onEscape, true);
        await nextTick();
        place();
    } else {
        document.removeEventListener('keydown', onEscape, true);
    }
});

watch(() => props.disabled, (off) => { if (off) hide(); });
watch(label, () => { if (visible.value) nextTick(place); });

onBeforeUnmount(() => {
    clearTimeout(timer);
    document.removeEventListener('keydown', onEscape, true);
});
</script>

<template>
    <span
        ref="wrapper"
        class="relative inline-flex"
        @pointerenter="onEnter"
        @pointerleave="hide"
        @focusin="onFocusIn"
        @focusout="hide"
    >
        <slot :describedby="id" />
        <span
            v-show="visible"
            :id="id"
            ref="tip"
            role="tooltip"
            :class="['absolute left-1/2 px-2 py-1 rounded-sm bg-inverse-surface text-inverse-on-surface text-xs font-medium whitespace-nowrap pointer-events-none z-10', below ? 'top-full mt-1' : 'bottom-full mb-2']"
            :style="{ transform: `translateX(calc(-50% + ${shift}px))` }"
        >{{ label }}</span>
    </span>
</template>

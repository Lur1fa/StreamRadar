<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { usePreviewSheets } from '@/composables/usePreviewSheets';
import { SEEK_STEP } from '@/composables/usePlayerShortcuts';
import { chapterAt, clock, filled, pieces, previewAt, spanAt, type Chapter, type Previews, type Span } from '@/utils/seekBar';

/** The player's bar: a slider with chapters, muted parts and a preview of where a click would go. */
const props = withDefaults(defineProps<{
    position: number;
    duration: number;
    chapters?: Chapter[];
    muted?: Span[];
    previews?: Previews | null;
    /** Show the chapters as separate pieces of the bar. */
    split?: boolean;
    /** Names a moment, for the label and for screen readers. */
    format?: (seconds: number) => string;
}>(), { chapters: () => [], muted: () => [], previews: null, split: false, format: clock });

const emit = defineEmits<{
    /** Go there: on release after a drag, or by key. */
    seek: [seconds: number];
    /** Where the thumb is while it is dragged; null when the drag is over. */
    scrub: [seconds: number | null];
}>();

/** Below this width the pictures are shown smaller, so that they fit in the player. */
const NARROW = 480;
const NARROW_SCALE = 0.6;
const TEXT_WIDTH = 176;

const bar = ref<HTMLElement | null>(null);
const slider = ref<HTMLInputElement | null>(null);
const width = ref(0);
const hover = ref<number | null>(null);
const drag = ref<number | null>(null);
const { sheets, loadSheet } = usePreviewSheets();

const shown = computed(() => drag.value ?? props.position);
const pointed = computed(() => drag.value ?? hover.value);
const percent = (seconds: number) => (props.duration > 0 ? Math.min(100, Math.max(0, (seconds / props.duration) * 100)) : 0);
const parts = computed(() => pieces(props.split ? props.chapters : [], props.duration));
const spoken = computed(() => [props.format(shown.value), chapterAt(props.chapters, shown.value)?.title].filter(Boolean).join(', '));

const picture = computed(() => (pointed.value !== null && props.previews ? previewAt(props.previews, pointed.value) : null));
watch(() => picture.value?.image, (image) => { if (image) loadSheet(image); });

const pictureStyle = computed(() => {
    const p = props.previews;
    const at = picture.value;
    if (!p || !at || sheets[at.image] === null) return null;
    const scale = width.value < NARROW ? NARROW_SCALE : 1;
    const sheet = sheets[at.image];
    return {
        width: `${p.width * scale}px`,
        height: `${p.height * scale}px`,
        ...(sheet && {
            backgroundImage: `url(${sheet})`,
            backgroundSize: `${p.width * p.cols * scale}px auto`,
            backgroundPosition: `${-at.x * scale}px ${-at.y * scale}px`,
        }),
    };
});

const label = computed(() => {
    const at = pointed.value;
    if (at === null) return null;
    const half = Math.max(TEXT_WIDTH, pictureStyle.value ? parseFloat(pictureStyle.value.width) + 4 : 0) / 2;
    const x = Math.min(width.value - half, Math.max(half, (percent(at) / 100) * width.value));
    return { at, x, chapter: chapterAt(props.chapters, at)?.title, muted: spanAt(props.muted, at) !== null };
});

function secondsAt(e: PointerEvent): number {
    const box = bar.value!.getBoundingClientRect();
    width.value = box.width;
    return Math.min(1, Math.max(0, (e.clientX - box.left) / box.width)) * props.duration;
}

function onDown(e: PointerEvent) {
    if (!props.duration || e.button !== 0) return;
    bar.value!.setPointerCapture(e.pointerId);
    if (e.pointerType === 'touch') {
        // Without a hover, focus is what keeps the controls on screen.
        e.preventDefault();
        slider.value?.focus({ preventScroll: true });
    }
    drag.value = secondsAt(e);
    emit('scrub', drag.value);
}

function onMove(e: PointerEvent) {
    if (!props.duration) return;
    if (drag.value !== null) {
        drag.value = secondsAt(e);
        emit('scrub', drag.value);
    } else if (e.pointerType !== 'touch') {
        hover.value = secondsAt(e);
    }
}

function onUp() {
    if (drag.value === null) return;
    emit('seek', drag.value);
    endDrag();
}

function endDrag() {
    if (drag.value === null) return;
    drag.value = null;
    emit('scrub', null);
}

/** The slider's own arrow step is one second; a jump here is as long as the player's shortcut. */
function onKey(e: KeyboardEvent) {
    const steps: Record<string, number> = { ArrowLeft: -SEEK_STEP, ArrowDown: -SEEK_STEP, ArrowRight: SEEK_STEP, ArrowUp: SEEK_STEP };
    const step = steps[e.key];
    if (step === undefined || e.ctrlKey || e.metaKey || e.altKey) return;
    e.preventDefault();
    emit('seek', Math.min(props.duration, Math.max(0, props.position + step)));
}

function onInput(e: Event) {
    emit('seek', Number((e.target as HTMLInputElement).value));
}
</script>

<template>
    <div
        ref="bar"
        data-seek-bar
        :class="['group/bar relative h-5 min-w-0 flex-1 touch-none', duration > 0 && 'cursor-pointer']"
        @pointerdown="onDown"
        @pointermove="onMove"
        @pointerup="onUp"
        @pointercancel="endDrag"
        @lostpointercapture="endDrag"
        @pointerleave="hover = null"
    >
        <!-- Keyboard and screen readers use this slider; the pointer uses the bar around it. -->
        <input
            ref="slider"
            type="range"
            min="0"
            :max="duration"
            step="1"
            :value="shown"
            :disabled="!duration"
            aria-label="Seek"
            :aria-valuetext="spoken"
            class="peer pointer-events-none absolute inset-0 w-full opacity-0"
            @keydown="onKey"
            @input="onInput"
        />
        <!-- With a gap around the handle. -->
        <div class="absolute inset-x-0 top-1/2 h-1.5 -translate-y-1/2 transition-[height] spatial motion-reduce:transition-none group-hover/bar:h-2 @min-[40rem]:h-2 @min-[40rem]:group-hover/bar:h-2.5" :style="duration > 0 ? { maskImage: `linear-gradient(90deg, #000 calc(${percent(shown)}% - 6px), transparent 0 calc(${percent(shown)}% + 6px), #000 0)` } : undefined" aria-hidden="true">
            <div
                v-for="(part, i) in parts"
                :key="part.start"
                data-part
                class="absolute inset-y-0 overflow-hidden rounded-full bg-on-surface/30"
                :style="{ left: `calc(${percent(part.start)}% + ${i > 0 ? 1.5 : 0}px)`, right: i < parts.length - 1 ? `calc(${100 - percent(part.end)}% + 1.5px)` : '0' }"
            >
                <div v-if="pointed !== null" class="absolute inset-y-0 left-0 bg-on-surface/30" :style="{ width: `${filled(part, pointed) * 100}%` }"></div>
                <div class="absolute inset-y-0 left-0 bg-primary" :style="{ width: `${filled(part, shown) * 100}%` }"></div>
            </div>
            <!-- Muted parts read as a dashed line, played or not. -->
            <div v-for="part in muted" :key="`muted-${part.start}`" data-muted class="absolute inset-y-0 bg-[repeating-linear-gradient(90deg,transparent_0_2px,rgb(0_0_0/0.8)_2px_5px)]" :style="{ left: `${percent(part.start)}%`, width: `${percent(part.end) - percent(part.start)}%` }"></div>
        </div>
        <div
            v-if="duration > 0"
            aria-hidden="true"
            class="absolute top-1/2 h-5 w-1 -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary outline-offset-2 outline-secondary peer-focus-visible:outline-2"
            :style="{ left: `${percent(shown)}%` }"
        ></div>
        <div v-if="label" data-seek-preview aria-hidden="true" class="pointer-events-none absolute bottom-full z-10 mb-1.5 flex -translate-x-1/2 flex-col items-center gap-1 text-center text-on-surface" :style="{ left: `${label.x}px` }">
            <div v-if="pictureStyle" class="rounded-xl bg-surface-container-highest bg-no-repeat shadow-2 ring-2 ring-on-surface/90" :style="pictureStyle"></div>
            <div class="max-w-44 rounded-lg bg-surface-container-high px-2 py-1 text-xs font-medium shadow-2">
                <span class="whitespace-nowrap tabular-nums">{{ format(label.at) }}</span><span v-if="label.muted" class="text-tertiary"> · Muted</span>
                <span v-if="label.chapter" class="block truncate text-on-surface-variant">{{ label.chapter }}</span>
            </div>
        </div>
    </div>
</template>

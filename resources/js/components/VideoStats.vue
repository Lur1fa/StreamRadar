<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type Hls from 'hls.js';
import { X } from '@/icons';
import PlayerTooltip from '@/components/PlayerTooltip.vue';
import type { Sound } from '@/utils/quality';

const props = defineProps<{
    video: HTMLVideoElement | null;
    hls: Hls | null;
    live: boolean;
    /** A live stream that is rewound. */
    recording: boolean;
    source: { playerType: string; platform: string; fallback: boolean } | null;
    levelMode: string;
    /** The sound alone, if that is what hls.js has loaded: its own playlist names no bitrate and no codecs. */
    sound: Sound | null;
    /** Seconds behind the broadcaster (useLatency). */
    latency: number | null;
}>();

defineEmits<{ close: [] }>();

const NONE = '–';
const rows = ref<{ label: string; value: string }[]>([]);
let timer: number | undefined;

function bufferAhead(video: HTMLVideoElement): string {
    const t = video.currentTime;
    for (let i = 0; i < video.buffered.length; i++) {
        if (t >= video.buffered.start(i) && t <= video.buffered.end(i)) return `${(video.buffered.end(i) - t).toFixed(1)} s`;
    }
    return NONE;
}

function refresh() {
    const video = props.video;
    const hls = props.hls;
    const level = hls && hls.currentLevel >= 0 ? hls.levels[hls.currentLevel] : undefined;
    const out: { label: string; value: string }[] = [];

    out.push({
        label: 'Resolution',
        value: video && video.videoWidth
            ? `${video.videoWidth}×${video.videoHeight} / ${video.clientWidth}×${video.clientHeight} × ${window.devicePixelRatio}`
            : NONE,
    });
    out.push({ label: 'Frame rate', value: level && level.frameRate ? `${level.frameRate} fps` : NONE });
    const sound = hls ? props.sound : null; // it stays set until the next stream has loaded
    const bitrate = sound?.bitrate || level?.bitrate;
    const kbps = bitrate ? `${Math.round(bitrate / 1000)} kbps` : NONE;
    const est = hls && hls.bandwidthEstimate > 0 ? `est. ${Math.round(hls.bandwidthEstimate / 1000)} kbps` : null;
    out.push({ label: 'Bitrate', value: est ? `${kbps}, ${est}` : kbps });
    const codecs = sound?.codecs || [level?.videoCodec, level?.audioCodec].filter(Boolean).join(', ');
    out.push({ label: 'Codecs', value: codecs || NONE });
    out.push({ label: 'Buffer', value: video ? bufferAhead(video) : NONE });
    if (props.live) {
        out.push({ label: 'Latency', value: props.latency !== null ? `${props.latency.toFixed(1)} s` : NONE });
    }
    const quality = video?.getVideoPlaybackQuality?.();
    out.push({ label: 'Dropped frames', value: quality ? `${quality.droppedVideoFrames} / ${quality.totalVideoFrames}` : NONE });
    out.push({ label: 'Quality', value: props.levelMode || NONE });
    if (props.live) {
        const type = props.source ? `${props.source.playerType}/${props.source.platform}` : null;
        out.push({ label: 'Source', value: type ? (props.source?.fallback ? `${type} (last resort)` : type) : NONE });
    }
    if (props.recording) out.push({ label: 'Source', value: 'Recording' });
    rows.value = out;
}

onMounted(() => {
    refresh();
    timer = window.setInterval(refresh, 1000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <!-- Shrinks to the room that is left, and then the rows scroll. -->
    <div class="relative flex min-h-16 max-w-full px-3 py-2 @max-[16rem]:min-h-8 @max-[16rem]:py-1 rounded-xl bg-black/75 text-on-surface font-mono text-xs leading-5 @max-[16rem]:leading-none select-text pointer-events-auto" role="group" aria-label="Video stats">
        <PlayerTooltip v-slot="{ describedby }" class="absolute! top-1 right-1" text="Close" below>
            <button type="button" class="icon-btn h-6 w-6 before:hidden pointer-coarse:before:block" aria-label="Close video stats" :aria-describedby="describedby" @click="$emit('close')">
                <X class="w-3.5 h-3.5" />
            </button>
        </PlayerTooltip>
        <!-- Up and Down scroll it, and don't change the volume meanwhile. -->
        <dl tabindex="0" class="grid grid-cols-[auto_1fr] gap-x-3 pr-4 overflow-y-auto" @keydown.up.stop @keydown.down.stop>
            <template v-for="row in rows" :key="row.label">
                <dt class="text-on-surface-variant">{{ row.label }}</dt>
                <dd class="tabular-nums">{{ row.value }}</dd>
            </template>
        </dl>
    </div>
</template>

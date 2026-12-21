<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type Hls from 'hls.js';
import { X } from 'lucide-vue-next';

const props = defineProps<{
    video: HTMLVideoElement | null;
    hls: Hls | null;
    live: boolean;
    source: { playerType: string; platform: string; fallback: boolean } | null;
    levelMode: string;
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
    const kbps = level?.bitrate ? `${Math.round(level.bitrate / 1000)} kbps` : NONE;
    const est = hls && hls.bandwidthEstimate > 0 ? `est. ${Math.round(hls.bandwidthEstimate / 1000)} kbps` : null;
    out.push({ label: 'Bitrate', value: est ? `${kbps}, ${est}` : kbps });
    const codecs = [level?.videoCodec, level?.audioCodec].filter(Boolean).join(', ');
    out.push({ label: 'Codecs', value: codecs || NONE });
    out.push({ label: 'Buffer', value: video ? bufferAhead(video) : NONE });
    if (props.live) {
        let latency: number | null = null;
        if (hls?.playingDate) latency = (Date.now() - hls.playingDate.getTime()) / 1000;
        else if (hls && typeof hls.latency === 'number' && hls.latency > 0) latency = hls.latency;
        out.push({ label: 'Latency', value: latency !== null && latency >= 0 ? `${latency.toFixed(1)} s` : NONE });
    }
    const quality = video?.getVideoPlaybackQuality?.();
    out.push({ label: 'Dropped frames', value: quality ? `${quality.droppedVideoFrames} / ${quality.totalVideoFrames}` : NONE });
    out.push({ label: 'Quality', value: props.levelMode || NONE });
    if (props.live) {
        const type = props.source ? `${props.source.playerType}/${props.source.platform}` : null;
        out.push({ label: 'Source', value: type ? (props.source?.fallback ? `${type} (ads removed)` : type) : NONE });
    }
    rows.value = out;
}

onMounted(() => {
    refresh();
    timer = window.setInterval(refresh, 1000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="absolute top-2 left-2 z-10 max-w-[calc(100%-1rem)] px-3 py-2 rounded-lg bg-black/75 text-white font-mono text-xs leading-5 select-text" role="group" aria-label="Video stats">
        <button type="button" class="absolute top-1 right-1 p-0.5 rounded hover:bg-white/20" aria-label="Close video stats" @click="$emit('close')">
            <X class="w-3.5 h-3.5" />
        </button>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 pr-4">
            <template v-for="row in rows" :key="row.label">
                <dt class="text-zinc-300">{{ row.label }}</dt>
                <dd class="tabular-nums">{{ row.value }}</dd>
            </template>
        </dl>
    </div>
</template>

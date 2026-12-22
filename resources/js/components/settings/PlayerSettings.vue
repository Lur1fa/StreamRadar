<script setup lang="ts">
import { MonitorPlay } from 'lucide-vue-next';
import SettingRow from '@/components/settings/SettingRow.vue';
import ToggleSwitch from '@/components/settings/ToggleSwitch.vue';
import type { ClickAction, PlayerPrefs } from '@/types';

/** The Player card of Settings. Changes go into the page's form and are stored with Save Settings. */
const props = defineProps<{ player: PlayerPrefs; /** Server errors, keyed like `player.volume_step`. */ errors: Record<string, string> }>();
const emit = defineEmits<{ change: [patch: Partial<PlayerPrefs>] }>();

function set<K extends keyof PlayerPrefs>(key: K, value: PlayerPrefs[K]) {
    emit('change', { [key]: value } as Partial<PlayerPrefs>);
}

const num = (e: Event) => Number((e.target as HTMLInputElement).value);
const str = <T extends string>(e: Event) => (e.target as HTMLSelectElement).value as T;
const err = (key: keyof PlayerPrefs) => props.errors[`player.${key}`];

const clicks: { key: 'click_left' | 'click_middle' | 'click_right'; label: string; description?: string }[] = [
    { key: 'click_left', label: 'Left click', description: 'What a click on the video does.' },
    { key: 'click_middle', label: 'Middle click' },
    { key: 'click_right', label: 'Right click', description: 'Nothing keeps the browser menu.' },
];
const clickOptions: { value: ClickAction; label: string }[] = [
    { value: 'none', label: 'Nothing' },
    { value: 'play', label: 'Play/pause' },
    { value: 'mute', label: 'Mute/unmute' },
    { value: 'theatre', label: 'Theatre mode' },
    { value: 'fullscreen', label: 'Fullscreen' },
];

const selectClass = 'px-2 py-1 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500';
const rangeClass = 'w-36 accent-purple-500';
const valueClass = 'w-12 whitespace-nowrap text-right text-sm tabular-nums text-gray-600 dark:text-zinc-400';
const subheadClass = 'pt-4 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-zinc-400';
</script>

<template>
    <div id="section-player" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
        <div class="flex items-center gap-2 mb-1">
            <MonitorPlay class="w-5 h-5 text-purple-500" />
            <h2 class="text-lg font-bold text-gray-900 dark:text-white">Player</h2>
        </div>
        <p class="text-xs text-gray-500 dark:text-zinc-400">How the player behaves on channel and video pages. These options follow your account to every device.</p>

        <div class="divide-y divide-gray-100 dark:divide-zinc-800">
            <SettingRow label="Miniplayer" description="Keep playing in a small player when you leave a stream, video or clip." for="player-miniplayer">
                <ToggleSwitch id="player-miniplayer" :model-value="player.miniplayer" @update:model-value="set('miniplayer', $event)" />
            </SettingRow>

            <h3 :class="subheadClass">Live streams</h3>
            <SettingRow label="Always open in theatre mode" description="Channel pages open in theatre mode. When off, the last choice is remembered." for="player-always-theatre">
                <ToggleSwitch id="player-always-theatre" :model-value="player.always_theatre" @update:model-value="set('always_theatre', $event)" />
            </SettingRow>
            <SettingRow label="Latency in the controls" description="Shows the delay to the broadcaster next to the volume; click it for video stats." for="player-latency-readout">
                <ToggleSwitch id="player-latency-readout" :model-value="player.latency_readout" @update:model-value="set('latency_readout', $event)" />
            </SettingRow>
            <SettingRow label="Restart when behind" description="If the stream stays further behind than the allowed delay, jump to live, and reload it if that does not help." for="player-auto-restart">
                <ToggleSwitch id="player-auto-restart" :model-value="player.auto_restart" @update:model-value="set('auto_restart', $event)" />
            </SettingRow>
            <SettingRow label="Allowed delay" for="player-restart-delay" :disabled="!player.auto_restart" :error="err('restart_delay')">
                <input id="player-restart-delay" :aria-invalid="!!err('restart_delay')" aria-describedby="player-restart-delay-error" type="range" min="10" max="120" step="5" :value="player.restart_delay" :disabled="!player.auto_restart" :class="rangeClass" @input="set('restart_delay', num($event))" />
                <span :class="valueClass">{{ player.restart_delay }} s</span>
            </SettingRow>
            <SettingRow label="Stream start time" description="Show when the stream started when hovering the uptime." for="player-start-time">
                <ToggleSwitch id="player-start-time" :model-value="player.start_time_tooltip" @update:model-value="set('start_time_tooltip', $event)" />
            </SettingRow>

            <h3 :class="subheadClass">Past broadcasts</h3>
            <SettingRow label="Chapters on the playback bar" description="Split the bar where the category changes. The chapter names and the chapter list are always there." for="player-chapters-on-bar">
                <ToggleSwitch id="player-chapters-on-bar" :model-value="player.chapters_on_bar" @update:model-value="set('chapters_on_bar', $event)" />
            </SettingRow>

            <h3 :class="subheadClass">Keyboard</h3>
            <SettingRow label="Letter shortcuts" description="K plays or pauses, M mutes, F opens fullscreen, &lt; and &gt; change the speed. Turn off if voice control or another tool presses them by accident; Space and the arrow keys keep working." for="player-letter-shortcuts">
                <ToggleSwitch id="player-letter-shortcuts" :model-value="player.letter_shortcuts" @update:model-value="set('letter_shortcuts', $event)" />
            </SettingRow>

            <h3 :class="subheadClass">Mouse</h3>
            <SettingRow v-for="click in clicks" :key="click.key" :label="click.label" :description="click.description" :for="`player-${click.key}`">
                <select :id="`player-${click.key}`" :class="selectClass" :value="player[click.key]" @change="set(click.key, str<ClickAction>($event))">
                    <option v-for="o in clickOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
            </SettingRow>
            <SettingRow label="Volume on scroll" description="Change the volume with the mouse wheel over the video." for="player-wheel-volume">
                <select id="player-wheel-volume" :class="selectClass" :value="player.wheel_volume" @change="set('wheel_volume', str($event))">
                    <option value="off">Off</option>
                    <option value="on">On</option>
                    <option value="alt">With Alt</option>
                    <option value="ctrl">With Ctrl</option>
                    <option value="shift">With Shift</option>
                </select>
            </SettingRow>
            <SettingRow label="Volume step" for="player-volume-step" :disabled="player.wheel_volume === 'off'" :error="err('volume_step')">
                <input id="player-volume-step" :aria-invalid="!!err('volume_step')" aria-describedby="player-volume-step-error" type="range" min="1" max="20" step="1" :value="player.volume_step" :disabled="player.wheel_volume === 'off'" :class="rangeClass" @input="set('volume_step', num($event))" />
                <span :class="valueClass">{{ player.volume_step }}%</span>
            </SettingRow>
        </div>
    </div>
</template>

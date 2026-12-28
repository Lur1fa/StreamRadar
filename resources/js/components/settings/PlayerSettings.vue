<script setup lang="ts">
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsGroup from '@/components/settings/SettingsGroup.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { filled } from '@/utils/slider';
import type { ClickAction, PlayerPrefs } from '@/types';

/** The Player section of Settings. Changes go into the page's form and are stored with the save bar. */
const props = defineProps<{ player: PlayerPrefs; /** Server errors, keyed like `player.volume_step`. */ errors: Record<string, string> }>();
const emit = defineEmits<{ change: [patch: Partial<PlayerPrefs>] }>();

function set<K extends keyof PlayerPrefs>(key: K, value: PlayerPrefs[K]) {
    emit('change', { [key]: value } as Partial<PlayerPrefs>);
}

const on = (e: Event) => (e.target as HTMLInputElement).checked;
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

const selectClass = 'field max-w-full';
const rangeClass = 'slider w-36 min-w-0';
const valueClass = 'w-12 whitespace-nowrap text-right text-sm tabular-nums text-on-surface-variant';
</script>

<template>
    <SettingsSection id="player" label="Player" description="How the player behaves on channel and video pages. These options follow your account to every device.">
        <SettingsGroup>
            <SettingRow label="Miniplayer" description="Keep playing in a small player when you leave a stream, video or clip." for="player-miniplayer">
                <input id="player-miniplayer" type="checkbox" class="check" :checked="player.miniplayer" @change="set('miniplayer', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Live streams">
            <SettingRow label="Always open in theatre mode" description="Channel pages open in theatre mode. When off, the last choice is remembered." for="player-always-theatre">
                <input id="player-always-theatre" type="checkbox" class="check" :checked="player.always_theatre" @change="set('always_theatre', on($event))" />
            </SettingRow>
            <SettingRow label="Latency in the controls" description="Shows the delay to the broadcaster next to the volume; click it for video stats." for="player-latency-readout">
                <input id="player-latency-readout" type="checkbox" class="check" :checked="player.latency_readout" @change="set('latency_readout', on($event))" />
            </SettingRow>
            <SettingRow label="Restart when behind" description="If the stream stays further behind than the allowed delay, jump to live, and reload it if that does not help." for="player-auto-restart">
                <input id="player-auto-restart" type="checkbox" class="check" :checked="player.auto_restart" @change="set('auto_restart', on($event))" />
            </SettingRow>
            <SettingRow label="Allowed delay" for="player-restart-delay" :disabled="!player.auto_restart" :error="err('restart_delay')">
                <input id="player-restart-delay" :aria-invalid="!!err('restart_delay')" aria-describedby="player-restart-delay-error" type="range" min="10" max="120" step="5" :value="player.restart_delay" :disabled="!player.auto_restart" :class="rangeClass" :style="filled(player.restart_delay, 10, 120)" @input="set('restart_delay', num($event))" />
                <span :class="valueClass">{{ player.restart_delay }} s</span>
            </SettingRow>
            <SettingRow label="Stream start time" description="Show when the stream started when hovering the uptime." for="player-start-time">
                <input id="player-start-time" type="checkbox" class="check" :checked="player.start_time_tooltip" @change="set('start_time_tooltip', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Past broadcasts">
            <SettingRow label="Chapters on the playback bar" description="Split the bar where the category changes. The chapter names and the chapter list are always there." for="player-chapters-on-bar">
                <input id="player-chapters-on-bar" type="checkbox" class="check" :checked="player.chapters_on_bar" @change="set('chapters_on_bar', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Keyboard">
            <SettingRow label="Letter shortcuts" description="K plays or pauses, M mutes, F opens fullscreen, &lt; and &gt; change the speed. Turn off if voice control or another tool presses them by accident; Space and the arrow keys keep working." for="player-letter-shortcuts">
                <input id="player-letter-shortcuts" type="checkbox" class="check" :checked="player.letter_shortcuts" @change="set('letter_shortcuts', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Mouse">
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
                <input id="player-volume-step" :aria-invalid="!!err('volume_step')" aria-describedby="player-volume-step-error" type="range" min="1" max="20" step="1" :value="player.volume_step" :disabled="player.wheel_volume === 'off'" :class="rangeClass" :style="filled(player.volume_step, 1, 20)" @input="set('volume_step', num($event))" />
                <span :class="valueClass">{{ player.volume_step }}%</span>
            </SettingRow>
        </SettingsGroup>
    </SettingsSection>
</template>

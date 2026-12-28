<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsGroup from '@/components/settings/SettingsGroup.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import ColorField from '@/components/settings/ColorField.vue';
import TextField from '@/components/TextField.vue';
import RuleList from '@/components/settings/RuleList.vue';
import { filled } from '@/utils/slider';
import type { ChatPrefs } from '@/types';

/** The Chat section of Settings. Changes go into the page's form and are stored with the save bar. */
const props = defineProps<{ chat: ChatPrefs; /** Server errors, keyed like `chat.font_size`. */ errors: Record<string, string> }>();
const emit = defineEmits<{ change: [patch: Partial<ChatPrefs>]; /** Something is typed for a list but not added yet. */ unsaved: [value: boolean] }>();

function set<K extends keyof ChatPrefs>(key: K, value: ChatPrefs[K]) {
    emit('change', { [key]: value } as Partial<ChatPrefs>);
}

const on = (e: Event) => (e.target as HTMLInputElement).checked;
const num = (e: Event) => Number((e.target as HTMLInputElement).value);
const str = <T extends string>(e: Event) => (e.target as HTMLSelectElement).value as T;
const err = (key: keyof ChatPrefs) => props.errors[`chat.${key}`];

/** Badges of the last chat opened in this tab (ChatPanel stores them), for the badge picker. */
const BADGES_KEY = 'sr.chat.badges';
const knownBadges = ref<[string, string][]>(readBadges());
const pickedBadge = ref('');
const manualBadge = ref('');
function readBadges(): [string, string][] {
    try {
        const raw = JSON.parse(sessionStorage.getItem(BADGES_KEY) ?? '{}');
        return Object.entries(raw as Record<string, string>).filter(([k, v]) => typeof v === 'string' && /^[a-z0-9_-]+\/[A-Za-z0-9_.-]+$/.test(k)).sort();
    } catch {
        return [];
    }
}

/** The lists with a half typed entry. */
const typed = reactive<Record<string, boolean>>({});
const unsaved = computed(() => Object.values(typed).some(Boolean) || !!manualBadge.value.trim());
watch(unsaved, (value) => emit('unsaved', value));
onBeforeUnmount(() => emit('unsaved', false));

const selectClass = 'field max-w-full';
const rangeClass = 'slider w-36 min-w-0';
const valueClass = 'w-20 whitespace-nowrap text-right text-sm tabular-nums text-on-surface-variant';
</script>

<template>
    <SettingsSection id="chat" label="Chat" description="How chat looks on channel and video pages. These options follow your account to every device.">
        <SettingsGroup label="Text and lines">
            <SettingRow label="Font size" description="How large chat text is." for="chat-font-size" :error="err('font_size')">
                <input id="chat-font-size" :aria-invalid="!!err('font_size')" aria-describedby="chat-font-size-error" type="range" min="10" max="24" step="1" :value="chat.font_size" :class="rangeClass" :style="filled(chat.font_size, 10, 24)" @input="set('font_size', num($event))" />
                <span :class="valueClass">{{ chat.font_size }} px</span>
            </SettingRow>
            <SettingRow label="Line spacing" description="Space between chat lines." for="chat-line-spacing">
                <select id="chat-line-spacing" :class="selectClass" :value="chat.line_spacing" @change="set('line_spacing', str($event))">
                    <option value="compact">Compact</option>
                    <option value="default">Default</option>
                    <option value="comfortable">Comfortable</option>
                </select>
            </SettingRow>
            <SettingRow label="Message separators" description="A thin line between messages." for="chat-separators">
                <input id="chat-separators" type="checkbox" class="check" :checked="chat.separators" @change="set('separators', on($event))" />
            </SettingRow>
            <SettingRow label="Separator color" for="chat-separator-color" :disabled="!chat.separators" :error="err('separator_color')">
                <ColorField id="chat-separator-color" :aria-invalid="!!err('separator_color')" aria-describedby="chat-separator-color-error" :model-value="chat.separator_color" :disabled="!chat.separators" @update:model-value="set('separator_color', $event)" />
            </SettingRow>
            <SettingRow label="Alternating backgrounds" description="Every other message gets a background, for easier reading." for="chat-alternating">
                <input id="chat-alternating" type="checkbox" class="check" :checked="chat.alternating" @change="set('alternating', on($event))" />
            </SettingRow>
            <SettingRow label="Background color" for="chat-alternating-color" :disabled="!chat.alternating" :error="err('alternating_color')">
                <ColorField id="chat-alternating-color" :aria-invalid="!!err('alternating_color')" aria-describedby="chat-alternating-color-error" :model-value="chat.alternating_color" :disabled="!chat.alternating" @update:model-value="set('alternating_color', $event)" />
            </SettingRow>
            <SettingRow label="Hide scrollbar" description="Chat still scrolls with the wheel or touch." for="chat-hide-scrollbar">
                <input id="chat-hide-scrollbar" type="checkbox" class="check" :checked="chat.hide_scrollbar" @change="set('hide_scrollbar', on($event))" />
            </SettingRow>
            <SettingRow label="Newest messages on top" description="Reverses the chat so new messages appear at the top." for="chat-reverse">
                <input id="chat-reverse" type="checkbox" class="check" :checked="chat.reverse" @change="set('reverse', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Timestamps and names">
            <SettingRow label="Timestamps" description="Show when each message was sent." for="chat-timestamps">
                <select id="chat-timestamps" :class="selectClass" :value="chat.timestamps" @change="set('timestamps', str($event))">
                    <option value="hide">Hide</option>
                    <option value="show">Show</option>
                </select>
            </SettingRow>
            <SettingRow label="Show seconds" for="chat-timestamp-seconds" :disabled="chat.timestamps === 'hide'">
                <input id="chat-timestamp-seconds" type="checkbox" class="check" :checked="chat.timestamp_seconds" :disabled="chat.timestamps === 'hide'" @change="set('timestamp_seconds', on($event))" />
            </SettingRow>
            <SettingRow label="Time format" description="Browser default follows your language settings." for="chat-timestamp-format">
                <select id="chat-timestamp-format" :class="selectClass" :value="chat.timestamp_format" @change="set('timestamp_format', str($event))">
                    <option value="locale">Browser default</option>
                    <option value="12">12-hour</option>
                    <option value="24">24-hour</option>
                </select>
            </SettingRow>
            <SettingRow label="/me messages" description="How messages sent with /me are shown." for="chat-me-style">
                <select id="chat-me-style" :class="selectClass" :value="chat.me_style" @change="set('me_style', str($event))">
                    <option value="colored">Colored italic</option>
                    <option value="italic">Italic</option>
                    <option value="plain">Plain</option>
                </select>
            </SettingRow>
            <SettingRow label="Localized names" description="For names in another script: show the display name, both names, or the login." for="chat-localized-names">
                <select id="chat-localized-names" :class="selectClass" :value="chat.localized_names" @change="set('localized_names', str($event))">
                    <option value="display">Display name</option>
                    <option value="both">Both</option>
                    <option value="login">Login</option>
                </select>
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Emotes">
            <SettingRow label="Emote spacing" description="Space around emotes. Below zero, emotes overlap and lines stay shorter." for="chat-emote-spacing" :error="err('emote_spacing')">
                <input id="chat-emote-spacing" :aria-invalid="!!err('emote_spacing')" aria-describedby="chat-emote-spacing-error" type="range" min="-0.5" max="0.5" step="0.125" :value="chat.emote_spacing" :class="rangeClass" :style="filled(chat.emote_spacing, -0.5, 0.5)" @input="set('emote_spacing', num($event))" />
                <span :class="valueClass">{{ chat.emote_spacing }} rem</span>
            </SettingRow>
            <SettingRow label="Emote size" description="How large emotes are, as a multiple of their normal size." for="chat-emote-scale" :error="err('emote_scale')">
                <input id="chat-emote-scale" :aria-invalid="!!err('emote_scale')" aria-describedby="chat-emote-scale-error" type="range" min="0.5" max="3" step="0.25" :value="chat.emote_scale" :class="rangeClass" :style="filled(chat.emote_scale, 0.5, 3)" @input="set('emote_scale', num($event))" />
                <span :class="valueClass">{{ chat.emote_scale }}×</span>
            </SettingRow>
            <SettingRow label="Emote effects" description="Stack zero-width emotes on the emote before them, and apply FrankerFaceZ effects such as ffzSpin." for="chat-emote-effects">
                <input id="chat-emote-effects" type="checkbox" class="check" :checked="chat.emote_effects" @change="set('emote_effects', on($event))" />
            </SettingRow>
            <SettingRow label="Emote image format" description="Used for 7TV emotes in chats you open from now on." for="chat-emote-format">
                <select id="chat-emote-format" :class="selectClass" :value="chat.emote_format" @change="set('emote_format', str($event))">
                    <option value="webp">WEBP</option>
                    <option value="avif">AVIF (smaller, newer browsers)</option>
                </select>
            </SettingRow>
            <SettingRow label="Unlisted 7TV emotes" description="Emotes that 7TV has not approved for its public list." for="chat-unlisted-emotes">
                <select id="chat-unlisted-emotes" :class="selectClass" :value="chat.unlisted_emotes" @change="set('unlisted_emotes', str($event))">
                    <option value="show">Show</option>
                    <option value="blur">Blur until hovered</option>
                    <option value="hide">Show as text</option>
                </select>
            </SettingRow>
            <SettingRow label="Twitch GIFs" description="GIFs that viewers send from Twitch's GIF picker." for="chat-gif-mode">
                <select id="chat-gif-mode" :class="selectClass" :value="chat.gif_mode" @change="set('gif_mode', str($event))">
                    <option value="emote">Emote-sized</option>
                    <option value="full">Full size</option>
                    <option value="hidden">Hidden</option>
                </select>
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Shared Chat">
            <SettingRow label="Hide shared chat messages" description="Hide messages that come from other channels during a Shared Chat." for="chat-hide-shared">
                <input id="chat-hide-shared" type="checkbox" class="check" :checked="chat.hide_shared" @change="set('hide_shared', on($event))" />
            </SettingRow>
            <SettingRow label="Shared chat indicator" description="Show the source channel's avatar on those messages." for="chat-shared-indicator" :disabled="chat.hide_shared">
                <input id="chat-shared-indicator" type="checkbox" class="check" :checked="chat.shared_indicator" :disabled="chat.hide_shared" @change="set('shared_indicator', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Users and moderation">
            <SettingRow label="User card" description="Click a name to see the user's details and their messages in this session." for="chat-user-card">
                <input id="chat-user-card" type="checkbox" class="check" :checked="chat.user_card" @change="set('user_card', on($event))" />
            </SettingRow>
            <SettingRow label="Remember user messages" description="Keep recent messages per user in this tab for the user card." for="chat-store-messages" :disabled="!chat.user_card">
                <input id="chat-store-messages" type="checkbox" class="check" :checked="chat.store_user_messages" :disabled="!chat.user_card" @change="set('store_user_messages', on($event))" />
            </SettingRow>
            <SettingRow label="Highlight the open card's user" for="chat-highlight-card-user" :disabled="!chat.user_card">
                <input id="chat-highlight-card-user" type="checkbox" class="check" :checked="chat.highlight_card_user" :disabled="!chat.user_card" @change="set('highlight_card_user', on($event))" />
            </SettingRow>
            <SettingRow label="Mod log" description="A panel with recent timeouts, bans, deletions and moderator messages. Moderator names are not available." for="chat-mod-log">
                <input id="chat-mod-log" type="checkbox" class="check" :checked="chat.mod_log" @change="set('mod_log', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Badges">
            <SettingRow label="FrankerFaceZ badges" description="Shown after the Twitch badges." for="chat-badges-ffz">
                <input id="chat-badges-ffz" type="checkbox" class="check" :checked="chat.badges_ffz" @change="set('badges_ffz', on($event))" />
            </SettingRow>
            <SettingRow label="Chatterino badges" for="chat-badges-chatterino">
                <input id="chat-badges-chatterino" type="checkbox" class="check" :checked="chat.badges_chatterino" @change="set('badges_chatterino', on($event))" />
            </SettingRow>
            <SettingRow label="7TV badges" for="chat-badges-7tv">
                <input id="chat-badges-7tv" type="checkbox" class="check" :checked="chat.badges_7tv" @change="set('badges_7tv', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="7TV cosmetics">
            <SettingRow label="Name paints" description="Show 7TV name paints." for="chat-paints">
                <input id="chat-paints" type="checkbox" class="check" :checked="chat.paints" @change="set('paints', on($event))" />
            </SettingRow>
            <SettingRow label="Paint on localized names" description="Which name is painted when both are shown." for="chat-paint-name" :disabled="!chat.paints || chat.localized_names !== 'both'">
                <select id="chat-paint-name" :class="selectClass" :value="chat.paint_name" :disabled="!chat.paints || chat.localized_names !== 'both'" @change="set('paint_name', str($event))">
                    <option value="localized">Localized name</option>
                    <option value="login">Login</option>
                </select>
            </SettingRow>
            <SettingRow label="Paint shadows" description="Fewer shadows are easier on slow devices." for="chat-paint-shadows" :disabled="!chat.paints">
                <select id="chat-paint-shadows" :class="selectClass" :value="chat.paint_shadows" :disabled="!chat.paints" @change="set('paint_shadows', str($event))">
                    <option value="all">All</option>
                    <option value="one">First only</option>
                    <option value="none">None</option>
                </select>
            </SettingRow>
            <SettingRow label="7TV avatars" description="Show animated 7TV avatars on channel pages and user cards." for="chat-avatars-7tv">
                <input id="chat-avatars-7tv" type="checkbox" class="check" :checked="chat.avatars_7tv" @change="set('avatars_7tv', on($event))" />
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Filtering">
            <SettingRow label="Hide phrases" description="Hide messages that match your rules or an enabled preset." for="chat-phrase-hiding">
                <input id="chat-phrase-hiding" type="checkbox" class="check" :checked="chat.phrase_hiding" @change="set('phrase_hiding', on($event))" />
            </SettingRow>
            <SettingRow label="Preset: Drops spam" description="Hides messages that are only !drop, !drops or !claim." for="chat-preset-drops" :disabled="!chat.phrase_hiding">
                <input id="chat-preset-drops" type="checkbox" class="check" :checked="chat.preset_drops" :disabled="!chat.phrase_hiding" @change="set('preset_drops', on($event))" />
            </SettingRow>
            <SettingRow label="Preset: Chaos Mod" description="Hides messages that are only a number from 1 to 8." for="chat-preset-chaos" :disabled="!chat.phrase_hiding">
                <input id="chat-preset-chaos" type="checkbox" class="check" :checked="chat.preset_chaos" :disabled="!chat.phrase_hiding" @change="set('preset_chaos', on($event))" />
            </SettingRow>
            <RuleList
                :model-value="chat.phrase_rules"
                field="pattern"
                toggle
                label="Hide rules"
                entry-label="Word or phrase"
                :errors="errors"
                path="chat.phrase_rules"
                @unsaved="typed['chat.phrase_rules'] = $event"
                @update:model-value="set('phrase_rules', $event as ChatPrefs['phrase_rules'])"
            />
        </SettingsGroup>
        <SettingsGroup label="Deleted messages">
            <SettingRow label="Deleted messages" description="How messages removed by moderators, timeouts and bans are shown." for="chat-deleted-style">
                <select id="chat-deleted-style" :class="selectClass" :value="chat.deleted_style" @change="set('deleted_style', str($event))">
                    <option value="delete">Remove</option>
                    <option value="hidden">Replace with "message deleted"</option>
                    <option value="dimmed">Dim</option>
                    <option value="strikethrough">Strike through</option>
                    <option value="keep">Keep as is</option>
                </select>
            </SettingRow>
        </SettingsGroup>
        <SettingsGroup label="Highlights">
            <SettingRow label="Highlights" description="Color messages by phrase, badge or user." for="chat-highlights">
                <input id="chat-highlights" type="checkbox" class="check" :checked="chat.highlights" @change="set('highlights', on($event))" />
            </SettingRow>
            <RuleList
                :model-value="chat.highlight_phrases"
                field="pattern"
                color
                label="Phrases"
                entry-label="Word or phrase"
                :errors="errors"
                path="chat.highlight_phrases"
                @unsaved="typed['chat.highlight_phrases'] = $event"
                @update:model-value="set('highlight_phrases', $event as ChatPrefs['highlight_phrases'])"
            />
            <RuleList
                :model-value="chat.highlight_badges"
                field="badge"
                color
                label="Badges"
                :errors="errors"
                path="chat.highlight_badges"
                @update:model-value="set('highlight_badges', $event as ChatPrefs['highlight_badges'])"
            >
                <template #add="{ add }">
                    <div class="flex max-w-full flex-col gap-3 sm:items-end">
                        <div class="flex max-w-full items-center gap-2">
                            <TextField as="select" v-model="pickedBadge" label="Badge to highlight" class="w-56 min-w-0" :disabled="!knownBadges.length">
                                <option value="" disabled>{{ knownBadges.length ? 'Pick a badge' : 'Open a chat first' }}</option>
                                <option v-for="[key] in knownBadges" :key="key" :value="key">{{ key }}</option>
                            </TextField>
                            <button type="button" class="btn btn-tonal" :disabled="!pickedBadge" @click="add(pickedBadge); pickedBadge = ''">Add badge</button>
                        </div>
                        <div class="flex max-w-full items-center gap-2">
                            <TextField v-model="manualBadge" label="Badge as set/version" placeholder="subscriber/12" class="w-56 min-w-0" @keydown.enter.prevent="add(manualBadge); manualBadge = ''" />
                            <button type="button" class="btn btn-tonal" @click="add(manualBadge); manualBadge = ''">Add manually</button>
                        </div>
                    </div>
                </template>
            </RuleList>
            <RuleList
                :model-value="chat.highlight_users"
                field="login"
                color
                label="Users"
                entry-label="Login"
                :errors="errors"
                path="chat.highlight_users"
                @unsaved="typed['chat.highlight_users'] = $event"
                @update:model-value="set('highlight_users', $event as ChatPrefs['highlight_users'])"
            />
        </SettingsGroup>
    </SettingsSection>
</template>

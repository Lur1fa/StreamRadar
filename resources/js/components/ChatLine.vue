<script setup lang="ts">
import { computed, ref } from 'vue';
import { tokenize } from '@/utils/chat';
import { effectStyle, FX } from '@/utils/emoteEffects';
import { formatTimestamp, nameParts } from '@/utils/chatFormat';
import { paintStyle } from '@/utils/paint';
import { DARK_BACKGROUND, LIGHT_BACKGROUND, PAINT_CONTRAST, readableColor } from '@/utils/readableColor';
import { paintById } from '@/composables/usePaints';
import { personalEmotes } from '@/composables/usePersonalEmotes';
import { usePrefs } from '@/composables/usePrefs';
import { isDark } from '@/composables/useTheme';
import type { ChatMessage, ChatRoom, EmoteEntry } from '@/types';

type Body = Omit<ChatMessage, 'type' | 'channel'>;

const props = defineProps<{
    message: Body;
    badges: Map<string, string>;
    emotes: Map<string, EmoteEntry>;
    /** Gets the alternating background (every other message, when that option is on). */
    alt?: boolean;
    /** Removed by a moderator, a timeout or a ban; shown as the deleted-message option says. */
    deleted?: boolean;
    /** Color of the first matching highlight rule, or of the open card's user: a hex or CSS color. */
    highlight?: string | null;
    /** The other channel a Shared Chat message comes from. */
    source?: ChatRoom;
    /** The name is a button that opens the user card. */
    clickable?: boolean;
    /** This line's name takes part in the Tab order; arrow keys reach the others. */
    tabbable?: boolean;
}>();

const emit = defineEmits<{ 'open-user': [badges: { key: string; title: string; url: string; color?: string }[]] }>();

const { chat } = usePrefs();

/** The person's own 7TV emotes come before the channel's. */
const emoteLookup = computed(() => {
    const own = personalEmotes[chat.value?.emote_format ?? 'webp'](props.message.emote_set);
    return own ? { get: (name: string) => own.get(name) ?? props.emotes.get(name) } : props.emotes;
});
const tokens = computed(() =>
    tokenize(
        props.message.text,
        props.message.emotes,
        emoteLookup.value,
        { effects: chat.value?.emote_effects ?? true, unlisted: chat.value?.unlisted_emotes ?? 'show' },
        chat.value?.gif_mode === 'hidden' ? [] : props.message.gifs,
    ),
);
/** Both sizes at the density they have at the chosen emote size, so large emotes stay sharp. */
function srcset(e: { url: string; url2: string | null }): string | undefined {
    const scale = chat.value?.emote_scale ?? 1;
    return e.url2 ? `${e.url} ${1 / scale}x, ${e.url2} ${2 / scale}x` : undefined;
}
/** ffzW: twice as wide, which needs the image's own proportions. */
function widen(e: Event, fx: number) {
    const img = e.target as HTMLImageElement;
    if ((fx & FX.wide) !== 0 && img.naturalHeight > 0) img.style.aspectRatio = String((2 * img.naturalWidth) / img.naturalHeight);
}
const blurClass = (e: { unlisted: boolean }) => (e.unlisted && chat.value?.unlisted_emotes === 'blur' ? 'blur-sm hover:blur-none' : '');
const extraBadges = computed(() =>
    (props.message.extra_badges ?? []).filter((b) => (b.key.startsWith('ffz:') ? chat.value?.badges_ffz : b.key.startsWith('7tv:') ? chat.value?.badges_7tv : chat.value?.badges_chatterino) ?? true),
);
/** "sub-gifter" as "Sub gifter". */
const badgeName = (set: string) => set.charAt(0).toUpperCase() + set.slice(1).replace(/[-_]/g, ' ');
const badgeUrls = computed(() =>
    props.message.badges
        .map((b) => ({ key: `${b.set}/${b.version}`, title: badgeName(b.set), url: props.badges.get(`${b.set}/${b.version}`) }))
        .filter((b): b is { key: string; title: string; url: string } => !!b.url),
);
const background = computed(() => (isDark.value ? DARK_BACKGROUND : LIGHT_BACKGROUND));
/** The person's Twitch color, darker or lighter when it could not be read on the background. */
const color = computed(() => (props.message.color && /^#[0-9a-fA-F]{3,8}$/.test(props.message.color) ? readableColor(props.message.color, background.value) : undefined));
/** The name's parts, each with its style: the 7TV paint or the Twitch color. */
const names = computed(() => {
    const paint = chat.value?.paints ? paintById(props.message.paint) : null;
    const painted = paint ? paintStyle(paint, chat.value?.paint_shadows ?? 'all', color.value, (c) => readableColor(c, background.value, PAINT_CONTRAST)) : { color: color.value };
    return nameParts(props.message.name, props.message.login, chat.value?.localized_names ?? 'display', chat.value?.paint_name ?? 'localized')
        .map((p) => ({ text: p.text, style: p.painted ? painted : { color: color.value } }));
});
const time = computed(() => {
    const c = chat.value;
    if (!c || c.timestamps !== 'show' || !props.message.ts) return null;
    return formatTimestamp(props.message.ts, c.timestamp_format, c.timestamp_seconds);
});
const deletedStyle = computed(() => (props.deleted ? (chat.value?.deleted_style ?? 'delete') : null));
const revealed = ref(false);
const highlightStyle = computed(() => {
    // A rule's color can have an alpha value, which is left out.
    const highlight = props.highlight?.replace(/^(#.{6}).*/, '$1');
    return highlight ? { borderLeft: `3px solid ${highlight}`, backgroundColor: `color-mix(in srgb, ${highlight} 20%, transparent)` } : undefined;
});

/** /me text: colored italic (as Twitch), italic only, or like any other message. */
const meStyle = computed(() => (props.message.action ? (chat.value?.me_style ?? 'colored') : null));
</script>

<template>
    <div
        data-chat-line
        :data-alt="alt ? '' : undefined"
        :class="['px-2 break-words text-gray-800 dark:text-zinc-200', deletedStyle === 'dimmed' ? 'opacity-50' : '', deletedStyle === 'strikethrough' ? 'line-through' : '']"
        :style="highlightStyle"
    >
        <div v-if="message.reply" class="text-xs text-gray-500 dark:text-zinc-400 truncate">
            Replying to @{{ message.reply.login }}: {{ message.reply.text }}
        </div>
        <span v-if="time" class="mr-1.5 text-xs tabular-nums text-gray-500 dark:text-zinc-400">{{ time }}</span>
        <img
            v-if="source?.avatar"
            data-shared-source
            :src="source.avatar"
            :alt="`From ${source.display_name}`"
            :title="`From ${source.display_name}`"
            width="16"
            height="16"
            class="inline-block w-4 h-4 mr-1 rounded-full align-middle"
        />
        <img
            v-for="b in badgeUrls"
            :key="b.key"
            :src="b.url"
            :alt="b.title"
            :title="b.title"
            width="18"
            height="18"
            class="inline-block w-[18px] h-[18px] mr-1 align-middle"
        />
        <img
            v-for="b in extraBadges"
            :key="b.key"
            data-extra-badge
            :src="b.url"
            :alt="b.title"
            :title="b.title"
            width="18"
            height="18"
            class="inline-block w-[18px] h-[18px] mr-1 rounded-sm align-middle"
            :style="{ backgroundColor: b.color }"
        />
        <button
            v-if="clickable"
            type="button"
            data-chat-name
            :tabindex="tabbable ? 0 : -1"
            class="inline font-semibold break-words text-left rounded hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500"
            :style="{ color }"
            @click="emit('open-user', [...badgeUrls, ...extraBadges])"
        ><span v-for="(n, i) in names" :key="i" :style="n.style">{{ n.text }}</span></button><span v-else class="font-semibold"><span v-for="(n, i) in names" :key="i" :style="n.style">{{ n.text }}</span></span><span v-if="!message.action">: </span><template v-else>{{ ' ' }}</template>
        <button
            v-if="deletedStyle === 'hidden' && !revealed"
            type="button"
            class="italic text-gray-500 dark:text-zinc-400 hover:underline"
            title="Show the deleted message"
            @click="revealed = true"
        >message deleted</button>
        <span v-else :class="meStyle === 'colored' || meStyle === 'italic' ? 'italic' : ''" :style="meStyle === 'colored' ? { color } : undefined"><template v-for="(t, i) in tokens" :key="i"><img
                    v-if="t.kind === 'emote' && !t.overlays.length"
                    data-emote
                    :src="t.url"
                    :srcset="srcset(t)"
                    :alt="t.name"
                    :title="t.name"
                    :class="['inline-block max-w-none align-middle', blurClass(t)]"
                    :style="effectStyle(t.fx)"
                    @load="widen($event, t.fx)"
                /><span
                    v-else-if="t.kind === 'emote'"
                    data-emote-stack
                    :title="[t, ...t.overlays].map((e) => e.name).join(' ')"
                    :class="['inline-grid place-items-center align-middle', blurClass(t)]"
                    :style="effectStyle(t.fx)"
                ><img
                        v-for="(e, j) in [t, ...t.overlays]"
                        :key="j"
                        data-emote
                        :src="e.url"
                        :srcset="srcset(e)"
                        :alt="e.name"
                        class="max-w-none [grid-area:1/1]"
                        @load="widen($event, j === 0 ? t.fx : 0)"
                    /></span><img
                    v-else-if="t.kind === 'gif'"
                    data-gif
                    :data-emote="chat?.gif_mode === 'full' ? undefined : ''"
                    :src="t.url"
                    :alt="t.name"
                    :title="t.name"
                    :class="chat?.gif_mode === 'full' ? 'block h-40 max-w-full my-1 rounded object-contain object-left' : 'inline-block max-w-full object-contain align-middle'"
                /><template v-else>{{ t.value }}</template></template></span>
    </div>
</template>

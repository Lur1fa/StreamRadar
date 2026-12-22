<script setup lang="ts">
import { computed, type Component } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { ExternalLink, ShieldBan, UserMinus, UserPlus, Pin, PinOff } from 'lucide-vue-next';
import { channelUrl } from '@/utils';

/**
 * Pin, open, follow/unfollow and blacklist buttons of a stream. `labelled`
 * shows text buttons (card view); otherwise icons with tooltips and aria-labels (compact rows).
 */
const props = defineProps<{
    login: string;
    isPinned?: boolean;
    /** Offers Pin; only the radar's lists keep pins. */
    pinnable?: boolean;
    isTrackedChannel?: boolean;
    labelled?: boolean;
}>();

const emit = defineEmits<{
    togglePin: [login: string];
}>();

interface Action {
    key: string;
    icon: Component;
    label: string;
    tooltip: string;
    href?: string;
    /** An in-app page: an Inertia link instead of a new tab. */
    inApp?: boolean;
    run?: () => void;
    /** Hover colour of the icon button. */
    iconClass: string;
    /** Colours of the labelled button. */
    labelledClass: string;
}

const neutral = 'text-gray-500 hover:bg-gray-50 dark:text-zinc-400 dark:hover:bg-zinc-800';
const post = (url: string, data: Record<string, string>) => router.post(url, data, { preserveScroll: true });

const actions = computed<Action[]>(() => [
    ...(props.pinnable ? [{
        key: 'pin',
        icon: props.isPinned ? PinOff : Pin,
        label: props.isPinned ? 'Unpin' : 'Pin',
        tooltip: props.isPinned ? 'Unpin' : 'Pin',
        run: () => emit('togglePin', props.login),
        iconClass: 'hover:text-amber-600 dark:hover:text-amber-500',
        labelledClass: props.isPinned ? 'text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-500/10' : neutral,
    }] : []),
    {
        key: 'open',
        icon: ExternalLink,
        label: 'Watch',
        tooltip: 'Watch here',
        href: channelUrl(props.login),
        inApp: true,
        iconClass: 'hover:text-purple-500 dark:hover:text-purple-400',
        labelledClass: 'text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10',
    },
    ...(props.isTrackedChannel
        ? [{
            key: 'untrack',
            icon: UserMinus,
            label: 'Unfollow',
            tooltip: 'Unfollow channel',
            run: () => router.delete(`/tracking/channels/by-login/${encodeURIComponent(props.login)}`, { preserveScroll: true }),
            iconClass: 'hover:text-orange-500',
            labelledClass: `${neutral} hover:text-orange-600 dark:hover:text-orange-400`,
        }]
        : [{
            key: 'track',
            icon: UserPlus,
            label: 'Follow',
            tooltip: 'Follow channel',
            run: () => post('/tracking/channels', { user_login: props.login }),
            iconClass: 'hover:text-green-500',
            labelledClass: `${neutral} hover:text-green-600 dark:hover:text-green-400`,
        }, {
            key: 'block',
            icon: ShieldBan,
            label: 'Block',
            tooltip: 'Block',
            run: () => post('/blacklist', { type: 'channel', value: props.login }),
            iconClass: 'hover:text-red-500',
            labelledClass: `${neutral} hover:text-red-600 dark:hover:text-red-400`,
        }]),
]);
</script>

<template>
    <div :class="['flex items-center gap-1 transition-opacity [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover:opacity-100 [@media(hover:hover)]:group-has-focus-visible:opacity-100', labelled && 'mt-2 pt-2 border-t border-gray-100/60 dark:border-zinc-800/60']">
        <component
            :is="action.inApp ? Link : action.href ? 'a' : 'button'"
            v-for="action in actions"
            :key="action.key"
            :href="action.href"
            :target="action.href && !action.inApp ? '_blank' : undefined"
            :rel="action.href && !action.inApp ? 'noopener noreferrer' : undefined"
            :type="action.href ? undefined : 'button'"
            v-tooltip="labelled ? null : action.tooltip"
            :aria-label="labelled ? `${action.label} ${login}` : `${action.tooltip} (${login})`"
            :class="labelled
                ? ['flex items-center gap-1 px-2 py-1 text-xs font-medium rounded-md transition-colors', action.labelledClass]
                : ['p-1 text-gray-500 dark:text-zinc-400', action.iconClass]"
            @click="action.run?.()"
        >
            <component :is="action.icon" aria-hidden="true" :class="labelled ? 'w-3.5 h-3.5' : 'w-4 h-4'" />
            <template v-if="labelled">{{ action.label }}</template>
        </component>
    </div>
</template>

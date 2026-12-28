<script setup lang="ts">
import { computed } from 'vue';
import { AlertTriangle, BellOff, CirclePause, Copy, EllipsisVertical, Pencil, Trash2 } from '@/icons';
import ToggleSwitch from '@/components/settings/ToggleSwitch.vue';
import { iconButton } from '@/components/alerts/styles';
import PopupTransition from '@/components/PopupTransition.vue';
import { useMenu } from '@/composables/useMenu';
import { destinationChannels, relativeTime } from '@/utils';
import { describeExclude, describeOnlyIf, describeTrigger, describeWhere } from '@/utils/alertRules';
import type { AlertRule, Category } from '@/types';

/** An alert rule in the list, as sentences. The default slot holds its edit form. */
const props = defineProps<{ rule: AlertRule; categories: Category[]; channels: ReturnType<typeof destinationChannels>; now: number; editing: boolean }>();
const emit = defineEmits<{ edit: []; toggle: []; duplicate: []; delete: [] }>();

const sentTo = computed(() => props.channels.filter((c) => props.rule[c.flag]));
const onlyIf = computed(() => describeOnlyIf(props.rule));
const notIf = computed(() => describeExclude(props.rule.exclude));

const lost = computed(() => typeof props.rule.lost_category === 'string');

const { open, up, root, button, panel, toggle, pick, onButtonKey, onPanelKey } = useMenu();

const on = computed(() => props.rule.is_active && !lost.value);
const strong = computed(() => ['font-medium', on.value && 'text-on-surface']);
const item = 'menu-item';
</script>

<template>
    <article class="card">
        <!-- On a phone the text goes below the switch and the buttons. -->
        <div class="flex items-center gap-x-4 gap-y-2 p-4 max-sm:flex-wrap sm:items-start sm:p-5">
            <ToggleSwitch :model-value="on" :disabled="lost" :aria-label="`${rule.name}: on`" class="sm:mt-0.5" @update:model-value="emit('toggle')" />
            <div class="min-w-0 space-y-1 max-sm:order-1 max-sm:basis-full sm:flex-1 text-sm break-words text-on-surface-variant">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <h2 :class="['type-title', on && 'text-on-surface']">{{ rule.name }}</h2>
                    <span v-if="!on" class="tag">Paused</span>
                </div>
                <p><span :class="strong">{{ rule.streamer_login ? `@${rule.streamer_login}` : 'Anyone' }}</span> {{ describeTrigger(rule) }} in <span :class="strong">{{ describeWhere(rule, categories) }}</span></p>
                <p v-if="lost" class="flex items-start gap-1.5 text-tertiary"><CirclePause aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0" /><span class="min-w-0">You don’t follow its only category anymore. <button type="button" class="font-medium underline" @click="emit('edit')">Choose where it applies</button></span></p>
                <p v-if="onlyIf">Only if {{ onlyIf }}</p>
                <p v-if="notIf" class="flex items-start gap-1.5"><BellOff aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0 text-error" /><span class="min-w-0">Not if {{ notIf }}</span></p>
                <p class="flex flex-wrap items-center gap-x-2 gap-y-1 pt-1 text-xs">
                    <span v-for="c in sentTo" :key="c.flag" class="tag">{{ c.label }}</span>
                    <span v-if="!sentTo.length" class="inline-flex items-center gap-1 font-medium text-error"><AlertTriangle aria-hidden="true" class="h-3.5 w-3.5" />Sent nowhere: choose a destination</span>
                    <span>{{ rule.latest_tracking ? `Last alert ${relativeTime(rule.latest_tracking.triggered_at, now, { month: 'short', day: 'numeric' })}` : 'No alerts yet' }}</span>
                    <span v-if="rule.silenced_count">{{ rule.silenced_count.toLocaleString() }} {{ rule.silenced_count === 1 ? 'stream' : 'streams' }} kept quiet by “Not if”</span>
                </p>
            </div>
            <div ref="root" class="relative ml-auto flex shrink-0 gap-2">
                <button type="button" :class="iconButton" :data-edit="rule.id" v-tooltip="'Edit'" :aria-label="`Edit ${rule.name}`" :aria-expanded="editing" @click="emit('edit')"><Pencil /></button>
                <button ref="button" type="button" :class="iconButton" v-tooltip="'More actions'" :aria-label="`More actions for ${rule.name}`" aria-haspopup="menu" :aria-expanded="open" @click="toggle" @keydown="onButtonKey"><EllipsisVertical /></button>
                <PopupTransition>
                    <div v-if="open" ref="panel" role="menu" :class="['absolute right-0 z-20 menu w-48', up ? 'bottom-10 [--from:0.5rem]' : 'top-10']" @keydown="onPanelKey">
                        <button type="button" role="menuitem" :class="item" @click="pick(() => emit('duplicate'))"><Copy />Duplicate</button>
                        <slot name="menu" :item="item" :pick="pick" />
                        <button type="button" role="menuitem" :class="[item, 'text-error']" @click="pick(() => emit('delete'))"><Trash2 />Delete</button>
                    </div>
                </PopupTransition>
            </div>
        </div>
        <div v-if="editing" class="border-t border-outline-variant"><slot /></div>
    </article>
</template>

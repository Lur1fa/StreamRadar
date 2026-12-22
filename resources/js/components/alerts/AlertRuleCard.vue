<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { AlertTriangle, BellOff, CirclePause, Copy, EllipsisVertical, Pencil, Trash2 } from 'lucide-vue-next';
import ToggleSwitch from '@/components/settings/ToggleSwitch.vue';
import { iconButton } from '@/components/alerts/styles';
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

const open = ref(false);
const root = ref<HTMLElement | null>(null);
const button = ref<HTMLButtonElement | null>(null);
const panel = ref<HTMLElement | null>(null);

async function toggleMenu() {
    open.value = !open.value;
    if (!open.value) return;
    await nextTick();
    panel.value?.querySelector<HTMLElement>('button')?.focus();
}

function pick(action: () => void) {
    open.value = false;
    button.value?.focus();
    action();
}

function onMenuKey(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        open.value = false;
        button.value?.focus();
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const items = Array.from(panel.value?.querySelectorAll<HTMLElement>('button') ?? []);
        const i = items.indexOf(document.activeElement as HTMLElement);
        items[(i + (event.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length]?.focus();
    }
}

function onDocPointer(event: MouseEvent) {
    if (open.value && !root.value?.contains(event.target as Node)) open.value = false;
}
onMounted(() => document.addEventListener('mousedown', onDocPointer));
onBeforeUnmount(() => document.removeEventListener('mousedown', onDocPointer));

const strong = 'font-medium text-gray-800 dark:text-zinc-200';
const item = 'flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-700 dark:text-zinc-300 hover:bg-gray-100 focus:bg-gray-100 dark:hover:bg-zinc-800 dark:focus:bg-zinc-800 outline-none';
</script>

<template>
    <article class="bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none">
        <div class="flex items-start gap-4 p-4">
            <ToggleSwitch :model-value="rule.is_active && !lost" :disabled="lost" :aria-label="`${rule.name}: on`" class="mt-0.5" @update:model-value="emit('toggle')" />
            <div :class="['min-w-0 flex-1 space-y-1 text-sm text-gray-600 dark:text-zinc-400 break-words', !rule.is_active && 'opacity-60']">
                <h2 class="font-semibold text-gray-900 dark:text-white">{{ rule.name }}</h2>
                <p><span :class="strong">{{ rule.streamer_login ? `@${rule.streamer_login}` : 'Anyone' }}</span> {{ describeTrigger(rule) }} in <span :class="strong">{{ describeWhere(rule, categories) }}</span></p>
                <p v-if="lost" class="flex items-start gap-1.5 text-amber-700 dark:text-amber-400"><CirclePause aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0" /><span class="min-w-0">Paused: you don’t follow its only category anymore. <button type="button" class="font-medium underline" @click="emit('edit')">Choose where it applies</button></span></p>
                <p v-if="onlyIf">Only if {{ onlyIf }}</p>
                <p v-if="notIf" class="flex items-start gap-1.5 text-red-700 dark:text-red-400"><BellOff aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0" /><span class="min-w-0">Not if {{ notIf }}</span></p>
                <p class="flex flex-wrap gap-x-3 pt-0.5 text-xs text-gray-500 dark:text-zinc-400">
                    <span v-for="c in sentTo" :key="c.flag" :class="['font-medium', c.text]">{{ c.label }}</span>
                    <span v-if="!sentTo.length" class="inline-flex items-center gap-1 font-medium text-red-700 dark:text-red-400"><AlertTriangle aria-hidden="true" class="h-3.5 w-3.5" />Sent nowhere: choose a destination</span>
                    <span>{{ rule.latest_tracking ? `Last alert ${relativeTime(rule.latest_tracking.triggered_at, now, { month: 'short', day: 'numeric' })}` : 'No alerts yet' }}</span>
                </p>
            </div>
            <div ref="root" class="relative flex shrink-0">
                <button type="button" :class="iconButton" :data-edit="rule.id" :aria-label="`Edit ${rule.name}`" :aria-expanded="editing" @click="emit('edit')"><Pencil class="w-4 h-4" /></button>
                <button ref="button" type="button" :class="iconButton" :aria-label="`More actions for ${rule.name}`" aria-haspopup="menu" :aria-expanded="open" @click="toggleMenu"><EllipsisVertical class="w-4 h-4" /></button>
                <div v-if="open" ref="panel" role="menu" class="absolute right-0 top-10 z-20 w-44 overflow-hidden rounded-xl bg-white dark:bg-zinc-900 py-1 shadow-lg ring-1 ring-black/5 dark:ring-white/10" @keydown="onMenuKey" @keydown.tab="open = false">
                    <button type="button" role="menuitem" :class="item" @click="pick(() => emit('duplicate'))"><Copy class="w-4 h-4" />Duplicate</button>
                    <slot name="menu" :item="item" :pick="pick" />
                    <button type="button" role="menuitem" :class="[item, 'text-red-600! dark:text-red-400!']" @click="pick(() => emit('delete'))"><Trash2 class="w-4 h-4" />Delete</button>
                </div>
            </div>
        </div>
        <div v-if="editing" class="border-t border-gray-100 dark:border-zinc-800"><slot /></div>
    </article>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import { BellOff, ListPlus, Pencil, Plus, Trash2 } from 'lucide-vue-next';
import { iconButton, pillButton } from '@/components/alerts/styles';
import { destinationChannels } from '@/utils';
import { describeExclude, describeOnlyIf, describeTrigger, describeWhere } from '@/utils/alertRules';
import type { AlertPreset, AlertRule, Category } from '@/types';

/** A preset in the list, as sentences. The default slot holds its edit form. */
const props = defineProps<{ preset: AlertPreset; categories: Category[]; channels: ReturnType<typeof destinationChannels>; editing: boolean; /** There are rules to add it to. */ canApply: boolean }>();
const emit = defineEmits<{ use: []; apply: []; edit: []; delete: [] }>();

const lines = computed(() => {
    const { when, only_if: onlyIf, dont_alert: dontAlert, send_to: sendTo, notification } = props.preset.parts;
    // Without either key (its categories weren't known when it was imported), it says nothing about them.
    const where = when && ('category_ids' in when || 'category_tags' in when) ? ` in ${describeWhere(when as AlertRule, props.categories)}` : '';
    return {
        when: when && `When someone ${describeTrigger(when as AlertRule)}${where}`,
        onlyIf: onlyIf && (describeOnlyIf(onlyIf as AlertRule) ? `Only if ${describeOnlyIf(onlyIf as AlertRule)}` : 'No “Only if” conditions'),
        notIf: dontAlert && (describeExclude(dontAlert.exclude ?? null) ? `Not if ${describeExclude(dontAlert.exclude ?? null)}` : 'No “Don’t alert if” entries'),
        sendTo: sendTo && `Send to ${props.channels.filter((c) => sendTo[c.flag]).map((c) => c.label).join(', ') || 'nothing'}`,
        notification: notification && (notification.notification_template ? 'Custom notification' : 'Built-in notification'),
    };
});
</script>

<template>
    <article class="bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none">
        <div class="flex flex-wrap items-start gap-x-4 gap-y-3 p-4">
            <div class="min-w-0 flex-1 basis-64 space-y-1 text-sm text-gray-600 dark:text-zinc-400 break-words">
                <h3 class="font-semibold text-gray-900 dark:text-white">{{ preset.name }}</h3>
                <p v-if="lines.when">{{ lines.when }}</p>
                <p v-if="lines.onlyIf">{{ lines.onlyIf }}</p>
                <p v-if="lines.notIf" class="flex items-start gap-1.5 text-red-700 dark:text-red-400"><BellOff aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0" /><span class="min-w-0">{{ lines.notIf }}</span></p>
                <p v-if="lines.sendTo">{{ lines.sendTo }}</p>
                <p v-if="lines.notification">{{ lines.notification }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" :class="pillButton" :aria-label="`New alert with ${preset.name}`" @click="emit('use')"><Plus class="h-3.5 w-3.5" />New alert</button>
                <button v-if="canApply" type="button" :class="pillButton" :aria-label="`Add ${preset.name} to rules`" @click="emit('apply')"><ListPlus class="h-3.5 w-3.5" />Add to rules</button>
                <span class="flex">
                    <button type="button" :class="iconButton" :data-edit="`preset-${preset.id}`" :aria-label="`Edit ${preset.name}`" :aria-expanded="editing" @click="emit('edit')"><Pencil class="h-4 w-4" /></button>
                    <button type="button" :class="iconButton" :aria-label="`Delete ${preset.name}`" @click="emit('delete')"><Trash2 class="h-4 w-4" /></button>
                </span>
            </div>
        </div>
        <div v-if="editing" class="border-t border-gray-100 dark:border-zinc-800"><slot /></div>
    </article>
</template>

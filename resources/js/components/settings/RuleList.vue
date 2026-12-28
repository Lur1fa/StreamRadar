<script setup lang="ts">
import { ref, useId, watch } from 'vue';
import { Plus, Trash2 } from '@/icons';
import FieldError from '@/components/FieldError.vue';
import TextField from '@/components/TextField.vue';
import ColorField from '@/components/settings/ColorField.vue';
import { errorFor } from '@/utils/errors';
import { ruleError } from '@/utils/chatRules';
import { loginFrom } from '@/utils/login';

type Item = Record<string, any>;

/**
 * A list of chat rules: phrase rules, or highlights by phrase, badge or user. `field` is the
 * entry's main text; phrase entries also get the regex, case and whole-word checkboxes.
 */
const props = defineProps<{
    modelValue: Item[];
    field: 'pattern' | 'badge' | 'login';
    /** Entries have an on/off checkbox. */
    toggle?: boolean;
    /** Entries have a color. */
    color?: boolean;
    label: string;
    /** Names the field for a new entry. */
    entryLabel?: string;
    /** Server errors, keyed like `chat.phrase_rules.0.pattern`. */
    errors: Record<string, string>;
    path: string;
}>();
const emit = defineEmits<{ 'update:modelValue': [items: Item[]]; /** A new entry is typed but not added yet. */ unsaved: [value: boolean] }>();

const draft = ref('');
watch(() => !!draft.value.trim(), (value) => emit('unsaved', value));
const DEFAULT_COLOR = '#9147ff';
const isPhrase = () => props.field === 'pattern';

function blank(value: string): Item {
    const item: Item = { [props.field]: value };
    if (isPhrase()) Object.assign(item, { regex: false, case: false, whole_word: true });
    if (props.toggle) item.enabled = true;
    if (props.color) item.color = DEFAULT_COLOR;
    return item;
}

function normalise(value: string): string {
    return props.field === 'login' ? loginFrom(value) : props.field === 'badge' ? value.trim() : value;
}

const VALID: Record<string, RegExp> = { badge: /^[a-z0-9_-]+\/[A-Za-z0-9_.-]+$/, login: /^[a-z0-9_]{1,25}$/ };
const invalid = ref('');

function valid(v: string): boolean {
    const ok = v !== '' && (VALID[props.field]?.test(v) ?? v.length <= 200);
    invalid.value = ok || v === '' ? '' : props.field === 'badge' ? 'Type a badge as set/version, like subscriber/12.' : props.field === 'login' ? 'Type a Twitch login.' : 'Use at most 200 characters.';
    return ok;
}

function add(value = draft.value) {
    const v = normalise(value);
    if (!valid(v) || props.modelValue.some((i) => i[props.field] === v)) return;
    emit('update:modelValue', [...props.modelValue, blank(v)]);
    draft.value = '';
}

function update(index: number, patch: Item) {
    emit('update:modelValue', props.modelValue.map((item, i) => (i === index ? { ...item, ...patch } : item)));
}

function setText(index: number, e: Event) {
    const input = e.target as HTMLInputElement;
    const v = normalise(input.value);
    if (!valid(v)) input.value = props.modelValue[index][props.field];
    else update(index, { [props.field]: v });
}

function remove(index: number) {
    emit('update:modelValue', props.modelValue.filter((_, i) => i !== index));
}

function error(index: number, item: Item): string | undefined {
    const server = errorFor(props.errors, `${props.path}.${index}`);
    if (server) return server;
    return isPhrase() && item.regex ? (ruleError(item as never) ?? undefined) : undefined;
}

const uid = useId();
defineExpose({ add });

const inputClass = 'field';
const checkClass = 'inline-flex min-h-8 cursor-pointer items-center gap-2 text-sm text-on-surface-variant';
</script>

<template>
    <div :data-field="path" class="space-y-3 px-4 py-3 sm:px-5">
        <div class="flex flex-wrap items-center gap-2">
            <span class="basis-full type-title sm:flex-1 sm:basis-0">{{ label }}</span>
            <slot name="add" :add="add">
                <TextField v-model="draft" :label="entryLabel ?? ''" :aria-label="`${entryLabel}, new in ${label}`" :aria-invalid="!!invalid" :aria-describedby="`${uid}-list`" class="w-56 max-w-full flex-1 sm:flex-none" @keydown.enter.prevent="add()" />
                <button type="button" class="btn btn-tonal" @click="add()">
                    <Plus class="h-5 w-5" />Add
                </button>
            </slot>
        </div>
        <FieldError :id="`${uid}-list`" :message="invalid || errors[path]" />
        <p v-if="!modelValue.length" class="text-sm text-on-surface-variant">No entries yet.</p>
        <ul v-else class="rows">
            <li v-for="(item, i) in modelValue" :key="`${i}:${item[field]}`" :data-field="`${path}.${i}`" class="bg-surface-container-high p-2">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <input
                        type="text"
                        :value="item[field]"
                        :aria-label="`${label}: entry ${i + 1}`"
                        :aria-invalid="!!error(i, item)"
                        :aria-describedby="`${uid}-${i}`"
                        :class="[inputClass, 'min-w-0 flex-1 basis-40', field === 'pattern' && item.regex ? 'font-mono' : '']"
                        @change="setText(i, $event)"
                    />
                    <template v-if="field === 'pattern'">
                        <label :class="checkClass"><input type="checkbox" class="check" :checked="item.regex" @change="update(i, { regex: !item.regex })" />Regex</label>
                        <label :class="checkClass"><input type="checkbox" class="check" :checked="item.case" @change="update(i, { case: !item.case })" />Case</label>
                        <label :class="checkClass"><input type="checkbox" class="check" :checked="item.whole_word" @change="update(i, { whole_word: !item.whole_word })" />Whole word</label>
                    </template>
                    <label v-if="toggle" :class="checkClass"><input type="checkbox" class="check" :checked="item.enabled" @change="update(i, { enabled: !item.enabled })" />On</label>
                    <ColorField v-if="color" opaque :model-value="item.color" @update:model-value="update(i, { color: $event })" />
                    <button type="button" class="icon-btn" v-tooltip="'Delete'" :aria-label="`Delete ${item[field]}`" @click="remove(i)">
                        <Trash2 />
                    </button>
                </div>
                <FieldError :id="`${uid}-${i}`" :message="error(i, item)" />
            </li>
        </ul>
    </div>
</template>

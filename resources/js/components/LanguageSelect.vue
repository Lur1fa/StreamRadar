<script setup lang="ts">
import { computed } from 'vue';
import { byLanguageName, languageName, LANGUAGES } from '@/utils/languages';

/** Twitch's languages by name. `none` is the text of the empty choice. */
const props = withDefaults(defineProps<{ none: string; /** Already chosen: not offered again. */ without?: string[] }>(), { without: () => [] });
const model = defineModel<string>({ required: true });

const options = computed(() => {
    // An unknown stored code stays visible, so it can be replaced.
    const codes = model.value && !LANGUAGES.includes(model.value) ? [model.value, ...LANGUAGES] : LANGUAGES;
    return codes.filter((code) => !props.without.includes(code)).sort(byLanguageName);
});
</script>

<template>
    <select v-model="model">
        <option value="">{{ none }}</option>
        <option v-for="code in options" :key="code" :value="code">{{ languageName(code) }}</option>
    </select>
</template>

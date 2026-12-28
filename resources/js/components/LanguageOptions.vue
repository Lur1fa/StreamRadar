<script setup lang="ts">
import { computed } from 'vue';
import { byLanguageName, languageName, LANGUAGES } from '@/utils/languages';

/** Twitch's languages by name, for a select. `none` is the text of the empty choice. */
const props = withDefaults(defineProps<{ none: string; /** Already chosen: not offered again. */ without?: string[]; /** An unknown stored code stays visible, so it can be replaced. */ current?: string }>(), { without: () => [], current: '' });

const options = computed(() => {
    const codes = props.current && !LANGUAGES.includes(props.current) ? [props.current, ...LANGUAGES] : LANGUAGES;
    return codes.filter((code) => !props.without.includes(code)).sort(byLanguageName);
});
</script>

<template>
    <option value="">{{ none }}</option>
    <option v-for="code in options" :key="code" :value="code">{{ languageName(code) }}</option>
</template>

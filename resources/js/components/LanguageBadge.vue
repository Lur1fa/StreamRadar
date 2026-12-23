<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import SignLanguageIcon from '@/components/SignLanguageIcon.vue';
import { languageName } from '@/utils/languages';

/**
 * A stream's language as a short code ("EN") or a country flag, as the account chose in Settings → Display.
 * Sign language gets an icon in place of a flag.
 * `display` overrides the setting (the Settings preview).
 */
const props = defineProps<{ code: string; size?: number; display?: 'code' | 'flag'; country?: string }>();

// Flags are bundled with the app (flag-icons, MIT): the browser never contacts a flag host.
const flagFiles = import.meta.glob<string>('../../images/flags/*.svg', {
    eager: true,
    query: '?url',
    import: 'default',
});

const langToCountry: Record<string, string> = {
    en: 'gb', pl: 'pl', de: 'de', fr: 'fr', es: 'es', pt: 'br', it: 'it',
    ru: 'ru', ja: 'jp', ko: 'kr', zh: 'cn', tr: 'tr', nl: 'nl', sv: 'se',
    no: 'no', da: 'dk', fi: 'fi', cs: 'cz', hu: 'hu', ro: 'ro', bg: 'bg',
    el: 'gr', uk: 'ua', th: 'th', vi: 'vn', id: 'id', ms: 'my', ar: 'sa',
    he: 'il', hi: 'in', sk: 'sk', hr: 'hr', lt: 'lt', lv: 'lv', et: 'ee',
    sl: 'si', sr: 'rs', ca: 'es', tl: 'ph',
};

const page = usePage();
const mode = computed(() => props.display ?? page.props.display?.language ?? 'code');

const flag = computed(() => {
    if (mode.value !== 'flag') return null;
    const code = props.code.toLowerCase();
    const country = props.country ?? page.props.display?.flags?.[code] ?? langToCountry[code];
    return country ? flagFiles[`../../images/flags/${country}.svg`] ?? null : null;
});

// American Sign Language isn't tied to one country, and the US flag reads as English.
const isSignLanguage = computed(() => mode.value === 'flag' && props.code.toLowerCase() === 'asl');

const label = computed(() => languageName(props.code.toLowerCase()));
</script>

<template>
    <img
        v-if="flag"
        :src="flag"
        :alt="label"
        :title="label"
        :style="{ width: `${size || 16}px`, height: `${Math.round((size || 16) * 0.75)}px` }"
        class="inline-block shrink-0 rounded-sm object-cover"
        loading="lazy"
    />
    <SignLanguageIcon
        v-else-if="isSignLanguage"
        role="img"
        :aria-label="label"
        :style="{ width: `${size || 16}px`, height: `${size || 16}px` }"
        class="inline-block shrink-0 text-gray-600 dark:text-zinc-400"
    ><title>{{ label }}</title></SignLanguageIcon>
    <abbr
        v-else
        :title="label"
        class="inline-block shrink-0 px-1 no-underline text-[10px] font-semibold leading-[14px] uppercase rounded-[3px] ring-1 ring-inset ring-gray-300 text-gray-600 dark:ring-zinc-600 dark:text-zinc-400"
    >{{ code }}</abbr>
</template>

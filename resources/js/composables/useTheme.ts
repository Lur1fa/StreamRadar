import { ref, onMounted, watch } from 'vue';
import { readStored, writeStored } from '@/utils/storage';

type Theme = 'light' | 'dark' | 'system';

const theme = ref<Theme>(readStored<Theme>('sr.theme', 'system'));

/** Whether the page is dark right now, with "system" resolved. */
export const isDark = ref(document.documentElement.classList.contains('dark'));

function applyTheme(value: Theme) {
    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
    isDark.value = value === 'dark' || (value === 'system' && prefersDark);

    document.documentElement.classList.toggle('dark', isDark.value);
}

export function useTheme() {
    function setTheme(value: Theme) {
        theme.value = value;
        writeStored('sr.theme', value);
        applyTheme(value);
    }

    onMounted(() => {
        applyTheme(theme.value);

        const mq = window.matchMedia('(prefers-color-scheme: dark)');
        mq.addEventListener('change', () => {
            if (theme.value === 'system') {
                applyTheme('system');
            }
        });
    });

    return { theme, setTheme };
}

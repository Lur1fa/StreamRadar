import { ref, watch } from 'vue';
import { readStored, writeStored } from '@/utils/storage';

const density = ref(readStored('sr.density', 'comfortable'));
watch(density, (value) => writeStored('sr.density', value));

/** Whether stream lists show cards ("comfortable") or rows ("compact"), the same on every page. */
export function useDensity() {
    return density;
}

import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

export const SLEEP_MINUTES = [15, 30, 45, 60, 90];
/** This long before the end, the player says so. */
const WARN_S = 60;

/** Outside the player, so that it goes on when another stream is opened. */
const endsAt = ref<number | null>(null);
const chosen = ref<number | null>(null);

function set(minutes: number | null) {
    chosen.value = minutes;
    endsAt.value = minutes === null ? null : Date.now() + minutes * 60_000;
}

/** Calls `onEnd` once the time is up. A timer that ends while there is no player does nothing. */
export function useSleepTimer(onEnd: () => void) {
    const now = ref(Date.now());
    let timer: number | undefined;

    const left = computed(() => (endsAt.value === null ? null : Math.max(0, Math.ceil((endsAt.value - now.value) / 1000))));
    const ending = computed(() => left.value !== null && left.value <= WARN_S);

    function choose(minutes: number | null) {
        now.value = Date.now();
        set(minutes);
    }

    onMounted(() => {
        if (endsAt.value !== null && endsAt.value <= Date.now()) set(null);
        timer = window.setInterval(() => {
            now.value = Date.now();
            if (endsAt.value === null || endsAt.value > now.value) return;
            set(null);
            onEnd();
        }, 1000);
    });
    onBeforeUnmount(() => clearInterval(timer));

    return { chosen, left, ending, choose };
}

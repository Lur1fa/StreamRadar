import { onBeforeUnmount, ref, watch, type Ref } from 'vue';
import { usePrefs } from '@/composables/usePrefs';

/** The 7TV profile picture of a Twitch account, or null: none set, not loaded yet, or switched off. */
export function useSevenTvAvatar(twitchId: () => string | null | undefined): Readonly<Ref<string | null>> {
    const { chat } = usePrefs();
    const avatar = ref<string | null>(null);
    let request = 0;

    watch(
        () => (chat.value?.avatars_7tv ? twitchId() : null),
        async (id) => {
            const mine = ++request;
            avatar.value = null;
            if (!id) return;
            try {
                const res = await fetch(`/chat/avatar?id=${encodeURIComponent(id)}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!res.ok) return;
                const url = ((await res.json()) as { avatar: string | null }).avatar;
                if (mine === request) avatar.value = url;
            } catch {
                // The Twitch avatar stays.
            }
        },
        { immediate: true },
    );
    onBeforeUnmount(() => {
        request++;
    });

    return avatar;
}

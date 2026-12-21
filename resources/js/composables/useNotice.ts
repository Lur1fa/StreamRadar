import { readonly, shallowRef } from 'vue';
import type { Flash } from '@/types';

const current = shallowRef<Flash>({ success: null, error: null });

/** The popup's message for changes saved without a page visit. FlashMessage shows it like the server's flash. */
export const notice = readonly(current);

export function notify(type: keyof Flash, message: string) {
    // A new object each time, so the same message shows again.
    current.value = { success: null, error: null, [type]: message };
}

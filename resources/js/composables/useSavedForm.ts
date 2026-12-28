import { useForm, type InertiaForm } from '@inertiajs/vue3';
import { changedOver, changedSince } from '@/utils/savedForm';

type Values = Record<string, any>;

/**
 * A form for settings that are stored on the server. It sends only what was changed, so that it
 * doesn't bring back what another device has replaced meanwhile, and what is typed while it saves stays.
 * `encode` turns the changes into what the server takes.
 */
export function useSavedForm<T extends Values>(url: string, stored: () => T, encode: (changes: Partial<T>, saved: T) => Values = (changes) => changes) {
    const form = useForm<Values>(stored());
    // A copy: `stored` may give objects that others change.
    const copy = (): T => JSON.parse(JSON.stringify(stored()));
    let saved = copy();
    form.transform((data) => encode(changedSince<T>(saved, data as T), saved));

    /** Show the stored values again, except for `keep`. */
    function reload(keep: Partial<T> = {}) {
        saved = copy();
        form.defaults(stored());
        form.reset();
        Object.assign(form, keep);
    }

    function save(onError?: () => void) {
        const sent = JSON.parse(JSON.stringify(form.data()));
        form.put(url, { preserveScroll: true, onSuccess: () => reload(changedOver<T>(copy(), sent, form.data() as T)), onError });
    }

    return { form: form as unknown as InertiaForm<T>, reload, save };
}

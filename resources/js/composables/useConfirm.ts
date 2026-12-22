import { nextTick, readonly, ref } from 'vue';

export interface Question {
    title: string;
    message?: string;
    /** The button that goes ahead, named after what it does. */
    confirmLabel: string;
    cancelLabel?: string;
    /** Red, for what removes something. On unless it is false. */
    destructive?: boolean;
}

/** The last question, kept while its dialog fades out. */
const question = ref<Question | null>(null);
const open = ref(false);
let answer: ((yes: boolean) => void) | null = null;

/** Asks in the app's one confirm dialog (ConfirmModal in AppLayout). A new question answers an open one with no. */
export function confirmed(next: Question): Promise<boolean> {
    answer?.(false);
    question.value = next;
    open.value = true;
    return new Promise(resolve => { answer = resolve; });
}

/** For ConfirmModal. */
export function useQuestion() {
    async function settle(yes: boolean) {
        const resolve = answer;
        if (!resolve) return;
        answer = null;
        open.value = false;
        // The dialog gives focus and scroll back first, so that a dialog behind it can then close and do the same.
        await nextTick();
        resolve(yes);
    }

    return { question: readonly(question), open: readonly(open), settle };
}

/** The question before input is lost. */
export function confirmedDiscard(title = 'Discard your changes?'): Promise<boolean> {
    return confirmed({ title, message: 'What you entered has not been saved.', confirmLabel: 'Discard', cancelLabel: 'Keep editing' });
}

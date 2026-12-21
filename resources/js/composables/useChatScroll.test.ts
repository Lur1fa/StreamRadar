import assert from 'node:assert/strict';
import { test } from 'node:test';
import { nextTick, ref } from 'vue';
import { useChatScroll } from './useChatScroll.ts';

/** A list 100 px high with `height` px of content; scrollTop is clamped as in a browser. */
function setup({ reverse = false, height = 1000 } = {}) {
    let top = 0;
    const el = {
        clientHeight: 100,
        scrollHeight: height,
        get scrollTop() {
            return top;
        },
        set scrollTop(v: number) {
            top = Math.max(0, Math.min(v, this.scrollHeight - this.clientHeight));
        },
    };
    const chat = useChatScroll(ref(el as unknown as HTMLElement), () => reverse);
    chat.toEdge();
    const scrollTo = (v: number) => {
        el.scrollTop = v;
        chat.onScroll();
    };
    const add = async (count = 1) => {
        chat.onAdded(count);
        el.scrollHeight += 20 * count;
        await nextTick();
    };
    const wheel = (deltaY: number, ctrlKey = false) => chat.onWheel({ deltaY, ctrlKey } as WheelEvent);
    return { el, chat, scrollTo, add, wheel };
}

test('follows new messages until the reader scrolls up', async () => {
    const { el, chat, scrollTo, add } = setup();
    await add();
    assert.equal(el.scrollTop, 920);
    scrollTo(915);
    assert.equal(chat.paused.value, true);
    await add(2);
    await add();
    assert.equal(el.scrollTop, 915);
    assert.equal(chat.unread.value, 3);
});

test('scrolling back down or the button resumes', async () => {
    const { el, chat, scrollTo, add } = setup();
    scrollTo(500);
    await add();
    scrollTo(700);
    assert.equal(chat.paused.value, true);
    scrollTo(910);
    assert.equal(chat.paused.value, false);
    assert.equal(chat.unread.value, 0);

    scrollTo(500);
    chat.toEdge();
    assert.equal(chat.paused.value, false);
    assert.equal(el.scrollTop, 920);
});

test('content that grows or shrinks does not pause', () => {
    const { el, chat, scrollTo } = setup();
    el.scrollHeight += 60;
    chat.onScroll();
    assert.equal(chat.paused.value, false);
    el.scrollHeight = 600;
    scrollTo(el.scrollTop);
    assert.equal(chat.paused.value, false);
});

test('the wheel pauses at once, only when there is something to scroll to', async () => {
    const { el, chat, add, wheel } = setup();
    wheel(100);
    wheel(-100, true);
    assert.equal(chat.paused.value, false);
    wheel(-100);
    assert.equal(chat.paused.value, true);
    await add();
    assert.equal(el.scrollTop, 900);

    const short = setup({ height: 80 });
    short.wheel(-100);
    assert.equal(short.chat.paused.value, false);
});

test('newest on top: scrolling down pauses and the view stays on the same messages', async () => {
    const { el, chat, scrollTo, add } = setup({ reverse: true });
    scrollTo(10);
    assert.equal(chat.paused.value, true);
    await add(2);
    assert.equal(el.scrollTop, 50);
    chat.onScroll();
    assert.equal(chat.paused.value, true);
    scrollTo(0);
    assert.equal(chat.paused.value, false);
});

test('reset follows again', async () => {
    const { el, chat, scrollTo, add } = setup();
    scrollTo(300);
    await add();
    chat.reset();
    assert.equal(chat.unread.value, 0);
    await add();
    assert.equal(el.scrollTop, 940);
});

import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';
import { appFetch, getJson, SignedOutError } from './getJson.ts';

const reload = mock.fn();

function answer(status: number, body = '{}') {
    globalThis.fetch = mock.fn(async () => new Response(body, { status })) as typeof fetch;
}

beforeEach(() => {
    reload.mock.resetCalls();
    (globalThis as any).window = { location: { reload } };
});
afterEach(() => { delete (globalThis as any).window; });

test('an ended session reloads the page instead of returning an answer', async () => {
    for (const status of [401, 419]) {
        answer(status);
        await assert.rejects(appFetch('/watch/live/a/master.m3u8'), SignedOutError);
    }
    assert.equal(reload.mock.callCount(), 2);
});

test('other failures are left to the caller', async () => {
    answer(503);
    assert.equal((await appFetch('/x')).status, 503);
    assert.equal(reload.mock.callCount(), 0);
});

test('the server is told not to answer with a page', async () => {
    answer(200);
    await appFetch('/x');
    const [, init] = (globalThis.fetch as unknown as ReturnType<typeof mock.fn>).mock.calls[0].arguments as [string, RequestInit];
    assert.equal(new Headers(init.headers).get('Accept'), 'application/json');
});

test('getJson returns the body and throws the status of a failure', async () => {
    answer(200, '{"a":1}');
    assert.deepEqual(await getJson('/x'), { a: 1 });
    answer(500);
    await assert.rejects(getJson('/x'), /500/);
});

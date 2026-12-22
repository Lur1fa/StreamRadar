import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';

const reload = mock.fn();

/** A fresh copy: the module remembers that the page is on its way out. */
let copies = 0;
let appFetch: typeof import('./getJson.ts').appFetch;
let getJson: typeof import('./getJson.ts').getJson;
let SignedOutError: typeof import('./getJson.ts').SignedOutError;

function answer(status: number, body = '{}') {
    globalThis.fetch = mock.fn(async () => new Response(body, { status })) as typeof fetch;
}

beforeEach(async () => {
    const copy: string = `./getJson.ts?copy=${copies++}`;
    ({ appFetch, getJson, SignedOutError } = await import(copy));
    reload.mock.resetCalls();
    (globalThis as any).window = { location: { reload } };
});
afterEach(() => { delete (globalThis as any).window; });

for (const status of [401, 419]) {
    test(`an ended session (${status}) reloads the page instead of returning an answer`, async () => {
        answer(status);
        await assert.rejects(appFetch('/watch/live/a/master.m3u8'), SignedOutError);
        assert.equal(reload.mock.callCount(), 1);
    });
}

test('requests that fail while the page is leaving do not reload it again', async () => {
    answer(401);
    await assert.rejects(appFetch('/a'), SignedOutError);
    await assert.rejects(appFetch('/b'), SignedOutError);
    assert.equal(reload.mock.callCount(), 1);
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

test('a request can bring its own method and headers', async () => {
    answer(200);
    await appFetch('/x', { method: 'POST', headers: { 'X-XSRF-TOKEN': 't' } });
    const [, init] = (globalThis.fetch as unknown as ReturnType<typeof mock.fn>).mock.calls[0].arguments as [string, RequestInit];
    assert.equal(init.method, 'POST');
    assert.deepEqual(Object.fromEntries(new Headers(init.headers)), { accept: 'application/json', 'x-xsrf-token': 't' });
});

test('getJson returns the body and throws the status of a failure', async () => {
    answer(200, '{"a":1}');
    assert.deepEqual(await getJson('/x'), { a: 1 });
    answer(500);
    await assert.rejects(getJson('/x'), /500/);
});

test('a failure carries what the server answered', async () => {
    answer(422, '{"message":"No."}');
    await assert.rejects(getJson('/x'), { status: 422, data: { message: 'No.' } });
    answer(502, '<html>');
    await assert.rejects(getJson('/x'), { status: 502, data: null });
});

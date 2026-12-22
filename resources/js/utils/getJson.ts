import { xsrfToken } from '../csrf.ts';

/** Thrown by getJson and postJson for an error status, with what the server answered. */
export class HttpError extends Error {
    readonly status: number;
    readonly data: { message?: unknown; error?: unknown } | null;

    constructor(status: number, data: HttpError['data']) {
        super(String(status));
        this.status = status;
        this.data = data;
    }
}

/** Thrown by appFetch when the session has ended; the browser is already on its way to the sign-in page. */
export class SignedOutError extends Error {
    constructor() {
        super('Signed out');
    }
}

let leaving = false;

/**
 * Whether an answer of this app means that the session has ended. The page is then reloaded, which sends a
 * signed-out visitor to the sign-in page with this page as the address to return to.
 */
export function leaveIfSignedOut(status: number | undefined): boolean {
    if (status !== 401 && status !== 419) return false;
    // Once: more requests can fail before the page is gone, and someone may have chosen to stay for unsaved changes.
    if (!leaving) window.location.reload();
    leaving = true;
    return true;
}

/** fetch() for an endpoint of this app. Throws SignedOutError when the session has ended, which is not a failure to report. */
export async function appFetch(url: string, init: RequestInit = {}): Promise<Response> {
    // Without this header a signed-out visitor gets the sign-in page with status 200.
    const res = await fetch(url, { ...init, headers: { Accept: 'application/json', ...(init.headers as Record<string, string> | undefined) } });
    if (leaveIfSignedOut(res.status)) throw new SignedOutError();
    return res;
}

async function json<T>(res: Response): Promise<T> {
    if (!res.ok) throw new HttpError(res.status, await res.json().catch(() => null));
    return res.json() as Promise<T>;
}

/** GET a JSON endpoint of this app through appFetch(). Any error status throws an HttpError. */
export async function getJson<T>(url: string): Promise<T> {
    return json<T>(await appFetch(url));
}

/** The same with a POST. */
export async function postJson<T>(url: string, body: object = {}): Promise<T> {
    return json<T>(await appFetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
        body: JSON.stringify(body),
    }));
}

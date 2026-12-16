/** Thrown by getJson when the session has ended; the browser is already on its way to the sign-in page. */
export class SignedOutError extends Error {
    constructor() {
        super('Signed out');
    }
}

/**
 * GET a JSON endpoint of this app. A 401 or 419 means the session ended: the
 * page is reloaded, which sends a signed-out visitor to the sign-in page with
 * this page as the address to return to, and SignedOutError is thrown so the
 * caller does not report a failure. Any other error status throws an Error
 * carrying the status code.
 */
export async function getJson<T>(url: string): Promise<T> {
    const res = await fetch(url, { headers: { Accept: 'application/json' } });
    if (res.status === 401 || res.status === 419) {
        window.location.reload();
        throw new SignedOutError();
    }
    if (!res.ok) throw new Error(String(res.status));
    return res.json() as Promise<T>;
}

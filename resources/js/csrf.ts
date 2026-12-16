/**
 * The current CSRF token for X-XSRF-TOKEN, read from the XSRF-TOKEN cookie on
 * every call. Signing in is an XHR that regenerates the session without a page
 * reload, so the token in <meta name="csrf-token"> goes stale.
 */
export function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
    if (!match) return '';
    try {
        return decodeURIComponent(match[1]);
    } catch {
        return '';
    }
}

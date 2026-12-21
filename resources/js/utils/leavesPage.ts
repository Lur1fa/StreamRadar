export interface VisitLike {
    url: URL;
    method: string;
    preserveState: unknown;
}

/** Whether an Inertia visit replaces the page at `path`, so what was typed there is lost. */
export function leavesPage(visit: VisitLike, path: string): boolean {
    // Forms on the page come back to it with its state; only signing out does not.
    if (visit.method !== 'get') return visit.url.pathname === '/logout';

    return visit.url.pathname !== path || visit.preserveState === false;
}

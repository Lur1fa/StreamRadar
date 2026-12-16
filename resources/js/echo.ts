import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

let instance: Echo<'reverb'> | null = null;

/**
 * Singleton Echo connection. In production nginx serves /app/ on the page's own
 * origin; VITE_REVERB_HOST / VITE_REVERB_PORT override this for local development.
 */
export function getEcho(key: string): Echo<'reverb'> {
    if (instance) return instance;

    const defaultPort = Number(location.port) || (location.protocol === 'https:' ? 443 : 80);
    const port = Number(import.meta.env.VITE_REVERB_PORT) || defaultPort;
    const host = (import.meta.env.VITE_REVERB_HOST as string | undefined) || location.hostname;
    const csrf = document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '';

    instance = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        forceTLS: location.protocol === 'https:',
        enabledTransports: ['ws', 'wss'],
        authEndpoint: '/broadcasting/auth',
        auth: { headers: { 'X-CSRF-TOKEN': csrf } },
    });

    return instance;
}

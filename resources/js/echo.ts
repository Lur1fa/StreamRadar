import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { xsrfToken } from '@/csrf';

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

    instance = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        forceTLS: location.protocol === 'https:',
        enabledTransports: ['ws', 'wss'],
        authEndpoint: '/broadcasting/auth',
        // Echo's authorizer posts with the token read fresh from the cookie per request.
        authorizer: (channel: { name: string }) => ({
            authorize: (socketId: string, callback: (error: Error | null, data: { auth: string; channel_data?: string; shared_secret?: string } | null) => void) => {
                fetch('/broadcasting/auth', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({ socket_id: socketId, channel_name: channel.name }),
                })
                    .then((res) => {
                        if (!res.ok) throw new Error(`Auth failed (${res.status})`);
                        return res.json();
                    })
                    .then((data) => callback(null, data))
                    .catch((e: Error) => callback(e, null));
            },
        }),
    });

    return instance;
}

import { defineConfig } from '@playwright/test';

/** Dialogs and forms in the whole app, against a database of its own. Twitch cannot be reached. */
const url = 'http://127.0.0.1:5198';
const database = 'storage/framework/testing/browser.sqlite';

export default defineConfig({
    testDir: 'tests/browser',
    workers: 1, // One account and one database.
    forbidOnly: Boolean(process.env.CI),
    reporter: 'list',
    timeout: 15_000,
    expect: { timeout: 4_000 },
    use: { baseURL: url, actionTimeout: 4_000 },
    webServer: {
        command: [
            `rm -f ${database} && touch ${database}`,
            'php artisan migrate --force --quiet',
            'php artisan user:create --admin --name=Alex --email=alex@example.com --password=correct-horse-battery',
            'cd public && exec php -S 127.0.0.1:5198 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php 2>&1',
        ].join(' && '),
        url: `${url}/login`,
        env: {
            APP_ENV: 'local',
            APP_URL: url,
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: `${import.meta.dirname}/${database}`,
            CACHE_STORE: 'database',
            SESSION_DRIVER: 'file',
            SESSION_SECURE_COOKIE: 'false',
            QUEUE_CONNECTION: 'sync',
            BROADCAST_CONNECTION: 'null',
            MAIL_MAILER: 'array',
            HTTPS_PROXY: 'http://127.0.0.1:9',
            https_proxy: 'http://127.0.0.1:9', // Some tools read only this one, and it comes first.
            NO_PROXY: '',
            no_proxy: '',
        },
    },
});

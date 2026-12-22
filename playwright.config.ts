import { defineConfig } from '@playwright/test';

const url = 'http://127.0.0.1:5199';

export default defineConfig({
    testDir: 'tests/player',
    fullyParallel: true,
    forbidOnly: Boolean(process.env.CI),
    reporter: 'list',
    use: { baseURL: url },
    webServer: {
        command: 'npx vite --config tests/player/vite.config.ts --host 127.0.0.1 --port 5199 --strictPort',
        url,
    },
});

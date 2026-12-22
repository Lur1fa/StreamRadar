import { fileURLToPath } from 'node:url';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vite';

const path = (relative: string) => fileURLToPath(new URL(relative, import.meta.url));

export default defineConfig({
    root: path('.'),
    plugins: [vue(), tailwindcss()],
    resolve: { alias: { '@': path('../../resources/js') } },
    server: { fs: { allow: [path('../..')] } },
    // The player loads hls.js later on, and a package found that late reloads the page.
    optimizeDeps: { include: ['hls.js'] },
});

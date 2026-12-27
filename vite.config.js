import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel(['resources/css/app.css', 'resources/js/app.js']),
    ],
    build: {
        watch: process.env.VITE_USE_POLLING === 'true' ? { watcher: { usePolling: true, pollInterval: 1000 } } : null,
    },
});

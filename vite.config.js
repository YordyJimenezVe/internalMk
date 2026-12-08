import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.js',
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    build: {
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (id.includes('node_modules/chart.js') || id.includes('node_modules/vue-chartjs')) {
                        return 'charts';
                    }
                    if (id.includes('node_modules/@fortawesome')) {
                        return 'icons';
                    }
                    if (id.includes('node_modules/vue') || id.includes('node_modules/@inertiajs')) {
                        return 'vendor-vue';
                    }
                },
            },
        },
    },
});

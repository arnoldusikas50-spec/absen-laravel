import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/cetak-aksi.css',
                'resources/css/icons.css',
                'resources/css/leaflet.css',
                'resources/css/tailwind-admin.css',
                'resources/js/app.js',
                'resources/js/mobile.js',
                'resources/js/pages/qrcode.js',
                'resources/js/pages/qr-scanner.js',
                'resources/js/pages/absen-mobile.js',
            ],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});

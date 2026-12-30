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
                'resources/css/pages/absen-mobile.css',
                'resources/css/pages/presensi-siswa-qr.css',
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
                bunny('Plus Jakarta Sans', {
                    weights: [400, 500, 600, 700, 800],
                }),
                bunny('Outfit', {
                    weights: [400, 500, 600, 700, 800],
                }),
                bunny('Inter', {
                    weights: [400, 500, 600, 700, 800, 900],
                }),
                bunny('JetBrains Mono', {
                    weights: [400, 500, 600, 700, 800],
                }),
            ],
        }),
        tailwindcss(),
    ],
    build: {
        rolldownOptions: {
            // Import yang tidak ter-resolve (mis. node_modules belum terpasang
            // lengkap di server build) diam-diam dibiarkan bundler sebagai
            // external, menghasilkan chunk berisi `import ... from "alpinejs"`
            // yang ditolak browser di production. Gagalkan build lebih awal.
            onLog(level, log, defaultHandler) {
                if (log.code === 'UNRESOLVED_IMPORT') {
                    throw new Error(
                        `Import tidak ter-resolve saat build: ${log.message}. ` +
                            'Jalankan npm ci (termasuk devDependencies) sebelum npm run build.',
                    );
                }

                defaultHandler(level, log);
            },
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});

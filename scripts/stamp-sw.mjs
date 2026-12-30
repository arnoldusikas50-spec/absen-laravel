// Perbarui CACHE_VERSION di public/sw.js dari hash build frontend.
// Setiap aset Vite berubah, hash manifest berubah, dan service worker
// mengganti cache lama tanpa perlu menaikkan versi manual.
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';

const root = new URL('../', import.meta.url);
const manifestPath = new URL('public/build/manifest.json', root);
const fontsPath = new URL('public/build/fonts-manifest.json', root);
const swPath = new URL('public/sw.js', root);

if (!existsSync(manifestPath)) {
    console.error('stamp-sw: public/build/manifest.json tidak ditemukan. Jalankan vite build dulu.');
    process.exit(1);
}

const hash = createHash('sha256');
hash.update(readFileSync(manifestPath));
if (existsSync(fontsPath)) {
    hash.update(readFileSync(fontsPath));
}
const version = 'presensi-' + hash.digest('hex').slice(0, 12);

const sw = readFileSync(swPath, 'utf8');
const updated = sw.replace(
    /const CACHE_VERSION = '[^']+';/,
    `const CACHE_VERSION = '${version}';`,
);

if (updated === sw && !sw.includes(`const CACHE_VERSION = '${version}';`)) {
    console.error('stamp-sw: pola CACHE_VERSION tidak ditemukan di public/sw.js.');
    process.exit(1);
}

writeFileSync(swPath, updated);
console.log(`stamp-sw: CACHE_VERSION = ${version}`);

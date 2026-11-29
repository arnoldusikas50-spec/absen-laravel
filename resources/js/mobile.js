import Alpine from 'alpinejs';

/*
 * Entry Alpine untuk layout mobile (layouts/mobile_tw & layouts/mobile_siswa).
 *
 * Layout admin memakai resources/js/app.js yang memuat store sidebar, menu
 * pengguna, dan jembatan API Bootstrap/jQuery. Halaman mobile tidak butuh itu,
 * jadi bundle-nya dipisah: Alpine saja, komponen didaftarkan oleh view lewat
 * document.addEventListener('alpine:init', ...).
 */

window.Alpine = Alpine;

Alpine.start();

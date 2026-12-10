import '../vendor/qrcode.min.js';

/**
 * Render QR kartu tanpa memblokir halaman.
 *
 * - Kanvas dibatasi BATAS_PIKSEL agar tidak membuat kanvas raksasa (512x512
 *   untuk kotak 74 px) yang lambat dan boros memori.
 * - QR digambar beberapa per frame, jadi kartu tampil dulu lalu QR menyusul.
 * - Mode lazy hanya menggambar QR saat kartunya masuk layar.
 * - flush() menggambar semua QR yang tertunda, dipakai sebelum mencetak.
 */
const BATAS_PIKSEL = 256;
const MIN_PIKSEL = 96;
const PER_FRAME = 6;

/** QR yang belum digambar. */
const tertunda = new Set();
/** QR yang menunggu giliran frame berikutnya. */
const antrean = [];
let berjalan = false;
let pengamat = null;

/**
 * Ukuran kanvas: sekitar 3x ukuran tampil, dibatasi 96-256 px.
 *
 * @param {HTMLElement} el
 * @returns {number}
 */
function ukuranPiksel(el) {
    const nominal = parseInt(el.dataset.size || '64', 10) || 64;
    const tampil = el.clientWidth || 0;
    const dasar = tampil > 0 ? tampil * 3 : nominal * 2;

    return Math.max(MIN_PIKSEL, Math.min(BATAS_PIKSEL, Math.round(dasar)));
}

/**
 * Gambar satu QR. Elemen yang sudah siap dilewati.
 *
 * @param {HTMLElement} el
 */
function gambar(el) {
    tertunda.delete(el);
    if (el.dataset.qrSiap === '1') {
        return;
    }
    el.dataset.qrSiap = '1';

    const kode = el.dataset.code;
    if (!kode) {
        const kosong = document.createElement('span');
        kosong.className = 'text-[10px] text-slate-400';
        kosong.textContent = el.dataset.qrKosong || 'QR kosong';
        el.replaceChildren(kosong);
        return;
    }

    const piksel = ukuranPiksel(el);
    try {
        new QRCode(el, {
            text: String(kode),
            width: piksel,
            height: piksel,
            colorDark: el.dataset.qrWarna || '#09265e',
            colorLight: '#ffffff',
            correctLevel: QRCode.CorrectLevel.H,
        });
    } catch (e) {
        const fallback = document.createElement('span');
        fallback.className = 'font-mono text-xs font-bold';
        fallback.textContent = String(kode);
        el.replaceChildren(fallback);
    }
}

/** Proses antrean sedikit demi sedikit agar frame tetap ringan. */
function jalan() {
    let jumlah = 0;
    while (antrean.length > 0 && jumlah < PER_FRAME) {
        gambar(antrean.shift());
        jumlah++;
    }

    if (antrean.length > 0) {
        requestAnimationFrame(jalan);
    } else {
        berjalan = false;
    }
}

/**
 * @param {HTMLElement} el
 */
function dorong(el) {
    if (antrean.indexOf(el) !== -1) {
        return;
    }
    antrean.push(el);
    if (!berjalan) {
        berjalan = true;
        requestAnimationFrame(jalan);
    }
}

function siapkanPengamat() {
    if (pengamat || !('IntersectionObserver' in window)) {
        return;
    }
    pengamat = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) {
                return;
            }
            pengamat.unobserve(entry.target);
            dorong(entry.target);
        });
    }, { rootMargin: '400px 0px' });
}

/**
 * Daftarkan QR di dalam root untuk digambar.
 *
 * @param {Document|HTMLElement} [root]
 * @param {{lazy?: boolean, selector?: string, teksKosong?: string, warna?: string}} [opsi]
 */
function render(root, opsi = {}) {
    const akar = root && typeof root.querySelectorAll === 'function' ? root : document;
    const selector = opsi.selector || '.qr-print-box, .qr-box';
    const lazy = opsi.lazy === true;

    akar.querySelectorAll(selector).forEach((el) => {
        if (el.dataset.qrSiap === '1' || tertunda.has(el)) {
            return;
        }
        if (opsi.teksKosong) {
            el.dataset.qrKosong = opsi.teksKosong;
        }
        if (opsi.warna) {
            el.dataset.qrWarna = opsi.warna;
        }

        tertunda.add(el);

        if (!lazy) {
            dorong(el);
            return;
        }

        if (!('IntersectionObserver' in window)) {
            dorong(el);
            return;
        }

        siapkanPengamat();
        pengamat.observe(el);
    });
}

/** Gambar semua QR yang tertunda. Dipakai sebelum halaman dicetak. */
function flush() {
    if (pengamat) {
        pengamat.disconnect();
        pengamat = null;
    }
    antrean.length = 0;
    berjalan = false;

    Array.from(tertunda).forEach(gambar);
}

window.KartuQr = { render, flush };
window.addEventListener('beforeprint', flush);

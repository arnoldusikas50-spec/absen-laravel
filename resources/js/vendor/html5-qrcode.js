import './html5-qrcode.min.js';

// Bundle UMD mengekspos window.__Html5QrcodeLibrary__; Blade memakai nama
// global pendek (Html5Qrcode, Html5QrcodeSupportedFormats, dst).
// File min-nya membawa PATCH LOKAL di baris pertamanya: assignment hasil
// bundle ke window.__Html5QrcodeLibrary__. Tanpa itu bundler mengubah
// variabel klasiknya menjadi lokal modul dan window.__Html5QrcodeLibrary__
// tetap undefined ("Cannot read properties of undefined (reading
// 'Html5QrcodeScanner')") sehingga global di bawah tidak pernah terpasang.
const lib = window.__Html5QrcodeLibrary__ || {};

window.Html5Qrcode = lib.Html5Qrcode;
window.Html5QrcodeSupportedFormats = lib.Html5QrcodeSupportedFormats;
window.Html5QrcodeScannerState = lib.Html5QrcodeScannerState;
window.Html5QrcodeScanType = lib.Html5QrcodeScanType;

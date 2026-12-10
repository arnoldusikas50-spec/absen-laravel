import './html5-qrcode.min.js';

// Bundle UMD mengekspos window.__Html5QrcodeLibrary__; Blade memakai nama
// global pendek (Html5Qrcode, Html5QrcodeSupportedFormats, dst).
const lib = window.__Html5QrcodeLibrary__ || {};

window.Html5Qrcode = lib.Html5Qrcode;
window.Html5QrcodeSupportedFormats = lib.Html5QrcodeSupportedFormats;
window.Html5QrcodeScannerState = lib.Html5QrcodeScannerState;
window.Html5QrcodeScanType = lib.Html5QrcodeScanType;

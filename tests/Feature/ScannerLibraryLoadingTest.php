<?php

namespace Tests\Feature;

use Tests\TestCase;

class ScannerLibraryLoadingTest extends TestCase
{
    public function test_html5_qrcode_vendor_bundle_writes_library_to_window(): void
    {
        $bundle = file_get_contents(resource_path('js/vendor/html5-qrcode.min.js'));

        $this->assertIsString($bundle);
        // Patch lokal: hasil bundle harus ditulis ke window agar salinan
        // webpack/UMD ini tetap bekerja saat dibundel Vite sebagai ESM.
        // Tanpa itu window.__Html5QrcodeLibrary__ undefined dan modul
        // qr-scanner melempar "Cannot read properties of undefined
        // (reading 'Html5QrcodeScanner')" sebelum global terpasang.
        $this->assertStringContainsString('window.__Html5QrcodeLibrary__=n', $bundle);
        $this->assertStringNotContainsString('})(),__Html5QrcodeLibrary__=n', $bundle);
    }

    public function test_desktop_scanner_defers_camera_init_until_dom_content_loaded(): void
    {
        $blade = file_get_contents(resource_path('views/admin/presensi/scanner_siswa_desktop.blade.php'));

        $this->assertIsString($blade);
        // @vite memuat qr-scanner sebagai module script (deferred); kamera
        // tidak boleh dimulai dari skrip inline sinkron.
        $this->assertStringContainsString("document.addEventListener('DOMContentLoaded', initCamera);", $blade);
        $this->assertStringContainsString("if (typeof Html5Qrcode === 'undefined')", $blade);
    }

    public function test_mobile_scanner_guards_missing_html5_qrcode(): void
    {
        $blade = file_get_contents(resource_path('views/members/guru/presensi_siswa_qr.blade.php'));

        $this->assertIsString($blade);
        $this->assertStringContainsString("if (typeof Html5Qrcode === 'undefined')", $blade);
    }

    public function test_boost_browser_logs_watcher_config_is_registered(): void
    {
        $this->assertFileExists(config_path('boost.php'));
        $this->assertIsBool(config('boost.browser_logs_watcher'));
    }
}

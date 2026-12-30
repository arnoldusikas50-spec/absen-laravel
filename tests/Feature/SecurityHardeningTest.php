<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regresi pengerasan keamanan 2026-12-11:
 * bypass scanner untuk sesi login, ganti password tanpa password lama,
 * enumerasi username, must_change_password, pendaftaran wajah pertama,
 * throttle unlock kiosk, snapshot restore JSON, dan health check yang
 * tidak crash saat cache mati.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $attrs */
    private function buatUser(string $role, array $attrs = []): User
    {
        // ID grup mengikuti konvensi produksi (1=admin, 2=guru, 3=siswa)
        // karena sebagian kode lama masih membaca ID numerik sebagai fallback.
        $idByRole = ['admin' => 1, 'guru' => 2, 'siswa' => 3];
        $groupId = DB::table('groups')->where('name', $role)->value('id');
        if ($groupId === null) {
            $groupId = $idByRole[$role] ?? (int) DB::table('groups')->insertGetId([
                'name' => $role,
                'description' => '',
            ]);
            if (! isset($idByRole[$role])) {
                // insertGetId sudah membuat barisnya.
            } else {
                DB::table('groups')->insert([
                    'id' => $groupId,
                    'name' => $role,
                    'description' => '',
                ]);
            }
        }

        $user = User::factory()->create($attrs);
        DB::table('users_groups')->insert([
            'user_id' => $user->id,
            'group_id' => $groupId,
        ]);

        return $user;
    }

    private function buatGuruMaster(User $user): void
    {
        DB::table('master_guru')->insert([
            'id_user' => $user->id,
            'nama_guru' => 'Guru Uji',
            'nip' => '1987654321',
            'kode_guru' => 'GU',
        ]);
    }

    public function test_siswa_login_tidak_bisa_scan_setelah_bypass_scanner_ditutup(): void
    {
        $siswa = $this->buatUser('siswa');

        $response = $this->actingAs($siswa)->post('scanner/scan', [
            'qr_value' => '24010001',
            'mode' => 'masuk',
        ]);

        $response->assertStatus(403)
            ->assertJson(['status' => false]);
    }

    public function test_guru_biasa_tanpa_token_kiosk_atau_tugas_tidak_bisa_scan(): void
    {
        $guru = $this->buatUser('guru');
        $this->buatGuruMaster($guru);

        $response = $this->actingAs($guru)->post('scanner/scan', [
            'qr_value' => '24010001',
            'mode' => 'masuk',
        ]);

        $response->assertStatus(403)
            ->assertJson(['status' => false]);
    }

    public function test_unlock_kiosk_dibatasi_rate_limiter(): void
    {
        // Setiap $this->post() membangun ulang aplikasi (cache array baru),
        // jadi akumulasi percobaan antar-request tidak teramati di test.
        // Yang dikunci regresinya: route unlock terikat throttle:kiosk-unlock
        // dan limiternya terdaftar (5/menit/IP).
        $this->assertNotNull(RateLimiter::limiter('kiosk-unlock'));

        $middleware = null;
        foreach (Route::getRoutes() as $route) {
            if ($route->uri() === 'kiosk' && in_array('POST', $route->methods(), true)) {
                $middleware = $route->gatherMiddleware();
                break;
            }
        }
        $this->assertContains('throttle:kiosk-unlock', $middleware ?? []);

        // Request pertama tetap dilayani (redirect ke halaman kunci karena
        // token belum diatur di DB test).
        $this->post('kiosk', ['k' => 'token-salah'])->assertStatus(302);
    }

    public function test_ganti_password_guru_wajib_password_lama(): void
    {
        $guru = $this->buatUser('guru', ['must_change_password' => true]);
        $this->buatGuruMaster($guru);

        // Tanpa password lama: ditolak, password tidak berubah.
        $this->actingAs($guru)->post('presensi/update-login', [
            'username' => $guru->username,
            'new_password' => 'PasswordBaru123',
        ])->assertOk()->assertJson(['status' => false]);

        $hashLama = (string) DB::table('users')->where('id', $guru->id)->value('password');
        $this->assertTrue(Hash::check('password', $hashLama));

        // Password lama salah: tetap ditolak.
        $this->actingAs($guru)->post('presensi/update-login', [
            'username' => $guru->username,
            'new_password' => 'PasswordBaru123',
            'old_password' => 'bukan-passwordnya',
        ])->assertOk()->assertJson(['status' => false]);

        // Password lama benar: berhasil, flag wajib ganti bersih.
        $this->actingAs($guru)->post('presensi/update-login', [
            'username' => $guru->username,
            'new_password' => 'PasswordBaru123',
            'old_password' => 'password',
        ])->assertOk()->assertJson(['status' => true]);

        $baris = DB::table('users')->where('id', $guru->id)->first();
        $this->assertTrue(Hash::check('PasswordBaru123', (string) $baris->password));
        $this->assertFalse((bool) $baris->must_change_password);
    }

    public function test_login_tidak_membedakan_username_tidak_terdaftar(): void
    {
        $response = $this->post('auth/login', [
            'username' => 'pengguna-tidak-ada',
            'password' => 'apapun123',
        ]);

        $response->assertOk()
            ->assertJson(['status' => false, 'message' => 'Username atau Password salah!']);
    }

    public function test_siswa_berflag_wajib_ganti_password_diarahkan_dan_bisa_menggantinya(): void
    {
        $siswa = $this->buatUser('siswa', ['must_change_password' => true]);

        $this->actingAs($siswa)->get('siswa/presensi')
            ->assertRedirect(url('siswa/ganti-password'));

        $this->actingAs($siswa)->get('siswa/ganti-password')->assertOk();

        $this->actingAs($siswa)->post('siswa/ganti-password', [
            'old_password' => 'password',
            'new_password' => 'PasswordBaru123',
            'new_password_confirmation' => 'PasswordBaru123',
        ])->assertRedirect(url('siswa/presensi'));

        $baris = DB::table('users')->where('id', $siswa->id)->first();
        $this->assertTrue(Hash::check('PasswordBaru123', (string) $baris->password));
        $this->assertFalse((bool) $baris->must_change_password);
    }

    public function test_pendaftaran_wajah_pertama_masuk_antrean_pending_bukan_langsung_aktif(): void
    {
        $guru = $this->buatUser('guru');
        $this->buatGuruMaster($guru);

        $this->actingAs($guru)->post('presensi/register-face', [
            'face_descriptor' => json_encode(array_fill(0, 128, 0.01)),
        ])->assertOk()->assertJson(['status' => true]);

        // Belum aktif di users, tetapi ada pengajuan pending untuk admin.
        $this->assertEmpty(DB::table('users')->where('id', $guru->id)->value('face_descriptor'));
        $this->assertDatabaseHas('face_registration_requests', [
            'user_id' => $guru->id,
            'status' => 'pending',
        ]);
    }

    public function test_restore_json_membuat_snapshot_sebelum_tulis(): void
    {
        $admin = $this->buatUser('admin');
        DB::table('absensi_setting')->insert(['id' => 991]);

        $sebelum = glob(storage_path('app/backups/pre_restore_json_*.json')) ?: [];
        $file = UploadedFile::fake()->createWithContent('backup.json', (string) json_encode([
            'tables' => ['absensi_setting' => [['id' => 991]]],
        ]));

        try {
            // Tanpa header AJAX, restore menjawab redirect + flash (bukan JSON).
            $this->actingAs($admin)->post('admin/presensi/restore', [
                'file_backup' => $file,
            ])->assertRedirect();

            $sesudah = glob(storage_path('app/backups/pre_restore_json_*.json')) ?: [];
            $baru = array_values(array_diff($sesudah, $sebelum));
            $this->assertNotEmpty($baru, 'Restore JSON harus membuat snapshot sebelum menulis.');

            $isi = (string) file_get_contents($baru[0]);
            $this->assertStringContainsString('absensi_setting', $isi);
            $this->assertStringContainsString('pre_restore_json', $isi);
        } finally {
            foreach (array_diff(glob(storage_path('app/backups/pre_restore_json_*.json')) ?: [], $sebelum) as $f) {
                @unlink($f);
            }
        }
    }

    public function test_health_check_tidak_crash_saat_cache_store_rusak(): void
    {
        config()->set('cache.default', 'store-tidak-ada');

        // Dulu Cache::get di checkWritable() melempar exception dan command
        // mati sebelum mengirim alert. Sekarang harus selesai dengan exit
        // code 0/1 (tergantung komponen lain), bukan exception.
        $exit = Artisan::call('health:check');

        $this->assertContains($exit, [0, 1]);
    }

    public function test_role_middleware_mengizinkan_kepsek_di_rute_role_admin_kepsek(): void
    {
        $guru = $this->buatUser('guru');
        $this->buatGuruMaster($guru);
        DB::table('master_guru')->where('id_user', $guru->id)->update(['tgs_tambahan' => 'Kepala Sekolah']);
        $this->actingAs($guru);

        $request = Request::create('admin/jurnal', 'GET');
        $response = (new RoleMiddleware)->handle(
            $request,
            fn () => response('ok'),
            'admin',
            'kepsek'
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_cron_menolak_key_di_query_dan_menerima_bearer(): void
    {
        config()->set('services.cron.secret_key', 'rahasia-uji');

        $this->get('cron/bel-ganti-jam?key=rahasia-uji')->assertStatus(403);

        $this->withHeaders(['Authorization' => 'Bearer rahasia-uji'])
            ->get('cron/bel-ganti-jam')
            ->assertStatus(200);
    }

    public function test_security_headers_dan_csp_terpasang(): void
    {
        $response = $this->get('/up');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
    }

    public function test_player_bel_tanpa_cdn_dan_layout_mobile_bisa_di_zoom(): void
    {
        $player = (string) file_get_contents(resource_path('views/admin/bel/player.blade.php'));
        $this->assertStringNotContainsString('cdn.tailwindcss.com', $player);
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $player);
        $this->assertStringContainsString('resources/css/icons.css', $player);

        foreach (['layouts/main.blade.php', 'layouts/mobile_tw.blade.php', 'layouts/mobile_siswa.blade.php'] as $layout) {
            $html = (string) file_get_contents(resource_path('views/'.$layout));
            $this->assertStringNotContainsString('user-scalable=no', $html);
            $this->assertStringNotContainsString('maximum-scale=1', $html);
        }
    }

    public function test_halaman_channel_notifikasi_menjelaskan_web_push_dan_badge_sidebar_dicache(): void
    {
        $view = (string) file_get_contents(resource_path('views/admin/presensi/notif_config.blade.php'));
        $this->assertStringContainsString('Web Push', $view);
        $this->assertStringContainsString('tidak ikut diatur', $view);

        $sidebar = (string) file_get_contents(resource_path('views/partials/sidebar.blade.php'));
        $this->assertStringContainsString('Cache::remember', $sidebar);
    }

    public function test_font_lokal_tanpa_google_fonts_dan_versi_cache_sw_otomatis(): void
    {
        foreach ([
            'layouts/main.blade.php',
            'layouts/mobile_tw.blade.php',
            'layouts/mobile_siswa.blade.php',
            'backend/login.blade.php',
            'members/guru/absen_login.blade.php',
            'members/guru/absen_mobile.blade.php',
            'admin/presensi/kiosk_rfid.blade.php',
            'admin/presensi/scanner_siswa_desktop.blade.php',
        ] as $view) {
            $html = (string) file_get_contents(resource_path('views/'.$view));
            $this->assertStringNotContainsString('fonts.googleapis.com', $html, $view);
            $this->assertStringNotContainsString('fonts.gstatic.com', $html, $view);
        }

        foreach (['layouts/main.blade.php', 'backend/login.blade.php', 'admin/presensi/kiosk_rfid.blade.php'] as $view) {
            $html = (string) file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('@fonts', $html, $view);
        }

        $middleware = (string) file_get_contents(app_path('Http/Middleware/SecurityHeaders.php'));
        $this->assertStringNotContainsString('fonts.googleapis.com', $middleware);
        $this->assertStringNotContainsString('fonts.gstatic.com', $middleware);

        $pkg = json_decode((string) file_get_contents(base_path('package.json')), true);
        $this->assertStringContainsString('scripts/stamp-sw.mjs', (string) ($pkg['scripts']['build'] ?? ''));
        $this->assertFileExists(base_path('scripts/stamp-sw.mjs'));
    }
}

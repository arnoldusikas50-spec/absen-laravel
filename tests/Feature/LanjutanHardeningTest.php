<?php

namespace Tests\Feature;

use App\Console\Commands\CronUlangTahunCommand;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regresi batch lanjutan: reset password mandiri, WA orang tua surat
 * panggilan, bukti izin disk privat, dan klaim atomik cron ulang tahun.
 */
class LanjutanHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $attrs */
    private function buatUser(string $role, array $attrs = []): User
    {
        $idByRole = ['admin' => 1, 'guru' => 2, 'siswa' => 3];
        $groupId = DB::table('groups')->where('name', $role)->value('id');
        if ($groupId === null) {
            $groupId = $idByRole[$role];
            DB::table('groups')->insert([
                'id' => $groupId,
                'name' => $role,
                'description' => '',
            ]);
        }

        $user = User::factory()->create($attrs);
        DB::table('users_groups')->insert([
            'user_id' => $user->id,
            'group_id' => $groupId,
        ]);

        return $user;
    }

    public function test_reset_password_mandiri_via_email_bekerja_sekali_pakai(): void
    {
        Notification::fake();

        $user = $this->buatUser('guru', [
            'email' => 'guru.uji@sekolah.id',
            'must_change_password' => true,
            'remember_token' => 'remember-lama',
        ]);

        $this->post('lupa-password', ['email' => 'guru.uji@sekolah.id'])
            ->assertRedirect(url('auth'));

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        $this->assertNotEmpty($token);

        $this->get('reset-password/'.$token.'?email='.urlencode('guru.uji@sekolah.id'))
            ->assertOk()
            ->assertSee('Atur Ulang Password', false);

        $this->post('reset-password', [
            'token' => $token,
            'email' => 'guru.uji@sekolah.id',
            'password' => 'PasswordBaru123',
            'password_confirmation' => 'PasswordBaru123',
        ])->assertRedirect(url('auth'));

        $baris = DB::table('users')->where('id', $user->id)->first();
        $this->assertTrue(Hash::check('PasswordBaru123', (string) $baris->password));
        $this->assertFalse((bool) $baris->must_change_password);
        $this->assertNotSame('remember-lama', (string) $baris->remember_token);

        // Token sekali pakai: percobaan kedua harus ditolak.
        $this->post('reset-password', [
            'token' => $token,
            'email' => 'guru.uji@sekolah.id',
            'password' => 'PasswordLain123',
            'password_confirmation' => 'PasswordLain123',
        ])->assertRedirect();
        $this->assertTrue(Hash::check('PasswordBaru123', (string) DB::table('users')->where('id', $user->id)->value('password')));
    }

    public function test_lupa_password_email_tidak_terdaftar_tetap_jawaban_generik(): void
    {
        Notification::fake();

        $this->post('lupa-password', ['email' => 'tidakada@sekolah.id'])
            ->assertRedirect(url('auth'))
            ->assertSessionHas('success');

        Notification::assertNothingSent();
    }

    public function test_surat_panggilan_mengirim_wa_langsung_ke_orang_tua(): void
    {
        Http::fake([
            'gateway.example/*' => Http::response(['status' => true], 200),
        ]);

        DB::table('absensi_setting')->insert([
            'wa_gateway_mode' => 'fonnte',
            'wa_gateway_url' => 'https://gateway.example/send',
            'wa_token' => 'token-uji',
            'wa_target_number' => '6280000000000',
        ]);

        DB::table('master_siswa')->insert([
            'id_siswa' => 5,
            'nisn' => '0011223344',
            'nis' => '24010005',
            'nama' => 'Anak Uji',
            'username' => 'anakuji',
            'nik' => '0',
            'warga_negara' => 'Indonesia',
            'uid' => 'uji-ortu-5',
            'nohp_ayah' => '0812-3456-7890',
            'nohp_ibu' => '+62 812 3456 7890',
            'nohp_wali' => '',
        ]);

        $svc = new NotificationService;
        $svc->notifySuratPanggilan([
            ['id_siswa' => 5, 'level' => 1, 'alpha' => 3, 'terlambat' => 2, 'id_user_wali' => 0],
        ], '11', '2026');

        // Ayah dan ibu sama-sama 6281234567890 setelah normalisasi → satu pesan.
        $this->assertSame(1, $svc->lastPanggilanOrtuTerkirim);
        $keOrtu = collect(Http::recorded())
            ->filter(fn ($pair) => ($pair[0]['target'] ?? null) === '6281234567890');
        $this->assertCount(1, $keOrtu);
        $this->assertStringContainsString('Anak Uji', (string) $keOrtu->first()[0]['message']);
    }

    public function test_bukti_izin_disk_privat_hanya_bisa_dibuka_admin(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('izin/bukti-uji.jpg', 'isi-bukti-rahasia');

        $admin = $this->buatUser('admin');
        $response = $this->actingAs($admin)
            ->get(route('admin.presensi.izin.bukti.show', 'bukti-uji.jpg'))
            ->assertOk();

        // BinaryFileResponse: isi tidak lewat getContent() di test, file yang
        // disajikanlah yang dibuktikan ada di disk privat.
        $file = $response->baseResponse->getFile();
        $this->assertNotNull($file);
        $this->assertSame('isi-bukti-rahasia', (string) file_get_contents($file->getPathname()));

        $guru = $this->buatUser('guru');
        $this->actingAs($guru)
            ->get(route('admin.presensi.izin.bukti.show', 'bukti-uji.jpg'))
            ->assertRedirect(url('dashboard'));
    }

    public function test_klaim_awal_cron_hanya_pemenang_yang_lolos(): void
    {
        $command = new CronUlangTahunCommand;
        $method = new ReflectionMethod(CronUlangTahunCommand::class, 'klaimAwal');
        $klaim = fn (string $periode): bool => (bool) $method->invoke($command, $periode);

        $this->assertTrue($klaim('2099-01-01'));
        $this->assertFalse($klaim('2099-01-01'), 'Klaim kedua yang berdekatan harus kalah');

        // Klaim lama (>15 menit) yang belum terkirim boleh diambil ulang.
        DB::table('cron_notifikasi_log')
            ->where('jenis', 'ulang_tahun')->where('periode', '2099-01-01')
            ->update(['updated_at' => date('Y-m-d H:i:s', time() - 960)]);
        $this->assertTrue($klaim('2099-01-01'));

        // Sudah terkirim: tidak pernah boleh diklaim lagi.
        DB::table('cron_notifikasi_log')
            ->where('jenis', 'ulang_tahun')->where('periode', '2099-01-01')
            ->update(['terkirim' => 1, 'updated_at' => date('Y-m-d H:i:s', time() - 960)]);
        $this->assertFalse($klaim('2099-01-01'));
    }
}

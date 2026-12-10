<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regresi batch 2FA TOTP + token kiosk per-perangkat.
 */
class TwoFactorAndKioskDeviceTest extends TestCase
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

    /** Kode 6 digit yang dijamin bukan kode sah di jendela waktu ±1 langkah. */
    private function kodeSalah(TwoFactorService $svc, string $secret): string
    {
        $sah = [
            $svc->currentCode($secret, time() - 30),
            $svc->currentCode($secret),
            $svc->currentCode($secret, time() + 30),
        ];
        for ($i = 111111; $i < 999999; $i += 111111) {
            $kandidat = str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            if (! in_array($kandidat, $sah, true)) {
                return $kandidat;
            }
        }

        return '000000';
    }

    private function aktifkan2fa(User $user, TwoFactorService $svc, string $secret, array $plainRecovery = []): void
    {
        $user->two_factor_secret = $secret;
        $user->two_factor_recovery_codes = array_map(
            static fn (string $c): string => $svc->hashRecoveryCode($c),
            $plainRecovery
        );
        $user->two_factor_confirmed_at = now();
        $user->save();
    }

    public function test_service_totp_memverifikasi_kode_saat_ini_dan_menolak_yang_salah(): void
    {
        $svc = new TwoFactorService;
        $secret = $svc->generateSecret();

        $this->assertSame(32, strlen($secret));
        $this->assertTrue($svc->verify($secret, $svc->currentCode($secret)));
        $this->assertFalse($svc->verify($secret, $this->kodeSalah($svc, $secret)));
        $this->assertStringStartsWith('otpauth://totp/', $svc->otpAuthUri($secret, 'guru@sekolah.id'));
    }

    public function test_konfirmasi_setup_menyimpan_secret_terenkripsi_dan_menerbitkan_kode_pemulihan(): void
    {
        $svc = new TwoFactorService;
        $secret = $svc->generateSecret();
        $guru = $this->buatUser('guru');

        $this->actingAs($guru)
            ->withSession(['two_factor_pending_secret' => $secret])
            ->post('dua-faktor/confirm', ['kode' => $svc->currentCode($secret)])
            ->assertRedirect(url('dua-faktor/setup'))
            ->assertSessionHas('recovery_codes_baru');

        $mentah = DB::table('users')->where('id', $guru->id)->value('two_factor_secret');
        $this->assertNotEmpty($mentah);
        $this->assertNotSame($secret, (string) $mentah, 'Secret di DB harus ciphertext, bukan teks asli');

        $fresh = User::query()->find($guru->id);
        $this->assertSame($secret, $fresh->two_factor_secret);
        $this->assertNotNull($fresh->two_factor_confirmed_at);
        $this->assertCount(8, $fresh->two_factor_recovery_codes ?? []);
    }

    public function test_middleware_menahan_pengguna_2fa_aktif_sampai_terverifikasi(): void
    {
        $svc = new TwoFactorService;
        $secret = $svc->generateSecret();
        $guru = $this->buatUser('guru');
        $this->aktifkan2fa($guru, $svc, $secret);

        $this->actingAs($guru)->get('presensi/profile')
            ->assertRedirect(url('dua-faktor'));

        $this->actingAs($guru)->post('dua-faktor', ['kode' => $this->kodeSalah($svc, $secret)])
            ->assertRedirect(url('dua-faktor'));

        // Berhasil verify → kembali ke halaman yang semula dituju (intended).
        $this->actingAs($guru)->post('dua-faktor', ['kode' => $svc->currentCode($secret)])
            ->assertRedirect(url('presensi/profile'))
            ->assertSessionHas('two_factor_verified', true);
    }

    public function test_kode_pemulihan_hanya_bisa_dipakai_sekali(): void
    {
        $svc = new TwoFactorService;
        $secret = $svc->generateSecret();
        $plain = $svc->generateRecoveryCodes();
        $guru = $this->buatUser('guru');
        $this->aktifkan2fa($guru, $svc, $secret, $plain);

        $this->actingAs($guru)->post('dua-faktor', ['kode' => $plain[0]])
            ->assertRedirect(url('presensi'));

        $this->assertCount(7, User::query()->find($guru->id)->two_factor_recovery_codes ?? []);

        // Pemakaian kedua atas kode yang sama harus gagal.
        $this->actingAs($guru)->post('dua-faktor', ['kode' => $plain[0]])
            ->assertRedirect(url('dua-faktor'));
    }

    public function test_token_perangkat_kiosk_diterima_tanpa_token_bersama(): void
    {
        $tokenAsli = 'token-perangkat-uji-0123456789abcdef';
        DB::table('kiosk_devices')->insert([
            'nama' => 'Tablet Lobby',
            'token_hash' => hash('sha256', $tokenAsli),
            'aktif' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Tanpa token: 403 di gerbang.
        $this->post('scanner/scan', ['qr_value' => '24010001', 'mode' => 'masuk'])
            ->assertStatus(403);

        // Dengan token perangkat: lolos gerbang (gagalnya sekarang soal GPS
        // yang memang tidak dikirim di test ini), bukan lagi soal token.
        $response = $this->post('scanner/scan', ['qr_value' => '24010001', 'mode' => 'masuk'], ['X-Kiosk-Token' => $tokenAsli]);
        // Lolos gerbang token: responsnya kini penolakan GPS (403 dari
        // checkScanLokasi karena koordinat tidak dikirim), bukan token.
        $this->assertStringContainsString('GPS', (string) $response->getContent());
        $this->assertStringNotContainsString('Token kiosk tidak valid', (string) $response->getContent());
    }

    public function test_admin_membuat_perangkat_kiosk_token_asli_hanya_sekali(): void
    {
        $admin = $this->buatUser('admin');

        $response = $this->actingAs($admin)->post('admin/presensi/kiosk-perangkat', [
            'nama' => 'Tablet Perpustakaan',
        ]);
        $response->assertRedirect(url('admin/presensi/kiosk-perangkat'));

        $tokenAsli = $response->getSession()->get('token_baru');
        $this->assertIsString($tokenAsli);
        $this->assertSame(48, strlen($tokenAsli));

        $row = DB::table('kiosk_devices')->where('nama', 'Tablet Perpustakaan')->first();
        $this->assertNotNull($row);
        $this->assertSame(hash('sha256', $tokenAsli), $row->token_hash);
        $this->assertNotSame($tokenAsli, (string) $row->token_hash);
    }
}

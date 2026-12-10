<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Portal orang tua: tautan anak, privasi antar-anak, pengajuan izin,
 * persetujuan admin yang menulis presensi, dan pembuatan akun ortu.
 */
class ParentPortalTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $attrs */
    private function buatUser(string $role, array $attrs = []): User
    {
        $idByRole = ['admin' => 1, 'guru' => 2, 'siswa' => 3, 'ortu' => 4];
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

    private function buatSiswa(int $id, string $nis, string $nama): void
    {
        DB::table('master_siswa')->insert([
            'id_siswa' => $id,
            'nisn' => '00'.$nis,
            'nis' => $nis,
            'nama' => $nama,
            'username' => 'siswa'.$id,
            'nik' => '0',
            'warga_negara' => 'Indonesia',
            'uid' => 'uji-ortu-siswa-'.$id,
        ]);
    }

    private function tautkan(User $ortu, int $idSiswa): void
    {
        DB::table('ortu_anak')->insert([
            'user_id' => $ortu->id,
            'id_siswa' => $idSiswa,
            'hubungan' => 'Orang Tua',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array{tp:int, smt:int, kelas:int} */
    private function buatKelasAktif(int $idSiswa): array
    {
        $idTp = (int) DB::table('master_tp')->insertGetId(['tahun' => '2026/2027', 'active' => 1]);
        $idSmt = (int) DB::table('master_smt')->insertGetId(['smt' => '1', 'nama_smt' => 'Ganjil', 'active' => 1]);
        // FK master_kelas.level_id mengacu ke level_kelas (bukan level_guru).
        DB::table('level_kelas')->insertOrIgnore(['id_level' => 1, 'level' => 10]);
        $idKelas = (int) DB::table('master_kelas')->insertGetId([
            'id_tp' => $idTp,
            'id_smt' => $idSmt,
            'nama_kelas' => 'X RPL 1',
            'level_id' => 1,
        ]);
        DB::table('kelas_siswa')->insert([
            'id_kelas_siswa' => 1,
            'id_tp' => $idTp,
            'id_smt' => $idSmt,
            'id_siswa' => $idSiswa,
            'id_kelas' => $idKelas,
        ]);

        return ['tp' => $idTp, 'smt' => $idSmt, 'kelas' => $idKelas];
    }

    public function test_portal_hanya_menampilkan_anak_tertaut(): void
    {
        $ortu = $this->buatUser('ortu');
        $this->buatSiswa(11, '24010011', 'Anak Tertaut');
        $this->buatSiswa(12, '24010012', 'Anak Bukan Tertaut');
        $this->tautkan($ortu, 11);

        $this->actingAs($ortu)->get('ortu/presensi')
            ->assertOk()
            ->assertSee('Anak Tertaut');

        // Meminta anak lain lewat parameter tidak boleh membocorkan datanya.
        $this->actingAs($ortu)->get('ortu/presensi?id_siswa=12')
            ->assertOk()
            ->assertDontSee('Anak Bukan Tertaut');
    }

    public function test_pengajuan_izin_valid_overlap_dan_anak_lain(): void
    {
        $ortu = $this->buatUser('ortu');
        $this->buatSiswa(11, '24010011', 'Anak A');
        $this->buatSiswa(12, '24010012', 'Anak B');
        $this->tautkan($ortu, 11);

        $mulai = date('Y-m-d', strtotime('-2 days'));
        $selesai = date('Y-m-d', strtotime('-1 day'));

        $this->actingAs($ortu)->post('ortu/izin', [
            'id_siswa' => 11,
            'jenis' => 'sakit',
            'tgl_mulai' => $mulai,
            'tgl_selesai' => $selesai,
            'keterangan' => 'Demam tinggi sejak semalam',
        ])->assertRedirect();

        $this->assertDatabaseHas('izin_siswa_pengajuan', [
            'id_siswa' => 11,
            'user_ortu_id' => $ortu->id,
            'jenis' => 'sakit',
            'status' => 'pending',
        ]);

        // Rentang yang sama saat masih pending → ditolak.
        $this->actingAs($ortu)->post('ortu/izin', [
            'id_siswa' => 11,
            'jenis' => 'izin',
            'tgl_mulai' => $mulai,
            'tgl_selesai' => $selesai,
            'keterangan' => 'Acara keluarga penting',
        ])->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, DB::table('izin_siswa_pengajuan')->where('id_siswa', 11)->count());

        // Anak yang tidak tertaut → ditolak.
        $this->actingAs($ortu)->post('ortu/izin', [
            'id_siswa' => 12,
            'jenis' => 'izin',
            'tgl_mulai' => $mulai,
            'tgl_selesai' => $selesai,
            'keterangan' => 'Alasan yang sah untuk anak lain',
        ])->assertRedirect()->assertSessionHas('error');
        $this->assertSame(0, DB::table('izin_siswa_pengajuan')->where('id_siswa', 12)->count());
    }

    public function test_admin_menyetujui_pengajuan_dan_presensi_tertulis_tanpa_menimpa_scan(): void
    {
        $ortu = $this->buatUser('ortu');
        $admin = $this->buatUser('admin');
        $this->buatSiswa(11, '24010011', 'Anak A');
        $this->tautkan($ortu, 11);
        $kelas = $this->buatKelasAktif(11);

        $mulai = date('Y-m-d', strtotime('-2 days'));
        $selesai = date('Y-m-d', strtotime('-1 day'));

        // Hari kedua sudah tercatat hadir via scan — tidak boleh ditimpa.
        DB::table('presensi_siswa')->insert([
            'id_kelas' => $kelas['kelas'],
            'id_siswa' => 11,
            'tgl' => $selesai,
            'status' => 'HADIR',
            'jam_masuk' => '07:00:00',
        ]);

        $idPengajuan = (int) DB::table('izin_siswa_pengajuan')->insertGetId([
            'id_siswa' => 11,
            'user_ortu_id' => $ortu->id,
            'tgl_mulai' => $mulai,
            'tgl_selesai' => $selesai,
            'jenis' => 'sakit',
            'keterangan' => 'Demam',
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->actingAs($admin)->post('admin/ortu/pengajuan/'.$idPengajuan.'/approve')
            ->assertRedirect(url('admin/ortu'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('izin_siswa_pengajuan', ['id' => $idPengajuan, 'status' => 'approved']);
        $this->assertDatabaseHas('presensi_siswa', [
            'id_siswa' => 11,
            'tgl' => $mulai,
            'status' => 'SAKIT',
        ]);
        // Baris scan hari kedua tetap HADIR.
        $this->assertSame('HADIR', (string) DB::table('presensi_siswa')->where('id_siswa', 11)->where('tgl', $selesai)->value('status'));

        // Approve kedua pada pengajuan yang sama → error, tidak dobel tulis.
        $this->actingAs($admin)->post('admin/ortu/pengajuan/'.$idPengajuan.'/approve')
            ->assertRedirect(url('admin/ortu'))
            ->assertSessionHas('error');
    }

    public function test_admin_menolak_pengajuan_dengan_catatan(): void
    {
        $ortu = $this->buatUser('ortu');
        $admin = $this->buatUser('admin');
        $this->buatSiswa(11, '24010011', 'Anak A');
        $this->tautkan($ortu, 11);

        $idPengajuan = (int) DB::table('izin_siswa_pengajuan')->insertGetId([
            'id_siswa' => 11,
            'user_ortu_id' => $ortu->id,
            'tgl_mulai' => date('Y-m-d', strtotime('-1 day')),
            'tgl_selesai' => date('Y-m-d', strtotime('-1 day')),
            'jenis' => 'izin',
            'keterangan' => 'Keperluan keluarga',
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->actingAs($admin)->post('admin/ortu/pengajuan/'.$idPengajuan.'/reject', [
            'admin_note' => 'Bukti belum dilampirkan, hubungi wali kelas.',
        ])->assertRedirect(url('admin/ortu'));

        $this->assertDatabaseHas('izin_siswa_pengajuan', [
            'id' => $idPengajuan,
            'status' => 'rejected',
            'admin_note' => 'Bukti belum dilampirkan, hubungi wali kelas.',
        ]);
        $this->assertSame(0, DB::table('presensi_siswa')->where('id_siswa', 11)->count());
    }

    public function test_admin_membuat_akun_ortu_tertaut_anak_dan_wajib_ganti_password(): void
    {
        $admin = $this->buatUser('admin');
        $this->buatSiswa(11, '24010011', 'Anak A');

        $this->actingAs($admin)->post('admin/ortu', [
            'username' => 'ortubaru',
            'password' => 'rahasia123',
            'nama' => 'Budi Orangtua',
            'nis_list' => '24010011',
            'hubungan' => 'Ayah',
        ])->assertRedirect(url('admin/ortu'))->assertSessionHas('success');

        $user = DB::table('users')->where('username', 'ortubaru')->first();
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check('rahasia123', (string) $user->password));
        $this->assertTrue((bool) $user->must_change_password);
        $this->assertTrue(
            DB::table('users_groups as ug')
                ->join('groups as g', 'g.id', '=', 'ug.group_id')
                ->where('ug.user_id', $user->id)
                ->where('g.name', 'ortu')
                ->exists(),
            'Akun baru harus masuk grup ortu (ID numeriknya tergantung urutan pembuatan grup).'
        );
        $this->assertDatabaseHas('ortu_anak', ['user_id' => $user->id, 'id_siswa' => 11, 'hubungan' => 'Ayah']);
    }

    public function test_lampiran_bukti_ortu_privat_hanya_untuk_pemilik_dan_admin(): void
    {
        Storage::fake('private');

        $ortu = $this->buatUser('ortu');
        $ortuLain = $this->buatUser('ortu');
        $admin = $this->buatUser('admin');
        $this->buatSiswa(11, '24010011', 'Anak A');
        $this->tautkan($ortu, 11);

        $buktiPdf = UploadedFile::fake()->createWithContent(
            'surat-dokter.pdf',
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"
        );

        $this->actingAs($ortu)->post('ortu/izin', [
            'id_siswa' => 11,
            'jenis' => 'sakit',
            'tgl_mulai' => date('Y-m-d', strtotime('-1 day')),
            'tgl_selesai' => date('Y-m-d', strtotime('-1 day')),
            'keterangan' => 'Demam tinggi sejak semalam',
            'bukti' => $buktiPdf,
        ])->assertRedirect();

        $pengajuan = DB::table('izin_siswa_pengajuan')->where('id_siswa', 11)->first();
        $this->assertNotNull($pengajuan);
        $this->assertNotEmpty($pengajuan->bukti);
        $this->assertStringStartsWith('izin-siswa/', (string) $pengajuan->bukti);
        Storage::disk('private')->assertExists((string) $pengajuan->bukti);

        $this->actingAs($ortu)->get(route('ortu.izin.bukti', $pengajuan->id))->assertOk();
        $this->actingAs($admin)->get(route('ortu.izin.bukti', $pengajuan->id))->assertOk();
        $this->actingAs($ortuLain)->get(route('ortu.izin.bukti', $pengajuan->id))->assertStatus(403);
    }

    public function test_piket_hari_ini_bisa_menyetujui_dan_guru_biasa_ditolak(): void
    {
        $ortu = $this->buatUser('ortu');
        $this->buatSiswa(11, '24010011', 'Anak A');
        $this->tautkan($ortu, 11);
        $kelas = $this->buatKelasAktif(11);

        $piket = $this->buatUser('guru');
        DB::table('master_guru')->insert([
            'id_guru' => 21,
            'id_user' => $piket->id,
            'nama_guru' => 'Guru Piket Uji',
            'nip' => '1987654321',
            'kode_guru' => 'PK',
        ]);
        $hariIndo = ['Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa', 'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu'][date('l')];
        DB::table('piket_jadwal')->insert([
            'id_guru' => 21,
            'hari' => $hariIndo,
            'id_tp' => $kelas['tp'],
            'id_smt' => $kelas['smt'],
        ]);

        $guruBiasa = $this->buatUser('guru');
        DB::table('master_guru')->insert([
            'id_guru' => 22,
            'id_user' => $guruBiasa->id,
            'nama_guru' => 'Guru Biasa Uji',
            'nip' => '1987654322',
            'kode_guru' => 'GB',
        ]);

        $idPengajuan = (int) DB::table('izin_siswa_pengajuan')->insertGetId([
            'id_siswa' => 11,
            'user_ortu_id' => $ortu->id,
            'tgl_mulai' => date('Y-m-d', strtotime('-1 day')),
            'tgl_selesai' => date('Y-m-d', strtotime('-1 day')),
            'jenis' => 'izin',
            'keterangan' => 'Keperluan keluarga mendesak',
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Guru yang tidak piket hari ini ditolak gerbang piket.
        $this->actingAs($guruBiasa)->get('guru/piket/izin-siswa')
            ->assertRedirect(url('guru/piket'));

        // Petugas piket hari ini melihat daftar dan bisa menyetujui.
        $this->actingAs($piket)->get('guru/piket/izin-siswa')
            ->assertOk()
            ->assertSee('Anak A');

        $this->actingAs($piket)->post('guru/piket/izin-siswa/'.$idPengajuan.'/approve')
            ->assertRedirect(url('guru/piket/izin-siswa'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('izin_siswa_pengajuan', ['id' => $idPengajuan, 'status' => 'approved', 'processed_by' => $piket->id]);
        $this->assertDatabaseHas('presensi_siswa', [
            'id_siswa' => 11,
            'tgl' => date('Y-m-d', strtotime('-1 day')),
            'status' => 'IZIN',
        ]);
    }

    public function test_ortu_berflag_wajib_ganti_password_diarahkan_lalu_bisa_mengganti(): void
    {
        $ortu = $this->buatUser('ortu', ['must_change_password' => true]);
        $this->buatSiswa(11, '24010011', 'Anak A');
        $this->tautkan($ortu, 11);

        $this->actingAs($ortu)->get('ortu/presensi')
            ->assertRedirect(url('ortu/ganti-password'));

        $this->actingAs($ortu)->post('ortu/ganti-password', [
            'old_password' => 'password',
            'new_password' => 'PasswordBaru123',
            'new_password_confirmation' => 'PasswordBaru123',
        ])->assertRedirect(url('ortu/presensi'));

        $baris = DB::table('users')->where('id', $ortu->id)->first();
        $this->assertTrue(Hash::check('PasswordBaru123', (string) $baris->password));
        $this->assertFalse((bool) $baris->must_change_password);
    }
}

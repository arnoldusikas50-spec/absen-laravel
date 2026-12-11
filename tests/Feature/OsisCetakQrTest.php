<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\KartuSiswaController;
use App\Models\OsisModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OsisCetakQrTest extends TestCase
{
    public function test_anggota_list_membawa_nomor_rfid_untuk_qr_absen(): void
    {
        $this->createOsisSchema();
        $this->insertAnggota('04A1B2C3');

        $anggota = OsisModel::getAnggotaList(1)[0];

        $this->assertSame('04A1B2C3', $anggota->nomor_rfid);
        // Nilai QR absen mengikuti kartu siswa: RFID didahulukan atas NIS.
        $this->assertSame('04A1B2C3', KartuSiswaController::nomorKartuSiswa($anggota));
    }

    public function test_qr_absen_jatuh_ke_nis_bila_rfid_kosong(): void
    {
        $this->createOsisSchema();
        $this->insertAnggota(null);

        $anggota = OsisModel::getAnggotaList(1)[0];

        $this->assertSame('24010001', KartuSiswaController::nomorKartuSiswa($anggota));
    }

    public function test_sisi_belakang_merender_qr_absen_dan_barcode_no_anggota(): void
    {
        $html = view('admin.presensi.osis.partials.kartu_osis_belakang', [
            'k' => (object) [
                'siswa' => (object) [
                    'nama' => 'ANDI A. TONI',
                    'qr_value' => '04A1B2C3',
                    'barcode_value' => 'OSIS-2026-002',
                ],
                'anggota' => (object) ['nama_periode' => 'PERIODE 2026/2027'],
                'jabatan' => 'KETUA',
                'no_anggota' => 'OSIS-2026-002',
                'ttl' => 'Taloi, 28 Januari 2008',
            ],
            'periode_aktif' => (object) ['pembina' => 'JAMES LELAN', 'nip_pembina' => '123'],
            'setting' => (object) ['kepsek' => 'KEPSEK', 'nip' => '-', 'kota' => 'Kab. Kupang'],
        ])->render();

        // Kelas qr-print-box penting: renderer QR di halaman cetak OSIS
        // memilih elemen lewat kelas itu.
        $this->assertStringContainsString('qr-print-box', $html);
        $this->assertStringContainsString('data-code="04A1B2C3"', $html);
        $this->assertStringContainsString('SCAN UNTUK ABSEN', $html);
        $this->assertStringContainsString('osis-back-qr-logo', $html);
        $this->assertStringContainsString('assets/img/osis.png', $html);
        $this->assertStringContainsString('data-barcode="OSIS-2026-002"', $html);
        $this->assertStringContainsString('NO. ANGGOTA', $html);
        // Nomor di bawah QR tidak lagi dicetak.
        $this->assertStringNotContainsString('osis-back-qr-code', $html);
        // Panel hak & kewajiban sudah dihapus; ruangnya untuk QR yang besar.
        $this->assertStringNotContainsString('HAK &amp; KEWAJIBAN ANGGOTA', $html);
        $this->assertStringNotContainsString('Mematuhi AD/ART OSIS', $html);
    }

    public function test_nama_sekolah_di_kartu_depan_dibagi_dua_baris_seimbang(): void
    {
        $html = view('admin.presensi.osis.partials.kartu_osis_depan', [
            'k' => (object) [
                'siswa' => (object) ['nama' => 'ANDI A. TONI', 'foto_url' => ''],
                'jabatan' => 'KETUA',
                'periode_nama' => 'PERIODE 2026/2027',
            ],
            'periode_aktif' => (object) ['tahun_mulai' => '2026', 'tahun_selesai' => '2027'],
            'setting' => (object) ['sekolah' => 'SMA NEGERI 1 AMFOANG TIMUR'],
            'logo_url' => '',
        ])->render();

        $this->assertStringContainsString(
            '<span class="osis-front-school-line">SMA NEGERI 1</span><span class="osis-front-school-line">AMFOANG TIMUR</span>',
            $html
        );
    }

    public function test_nama_sekolah_pendek_tetap_satu_baris(): void
    {
        $html = view('admin.presensi.osis.partials.kartu_osis_depan', [
            'k' => (object) [
                'siswa' => (object) ['nama' => 'ANDI A. TONI', 'foto_url' => ''],
                'jabatan' => 'KETUA',
                'periode_nama' => 'PERIODE 2026/2027',
            ],
            'periode_aktif' => (object) ['tahun_mulai' => '2026', 'tahun_selesai' => '2027'],
            'setting' => (object) ['sekolah' => 'SMPN 1 KUPANG'],
            'logo_url' => '',
        ])->render();

        $this->assertStringContainsString('<span class="osis-front-school-line">SMPN 1 KUPANG</span>', $html);
        $this->assertSame(1, substr_count($html, 'osis-front-school-line'));
    }

    private function createOsisSchema(): void
    {
        Schema::create('master_siswa', function (Blueprint $table): void {
            $table->increments('id_siswa');
            $table->string('nama');
            $table->string('nis')->nullable();
            $table->string('nisn')->nullable();
            $table->string('nomor_rfid')->nullable();
            $table->string('jenis_kelamin')->nullable();
            $table->string('tempat_lahir')->nullable();
            $table->date('tanggal_lahir')->nullable();
            $table->string('alamat')->nullable();
            $table->string('foto')->nullable();
        });
        Schema::create('osis_jabatan', function (Blueprint $table): void {
            $table->increments('id_jabatan');
            $table->string('nama_jabatan');
            $table->string('singkatan')->nullable();
            $table->integer('urutan')->default(0);
        });
        Schema::create('osis_periode', function (Blueprint $table): void {
            $table->increments('id_periode');
            $table->string('nama_periode');
            $table->string('tahun_mulai')->nullable();
            $table->string('tahun_selesai')->nullable();
        });
        Schema::create('osis_anggota', function (Blueprint $table): void {
            $table->increments('id_anggota');
            $table->unsignedInteger('id_siswa');
            $table->unsignedInteger('id_jabatan')->nullable();
            $table->unsignedInteger('id_periode')->nullable();
            $table->string('no_anggota')->nullable();
            $table->timestamps();
        });
    }

    private function insertAnggota(?string $nomorRfid): void
    {
        DB::table('master_siswa')->insert([
            'id_siswa' => 5,
            'nama' => 'ANDI A. TONI',
            'nis' => '24010001',
            'nisn' => '0061234567',
            'nomor_rfid' => $nomorRfid,
        ]);
        DB::table('osis_jabatan')->insert([
            'id_jabatan' => 1,
            'nama_jabatan' => 'Ketua',
            'singkatan' => 'KET',
            'urutan' => 1,
        ]);
        DB::table('osis_periode')->insert([
            'id_periode' => 1,
            'nama_periode' => 'PERIODE 2026/2027',
            'tahun_mulai' => '2026',
            'tahun_selesai' => '2027',
        ]);
        DB::table('osis_anggota')->insert([
            'id_anggota' => 1,
            'id_siswa' => 5,
            'id_jabatan' => 1,
            'id_periode' => 1,
            'no_anggota' => 'OSIS-2026-002',
        ]);
    }
}

<?php

namespace App\Http\Controllers\Concerns;

use App\Services\PresensiSiswaSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper untuk check-in, check-out, dan update jam presensi siswa.
 * Dipisahkan agar controller tetap ringkas dan mudah diuji.
 */
trait PresensiSiswaCheckInOutHelpers
{
    public function checkIn(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
        }

        $idSiswa = static::intVal($this->request->input('id_siswa'));
        $idKelas = static::intVal($this->request->input('id_kelas'));
        $tgl = static::strVal($this->request->input('tgl')) ?: date('Y-m-d');
        $jamMasuk = static::strVal($this->request->input('jam_masuk')) ?: date('H:i:s');

        if (! $idSiswa || ! $idKelas) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak lengkap']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }
        if (! $this->validTgl($tgl) || $tgl > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid']);
        }
        if (! $this->validJam($jamMasuk)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam tidak valid']);
        }
        $jamMasuk = $this->normJam($jamMasuk);
        if (! $this->isSiswaKelas($idSiswa, $idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Siswa bukan anggota kelas ini']);
        }
        $idGuru = $this->resolveGuruId();

        // Cegah check-in pada hari libur (mingguan/nasional)
        $liburMsg = $this->isHariLibur($tgl);
        if ($liburMsg) {
            return $this->response->json(['status' => false, 'message' => $liburMsg]);
        }

        $db = DB::connection();
        // Grain unik = (id_siswa, tgl): cari tanpa filter kelas agar baris yang
        // tercipta di kelas lain (siswa pindah kelas) tetap ketemu lalu
        // dikembalikan ke kelas aktif — selaras checkOut()/scanQr().
        $existing = $db->table('presensi_siswa')
            ->where('id_siswa', $idSiswa)
            ->where('tgl', $tgl)
            ->first();

        try {
            if ($existing) {
                if (! empty($existing->jam_masuk)) {
                    return $this->response->json([
                        'status' => false,
                        'message' => 'Siswa sudah check-in pada '.substr(static::strVal($existing->jam_masuk), 0, 5),
                    ]);
                }
                if (in_array($existing->status, ['SAKIT', 'IZIN', 'ALPA'], true)) {
                    return $this->response->json([
                        'status' => false,
                        'message' => 'Siswa berstatus '.$existing->status.'. Ubah status dulu via Simpan Absensi.',
                    ]);
                }
                $manualIn = ['jam_masuk' => $jamMasuk, 'status' => 'HADIR', 'updated_at' => date('Y-m-d H:i:s')];
                if ($idGuru) {
                    $manualIn['id_guru'] = $idGuru;
                }
                // Pindah kelas: kembalikan baris ke kelas aktif yang diminta.
                if (static::intVal($existing->id_kelas ?? 0) !== $idKelas) {
                    $manualIn['id_kelas'] = $idKelas;
                }
                try {
                    if (Schema::hasColumn('presensi_siswa', 'sumber_masuk')) {
                        $manualIn['sumber_masuk'] = 'manual';
                    }
                    $ipM = (string) $this->request->ip();
                    if ($ipM !== '' && Schema::hasColumn('presensi_siswa', 'ip_masuk')) {
                        $manualIn['ip_masuk'] = substr(static::strVal($ipM), 0, 45);
                    }
                } catch (\Throwable $e) {
                }
                // Guard idempoten: update hanya bila jam_masuk masih kosong,
                // agar submit paralel tidak menulis ganda lalu sinkron poin ganda.
                $terupdate = $db->table('presensi_siswa')
                    ->where('id', $existing->id)
                    ->whereNull('jam_masuk')
                    ->update($manualIn);
                if ($terupdate === 0) {
                    $finalIn = $db->table('presensi_siswa')->select('jam_masuk')->where('id', $existing->id)->first();

                    return $this->response->json([
                        'status' => false,
                        'message' => 'Siswa sudah check-in pada '.substr((string) ($finalIn->jam_masuk ?? $jamMasuk), 0, 5),
                    ]);
                }
                PresensiSiswaSyncService::sinkron(static::intVal($existing->id));
            } else {
                try {
                    $rowIn = [
                        'id_kelas' => $idKelas,
                        'id_siswa' => $idSiswa,
                        'id_mapel' => null,
                        'id_guru' => $idGuru,
                        'tgl' => $tgl,
                        'jam_masuk' => $jamMasuk,
                        'status' => 'HADIR',
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];
                    try {
                        if (Schema::hasColumn('presensi_siswa', 'sumber_masuk')) {
                            $rowIn['sumber_masuk'] = 'manual';
                        }
                        $ipM2 = (string) $this->request->ip();
                        if ($ipM2 !== '' && Schema::hasColumn('presensi_siswa', 'ip_masuk')) {
                            $rowIn['ip_masuk'] = substr(static::strVal($ipM2), 0, 45);
                        }
                    } catch (\Throwable $e) {
                    }
                    $db->table('presensi_siswa')->insert($rowIn);
                } catch (\Exception $e) {
                    // Balapan insert ganda (unique key) → anggap sudah ada
                    $m = strtolower($e->getMessage().' '.$e->getCode());
                    if (str_contains($m, 'duplicate') || str_contains($m, 'uq_ps') || str_contains($m, '1062')) {
                        return $this->response->json(['status' => false, 'message' => 'Data sudah dicatat (duplikat dicegah)']);
                    }
                    throw $e;
                }
                PresensiSiswaSyncService::sinkron((int) DB::getPdo()->lastInsertId());
            }

            return $this->response->json([
                'status' => true,
                'message' => 'Check-in berhasil pukul '.substr(static::strVal($jamMasuk), 0, 5),
                'jam_masuk' => substr(static::strVal($jamMasuk), 0, 5),
            ]);

        } catch (\Exception $e) {
            Log::error('[PresensiSiswa::checkIn] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Terjadi kesalahan server']);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Check-Out satu siswa (catat jam_keluar)
    // POST: id_siswa, id_kelas, tgl, jam_keluar
    // ─────────────────────────────────────────────────────────────────────────

    public function checkOut(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
        }

        $idSiswa = static::intVal($this->request->input('id_siswa'));
        $idKelas = static::intVal($this->request->input('id_kelas'));
        $tgl = static::strVal($this->request->input('tgl')) ?: date('Y-m-d');
        $jamKeluar = static::strVal($this->request->input('jam_keluar')) ?: date('H:i:s');

        if (! $idSiswa || ! $idKelas) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak lengkap']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }
        if (! $this->validTgl($tgl) || $tgl > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid']);
        }
        if (! $this->validJam($jamKeluar)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam keluar tidak valid']);
        }
        $jamKeluar = $this->normJam($jamKeluar);

        // Sama seperti checkIn(): jangan isi jam pada hari libur. Baris
        // presence di hari libur bisa saja berasal dari data lama sebelum
        // validasi ini ada, jadi penutupannya tidak cukup hanya di check-in.
        $liburMsg = $this->isHariLibur($tgl);
        if ($liburMsg) {
            return $this->response->json(['status' => false, 'message' => $liburMsg]);
        }

        $db = DB::connection();
        // Grain unik = (id_siswa, tgl): cari tanpa filter kelas agar baris
        // yang tercatat di kelas lain tetap ketemu, lalu selaraskan kelasnya.
        $existing = $db->table('presensi_siswa')
            ->where('id_siswa', $idSiswa)
            ->where('tgl', $tgl)
            ->first();

        if (! $this->isSiswaKelas($idSiswa, $idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Siswa bukan anggota kelas ini']);
        }

        if (! $existing) {
            return $this->response->json([
                'status' => false,
                'message' => 'Siswa belum check-in hari ini',
            ]);
        }

        if ($existing->status !== 'HADIR') {
            return $this->response->json([
                'status' => false,
                'message' => 'Absen Pulang hanya untuk siswa berstatus HADIR (saat ini: '.$existing->status.')',
            ]);
        }

        if (empty($existing->jam_masuk)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Jam masuk belum tercatat',
            ]);
        }

        if (! empty($existing->jam_keluar)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Siswa sudah check-out pada '.substr(static::strVal($existing->jam_keluar), 0, 5),
            ]);
        }

        if ($jamKeluar < substr(static::strVal($existing->jam_masuk), 0, 8)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Jam keluar tidak boleh lebih awal dari jam masuk ('.substr(static::strVal($existing->jam_masuk), 0, 5).')',
            ]);
        }

        try {
            $manualOut = ['jam_keluar' => $jamKeluar, 'updated_at' => date('Y-m-d H:i:s')];
            // Pindah kelas: kembalikan baris ke kelas aktif yang diminta.
            if (static::intVal($existing->id_kelas ?? 0) !== $idKelas) {
                $manualOut['id_kelas'] = $idKelas;
            }
            try {
                if (Schema::hasColumn('presensi_siswa', 'sumber_keluar')) {
                    $manualOut['sumber_keluar'] = 'manual';
                }
                $ipO = (string) $this->request->ip();
                if ($ipO !== '' && Schema::hasColumn('presensi_siswa', 'ip_keluar')) {
                    $manualOut['ip_keluar'] = substr(static::strVal($ipO), 0, 45);
                }
                // Koreksi manual melengkapi pulang yang tadi ditandai cron.
                if (Schema::hasColumn('presensi_siswa', 'pulang_tidak_tercatat')) {
                    $manualOut['pulang_tidak_tercatat'] = 0;
                }
            } catch (\Throwable $e) {
            }
            // Guard idempoten: jangan timpa jam_keluar yang sudah terisi
            // (double-submit/check-out paralel) — update hanya bila masih kosong.
            $terupdate = $db->table('presensi_siswa')
                ->where('id', $existing->id)
                ->whereNull('jam_keluar')
                ->update($manualOut);
            if ($terupdate === 0) {
                return $this->response->json([
                    'status' => false,
                    'message' => 'Siswa sudah check-out (dicegah saat menyimpan)',
                ]);
            }
            PresensiSiswaSyncService::sinkron(static::intVal($existing->id));

            return $this->response->json([
                'status' => true,
                'message' => 'Absen Pulang berhasil pukul '.substr(static::strVal($jamKeluar), 0, 5),
                'jam_keluar' => substr(static::strVal($jamKeluar), 0, 5),
            ]);

        } catch (\Exception $e) {
            Log::error('[PresensiSiswa::checkOut] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Terjadi kesalahan server']);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Update jam masuk/keluar satu siswa secara manual
    // POST: id_siswa, id_kelas, tgl, jam_masuk (opsional), jam_keluar (opsional)
    // ─────────────────────────────────────────────────────────────────────────

    public function updateJam(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
        }

        $idSiswa = static::intVal($this->request->input('id_siswa'));
        $idKelas = static::intVal($this->request->input('id_kelas'));
        $tgl = static::strVal($this->request->input('tgl'));
        $jamMasuk = static::strVal($this->request->input('jam_masuk'));
        $jamKeluar = static::strVal($this->request->input('jam_keluar'));

        if (! $idSiswa || ! $idKelas || ! $this->validTgl($tgl)) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak lengkap']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }
        if ($tgl > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid']);
        }
        if ($jamMasuk === '' && $jamKeluar === '') {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada jam yang diubah']);
        }
        if ($jamMasuk !== '' && ! $this->validJam($jamMasuk)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam masuk tidak valid']);
        }
        if ($jamKeluar !== '' && ! $this->validJam($jamKeluar)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam keluar tidak valid']);
        }

        // Koreksi jam pada hari libur ditolak. Endpoint ini bukan sekadar
        // mengubah angka: ia juga mempromosikan baris TANPA_KETERANGAN
        // menjadi HADIR (lihat di bawah), jadi lewat sini kehadiran bisa
        // dibuat pada hari yang tidak seharusnya ada kehadiran.
        // Kalau memang ada kegiatan pada hari yang kini ditandai libur,
        // ubah dulu status liburnya di /settings, baru koreksi datanya.
        $liburMsg = $this->isHariLibur($tgl);
        if ($liburMsg) {
            return $this->response->json(['status' => false, 'message' => $liburMsg]);
        }

        $db = DB::connection();
        // Grain unik = (id_siswa, tgl): cari tanpa filter kelas agar baris
        // yang tercatat di kelas lain tetap ketemu, lalu selaraskan kelasnya.
        $existing = $db->table('presensi_siswa')
            ->where('id_siswa', $idSiswa)
            ->where('tgl', $tgl)
            ->first();

        if (! $this->isSiswaKelas($idSiswa, $idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Siswa bukan anggota kelas ini']);
        }

        if (! $existing) {
            return $this->response->json(['status' => false, 'message' => 'Data presensi tidak ditemukan']);
        }

        if (in_array($existing->status, ['SAKIT', 'IZIN', 'ALPA'], true)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengatur jam untuk status '.$existing->status]);
        }

        $effMasuk = ($jamMasuk !== '') ? $this->normJam($jamMasuk) : substr(static::strVal($existing->jam_masuk ?? ''), 0, 8);
        $effKeluar = ($jamKeluar !== '') ? $this->normJam($jamKeluar) : substr(static::strVal($existing->jam_keluar ?? ''), 0, 8);
        if ($effMasuk !== '' && $effKeluar !== '' && $effKeluar < $effMasuk) {
            return $this->response->json(['status' => false, 'message' => 'Jam keluar tidak boleh lebih awal dari jam masuk']);
        }
        // Jam keluar tanpa jam masuk = state yatim: tolak, isi masuk dulu.
        if ($effMasuk === '' && $effKeluar !== '') {
            return $this->response->json(['status' => false, 'message' => 'Isi jam masuk dulu sebelum jam keluar']);
        }

        $updateData = ['updated_at' => date('Y-m-d H:i:s')];

        // Pindah kelas: kembalikan baris ke kelas aktif yang diminta.
        if (static::intVal($existing->id_kelas ?? 0) !== $idKelas) {
            $updateData['id_kelas'] = $idKelas;
        }

        if ($jamMasuk !== '') {
            $updateData['jam_masuk'] = $this->normJam($jamMasuk);
        }
        if ($jamKeluar !== '') {
            $updateData['jam_keluar'] = $this->normJam($jamKeluar);
        }

        // Isi jam masuk pada baris TANPA_KETERANGAN = kehadiran → promosikan ke HADIR
        if ($existing->status === 'TANPA_KETERANGAN' && isset($updateData['jam_masuk'])) {
            $updateData['status'] = 'HADIR';
        }

        try {
            $db->table('presensi_siswa')->where('id', $existing->id)->update($updateData);

            // Koreksi jam bisa mengubah status keterlambatan → poin dihitung ulang.
            PresensiSiswaSyncService::sinkron(static::intVal($existing->id));

            return $this->response->json(['status' => true, 'message' => 'Jam berhasil diperbarui', 'promoted' => ($updateData['status'] ?? null) === 'HADIR']);
        } catch (\Exception $e) {
            Log::error('[PresensiSiswa::updateJam] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Terjadi kesalahan server']);
        }
    }
}

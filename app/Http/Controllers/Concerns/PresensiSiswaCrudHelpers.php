<?php

namespace App\Http\Controllers\Concerns;

use App\Services\PresensiBdrService;
use App\Services\PresensiSiswaSyncService;
use App\Services\SiswaPoinService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper presensi siswa untuk PresensiSiswaController (PresensiSiswaCrudHelpers).
 */
trait PresensiSiswaCrudHelpers
{
    // ─────────────────────────────────────────────────────────────────────────
    // HALAMAN UTAMA — input presensi harian
    // ─────────────────────────────────────────────────────────────────────────

    public function index(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        // Halaman input — batasi untuk pengelola (siswa tak boleh mengisi sendiri)
        if (! $this->canManageSiswa()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $user = $this->getUser();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $kelass = ($tp && $smt)
            ? $this->dropdownModel->getAllKelas($tp->id_tp, $smt->id_smt)
            : [];

        // Guru non-piket hanya melihat kelasnya sendiri di dropdown
        $allowed = $this->allowedKelasIds();
        if ($allowed !== null) {
            $kelass = array_intersect_key($kelass, array_flip($allowed));
        }

        // Jam default "Semua Hadir" mengikuti /settings (absensi_setting),
        // dengan override jadwal per hari bila ada (sama seperti scan QR).
        $absenSet = $this->absenSettingModel->first();
        $jamMasukDef = static::jamPendek($absenSet->jam_masuk ?? null, '07:15');
        $jamPulangDef = static::jamPendek($absenSet->jam_pulang ?? null, '14:00');
        $jadwalMap = [];
        try {
            $dbSet = DB::connection();
            if (Schema::hasTable('absensi_jadwal_kerja')) {
                foreach ($dbSet->table('absensi_jadwal_kerja')->select('hari', 'jam_masuk', 'jam_pulang')->get() as $j) {
                    $h = static::intVal($j->hari ?? 0);
                    if ($h < 1 || $h > 7) {
                        continue;
                    }
                    $jadwalMap[$h] = [
                        'masuk' => static::jamPendek($j->jam_masuk ?? null, $jamMasukDef),
                        'pulang' => static::jamPendek($j->jam_pulang ?? null, $jamPulangDef),
                    ];
                }
            }
        } catch (\Throwable $e) {
        }

        return view('presensi_siswa.index', [
            'user' => $user,
            'judul' => 'Presensi Siswa',
            'subjudul' => 'Kelola Absensi Harian Siswa',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'kelass' => $kelass,
            'jam_masuk_default' => $jamMasukDef,
            'jam_pulang_default' => $jamPulangDef,
            'jadwal_kerja_map' => $jadwalMap,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Daftar siswa per kelas
    // ─────────────────────────────────────────────────────────────────────────

    public function getSiswa(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $idKelas = static::intVal($this->request->input('id_kelas'));

        if (! $idKelas) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak lengkap']);
        }

        // TP/SMT diambil dari server (aktif), bukan dari POST client
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $db = DB::connection();
        if (! $db->table('master_kelas')->where('id_kelas', $idKelas)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak ditemukan']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }

        $siswa = $this->presensiModel->getSiswaByKelas($idKelas, $tp->id_tp, $smt->id_smt);
        foreach ($siswa as $s) {
            $s->foto_url = static::resolveFotoSiswa($s->foto, $s->nis);
        }

        return $this->response->json(['status' => true, 'data' => $siswa]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Data presensi yang sudah ada hari ini (untuk pre-fill form)
    // ─────────────────────────────────────────────────────────────────────────

    public function getPresensi(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $idKelas = static::intVal($this->request->input('id_kelas'));
        $tgl = static::strVal($this->request->input('tgl'));

        if (! $idKelas || ! $this->validTgl($tgl)) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak lengkap']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }

        // Grain harian tak butuh filter TP/SMT (satu baris per siswa per hari)
        $presensi = $this->presensiModel->getPresensiSiswa($idKelas, null, $tgl);

        return $this->response->json(['status' => true, 'data' => $presensi]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Kelas yang BDR (belajar dari rumah) pada satu tanggal
    // Dipakai halaman input: saran status BDR bila kelas terjadwal tidak KBM
    // di sekolah (mis. ujian kelas XII meliburkan kelas X & XI).
    // ─────────────────────────────────────────────────────────────────────────

    public function getBdr(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tgl = static::strVal($this->request->input('tgl'));
        if (! $this->validTgl($tgl)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid']);
        }

        $peta = [];
        try {
            foreach ((new PresensiBdrService)->kelasTerdampak($tgl) as $idKelas => $evt) {
                $peta[static::strVal($idKelas)] = trim(static::strVal($evt->judul ?? '')) ?: 'Belajar dari rumah';
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswa::getBdr] '.$e->getMessage());
        }

        return $this->response->json(['status' => true, 'data' => (object) $peta]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Simpan status kehadiran batch (upsert per siswa)
    // Dipakai untuk input massal status HADIR/SAKIT/IZIN/ALPA/TANPA_KETERANGAN/BDR
    // ─────────────────────────────────────────────────────────────────────────

    public function save(): mixed
    {
        // Panitia boleh input seperti di halaman index (hapus tetap admin/guru)
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
        }

        $idKelas = static::intVal($this->request->input('id_kelas'));
        $tgl = static::strVal($this->request->input('tgl'));
        $jamMasuk = static::strVal($this->request->input('jam_masuk')) ?: date('H:i:s');
        $presensi = $this->request->input('presensi');

        if (! $idKelas || ! $this->validTgl($tgl) || empty($presensi) || ! is_array($presensi)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap (kelas/tanggal tidak valid)']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }
        if ($tgl > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengisi presensi tanggal masa depan']);
        }
        if (! $this->validJam($jamMasuk)) {
            $jamMasuk = date('H:i:s');
        }
        $jamMasuk = $this->normJam($jamMasuk);
        $idGuru = $this->resolveGuruId();

        $db = DB::connection();

        // Hari libur: validasi di server. Scan QR sudah diblokir oleh
        // isHariLibur(), tapi POST langsung ke endpoint ini sebelumnya tetap
        // bisa mengisi HADIR pada hari libur — dan itu menggeser rekap
        // kehadiran, hitungan keterlambatan, serta poin disiplin siswa.
        // SAKIT / IZIN / ALPA tetap boleh: itu keterangan keadaan, bukan kehadiran.
        $isHariLibur = $this->isHariLibur($tgl);
        $liburLabel = $isHariLibur ? $isHariLibur : null;

        DB::beginTransaction();

        $saved = 0;
        $skipped = 0;
        $ditolakLibur = 0;
        $savedIds = [];

        try {
            foreach ($presensi as $item) {
                if (! is_array($item)) {
                    $skipped++;

                    continue;
                }
                $idSiswa = static::intVal($item['id_siswa'] ?? 0);
                $status = strtoupper(trim(static::strVal($item['status'] ?? 'TANPA_KETERANGAN')));
                $keterangan = mb_substr(trim(static::strVal($item['keterangan'] ?? '')), 0, 500);
                $jamMasukItem = trim(static::strVal($item['jam_masuk'] ?? ''));
                $jamKeluarItem = trim(static::strVal($item['jam_keluar'] ?? ''));

                if (! $idSiswa || ! $this->isSiswaKelas($idSiswa, $idKelas)) {
                    $skipped++;

                    continue;
                }
                if (! in_array($status, static::VALID_STATUS, true)) {
                    $status = 'TANPA_KETERANGAN';
                }
                // Hari libur: HADIR dihitung sebagai hari kerja sehingga harus
                // ditolak. SAKIT/IZIN/ALPA tetap dicatat sebagai keterangan.
                if ($liburLabel !== null && in_array($status, ['HADIR', 'TANPA_KETERANGAN'], true)) {
                    $ditolakLibur++;

                    continue;
                }
                if ($jamMasukItem !== '' && ! $this->validJam($jamMasukItem)) {
                    $jamMasukItem = '';
                }
                if ($jamKeluarItem !== '' && ! $this->validJam($jamKeluarItem)) {
                    $jamKeluarItem = '';
                }
                if ($jamMasukItem !== '') {
                    $jamMasukItem = $this->normJam($jamMasukItem);
                }
                if ($jamKeluarItem !== '') {
                    $jamKeluarItem = $this->normJam($jamKeluarItem);
                }
                // Keluar tak boleh lebih awal dari masuk
                if ($jamMasukItem !== '' && $jamKeluarItem !== '' && $jamKeluarItem < $jamMasukItem) {
                    $jamKeluarItem = '';
                }

                // Satu baris per siswa per hari (UNIQUE id_siswa+tgl).
                // Maks 2x percobaan: bila insert tabrakan unique key karena
                // submit ganda bersamaan, baca ulang lalu update — bukan rollback.
                $done = false;
                for ($attempt = 0; $attempt < 2 && ! $done; $attempt++) {
                    $existing = $db->table('presensi_siswa')
                        ->where('id_siswa', $idSiswa)
                        ->where('tgl', $tgl)
                        ->first();

                    $rowData = [
                        'id_kelas' => $idKelas,
                        'id_siswa' => $idSiswa,
                        'id_mapel' => null,
                        'id_guru' => $idGuru,
                        'tgl' => $tgl,
                        'status' => $status,
                        'keterangan' => $keterangan !== '' ? $keterangan : null,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];
                    try {
                        if ($status === 'HADIR' && Schema::hasColumn('presensi_siswa', 'sumber_masuk')) {
                            $rowData['sumber_masuk'] = 'manual';
                        }
                    } catch (\Throwable $e) {
                    }

                    if ($existing) {
                        if (in_array($status, static::STATUS_TANPA_JAM, true)) {
                            // Status berizin tak menyimpan jam kehadiran
                            $rowData['jam_masuk'] = null;
                            $rowData['jam_keluar'] = null;
                        } else {
                            // Jangan timpa jam yang sudah terisi; baris TANPA_KETERANGAN tanpa jam
                            if (empty($existing->jam_masuk)) {
                                $rowData['jam_masuk'] = $status === 'HADIR'
                                    ? ($jamMasukItem !== '' ? $jamMasukItem : $jamMasuk)
                                    : ($jamMasukItem !== '' ? $jamMasukItem : null);
                            }
                            if (empty($existing->jam_keluar) && $jamKeluarItem !== '' && $status === 'HADIR') {
                                $rowData['jam_keluar'] = $jamKeluarItem;
                            }
                        }
                        $db->table('presensi_siswa')->where('id', $existing->id)->update($rowData);
                        $savedIds[] = static::intVal($existing->id);
                        $done = true;
                    } else {
                        $rowData['jam_masuk'] = $status === 'HADIR'
                            ? ($jamMasukItem !== '' ? $jamMasukItem : $jamMasuk)
                            : null;
                        $rowData['jam_keluar'] = ($status === 'HADIR' && $jamKeluarItem !== '') ? $jamKeluarItem : null;
                        $rowData['created_at'] = date('Y-m-d H:i:s');
                        try {
                            $db->table('presensi_siswa')->insert($rowData);
                            $savedIds[] = (int) DB::getPdo()->lastInsertId();
                            $done = true;
                        } catch (\Throwable $ie) {
                            if (! static::isDuplicateKey($ie)) {
                                throw $ie;
                            }
                            // Balapan insert: iterasi berikut menemukan barisnya lalu update
                        }
                    }
                }
                if (! $done) {
                    throw new \RuntimeException('Gagal menyimpan presensi siswa '.$idSiswa.' (konflik tulis)');
                }
                $saved++;
            }

            DB::commit();

            // Poin dan denda dihitung setelah commit supaya keduanya tidak
            // berdiri di atas data yang belum benar-benar tersimpan.
            foreach ($savedIds as $sid) {
                PresensiSiswaSyncService::sinkron($sid);
            }

            $msg = "Presensi {$saved} siswa berhasil disimpan";
            if ($skipped > 0) {
                $msg .= " ({$skipped} dilewati: bukan anggota kelas aktif)";
            }
            if ($ditolakLibur > 0) {
                $msg .= " ({$ditolakLibur} ditolak: {$liburLabel})";
            }

            return $this->response->json([
                'status' => true,
                'message' => $msg,
                'saved' => $saved,
                'skipped' => $skipped,
                'ditolak_libur' => $ditolakLibur,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[PresensiSiswa::save] '.$e->getMessage());

            // Detail exception hanya ke log — pesan mentah bisa memuat SQL/struktur data.
            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan presensi — tidak ada yang tersimpan, coba lagi atau periksa log aplikasi.']);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Hapus satu record presensi
    // ─────────────────────────────────────────────────────────────────────────

    public function delete(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
        }

        $id = static::intVal($this->request->input('id'));
        if (! $id) {
            return $this->response->json(['status' => false, 'message' => 'ID tidak ditemukan']);
        }

        $db = DB::connection();
        $row = $db->table('presensi_siswa')->where('id', $id)->first();
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak ditemukan']);
        }
        // Sanity: baris harus menunjuk ke kelas yang benar-benar ada
        if (! $db->table('master_kelas')->where('id_kelas', $row->id_kelas)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Kelas pada data tidak valid']);
        }
        if (! $this->kelasAllowed(static::intVal($row->id_kelas))) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }
        $deleted = $db->table('presensi_siswa')->where('id', ['id' => $id])->delete();

        if ($deleted) {
            // Pengurangan poin otomatis ikut dicabut agar tidak ada poin yatim.
            SiswaPoinService::batalkan($id);
        }

        return $this->response->json([
            'status' => (bool) $deleted,
            'message' => $deleted ? 'Data berhasil dihapus' : 'Gagal menghapus data',
        ]);
    }
}

<?php

namespace App\Http\Controllers\Ortu;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Siswa\PresensiController as SiswaPresensiController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Portal orang tua/wali (role 'ortu'): hanya dapat melihat presensi
 * anak-anak yang tertaut di ortu_anak dan mengajukan izin/sakit anak.
 * Semua akses data divalidasi terhadap tautan tersebut di server.
 */
class OrtuController extends BaseController
{
    public function index(): mixed
    {
        if (! $this->inGroup('ortu')) {
            return redirect()->to('dashboard')->with('error', 'Akses khusus orang tua/wali.');
        }

        $anakList = $this->anakTertaut();
        $bulan = trim(static::strVal($this->request->query('bulan') ?? date('Y-m')));
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan) !== 1) {
            $bulan = date('Y-m');
        }

        $diminta = static::intVal($this->request->query('id_siswa'));
        $siswa = null;
        foreach ($anakList as $candidate) {
            if ($diminta > 0 && static::intVal($candidate->id_siswa) === $diminta) {
                $siswa = $candidate;
                break;
            }
        }
        $siswa ??= $anakList[0] ?? null;

        $today = null;
        $stats = ['hadir' => 0, 'izin' => 0, 'sakit' => 0, 'alpha' => 0, 'bdr' => 0, 'tanpa_keterangan' => 0, 'total' => 0];
        $riwayat = [];
        $pengajuan = [];

        if ($siswa !== null) {
            $idSiswa = static::intVal($siswa->id_siswa);
            try {
                $db = DB::connection();
                if (Schema::hasTable('presensi_siswa')) {
                    $today = $db->table('presensi_siswa')
                        ->where('id_siswa', $idSiswa)
                        ->where('tgl', date('Y-m-d'))
                        ->first();

                    $rows = $db->table('presensi_siswa')
                        ->select('tgl', 'status', 'jam_masuk', 'jam_keluar', 'keterangan')
                        ->where('id_siswa', $idSiswa)
                        ->where('tgl', '>=', $bulan.'-01')
                        ->where('tgl', '<', date('Y-m-d', strtotime($bulan.'-01 +1 month') ?: time()))
                        ->orderBy('tgl', 'desc')
                        ->get();
                    foreach ($rows as $r) {
                        $kategori = SiswaPresensiController::normalizeStatus($r->status ?? null);
                        $stats['total']++;
                        if (isset($stats[$kategori])) {
                            $stats[$kategori]++;
                        }
                        $r->kategori = $kategori;
                        $riwayat[] = $r;
                    }
                }
                if (Schema::hasTable('izin_siswa_pengajuan')) {
                    $pengajuan = $db->table('izin_siswa_pengajuan')
                        ->where('user_ortu_id', (int) $this->getUserId())
                        ->where('id_siswa', $idSiswa)
                        ->orderByDesc('created_at')
                        ->limit(10)
                        ->get()
                        ->all();
                }
            } catch (\Throwable $e) {
                Log::error('[Ortu] muat portal gagal: '.$e->getMessage());
            }
        }

        return view('members.ortu.presensi', [
            'title' => 'Presensi Anak',
            'anakList' => $anakList,
            'siswa' => $siswa,
            'bulan' => $bulan,
            'today' => $today,
            'todayCat' => $today ? SiswaPresensiController::normalizeStatus($today->status ?? null) : null,
            'stats' => $stats,
            'riwayat' => $riwayat,
            'pengajuan' => $pengajuan,
            'user' => $this->getUser(),
        ]);
    }

    /**
     * Ajukan izin/sakit anak (status pending sampai admin menyetujui).
     */
    public function ajukanIzin(): mixed
    {
        if (! $this->inGroup('ortu')) {
            return redirect()->to('dashboard')->with('error', 'Akses khusus orang tua/wali.');
        }

        $idSiswa = static::intVal($this->request->input('id_siswa'));
        $siswa = $this->resolveAnak($idSiswa);
        $kembali = static fn (string $pesan, bool $error = true) => redirect()->to('ortu/presensi?id_siswa='.$idSiswa)
            ->with($error ? 'error' : 'success', $pesan);

        if ($siswa === null) {
            return redirect()->to('ortu/presensi')->with('error', 'Anak tersebut tidak tertaut ke akun Anda.');
        }

        $tglMulai = trim(static::strVal($this->request->input('tgl_mulai')));
        $tglSelesai = trim(static::strVal($this->request->input('tgl_selesai')));
        $jenis = strtolower(trim(static::strVal($this->request->input('jenis'))));
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 500);

        $tsMulai = strtotime($tglMulai) ?: 0;
        $tsSelesai = strtotime($tglSelesai) ?: 0;
        if ($tsMulai === 0 || $tsSelesai === 0 || date('Y-m-d', $tsMulai) !== $tglMulai || date('Y-m-d', $tsSelesai) !== $tglSelesai) {
            return $kembali('Tanggal mulai/selesai tidak valid.');
        }
        if ($tsSelesai < $tsMulai) {
            return $kembali('Tanggal selesai lebih awal dari tanggal mulai.');
        }
        if ((int) round(($tsSelesai - $tsMulai) / 86400) > 31) {
            return $kembali('Rentang pengajuan maksimal 31 hari. Ajukan bertahap bila lebih panjang.');
        }
        if ($tsMulai < strtotime(date('Y-m-d', time() - 30 * 86400)) || $tsMulai > strtotime(date('Y-m-d', time() + 90 * 86400))) {
            return $kembali('Tanggal pengajuan di luar rentang yang diizinkan (30 hari ke belakang s.d. 90 hari ke depan).');
        }
        if (! in_array($jenis, ['izin', 'sakit'], true)) {
            return $kembali('Jenis pengajuan harus Izin atau Sakit.');
        }
        if (strlen($keterangan) < 10) {
            return $kembali('Keterangan wajib diisi (minimal 10 karakter) agar dapat diverifikasi.');
        }

        // Lampiran bukti opsional (surat dokter/screenshot), disk privat.
        $buktiPath = null;
        $namaBuktiBaru = '';
        $fileBukti = $this->request->file('bukti');
        if ($fileBukti && $fileBukti->isValid()) {
            if (! in_array(strtolower($fileBukti->guessExtension() ?? ''), ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                return $kembali('Bukti harus berupa PDF/JPG/PNG.');
            }
            if ($fileBukti->getSize() > 2 * 1024 * 1024) {
                return $kembali('Ukuran bukti maksimal 2 MB.');
            }
            $namaBuktiBaru = $fileBukti->hashName();
            if (Storage::disk('private')->putFileAs('izin-siswa', $fileBukti, $namaBuktiBaru) === false) {
                return $kembali('Bukti gagal disimpan. Coba lagi.');
            }
            $buktiPath = 'izin-siswa/'.$namaBuktiBaru;
        }

        try {
            $db = DB::connection();
            $overlap = $db->table('izin_siswa_pengajuan')
                ->where('id_siswa', $idSiswa)
                ->where('status', 'pending')
                ->where('tgl_mulai', '<=', $tglSelesai)
                ->where('tgl_selesai', '>=', $tglMulai)
                ->count();
            if ($overlap > 0) {
                return $kembali('Sudah ada pengajuan yang masih menunggu persetujuan pada rentang tanggal tersebut.');
            }

            $insertPengajuan = [
                'id_siswa' => $idSiswa,
                'user_ortu_id' => (int) $this->getUserId(),
                'tgl_mulai' => $tglMulai,
                'tgl_selesai' => $tglSelesai,
                'jenis' => $jenis,
                'keterangan' => $keterangan,
                'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($buktiPath !== null && Schema::hasColumn('izin_siswa_pengajuan', 'bukti')) {
                $insertPengajuan['bukti'] = $buktiPath;
            }
            $db->table('izin_siswa_pengajuan')->insert($insertPengajuan);
        } catch (\Throwable $e) {
            if ($namaBuktiBaru !== '') {
                try {
                    Storage::disk('private')->delete('izin-siswa/'.$namaBuktiBaru);
                } catch (\Throwable $ignored) {
                }
            }
            Log::error('[Ortu] ajukan izin gagal: '.$e->getMessage());

            return $kembali('Pengajuan gagal disimpan. Coba lagi atau hubungi sekolah.');
        }

        $this->saveAuditLog(2, 'Orang tua mengajukan izin siswa #'.$idSiswa.' ('.$tglMulai.' s.d. '.$tglSelesai.')');

        return $kembali('Pengajuan izin terkirim. Sekolah akan memverifikasi dan memberitahu hasilnya.', false);
    }

    /**
     * Sajikan lampiran bukti satu pengajuan. Boleh dibuka oleh: admin,
     * orang tua pemilik pengajuan, guru piket yang bertugas hari ini
     * (atau kepala sekolah). Selain itu 403 — bukti adalah dokumen pribadi.
     */
    public function showBukti(int $id): mixed
    {
        $pengajuan = null;
        try {
            $pengajuan = DB::table('izin_siswa_pengajuan')->where('id', $id)->first();
        } catch (\Throwable $e) {
            Log::error('[Ortu] muat pengajuan bukti gagal: '.$e->getMessage());
        }
        if ($pengajuan === null) {
            abort(404);
        }

        $userId = (int) $this->getUserId();
        $boleh = $this->inGroup('admin')
            || $userId === static::intVal($pengajuan->user_ortu_id ?? 0)
            || $this->guruPiketHariIni();
        if (! $boleh) {
            abort(403);
        }

        $stored = trim(static::strVal($pengajuan->bukti ?? ''));
        $aman = basename($stored);
        if ($aman === '' || preg_match('/[^A-Za-z0-9._-]/', $aman) === 1) {
            abort(404);
        }

        $disk = Storage::disk('private');
        $privatPath = 'izin-siswa/'.$aman;
        if ($disk->exists($privatPath)) {
            return response()->file($disk->path($privatPath), [
                'Content-Type' => $disk->mimeType($privatPath) ?: 'application/octet-stream',
                'Content-Disposition' => 'inline; filename="'.$aman.'"',
            ]);
        }

        abort(404);
    }

    /**
     * Apakah guru yang login bertugas piket hari ini (atau kepsek)?
     * Pola sama dengan gerbang piket lain: tugas tambahan piket, roster
     * piket_jadwal hari ini, atau tim piket bila jadwal hari ini kosong.
     */
    private function guruPiketHariIni(): bool
    {
        if (! $this->inGroup('guru')) {
            return false;
        }
        if ($this->isKepsek()) {
            return true;
        }

        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_guru')) {
                return false;
            }
            $guru = $db->table('master_guru')
                ->select('id_guru', 'tgs_tambahan', 'tugas_tambahan')
                ->where('id_user', (int) $this->getUserId())
                ->first();
            if ($guru === null) {
                return false;
            }
            foreach ([$guru->tgs_tambahan ?? null, $guru->tugas_tambahan ?? null] as $tgs) {
                if (stripos(trim(static::strVal($tgs)), 'piket') !== false) {
                    return true;
                }
            }

            if (! Schema::hasTable('piket_jadwal')) {
                return false;
            }
            $idGuru = static::intVal($guru->id_guru ?? 0);
            $hariIni = match (date('l')) {
                'Sunday' => 'Minggu',
                'Monday' => 'Senin',
                'Tuesday' => 'Selasa',
                'Wednesday' => 'Rabu',
                'Thursday' => 'Kamis',
                'Friday' => 'Jumat',
                'Saturday' => 'Sabtu',
            };
            $hariIniRow = $db->table('piket_jadwal')->where('hari', $hariIni)->count() > 0;
            if ($hariIniRow) {
                return $db->table('piket_jadwal')
                    ->where('hari', $hariIni)
                    ->where('id_guru', $idGuru)
                    ->count() > 0;
            }

            return $db->table('piket_jadwal')->where('id_guru', $idGuru)->count() > 0;
        } catch (\Throwable $e) {
            Log::error('[Ortu] cek piket bukti gagal: '.$e->getMessage());

            return false;
        }
    }

    /** Halaman ganti password orang tua (akun baru wajib ganti lewat sini). */
    public function gantiPassword(): mixed
    {
        if (! $this->inGroup('ortu')) {
            return redirect()->to('dashboard')->with('error', 'Akses khusus orang tua/wali.');
        }

        return view('members.ortu.ganti_password', [
            'title' => 'Ganti Password',
            'user' => $this->getUser(),
        ]);
    }

    public function simpanGantiPassword(): mixed
    {
        if (! $this->inGroup('ortu')) {
            return redirect()->to('dashboard')->with('error', 'Akses khusus orang tua/wali.');
        }

        $userId = (int) $this->getUserId();
        $old = static::strVal($this->request->input('old_password') ?? '');
        $new = static::strVal($this->request->input('new_password') ?? '');
        $confirm = static::strVal($this->request->input('new_password_confirmation') ?? '');

        $gagal = static fn (string $pesan) => redirect()->to('ortu/ganti-password')->with('error', $pesan);

        if (strlen($new) < 8 || strlen($new) > 72) {
            return $gagal('Password baru minimal 8 karakter.');
        }
        if ($confirm !== $new) {
            return $gagal('Konfirmasi password baru tidak sama.');
        }

        $row = DB::table('users')->select('password')->where('id', $userId)->first();
        if (! $row || ! Hash::check($old, static::strVal($row->password ?? ''))) {
            return $gagal('Password lama salah — password belum diubah.');
        }

        $update = ['password' => Hash::make($new)];
        if (Schema::hasColumn('users', 'must_change_password')) {
            $update['must_change_password'] = 0;
        }
        DB::table('users')->where('id', $userId)->update($update);
        $this->rotateSessionsAfterPasswordChange($userId, $new);

        return redirect()->to('ortu/presensi')->with('success', 'Password berhasil diganti. Sesi lain telah dikeluarkan.');
    }

    /**
     * Anak-anak yang tertaut ke akun ortu yang login, diratakan per id_siswa.
     *
     * @return array<int, \stdClass>
     */
    private function anakTertaut(): array
    {
        $userId = (int) $this->getUserId();
        if ($userId <= 0) {
            return [];
        }

        try {
            $db = DB::connection();
            if (! Schema::hasTable('ortu_anak') || ! Schema::hasTable('master_siswa')) {
                return [];
            }

            $tp = Schema::hasTable('master_tp') ? $db->table('master_tp')->where('active', 1)->first() : null;
            $smt = Schema::hasTable('master_smt') ? $db->table('master_smt')->where('active', 1)->first() : null;

            $query = $db->table('ortu_anak as oa')
                ->join('master_siswa as s', 's.id_siswa', '=', 'oa.id_siswa')
                ->leftJoin('kelas_siswa as ks', 'ks.id_siswa', '=', 'oa.id_siswa')
                ->leftJoin('master_kelas as mk', 'mk.id_kelas', '=', 'ks.id_kelas')
                ->select('s.id_siswa', 's.nama', 's.nis', 's.nisn', 'oa.hubungan', 'mk.nama_kelas')
                ->where('oa.user_id', $userId);
            if ($tp && Schema::hasColumn('kelas_siswa', 'id_tp')) {
                $query->where('ks.id_tp', $tp->id_tp);
            }
            if ($smt && Schema::hasColumn('kelas_siswa', 'id_smt')) {
                $query->where('ks.id_smt', $smt->id_smt);
            }

            $byId = [];
            foreach ($query->get() as $row) {
                $byId[static::intVal($row->id_siswa)] ??= $row;
            }

            return array_values($byId);
        } catch (\Throwable $e) {
            Log::error('[Ortu] muat anak tertaut gagal: '.$e->getMessage());

            return [];
        }
    }

    private function resolveAnak(int $idSiswa): ?\stdClass
    {
        if ($idSiswa <= 0) {
            return null;
        }
        foreach ($this->anakTertaut() as $anak) {
            if (static::intVal($anak->id_siswa) === $idSiswa) {
                return $anak;
            }
        }

        return null;
    }
}

<?php

namespace App\Http\Controllers\Siswa;

use App\Http\Controllers\Admin\KartuSiswaController;
use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\PoinSiswaModel;
use App\Services\PresensiBdrService;
use App\Services\SiswaDendaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Presensi Siswa — halaman mandiri untuk role siswa:
 * statistik kehadiran, status hari ini, riwayat + rekap bulanan.
 */
class PresensiController extends BaseController
{
    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Resolve baris master_siswa milik user login + kelas aktif TP/SMT berjalan.
     */
    private function resolveSiswa(): ?\stdClass
    {
        $user = $this->getUser();
        if (! $user || empty($user->username)) {
            return null;
        }

        $db = DB::connection();
        if (! Schema::hasTable('master_siswa')) {
            return null;
        }

        $siswa = $db->table('master_siswa')
            ->where('username', $user->username)
            ->first();
        if (! $siswa) {
            return null;
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $siswa->nama_kelas = '-';
        $siswa->id_kelas = 0;
        if ($tp && $smt && Schema::hasTable('kelas_siswa')) {
            $k = $db->table('kelas_siswa as ks')
                ->select('mk.nama_kelas', 'ks.id_kelas')
                ->join('master_kelas as mk', 'mk.id_kelas', '=', 'ks.id_kelas')
                ->where('ks.id_siswa', $siswa->id_siswa)
                ->where('ks.id_tp', $tp->id_tp)
                ->where('ks.id_smt', $smt->id_smt)
                ->first();
            if ($k) {
                $siswa->nama_kelas = $k->nama_kelas;
                $siswa->id_kelas = static::intVal($k->id_kelas);
            }
        }

        // Nomor QR di layar siswa harus sama dengan yang tercetak di kartu
        // (nomor kartu RFID bila sudah didaftarkan, jika tidak NIS/NISN).
        $siswa->qr_value = KartuSiswaController::nomorKartuSiswa($siswa);
        $siswa->foto_url = KartuSiswaController::resolveFotoUrl($siswa->foto ?? null, $siswa->nis ?? null);

        return $siswa;
    }

    /**
     * Kanonik untuk layar siswa. Status DB yang mungkin ditulis jalur lain
     * (PresensiSiswa::validasiMassal default 'TANPA_KETERANGAN', migrasi
     * default ENUM sama itu, scan QR, input piket) semuanya harus punya
     * ember sendiri — dulu TANPA_KETERANGAN jatuh ke 'lainnya' yang tidak
     * pernah ada di $out, sehingga hari-hari itu tetap memotong persentase
     * kehadiran tanpa pernah terlihat oleh siswanya. Rekap admin sudah
     * menampilkan kolom tanpa_keterangan sendiri; angka siswa dan admin
     * sekarang menjelaskan hal yang sama.
     */
    public static function normalizeStatus(?string $status): string
    {
        $st = strtoupper(trim(static::strVal($status)));
        if (in_array($st, ['HADIR', 'H'], true)) {
            return 'hadir';
        }
        if (in_array($st, ['IZIN', 'IJIN', 'I'], true)) {
            return 'izin';
        }
        if (in_array($st, ['SAKIT', 'S'], true)) {
            return 'sakit';
        }
        if (in_array($st, ['BDR', 'B'], true)) {
            return 'bdr';
        }
        if (in_array($st, ['ALPHA', 'ALPA', 'A'], true)) {
            return 'alpha';
        }
        if ($st === 'TANPA_KETERANGAN') {
            return 'tanpa_keterangan';
        }

        return 'lainnya';
    }

    /** @return array<string, int|float> */
    private function monthStats(int $idSiswa, string $yyyymm): array
    {
        $out = [
            'hadir' => 0, 'izin' => 0, 'sakit' => 0, 'alpha' => 0, 'bdr' => 0,
            'tanpa_keterangan' => 0, 'lainnya' => 0,
            'total' => 0, 'persen' => 0,
        ];
        try {
            $db = DB::connection();
            if (! Schema::hasTable('presensi_siswa')) {
                return $out;
            }
            $rows = $db->table('presensi_siswa')
                ->select('status')
                ->where('id_siswa', $idSiswa)
                ->where('tgl', '>=', $yyyymm.'-01')
                ->where('tgl', '<', date('Y-m-d', strtotime($yyyymm.'-01 +1 month') ?: time()))
                ->get();
            foreach ($rows as $r) {
                $cat = self::normalizeStatus($r->status ?? '');
                $out['total']++;
                if (isset($out[$cat])) {
                    $out[$cat]++;
                }
            }
            // Hari BDR dikecualikan: siswa tidak hadir karena kebijakan sekolah,
            // jadi tidak menurunkan persentase kehadiran pribadinya.
            $efektif = $out['total'] - $out['bdr'];
            if ($efektif > 0) {
                $out['persen'] = round(($out['hadir'] / $efektif) * 100, 1);
            }
        } catch (\Throwable $e) {
            Log::error('[Siswa\\Presensi::monthStats] '.$e->getMessage());
        }

        return $out;
    }

    /**
     * Rangkuman denda siswa untuk satu bulan — angka yang sama dengan kolom
     * "Denda" di rekap admin (SiswaDendaService::ringkasBulan).
     *
     * @return array{brutto:float, netto:float, perBulan:array<string, float>, cap:?float,
     *               alpha:int, bolos:int, tanpa_baris:int}|null
     */
    private function infoDendaBulan(int $idSiswa, int $idKelas, string $yyyymm): ?array
    {
        $db = DB::connection();
        if (! Schema::hasTable('presensi_siswa')) {
            return null;
        }

        [$tahun, $bulan] = array_map('intval', explode('-', $yyyymm, 2));
        $awal = $yyyymm.'-01';
        $akhir = date('Y-m-t', (strtotime(static::strVal($awal)) ?: time()));

        // Semua baris presensi siswa di bulan ini (sertakan kolom denda bila ada).
        $mapBySiswa = [];
        $kolom = ['id', 'id_siswa', 'id_kelas', 'tgl', 'status', 'jam_masuk', 'jam_keluar', 'denda', 'denda_jenis'];
        if (Schema::hasColumn('presensi_siswa', 'pulang_tidak_tercatat')) {
            $kolom[] = 'pulang_tidak_tercatat';
        }
        try {
            $rows = $db->table('presensi_siswa')->select($kolom)
                ->where('id_siswa', $idSiswa)
                ->where('tgl', '>=', $awal)
                ->where('tgl', '<=', $akhir)
                ->get();
            foreach ($rows as $r) {
                $mapBySiswa[static::intVal($r->id_siswa ?? 0)][substr(static::strVal($r->tgl ?? ''), 0, 10)] = $r;
            }
        } catch (\Throwable $e) {
            Log::error('[Siswa\\Presensi::infoDendaBulan] baca baris: '.$e->getMessage());

            return null;
        }

        // Hari mana kelas ini sudah tercatat presensinya (patokan alpha tanpa baris).
        $tercatatByKelas = [];
        if ($idKelas > 0) {
            try {
                $trows = $db->table('presensi_siswa')
                    ->select('id_kelas', 'tgl')
                    ->where('id_kelas', $idKelas)
                    ->where('tgl', '>=', $awal)
                    ->where('tgl', '<=', $akhir)
                    ->get();
                foreach ($trows as $tr) {
                    $tercatatByKelas[static::intVal($tr->id_kelas ?? 0)][substr(static::strVal($tr->tgl ?? ''), 0, 10)] = true;
                }
            } catch (\Throwable $e) {
                Log::error('[Siswa\\Presensi::infoDendaBulan] peta tercatat: '.$e->getMessage());
            }
        }

        // Peta BDR kelas (opsional; null dihitung internal oleh service).
        $bdrByKelas = null;
        if ($idKelas > 0) {
            try {
                $bdrSvc = new PresensiBdrService;
                $bdrByKelas = [$idKelas => $bdrSvc->tanggalUntukKelas($awal, $akhir, $idKelas)];
            } catch (\Throwable $e) {
                Log::error('[Siswa\\Presensi::infoDendaBulan] bdr: '.$e->getMessage());
            }
        }

        try {
            $dendaSvc = new SiswaDendaService;
            $ringkas = $dendaSvc->ringkasBulan([
                'bulan' => $bulan,
                'tahun' => $tahun,
                'students' => [['id_siswa' => $idSiswa, 'id_kelas' => $idKelas]],
                'mapBySiswa' => $mapBySiswa,
                'bdrByKelas' => $bdrByKelas,
                'tercatatByKelas' => $tercatatByKelas,
            ]);

            return $ringkas[$idSiswa] ?? null;
        } catch (\Throwable $e) {
            Log::error('[Siswa\\Presensi::infoDendaBulan] ringkas: '.$e->getMessage());

            return null;
        }
    }

    public function index(): mixed
    {
        if (! $this->isSiswa()) {
            return redirect()->to('auth')->with('error', 'Akses khusus siswa');
        }

        $siswa = $this->resolveSiswa();
        if (! $siswa) {
            return redirect()->to('auth/logout')->with('message', 'Data siswa tidak ditemukan untuk akun ini.');
        }

        $bulan = $this->request->query('bulan') ?? date('Y-m');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            $bulan = date('Y-m');
        }

        $db = DB::connection();
        $today = null;
        try {
            if (Schema::hasTable('presensi_siswa')) {
                $today = $db->table('presensi_siswa')
                    ->where('id_siswa', $siswa->id_siswa)
                    ->where('tgl', date('Y-m-d'))
                    ->first();
            }
        } catch (\Throwable $e) {
            Log::error('[Siswa\Presensi::index] status hari ini gagal dibaca: '.$e->getMessage());
        }

        $setting = $this->getSettingRow();

        // null = skor tidak terbaca, dan layar harus mengatakannya. Versi lama
        // menuliskan 100 di dua tempat (controller dan view) sehingga guru
        // piket yang ledgernya error melihat "100 / Sangat Baik" — PoinSiswaModel
        // sudah sengaja mengembalikan null supaya angka palsu tidak pernah
        // mengalir ke master_siswa.poin_disiplin; di sini penyambungnya yang
        // membungkam informasi itu.
        $skorDisiplin = null;
        $riwayatDisiplin = [];
        try {
            $poinModel = new PoinSiswaModel;
            $poinModel->ensureTables();
            $skorDisiplin = $poinModel->getSkor(static::intVal($siswa->id_siswa));
            $riwayatDisiplin = $poinModel->getRiwayat(static::intVal($siswa->id_siswa), 10);
        } catch (\Throwable $e) {
            Log::error('[Siswa\Presensi::index] skor disiplin#'.$siswa->id_siswa.' tidak terbaca: '.$e->getMessage());
        }

        return view('members.siswa.presensi', [
            'title' => 'Presensi Saya',
            'judul' => 'Presensi Saya',
            'subjudul' => 'Statistik, riwayat & rekap kehadiran',
            'user' => $this->getUser(),
            'setting' => $setting,
            'siswa' => $siswa,
            'bulan' => $bulan,
            'stats' => $this->monthStats(static::intVal($siswa->id_siswa), $bulan),
            'today' => $today,
            'today_cat' => $today ? self::normalizeStatus($today->status ?? '') : null,
            'skor_disiplin' => $skorDisiplin,
            'riwayat_disiplin' => $riwayatDisiplin,
            'denda' => $this->infoDendaBulan(static::intVal($siswa->id_siswa), static::intVal($siswa->id_kelas ?? 0), $bulan),
            'logo_url' => KartuSiswaController::resolveLogoUrl($setting),
        ]);
    }

    /**
     * Halaman ganti password sendiri. Siswa berpassword awal NISN
     * (must_change_password) diarahkan middleware ke sini dan tidak dapat
     * membuka halaman lain sampai passwordnya sendiri ditetapkan.
     */
    public function gantiPassword(): mixed
    {
        if (! $this->isSiswa()) {
            return redirect()->to('auth')->with('error', 'Akses khusus siswa');
        }

        return view('members.siswa.ganti_password', [
            'title' => 'Ganti Password',
            'user' => $this->getUser(),
        ]);
    }

    /** Simpan ganti password siswa; wajib password lama yang benar. */
    public function simpanGantiPassword(): mixed
    {
        if (! $this->isSiswa()) {
            return redirect()->to('auth')->with('error', 'Akses khusus siswa');
        }

        $userId = (int) $this->getUserId();
        $old = static::strVal($this->request->input('old_password') ?? '');
        $new = static::strVal($this->request->input('new_password') ?? '');
        $confirm = static::strVal($this->request->input('new_password_confirmation') ?? '');

        $gagal = static fn (string $pesan) => redirect()->to('siswa/ganti-password')->with('error', $pesan);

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

        return redirect()->to('siswa/presensi')->with('success', 'Password berhasil diganti. Sesi lain telah dikeluarkan.');
    }

    /**
     * JSON riwayat bulan berjalan untuk tabel (filter bulan dinamis).
     */
    public function history(): mixed
    {
        if (! $this->isSiswa()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses khusus siswa']);
        }
        $siswa = $this->resolveSiswa();
        if (! $siswa) {
            return $this->response->json(['status' => false, 'message' => 'Data siswa tidak ditemukan']);
        }

        $bulan = $this->request->query('bulan') ?? date('Y-m');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            $bulan = date('Y-m');
        }

        $rows = [];
        try {
            $db = DB::connection();
            if (Schema::hasTable('presensi_siswa')) {
                // Kolom yang benar-benar dibaca layar. Tanpa select(), respons
                // membawa lat/lng masuk-pulang, akurasi meter, ip_masuk/ip_keluar
                // dan id_mapel/id_guru — jejak lokasi presisi siswa usia sekolah
                // tidak ada alasan keluar dari endpoint ini.
                $rows = $db->table('presensi_siswa')
                    ->select('id', 'tgl', 'jam_masuk', 'jam_keluar', 'status', 'keterangan')
                    ->where('id_siswa', $siswa->id_siswa)
                    ->where('tgl', '>=', $bulan.'-01')
                    ->where('tgl', '<', date('Y-m-d', strtotime($bulan.'-01 +1 month') ?: time()))
                    ->orderBy('tgl', 'desc')
                    ->get();
                foreach ($rows as $r) {
                    $r->kategori = self::normalizeStatus($r->status ?? '');
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Siswa\Presensi::history] riwayat#'.$siswa->id_siswa.' gagal dibaca: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal memuat riwayat']);
        }

        $stats = $this->monthStats(static::intVal($siswa->id_siswa), $bulan);
        $denda = $this->infoDendaBulan(static::intVal($siswa->id_siswa), static::intVal($siswa->id_kelas ?? 0), $bulan);
        if ($denda !== null) {
            $stats['denda'] = $denda;
        }

        return $this->response->json([
            'status' => true,
            'data' => $rows,
            'stats' => $stats,
        ]);
    }
}

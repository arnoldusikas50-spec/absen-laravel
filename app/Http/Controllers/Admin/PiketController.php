<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\PiketJadwalModel;
use App\Models\PiketModel;
use App\Models\PiketPelaksanaanModel;
use App\Models\PiketPenggantiModel;
use App\Services\AttendancePolicy;
use App\Services\HariSekolahService;
use App\Services\PiketKepatuhanService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema; // To see monitoring stats

class PiketController extends BaseController
{
    protected DashboardModel $dashboardModel;

    protected PiketJadwalModel $piketJadwalModel;

    protected PiketModel $piketModel;

    protected ?\stdClass $tp = null;

    protected ?\stdClass $smt = null;

    public function __construct()
    {
        parent::__construct();
        $this->dashboardModel = new DashboardModel;
        $this->piketJadwalModel = new PiketJadwalModel;
        $this->piketJadwalModel->initialize();
        $this->piketModel = new PiketModel;
        $this->piketModel->initialize();
    }

    private function initData(): void
    {
        $tpSmt = $this->getTpSmt();

        if (! $tpSmt->tp) {
            $this->tp = (object) ['id_tp' => 0, 'tahun' => '-'];
        } else {
            $this->tp = $tpSmt->tp;
        }

        if (! $tpSmt->smt) {
            $this->smt = (object) ['id_smt' => 0, 'smt' => '-'];
        } else {
            $this->smt = $tpSmt->smt;
        }
    }

    /** @return array<string, mixed> */
    private function getCommonData(string $title): array
    {
        $this->initData();
        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_sekolah' => 'absensi by ikasmedia', 'logo' => null];
        }

        return [
            'judul' => $title,
            'user' => $this->getUser(),
            'tp_active' => $this->tp,
            'smt_active' => $this->smt,
            'setting' => $setting,
        ];
    }

    public function index(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        try {
            // View Jadwal & Monitoring Ringkas
            $data = $this->getCommonData('Manajemen Piket');
            $data['setting'] = is_object($data['setting'] ?? null) ? $data['setting'] : null;

            $hari_arr = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
            // Check if TP/SMT is valid
            if ($this->tp->id_tp == 0) {
                return redirect()->to('datatahun')->with('error', 'Tahun Pelajaran belum diset aktif. Aktifkan dulu TP/SMT.');
            }

            $jadwal_raw = $this->piketJadwalModel->getJadwalByTpSmt($this->tp->id_tp, $this->smt->id_smt);

            // Group by Hari
            $jadwal = [];
            foreach ($hari_arr as $h) {
                $jadwal[$h] = [];
            }
            if ($jadwal_raw) {
                foreach ($jadwal_raw as $row) {
                    if (isset($jadwal[$row->hari])) {
                        $jadwal[$row->hari][] = $row;
                    }
                }
            }

            $data['jadwal'] = $jadwal;
            $data['hari_list'] = $hari_arr;

            // Stats Hari Ini
            $hariService = new HariSekolahService;
            $statusHari = $hariService->status();
            $isHariSekolah = $statusHari['status'] === HariSekolahService::AKTIF;
            $hari_ini_indo = $statusHari['nama_hari'];
            $rosterHari = $hari_ini_indo;
            $rosterTanggal = $hariService->tanggalPanjang();
            if (! $isHariSekolah) {
                $berikut = $hariService->hariSekolahBerikutnya();
                if ($berikut !== null) {
                    $rosterHari = $hariService->namaHari($berikut);
                    $rosterTanggal = $hariService->tanggalPanjang($berikut);
                }
            }
            $data['is_hari_sekolah'] = $isHariSekolah;
            $data['libur_keterangan'] = $statusHari['keterangan'];
            $data['piket_hari_label'] = $rosterHari;
            $data['piket_tanggal_label'] = $rosterTanggal;
            $data['hari_ini_indo'] = $hari_ini_indo;
            $data['piket_hari_ini'] = $this->piketJadwalModel->getPiketHariIni($rosterHari, $this->tp->id_tp, $this->smt->id_smt);

            $tanggal = date('Y-m-d');
            try {
                $data['stats_hari_ini'] = $this->piketModel->getStats($tanggal); // Reuse existing model stats logic
            } catch (\Throwable $e) {
                Log::error('[Piket::index] getStats: '.$e->getMessage());
                $data['stats_hari_ini'] = ['tamu' => 0, 'kejadian' => 0, 'siswa_absen' => 0];
            }

            // Get All Guru for Modal Add (exclude Kepsek)
            $db = DB::connection();
            $kepsekIds = $this->getKepsekGuruIds($db, $data['setting']);
            $guruBuilder = $db->table('master_guru')->select('id_guru', 'nama_guru');
            if (Schema::hasColumn('master_guru', 'deleted_at')) {
                $guruBuilder->whereRaw('deleted_at IS NULL');
            }
            if (! empty($kepsekIds)) {
                $guruBuilder->whereNotIn('id_guru', $kepsekIds);
            }
            $data['guru_list'] = $guruBuilder->orderBy('nama_guru')->get();
            $data['kepsek_ids'] = $kepsekIds;

            return view('admin.piket.jadwal', $data);

        } catch (\Throwable $e) {
            Log::error('[Piket::index] '.$e->getMessage());

            return redirect()->to('dashboard')->with('error', 'Gagal memuat jadwal piket — periksa log aplikasi.');
        }
    }

    public function saveJadwal(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->getCommonData('Save'); // Init TP/SMT
        if ($this->tp->id_tp == 0) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran belum aktif']);
        }

        $hari = trim(static::strVal($this->request->input('hari')));
        $id_guru = static::intVal($this->request->input('id_guru'));
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 500);

        $validHari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        if (! in_array($hari, $validHari, true)) {
            return $this->response->json(['status' => false, 'message' => 'Hari tidak valid']);
        }
        if ($id_guru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Guru wajib dipilih']);
        }

        $db = DB::connection();
        $setting = $this->getSettingRow();
        $kepsekIds = $this->getKepsekGuruIds($db, $setting);
        if (in_array($id_guru, $kepsekIds, true)) {
            return $this->response->json(['status' => false, 'message' => 'Kepala Sekolah tidak dapat ditugaskan sebagai petugas piket']);
        }

        if (! $db->table('master_guru')->where('id_guru', $id_guru)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Data guru tidak ditemukan']);
        }

        // Cegah duplikat: guru yang sama di hari yang sama pada TP/SMT aktif
        $exists = $db->table('piket_jadwal')
            ->where('id_tp', $this->tp->id_tp)
            ->where('id_smt', $this->smt->id_smt)
            ->where('hari', $hari)
            ->where('id_guru', $id_guru)
            ->count();
        if ($exists > 0) {
            return $this->response->json(['status' => false, 'message' => 'Guru tersebut sudah terjadwal piket hari '.$hari]);
        }

        $maxUrutan = static::intVal($db->table('piket_jadwal')
            ->where('id_tp', $this->tp->id_tp)
            ->where('id_smt', $this->smt->id_smt)
            ->where('hari', $hari)
            ->max('urutan'));

        $insertData = [
            'id_tp' => $this->tp->id_tp,
            'id_smt' => $this->smt->id_smt,
            'hari' => $hari,
            'id_guru' => $id_guru,
            'urutan' => $maxUrutan + 1,
            'keterangan' => $keterangan !== '' ? $keterangan : null,
        ];

        try {
            $this->piketJadwalModel->newQuery()->insert($insertData);
        } catch (\Throwable $e) {
            Log::error('[Piket::saveJadwal] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan jadwal']);
        }

        return $this->response->json(['status' => true, 'message' => 'Guru piket ditambahkan']);
    }

    public function deleteJadwal(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id = static::intVal($this->request->input('id'));
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID tidak valid']);
        }
        if (! $this->piketJadwalModel->find($id)) {
            return $this->response->json(['status' => false, 'message' => 'Jadwal tidak ditemukan']);
        }
        try {
            $this->piketJadwalModel->where('id', $id)->delete();
        } catch (\Throwable $e) {
            Log::error('[Piket::deleteJadwal] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus jadwal']);
        }

        return $this->response->json(['status' => true, 'message' => 'Jadwal dihapus']);
    }

    /**
     * Memindahkan petugas piket antar hari atau mengubah urutan dalam hari yang sama.
     * POST: orders (JSON/array map: ['Senin' => [id1, id2], 'Selasa' => [id3]])
     */
    public function reorderJadwal(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->getCommonData('Reorder');
        if ($this->tp->id_tp == 0) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tahun Pelajaran belum aktif']);
        }

        $rawOrders = $this->request->input('orders');
        if (is_string($rawOrders)) {
            $decoded = json_decode($rawOrders, true);
            $rawOrders = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($rawOrders) || empty($rawOrders)) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Data urutan tidak valid']);
        }

        $validHari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $normalizedOrders = [];
        $submittedIds = [];

        foreach ($rawOrders as $hari => $ids) {
            $hariName = trim(static::strVal($hari));
            if (! in_array($hariName, $validHari, true) || ! is_array($ids)) {
                return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Hari atau daftar ID tidak valid']);
            }

            $cleanIds = [];
            foreach ($ids as $rawId) {
                $id = static::intVal($rawId);
                if ($id <= 0) {
                    return $this->response->statusCode(422)->json(['status' => false, 'message' => 'ID jadwal tidak valid']);
                }
                if (in_array($id, $submittedIds, true)) {
                    return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Duplikasi ID jadwal dalam permintaan']);
                }
                $submittedIds[] = $id;
                $cleanIds[] = $id;
            }
            $normalizedOrders[$hariName] = $cleanIds;
        }

        if (empty($submittedIds)) {
            return $this->response->json(['status' => true, 'message' => 'Tidak ada perubahan jadwal']);
        }

        $db = DB::connection();
        $activeRows = $db->table('piket_jadwal as pj')
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'pj.id_guru')
            ->select('pj.id', 'pj.hari', 'pj.id_guru', 'g.nama_guru')
            ->where('pj.id_tp', $this->tp->id_tp)
            ->where('pj.id_smt', $this->smt->id_smt)
            ->get()
            ->keyBy('id');

        foreach ($submittedIds as $id) {
            if (! $activeRows->has($id)) {
                return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Sebagian data jadwal tidak ditemukan']);
            }
        }

        // Simulasikan posisi akhir untuk mencegah guru yang sama rangkap di hari yang sama.
        $guruPerHari = [];
        foreach ($activeRows as $row) {
            $rid = static::intVal($row->id);
            if (in_array($rid, $submittedIds, true)) {
                continue;
            }
            $guruPerHari[$row->hari][static::intVal($row->id_guru)] = true;
        }

        foreach ($normalizedOrders as $hariName => $ids) {
            foreach ($ids as $id) {
                $row = $activeRows->get($id);
                $gid = static::intVal($row->id_guru ?? 0);
                if (isset($guruPerHari[$hariName][$gid])) {
                    $nama = trim(static::strVal($row->nama_guru ?? 'Guru'));

                    return $this->response->statusCode(422)->json([
                        'status' => false,
                        'message' => ($nama !== '' ? $nama : 'Guru').' sudah terjadwal piket hari '.$hariName,
                    ]);
                }
                $guruPerHari[$hariName][$gid] = true;
            }
        }

        try {
            $db->transaction(function () use ($db, $normalizedOrders) {
                foreach ($normalizedOrders as $hariName => $ids) {
                    foreach ($ids as $index => $id) {
                        $db->table('piket_jadwal')
                            ->where('id', $id)
                            ->where('id_tp', $this->tp->id_tp)
                            ->where('id_smt', $this->smt->id_smt)
                            ->update([
                                'hari' => $hariName,
                                'urutan' => $index + 1,
                            ]);
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::error('[Piket::reorderJadwal] '.$e->getMessage());

            return $this->response->statusCode(500)->json(['status' => false, 'message' => 'Gagal menyimpan urutan jadwal']);
        }

        return $this->response->json(['status' => true, 'message' => 'Urutan jadwal piket diperbarui']);
    }

    public function monitoring(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        // Detailed monitoring view for admin
        $data = $this->getCommonData('Monitoring Piket');

        $tanggal = $this->request->query('tanggal') ?: date('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', static::strVal($tanggal)) || $tanggal > date('Y-m-d')) {
            $tanggal = date('Y-m-d');
        }
        $data['tanggal'] = $tanggal;

        // Re-use logic from PiketModel
        $data['tamu'] = $this->piketModel->getTamu($tanggal);
        $data['kejadian'] = $this->piketModel->getKejadian($tanggal, static::intVal(is_object($data['tp_active'] ?? null) ? ($data['tp_active']->id_tp ?? 0) : 0), static::intVal(is_object($data['smt_active'] ?? null) ? ($data['smt_active']->id_smt ?? 0) : 0));

        // For absences, maybe just count or show list if critical
        // Let's show summary of today's absences count per class.
        // H/T = hadir (selaras dengan PiketModel::konflikKehadiran), jadi
        // rekap ketidakhadiran hanya menghitung S/I/A.
        $db = DB::connection();
        $rekap_absen = [];
        $sudah_direkap = false;
        if (Schema::hasTable('piket_absensi')) {
            try {
                $sudah_direkap = $db->table('piket_absensi')
                    ->where('tanggal', $tanggal)
                    ->count() > 0;
                $rekap_absen = $db->table('piket_absensi as p')
                    ->select('k.nama_kelas')
                    ->selectRaw('count(p.id) as total_absen')
                    ->join('master_kelas as k', 'k.id_kelas', '=', 'p.id_kelas')
                    ->where('p.tanggal', $tanggal)
                    ->whereNotIn('p.status', ['H', 'T'])
                    ->groupBy(['p.id_kelas', 'k.nama_kelas'])
                    ->get();
            } catch (\Throwable $e) {
                Log::error('[Piket::monitoring] rekap_absen: '.$e->getMessage());
            }
        }

        $data['rekap_absen'] = $rekap_absen;
        $data['sudah_direkap'] = $sudah_direkap;
        try {
            $data['divergensi'] = $this->piketModel->getDivergensi($tanggal, null, 50);
        } catch (\Throwable $e) {
            $data['divergensi'] = [];
        }

        // Jurnal KBM + kehadiran guru (paritas dengan monitoring piket guru).
        // Filter TP/SMT hanya untuk hari ini; tanggal lama tampil apa adanya.
        $isToday = ($tanggal === date('Y-m-d'));
        $tpF = ($isToday && is_object($data['tp_active'] ?? null)) ? static::intVal($data['tp_active']->id_tp ?? 0) : 0;
        $smtF = ($isToday && is_object($data['smt_active'] ?? null)) ? static::intVal($data['smt_active']->id_smt ?? 0) : 0;
        try {
            $data['jurnal'] = $this->piketModel->getJurnalHarian($tanggal, ['id_tp' => $tpF, 'id_smt' => $smtF]);
        } catch (\Throwable $e) {
            Log::error('[Piket::monitoring] jurnal: '.$e->getMessage());
            $data['jurnal'] = [];
        }
        try {
            $data['guru_absensi'] = $this->piketModel->getAllGuruWithAbsensi($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Piket::monitoring] guru_absensi: '.$e->getMessage());
            $data['guru_absensi'] = [];
        }

        // Kepatuhan petugas piket per orang + daftar pengganti (Tahap 1 & 2)
        $data['kepatuhan_petugas'] = [];
        $data['pengganti_list'] = [];
        $data['guru_list'] = [];
        try {
            $pelModel = new PiketPelaksanaanModel;
            $pelModel->initialize();
            $pengModel = new PiketPenggantiModel;
            $pengModel->initialize();

            $tpId = static::intVal(is_object($data['tp_active'] ?? null) ? ($data['tp_active']->id_tp ?? 0) : 0);
            $smtId = static::intVal(is_object($data['smt_active'] ?? null) ? ($data['smt_active']->id_smt ?? 0) : 0);
            $data['kepatuhan_petugas'] = $pelModel->getMonitoringHarian($tanggal, $tpId, $smtId, AttendancePolicy::namaHariId($tanggal));
            $data['pengganti_list'] = $pengModel->getList($tanggal);

            $guruBuilder = $db->table('master_guru')->select('id_guru', 'nama_guru');
            if (Schema::hasColumn('master_guru', 'deleted_at')) {
                $guruBuilder->whereRaw('deleted_at IS NULL');
            }
            $data['guru_list'] = $guruBuilder->orderBy('nama_guru')->get()->all();
        } catch (\Throwable $e) {
            Log::error('[Piket::monitoring] kepatuhan: '.$e->getMessage());
        }

        return view('admin.piket.monitoring', $data);
    }

    /**
     * Resolusi satu konflik divergensi oleh admin. Arah mengikuti status
     * piket: S/I/A piket = patokan → formal yang diselaraskan (jam scan
     * dipertahankan); H/T → piket yang mengikuti sistem.
     * Admin = override: tanpa batas H-7 / blokir libur (tanggung jawab admin).
     * POST: tanggal (Y-m-d, tak boleh future), id_siswa.
     */
    public function selarasDivergensi(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $idSiswa = static::intVal($this->request->input('id_siswa'));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || $tanggal > date('Y-m-d') || $idSiswa <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak valid']);
        }

        try {
            $db = DB::connection();
            $piket = $db->table('piket_absensi')
                ->where('tanggal', $tanggal)->where('id_siswa', $idSiswa)->first();
            if (! $piket) {
                return $this->response->json(['status' => false, 'message' => 'Data piket tidak ditemukan']);
            }
            $formal = $db->table('presensi_siswa')
                ->where('id_siswa', $idSiswa)->where('tgl', $tanggal)->first();
            $piketSt = strtoupper(trim(static::strVal($piket->status ?? '')));
            // S/I/A piket = patokan → formal yang mengikuti.
            if (in_array($piketSt, ['S', 'I', 'A'], true)) {
                $targetFormal = PiketModel::piketKeFormal($piketSt);
                if ($targetFormal === null) {
                    return $this->response->json(['status' => false, 'message' => 'Status piket tidak valid']);
                }
                if ($formal !== null && strtoupper(trim(static::strVal($formal->status ?? ''))) === $targetFormal) {
                    return $this->response->json(['status' => true, 'message' => 'Sudah selaras']);
                }
                $user = $this->getUser();
                $sync = $this->piketModel->syncPiketKeFormal([[
                    'tanggal' => $tanggal,
                    'id_kelas' => static::intVal($piket->id_kelas),
                    'id_siswa' => $idSiswa,
                    'status' => $piketSt,
                    'updated_by' => $user ? static::intVal($user->id) : null,
                ]], $tanggal);
                if (static::intVal($sync['dibuat']) + static::intVal($sync['diupdate']) <= 0) {
                    return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
                }

                return $this->response->json(['status' => true, 'message' => 'Diselaraskan mengikuti piket ('.$targetFormal.')']);
            }
            $target = PiketModel::formalKePiket(
                $formal->status ?? null,
                ! empty($formal->jam_masuk)
            );
            if ($target === null) {
                return $this->response->json(['status' => false, 'message' => 'Sistem belum mencatat siswa ini — selaraskan via halaman Absensi']);
            }
            if (strtoupper(trim(static::strVal($piket->status ?? ''))) === $target) {
                return $this->response->json(['status' => true, 'message' => 'Sudah selaras']);
            }
            $user = $this->getUser();
            $ok = $this->piketModel->saveAbsensiBatch([[
                'tanggal' => $tanggal,
                'id_kelas' => static::intVal($piket->id_kelas),
                'id_siswa' => $idSiswa,
                'status' => $target,
                'updated_by' => $user ? static::intVal($user->id) : null,
            ]]);
            if (! $ok) {
                return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
            }
        } catch (\Throwable $e) {
            Log::error('[Admin\Piket::selarasDivergensi] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
        }

        return $this->response->json(['status' => true, 'message' => 'Diselaraskan mengikuti sistem ('.$target.')']);
    }

    public function generateJadwal(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json([
                'status' => false,
                'message' => 'Akses ditolak',
            ]);
        }

        $this->initData();
        if (empty($this->tp->id_tp) || empty($this->smt->id_smt)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Tahun Pelajaran atau Semester aktif belum diset.',
            ]);
        }

        $jumlahPerHari = static::intVal($this->request->input('jumlah_per_hari') ?: 2);
        if ($jumlahPerHari < 1) {
            $jumlahPerHari = 1;
        } elseif ($jumlahPerHari > 10) {
            $jumlahPerHari = 10;
        }

        $hariInput = $this->request->input('hari');
        if (! is_array($hariInput) || empty($hariInput)) {
            $hariInput = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        }

        $validHari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $hariInput = array_map(static fn ($v): string => static::strVal($v), $hariInput);
        $selectedHari = array_values(array_intersect($validHari, $hariInput));

        if (empty($selectedHari)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Pilih minimal satu hari yang valid.',
            ]);
        }

        $mode = trim(static::strVal($this->request->input('mode'))) === 'append' ? 'append' : 'replace';
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan')) ?: 'Petugas Piket'), 0, 500);

        $db = DB::connection();
        $setting = $this->getSettingRow();
        $kepsekIds = $this->getKepsekGuruIds($db, $setting);

        // Ambil daftar guru (kecualikan Kepala Sekolah)
        $builder = $db->table('master_guru')->select('id_guru', 'nama_guru');
        if (Schema::hasColumn('master_guru', 'deleted_at')) {
            $builder->whereRaw('deleted_at IS NULL');
        }
        if (Schema::hasColumn('master_guru', 'status_aktif')) {
            $builder->where(function ($q) {
                $q->where('status_aktif', '!=', 'Tidak Aktif')->where('status_aktif', '!=', 'Nonaktif')->orWhereRaw('status_aktif IS NULL')->orWhere('status_aktif', '');
            });
        }
        if (! empty($kepsekIds)) {
            $builder->whereNotIn('id_guru', $kepsekIds);
        }
        $eligibleTeachers = $builder->get();

        if ($eligibleTeachers->isEmpty()) {
            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada data guru yang memenuhi syarat untuk dijadwalkan piket.',
            ]);
        }

        // get() Laravel mengembalikan Collection — array_map() menolak Collection
        // sebagai argumen #2, jadi dipetakan lewat API Collection lalu dikembalikan
        // sebagai array biasa (dibutuhkan array_fill_keys/array_diff di bawah).
        $eligibleTeacherIds = $eligibleTeachers
            ->map(fn ($g) => static::intVal($g->id_guru))
            ->values()
            ->all();

        // Jika mode replace, hapus jadwal lama untuk hari-hari terpilih pada TP dan SMT aktif
        if ($mode === 'replace') {
            $db->table('piket_jadwal')
                ->where('id_tp', $this->tp->id_tp)
                ->where('id_smt', $this->smt->id_smt)
                ->whereIn('hari', $selectedHari)
                ->delete();
        }

        // Ambil jadwal yang sudah ada (untuk append mode atau sisa hari lain)
        $existingJadwal = $db->table('piket_jadwal')
            ->where('id_tp', $this->tp->id_tp)
            ->where('id_smt', $this->smt->id_smt)
            ->get();

        // Hitung berapa kali tiap guru sudah dijadwalkan piket di TP/SMT ini
        $guruAssignmentCount = array_fill_keys($eligibleTeacherIds, 0);
        $assignedPerDay = [];
        $maxUrutanPerDay = [];
        foreach ($validHari as $h) {
            $assignedPerDay[$h] = [];
            $maxUrutanPerDay[$h] = 0;
        }

        foreach ($existingJadwal as $row) {
            $gid = static::intVal($row->id_guru);
            $hariName = $row->hari;
            if (isset($guruAssignmentCount[$gid])) {
                $guruAssignmentCount[$gid]++;
            }
            if (isset($assignedPerDay[$hariName])) {
                $assignedPerDay[$hariName][] = $gid;
                $maxUrutanPerDay[$hariName] = max($maxUrutanPerDay[$hariName], static::intVal($row->urutan ?? 0));
            }
        }

        $toInsert = [];
        $totalNew = 0;

        foreach ($selectedHari as $hari) {
            $alreadyOnDay = $assignedPerDay[$hari];
            $needed = $jumlahPerHari - count($alreadyOnDay);

            if ($needed <= 0) {
                continue;
            }

            // Guru yang belum bertugas di hari ini
            $candidates = array_values(array_diff($eligibleTeacherIds, $alreadyOnDay));
            if (empty($candidates)) {
                continue;
            }

            // Acak urutan tie-breaker, lalu urutkan berdasarkan jumlah tugas terendah
            shuffle($candidates);
            usort($candidates, function ($a, $b) use ($guruAssignmentCount) {
                return $guruAssignmentCount[$a] <=> $guruAssignmentCount[$b];
            });

            $picked = array_slice($candidates, 0, $needed);
            foreach ($picked as $gid) {
                $maxUrutanPerDay[$hari]++;
                $toInsert[] = [
                    'id_tp' => $this->tp->id_tp,
                    'id_smt' => $this->smt->id_smt,
                    'hari' => $hari,
                    'id_guru' => $gid,
                    'urutan' => $maxUrutanPerDay[$hari],
                    'keterangan' => $keterangan !== '' ? $keterangan : 'Petugas Piket',
                ];
                $guruAssignmentCount[$gid]++;
                $assignedPerDay[$hari][] = $gid;
                $totalNew++;
            }
        }

        if (! empty($toInsert)) {
            try {
                $this->piketJadwalModel->newQuery()->insert($toInsert);
            } catch (\Throwable $e) {
                Log::error('[Piket::generateJadwal] '.$e->getMessage());

                return $this->response->json([
                    'status' => false,
                    'message' => 'Gagal menyimpan jadwal hasil generate — periksa log aplikasi.',
                ]);
            }
        }

        $kepsekCount = count($kepsekIds);
        $msg = "Berhasil membuat jadwal piket untuk {$totalNew} penugasan guru (".count($selectedHari).' hari).';
        if ($kepsekCount > 0) {
            $msg .= ' Kepala Sekolah otomatis dikecualikan.';
        }

        return $this->response->json([
            'status' => true,
            'message' => $msg,
            'total_inserted' => $totalNew,
            'excluded_kepsek' => $kepsekCount,
        ]);
    }

    /**
     * Admin menunjuk pengganti piket langsung (otomatis disetujui).
     * POST /admin/piket/pengganti/simpan
     */
    public function simpanPengganti(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->initData();
        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $idAsli = static::intVal($this->request->input('id_guru_asli'));
        $idPengganti = static::intVal($this->request->input('id_guru_pengganti'));
        $alasan = mb_substr(trim(static::strVal($this->request->input('alasan'))), 0, 500);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tanggal tidak valid']);
        }
        if ($idAsli <= 0 || $idPengganti <= 0 || $idAsli === $idPengganti) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Guru asli dan pengganti harus berbeda']);
        }

        $pengModel = new PiketPenggantiModel;
        $pengModel->initialize();
        $pelModel = new PiketPelaksanaanModel;
        $pelModel->initialize();

        $terjadwal = \App\Services\WajibPiketPulangService::punyaKewajibanPiket(
            $idAsli,
            $tanggal,
            static::intVal($this->tp->id_tp ?? 0) ?: null,
            static::intVal($this->smt->id_smt ?? 0) ?: null
        );
        if (! $terjadwal) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Guru tersebut tidak memiliki jadwal piket aktif pada tanggal ini']);
        }

        $duplikat = DB::table('piket_pengganti')
            ->where('tanggal', $tanggal)
            ->where('id_guru_asli', $idAsli)
            ->where('status', PiketPenggantiModel::STATUS_DISETUJUI)
            ->exists();
        if ($duplikat) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Guru tersebut sudah memiliki pengganti resmi pada tanggal ini']);
        }

        $user = $this->getUser();
        $actorId = $user ? static::intVal($user->id) : null;
        $now = date('Y-m-d H:i:s');

        DB::table('piket_pengganti')->insert([
            'tanggal' => $tanggal,
            'id_guru_asli' => $idAsli,
            'id_guru_pengganti' => $idPengganti,
            'alasan' => $alasan !== '' ? $alasan : 'Ditunjuk oleh admin',
            'status' => PiketPenggantiModel::STATUS_DISETUJUI,
            'diminta_oleh' => $actorId,
            'approved_by' => $actorId,
            'approved_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $pelModel->tandaiDigantikan(
            $tanggal,
            $idAsli,
            static::intVal($this->tp->id_tp ?? 0),
            static::intVal($this->smt->id_smt ?? 0),
            $actorId,
            'Digantikan oleh guru ID '.$idPengganti
        );

        return $this->response->json(['status' => true, 'message' => 'Pengganti piket berhasil ditetapkan']);
    }

    /**
     * Admin menyetujui atau menolak pengajuan pengganti piket dari guru.
     * POST /admin/piket/pengganti/putusan
     */
    public function putusanPengganti(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->initData();
        $id = static::intVal($this->request->input('id'));
        $aksi = strtolower(trim(static::strVal($this->request->input('aksi'))));
        $catatan = mb_substr(trim(static::strVal($this->request->input('catatan'))), 0, 500);

        if ($id <= 0 || ! in_array($aksi, ['setujui', 'tolak'], true)) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Parameter tidak valid']);
        }

        $pengModel = new PiketPenggantiModel;
        $pengModel->initialize();
        $row = DB::table('piket_pengganti')->where('id', $id)->first();
        if (! $row) {
            return $this->response->statusCode(404)->json(['status' => false, 'message' => 'Pengajuan tidak ditemukan']);
        }

        $statusBaru = $aksi === 'setujui' ? PiketPenggantiModel::STATUS_DISETUJUI : PiketPenggantiModel::STATUS_DITOLAK;
        $user = $this->getUser();
        $actorId = $user ? static::intVal($user->id) : null;
        $now = date('Y-m-d H:i:s');

        DB::table('piket_pengganti')->where('id', $id)->update([
            'status' => $statusBaru,
            'approved_by' => $actorId,
            'approved_at' => $now,
            'catatan_admin' => $catatan !== '' ? $catatan : null,
            'updated_at' => $now,
        ]);

        if ($statusBaru === PiketPenggantiModel::STATUS_DISETUJUI) {
            $pelModel = new PiketPelaksanaanModel;
            $pelModel->initialize();
            $pelModel->tandaiDigantikan(
                static::strVal($row->tanggal),
                static::intVal($row->id_guru_asli),
                static::intVal($this->tp->id_tp ?? 0),
                static::intVal($this->smt->id_smt ?? 0),
                $actorId,
                'Digantikan oleh guru ID '.static::intVal($row->id_guru_pengganti)
            );
        }

        return $this->response->json([
            'status' => true,
            'message' => $aksi === 'setujui' ? 'Pengganti piket disetujui' : 'Pengajuan pengganti ditolak',
        ]);
    }

    /**
     * Admin memfinalisasi status kepatuhan piket satu tanggal secara manual.
     * POST /admin/piket/finalisasi-kepatuhan
     */
    public function finalisasiKepatuhan(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->initData();
        $tanggal = trim(static::strVal($this->request->input('tanggal') ?: date('Y-m-d')));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || $tanggal > date('Y-m-d')) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tanggal tidak valid']);
        }

        $hasil = (new PiketKepatuhanService)->finalisasiHarian(
            $tanggal,
            static::intVal($this->tp->id_tp ?? 0) ?: null,
            static::intVal($this->smt->id_smt ?? 0) ?: null
        );

        return $this->response->json([
            'status' => true,
            'message' => "Finalisasi selesai: {$hasil['selesai']} selesai, {$hasil['mangkir']} mangkir, {$hasil['digantikan']} digantikan, {$hasil['dikecualikan']} dikecualikan.",
            'data' => $hasil,
        ]);
    }

    /**
     * Identifikasi ID Guru Kepala Sekolah untuk pengecualian
     */
    /**
     * @return list<int>
     */
    protected function getKepsekGuruIds(Connection $db, ?object $setting = null): array
    {
        $kepsekIds = [];

        // 1. Dari jabatan_guru (id_jabatan = 1 atau level Kepala Sekolah)
        if (Schema::hasTable('jabatan_guru')) {
            $jg = $db->table('jabatan_guru')
                ->select('id_guru')
                ->where('id_jabatan', 1)
                ->get();
            foreach ($jg as $r) {
                if (! empty($r->id_guru)) {
                    $kepsekIds[] = static::intVal($r->id_guru);
                }
            }
        }

        // 2. Dari setting NIP dan Nama Kepala Sekolah
        $nipSetting = trim(static::strVal($setting->nip ?? ''));
        $namaSetting = strtolower(trim(static::strVal($setting->kepsek ?? '')));

        $builder = $db->table('master_guru')->select('id_guru', 'nip', 'nama_guru', 'tgs_tambahan');
        if (Schema::hasColumn('master_guru', 'deleted_at')) {
            $builder->whereRaw('deleted_at IS NULL');
        }
        $allGuru = $builder->get();

        foreach ($allGuru as $g) {
            $gid = static::intVal($g->id_guru);
            $gNip = trim(static::strVal($g->nip ?? ''));
            $gNama = strtolower(trim(static::strVal($g->nama_guru ?? '')));
            $gTgs = strtolower(trim(static::strVal($g->tgs_tambahan ?? '')));

            if ($nipSetting !== '' && $gNip !== '' && $gNip === $nipSetting) {
                $kepsekIds[] = $gid;
            } elseif ($namaSetting !== '' && $gNama !== '' && (stripos($gNama, $namaSetting) !== false || stripos($namaSetting, $gNama) !== false)) {
                $kepsekIds[] = $gid;
            } elseif (stripos($gTgs, 'kepala sekolah') !== false || stripos($gTgs, 'kepsek') !== false) {
                $kepsekIds[] = $gid;
            }
        }

        return array_values(array_unique(array_filter($kepsekIds)));
    }
}

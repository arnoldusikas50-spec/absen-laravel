<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JurnalGuruModel;
use App\Models\PiketJadwalModel;
use App\Models\PiketModel;
use App\Models\PiketPelaksanaanModel;
use App\Models\PiketPenggantiModel;
use App\Services\AttendancePolicy;
use App\Services\HariSekolahService;
use App\Services\IzinPulangService;
use App\Services\IzinSiswaService;
use App\Services\NotificationService;
use App\Services\PresensiBdrService;
use App\Services\SiswaPoinService;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PiketController extends BaseController
{
    protected DashboardModel $dashboardModel;

    protected ElearningModel $elearningModel;

    protected PiketModel $piketModel;

    protected PiketJadwalModel $piketJadwalModel;

    protected ?object $user = null;

    protected ?object $guru = null;

    protected ?\stdClass $tp = null;

    protected ?\stdClass $smt = null;

    public function __construct()
    {
        parent::__construct();
        $this->dashboardModel = new DashboardModel;
        $this->elearningModel = new ElearningModel;
        $this->piketModel = new PiketModel;
        $this->piketModel->initialize();
        $this->piketJadwalModel = new PiketJadwalModel;
        $this->piketJadwalModel->initialize();
    }

    private function initUser(): bool
    {
        $this->user = $this->getUser();
        if (! $this->user) {
            return false;
        }

        $tpSmt = $this->getTpSmt();
        $this->tp = $tpSmt->tp;
        $this->smt = $tpSmt->smt;

        // Ensure user is guru/admin
        $this->guru = $this->dashboardModel->getDataGuruByUserId($this->user->id);

        return true;
    }

    /** @return array<string, mixed> */
    private function getCommonData(string $title): array
    {
        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_sekolah' => 'absensi by ikasmedia', 'logo' => null, 'website' => ''];
        }

        return [
            'judul' => $title,
            'title' => $title,
            'user' => $this->user,
            'guru' => $this->guru,
            'tp_active' => $this->tp,
            'smt_active' => $this->smt,
            'setting' => $setting,
            'is_admin' => false,
        ];
    }

    /**
     * Cek apakah guru yang login bertugas piket hari ini.
     * Admin dan kepala sekolah selalu lolos agar tetap bisa monitoring.
     */
    private function isOnDutyToday(): bool
    {
        if ($this->inGroup('admin')) {
            return true;
        }
        if ($this->isKepsek()) {
            return true;
        }
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return false;
        }
        if (empty($this->tp) || empty($this->smt)) {
            return false;
        }
        $idGuru = static::intVal($this->guru->id_guru);
        $today = date('Y-m-d');

        // Pengganti resmi yang sudah disetujui berhak mengakses menu piket.
        if (PiketPenggantiModel::isPenggantiAktif($today, $idGuru)) {
            return true;
        }

        $hari = $this->getHariIndo(date('l'));
        $roster = $this->piketJadwalModel->getPiketHariIni($hari, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        foreach ($roster as $p) {
            if (static::intVal($p->id_guru ?? 0) === $idGuru) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tolak akses menu piket bila bukan petugas hari ini.
     * Return null bila lolos; response (redirect/403 JSON) bila ditolak.
     */
    private function requireOnDuty(): mixed
    {
        if ($this->isOnDutyToday()) {
            return null;
        }
        if ($this->request->ajax()) {
            return $this->response->statusCode(403)->json([
                'status' => false,
                'message' => 'Hanya petugas piket hari ini yang dapat mengakses menu ini',
            ]);
        }

        return redirect()->to('guru/piket')->with('error', 'Hanya petugas piket hari ini yang dapat mengakses menu tersebut');
    }

    public function index(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        // Dashboard piket memuat roster kehadiran seluruh guru — batasi untuk
        // guru/admin agar akun siswa tak bisa mengintip.
        if (empty($this->guru) && ! $this->isAdminPiket()) {
            return redirect()->to('dashboard')->with('error', 'Hanya guru piket yang dapat mengakses menu ini');
        }
        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Dashboard Piket');
        $tanggal = date('Y-m-d');

        $hariService = new HariSekolahService;
        $statusHari = $hariService->status($tanggal);
        $isHariSekolah = $statusHari['status'] === HariSekolahService::AKTIF;
        $hari_ini = $statusHari['nama_hari'];

        // Roster hari ini tetap dipakai untuk status "bertugas"; saat libur
        // roster yang ditampilkan adalah hari sekolah berikutnya.
        $rosterHariIni = $this->piketJadwalModel->getPiketHariIni($hari_ini, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $rosterHari = $hari_ini;
        $rosterTanggal = $hariService->tanggalPanjang($tanggal);
        if (! $isHariSekolah) {
            $berikut = $hariService->hariSekolahBerikutnya($tanggal);
            if ($berikut !== null) {
                $rosterHari = $hariService->namaHari($berikut);
                $rosterTanggal = $hariService->tanggalPanjang($berikut);
            }
        }
        $data['is_hari_sekolah'] = $isHariSekolah;
        $data['libur_keterangan'] = $statusHari['keterangan'];
        $data['piket_tanggal_label'] = $rosterTanggal;
        $data['piket_hari_ini'] = $isHariSekolah
            ? $rosterHariIni
            : $this->piketJadwalModel->getPiketHariIni($rosterHari, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));

        // Stats
        $data['stats'] = $this->piketModel->getStats($tanggal);
        $data['stat_izin_pulang'] = (new IzinPulangService)->countPending();

        // Ringkasan monitoring KBM (slot vs jurnal vs scan guru) — angka
        // mengikuti halaman input_laporan agar dashboard tak beda tafsir.
        $data['monitoring'] = $isHariSekolah
            ? $this->buildMonitoringRingkas($tanggal)
            : [
                'total_slot' => 0, 'jurnal_isi' => 0, 'jurnal_kosong' => 0,
                'belum_dicek' => 0, 'pengganti' => 0, 'tanpa_scan' => 0,
                'siswa_absen' => 0, 'persen_jurnal' => 0,
            ];

        // Latest journals
        $data['jurnal_terbaru'] = $this->piketModel->getJurnalHarian($tanggal, ['id_tp' => static::intVal($this->tp->id_tp ?? 0), 'id_smt' => static::intVal($this->smt->id_smt ?? 0)]);

        // Weekly piket schedule grouped per day + personal schedule of logged-in guru
        // (integrasi jadwal piket ke frontend presensi /guru/piket)
        $data['jadwal_mingguan'] = $this->piketJadwalModel->getJadwalMingguan(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $data['jadwal_saya'] = [];
        $data['is_on_duty'] = false;
        $data['is_kepsek'] = $this->isKepsek();
        $data['pelaksanaan_saya'] = null;
        $data['aktivitas_saya'] = ['tamu' => 0, 'kejadian' => 0, 'absensi' => 0, 'cek_guru' => 0, 'validasi_jurnal' => 0, 'total' => 0];
        if (! empty($this->guru) && ! empty($this->guru->id_guru)) {
            $idGuruLogin = static::intVal($this->guru->id_guru);
            $data['jadwal_saya'] = $this->piketJadwalModel->getJadwalByGuru(
                $idGuruLogin,
                ($this->tp->id_tp ?? 0),
                ($this->smt->id_smt ?? 0)
            );
            foreach ($rosterHariIni as $p) {
                if (static::intVal($p->id_guru ?? 0) === $idGuruLogin) {
                    $data['is_on_duty'] = true;
                    break;
                }
            }
            if (! $data['is_on_duty'] && PiketPenggantiModel::isPenggantiAktif($tanggal, $idGuruLogin)) {
                $data['is_on_duty'] = true;
            }
            if ($data['is_on_duty'] && ! $data['is_kepsek']) {
                try {
                    $pelModel = new PiketPelaksanaanModel;
                    $pelModel->initialize();
                    $data['pelaksanaan_saya'] = $pelModel->getByTanggalGuru($tanggal, $idGuruLogin);
                    $data['aktivitas_saya'] = PiketPelaksanaanModel::hitungAktivitasManual($tanggal, static::intVal($this->user->id ?? 0));
                } catch (\Throwable $e) {
                    Log::warning('[Piket::index] pelaksanaan_saya: '.$e->getMessage());
                }
            }
        }
        if ($data['is_kepsek']) {
            $data['is_on_duty'] = true;
        }

        // Today's teacher attendance (check-in/out) - all teachers with status
        $data['guru_absensi'] = $this->piketModel->getAllGuruWithAbsensi($tanggal);

        // Siswa AKTIF yang tidak hadir > 3 hari (bulan & minggu berjalan)
        // untuk ditindaklanjuti. Best-effort: gagal hitung → daftar kosong,
        // dashboard tetap tampil.
        try {
            $data['siswa_sering_alpha'] = $this->piketModel->getSiswaSeringAlpha(
                static::intVal($this->tp->id_tp ?? 0),
                static::intVal($this->smt->id_smt ?? 0),
                3,
                100
            );
        } catch (\Throwable $e) {
            Log::error('[Piket::index] sering alpha: '.$e->getMessage());
            $data['siswa_sering_alpha'] = [
                'bulan' => [], 'minggu' => [], 'label_bulan' => '',
                'label_minggu' => '', 'batas' => 3,
                'senin' => '', 'ahad' => '',
            ];
        }

        return view('members.guru.piket_mobile', $data);
    }

    // --- TAMU HANDLERS ---
    public function tamu(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $data = $this->getCommonData('Buku Tamu');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));

        $data['data_tamu'] = $this->piketModel->getTamu($tanggal);
        $data['tanggal'] = $tanggal;

        return view('members.guru.piket_tamu_mobile', $data);
    }

    private function validJamTamu(?string $jam): bool
    {
        return is_string($jam) && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim(static::strVal($jam))) === 1;
    }

    public function saveTamu(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $jamMasuk = trim(static::strVal($this->request->input('jam_masuk')));
        $nama = mb_substr(trim(static::strVal($this->request->input('nama'))), 0, 255);
        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($nama === '') {
            return $this->response->json(['status' => false, 'message' => 'Nama tamu wajib diisi']);
        }
        if ($jamMasuk !== '' && ! $this->validJamTamu($jamMasuk)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam masuk tidak valid (HH:MM)']);
        }

        $data = [
            'tanggal' => $tanggal,
            'jam_masuk' => $jamMasuk !== '' ? substr(static::strVal($jamMasuk), 0, 5).':00' : date('H:i:s'),
            'nama' => $nama,
            'instansi' => mb_substr(trim(static::strVal($this->request->input('instansi'))), 0, 255) ?: null,
            'bertemu' => mb_substr(trim(static::strVal($this->request->input('bertemu'))), 0, 255) ?: null,
            'keperluan' => mb_substr(trim(static::strVal($this->request->input('keperluan'))), 0, 1000) ?: null,
        ];
        $userId = static::intVal($this->user->id ?? 0);
        if ($userId > 0) {
            try {
                if (Schema::hasColumn('piket_tamu', 'created_by')) {
                    $data['created_by'] = $userId;
                }
                if (Schema::hasColumn('piket_tamu', 'updated_by')) {
                    $data['updated_by'] = $userId;
                }
            } catch (\Throwable $e) {
            }
        }

        if ($this->piketModel->saveTamu($data)) {
            $this->catatAksiPiket($tanggal, 'Input buku tamu');

            return $this->response->json(['status' => true, 'message' => 'Data tamu disimpan']);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan']);
    }

    public function deleteTamu(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $row = $id > 0 ? $this->piketModel->getTamuById($id) : null;
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data tamu tidak ditemukan']);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->deleteTamu($id) === false) {
            Log::error('[piket] deleteTamu gagal untuk id '.$id);

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus data tamu']);
        }

        return $this->response->json(['status' => true, 'message' => 'Data tamu dihapus']);
    }

    public function updateTamuKeluar(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $row = $id > 0 ? $this->piketModel->getTamuById($id) : null;
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data tamu tidak ditemukan']);
        }
        // Idempoten: sudah keluar → kembalikan jam tercatat, jangan timpa
        if (! empty($row->jam_keluar)) {
            return $this->response->json(['status' => true, 'message' => 'Tamu sudah tercatat keluar', 'jam_keluar' => substr(static::strVal($row->jam_keluar), 0, 5)]);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->updateTamuKeluar($id)) {
            $fresh = $this->piketModel->getTamuById($id);
            $jam = substr(static::strVal($fresh->jam_keluar ?? ''), 0, 5);

            return $this->response->json(['status' => true, 'message' => 'Jam keluar berhasil dicatat', 'jam_keluar' => $jam]);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal mencatat jam keluar']);
    }

    /**
     * Baris buku tamu/kejadian yang lebih tua dari batas edit historis.
     * Tanggal yang tidak terbaca dianggap baru — penolakan sepihak akan
     * membuat catatan hari ini tidak bisa diperbaiki sama sekali.
     */
    private function terlaluLama(object $row): bool
    {
        $tanggal = trim(static::strVal($row->tanggal ?? ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return false;
        }

        return ! $this->bolehEditTanggal($tanggal);
    }

    // --- KEJADIAN HANDLERS ---
    public function kejadian(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Catatan Kejadian');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));

        $data['data_kejadian'] = $this->piketModel->getKejadian($tanggal, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $data['tanggal'] = $tanggal;

        // Need List of Students for Dropdown
        // Simplification: Load All Students or search via Ajax (Better)
        // For now pass empty, assume using Select2 AJAX or simple text for simplicity
        // Let's grab all students for current active TP
        $db = DB::connection();
        $rows = $db->table('master_siswa as m')
            ->select('m.id_siswa', 'm.nama', 'k.nama_kelas')
            ->join('kelas_siswa as ks', 'ks.id_siswa', '=', 'm.id_siswa')
            ->join('master_kelas as k', 'k.id_kelas', '=', 'ks.id_kelas')
            ->where('ks.id_tp', ($this->tp->id_tp ?? 0))
            ->where('ks.id_smt', ($this->smt->id_smt ?? 0))
            ->orderBy('k.nama_kelas', 'asc')
            ->orderBy('m.nama', 'asc')
            ->get();
        // Satu siswa satu baris (data ganda riwayat tahun lalu terbuang)
        $seen = [];
        $data['siswa_list'] = [];
        foreach ($rows as $r) {
            $id = static::intVal($r->id_siswa ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $data['siswa_list'][] = $r;
        }

        return view('members.guru.piket_kejadian_mobile', $data);
    }

    public function saveKejadian(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $jam = trim(static::strVal($this->request->input('jam')));
        $jenis = trim(static::strVal($this->request->input('jenis')));
        $tingkat = strtolower(trim(static::strVal($this->request->input('tingkat')) ?: 'ringan'));
        $terlapor = static::intVal($this->request->input('terlapor_siswa_id') ?? 0);
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 2000);

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($jenis === '') {
            return $this->response->json(['status' => false, 'message' => 'Jenis kejadian wajib diisi']);
        }
        if ($jam !== '' && ! $this->validJamTamu($jam)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam tidak valid (HH:MM)']);
        }
        if (! in_array($tingkat, ['ringan', 'sedang', 'berat'], true)) {
            $tingkat = 'ringan';
        }
        if ($keterangan === '') {
            return $this->response->json(['status' => false, 'message' => 'Keterangan kejadian wajib diisi']);
        }
        if ($terlapor > 0) {
            try {
                $ada = DB::connection()->table('master_siswa')
                    ->where('id_siswa', $terlapor)->count() > 0;
            } catch (\Throwable $e) {
                $ada = false;
            }
            if (! $ada) {
                return $this->response->json(['status' => false, 'message' => 'Siswa terlapor tidak ditemukan']);
            }
        }

        $data = [
            'tanggal' => $tanggal,
            'jam' => $jam !== '' ? substr(static::strVal($jam), 0, 5).':00' : date('H:i:s'),
            'jenis' => mb_substr($jenis, 0, 50),
            'tingkat' => $tingkat,
            'pelapor' => mb_substr(trim(static::strVal($this->request->input('pelapor'))), 0, 255) ?: null,
            'terlapor_siswa_id' => $terlapor > 0 ? $terlapor : null,
            'keterangan' => $keterangan,
            'penanganan' => mb_substr(trim(static::strVal($this->request->input('penanganan'))), 0, 2000) ?: null,
            'tindak_lanjut' => mb_substr(trim(static::strVal($this->request->input('tindak_lanjut'))), 0, 2000) ?: null,
            'status' => 'belum',
        ];
        $userId = static::intVal($this->user->id ?? 0);
        if ($userId > 0) {
            try {
                if (Schema::hasColumn('piket_kejadian', 'created_by')) {
                    $data['created_by'] = $userId;
                }
                if (Schema::hasColumn('piket_kejadian', 'updated_by')) {
                    $data['updated_by'] = $userId;
                }
            } catch (\Throwable $e) {
            }
        }

        if ($this->piketModel->saveKejadian($data)) {
            $this->catatAksiPiket($tanggal, 'Input catatan kejadian');

            return $this->response->json(['status' => true, 'message' => 'Kejadian berhasil dicatat']);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan kejadian']);
    }

    public function updateKejadianStatus(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $status = trim(static::strVal($this->request->input('status')));
        $allowed = ['belum', 'proses', 'selesai'];
        if (! in_array($status, $allowed, true)) {
            return $this->response->json(['status' => false, 'message' => 'Status tidak valid']);
        }
        if ($id <= 0 || ! ($row = $this->piketModel->getKejadianById($id))) {
            return $this->response->json(['status' => false, 'message' => 'Data kejadian tidak ditemukan']);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->updateKejadianStatus($id, $status)) {
            return $this->response->json(['status' => true, 'message' => 'Status kejadian diperbarui']);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal memperbarui status']);
    }

    public function deleteKejadian(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $row = $id > 0 ? $this->piketModel->getKejadianById($id) : null;
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data kejadian tidak ditemukan']);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->deleteKejadian($id) === false) {
            Log::error('[piket] deleteKejadian gagal untuk id '.$id);

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus data kejadian']);
        }

        return $this->response->json(['status' => true, 'message' => 'Data kejadian dihapus']);
    }

    // --- ABSENSI HANDLERS ---
    public function absensi(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Rekap Absensi Siswa');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $id_kelas = (int) ($this->request->query('kelas') ?? 0); // Selected Class

        $data['tanggal'] = $tanggal;
        $data['kelas_selected'] = $id_kelas;

        // Get Classes
        $data['kelas_list'] = $this->elearningModel->getAllKelas(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));

        $data['siswa_absensi'] = [];
        if ($id_kelas > 0) {
            // Get Students in Class (lingkup TP/SMT aktif)
            $db = DB::connection();
            $qb = $db->table('kelas_siswa as ks')
                ->select('s.id_siswa', 's.nama', 's.nis')
                ->join('master_siswa as s', 's.id_siswa', '=', 'ks.id_siswa')
                ->where('ks.id_kelas', $id_kelas);
            try {
                if (Schema::hasColumn('kelas_siswa', 'id_tp')) {
                    $qb->where('ks.id_tp', ($this->tp->id_tp ?? 0));
                }
                if (Schema::hasColumn('kelas_siswa', 'id_smt')) {
                    $qb->where('ks.id_smt', ($this->smt->id_smt ?? 0));
                }
            } catch (\Throwable $e) {
            }
            // Hanya siswa AKTIF (buku_induk.status = '1').
            try {
                if (Schema::hasTable('buku_induk')) {
                    $qb->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ks.id_siswa')
                        ->where(function ($q) {
                            $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                        });
                }
            } catch (\Throwable $e) {
            }
            $students = $qb->orderBy('s.nama', 'asc')->get()->all();

            // Backfill best-effort: siswa yang scan telat otomatis tercatat
            // 'T' bila piket belum mengisinya. Kegagalan tak menggagalkan halaman.
            try {
                $this->piketModel->syncTelatOtomatis($tanggal, $id_kelas);
            } catch (\Throwable $e) {
                Log::error('[Piket::absensi] sync telat: '.$e->getMessage());
            }
            // Backfill best-effort: yang belum scan otomatis 'A' bila tanggal
            // sudah layak (lampau, atau hari ini setelah jam pulang). Isian
            // manual tak pernah ditimpa; yang baru dibuat diteruskan ke formal.
            try {
                $syncA = $this->piketModel->syncAlphaOtomatis($tanggal, $id_kelas);
                if (! empty($syncA['batch'])) {
                    $this->piketModel->syncPiketKeFormal($syncA['batch'], $tanggal);
                }
            } catch (\Throwable $e) {
                Log::error('[Piket::absensi] sync alpha: '.$e->getMessage());
            }

            // Get Existing Attendance (sanitasi: status korup → default H)
            $attendance = $this->piketModel->getAbsensiByKelas($tanggal, $id_kelas);
            $attMap = [];
            foreach ($attendance as $att) {
                $st = strtoupper(trim(static::strVal($att->status ?? '')));
                $attMap[static::intVal($att->id_siswa)] = in_array($st, self::ABSENSI_STATUS_VALID, true) ? $st : 'H';
            }

            // Relasi read-only ke kehadiran REAL (presensi_siswa hasil scan QR):
            // jam masuk/pulang + status formal per siswa, agar piket tahu
            // kondisi sebenarnya. Tak mengubah arsip piket maupun formal.
            $realMap = $this->piketModel->getRealSiswaMap(
                $tanggal,
                array_map(static fn ($s) => static::intVal($s->id_siswa ?? 0), $students)
            );
            // Ambang telat = rumus baku rekap & poin (jam_masuk + grace).
            $poinSvc = new SiswaPoinService;
            $realMasuk = 0;
            $realPulang = 0;
            $realKonflik = 0;
            $realTelat = 0;

            foreach ($students as $s) {
                $s->status = $attMap[static::intVal($s->id_siswa)] ?? 'H'; // Default Hadir
                $real = $realMap[static::intVal($s->id_siswa)] ?? null;
                $s->real_masuk = ($real && ! empty($real->jam_masuk)) ? substr(static::strVal($real->jam_masuk), 0, 5) : null;
                // Kolom pulang HANYA jam_keluar. Kolom legasi `jam` selalu
                // berisi jam masuk (ditulis scan saat check-in) — memakainya
                // sebagai pulang memalsukan data (0 baris 30 hari terakhir
                // yang jam-nya beda dari jam_masuk).
                $s->real_pulang = ($real && ! empty($real->jam_keluar)) ? substr(static::strVal($real->jam_keluar), 0, 5) : null;
                $s->real_status = $real ? strtoupper(trim(static::strVal($real->status ?? ''))) : null;
                $s->real_sumber_masuk = $real->sumber_masuk ?? null;
                $s->real_sumber_keluar = $real->sumber_keluar ?? null;
                $s->real_telat = $real ? $poinSvc->menitTerlambat($real->jam_masuk ?? null, $real->status ?? null, $real->tgl ?? $tanggal) : 0;
                // Konflik hanya bila baris formal ADA (tanpa baris = belum scan,
                // bukan konflik — selaras keputusan getDivergensi()).
                $s->real_konflik = ($real !== null)
                    ? PiketModel::konflikKehadiran($s->status, $s->real_status, $s->real_masuk !== null)
                    : null;
                if ($s->real_masuk !== null) {
                    $realMasuk++;
                }
                if ($s->real_pulang !== null) {
                    $realPulang++;
                }
                if ($s->real_konflik !== null) {
                    $realKonflik++;
                }
                if ($s->real_telat > 0) {
                    $realTelat++;
                }
                $data['siswa_absensi'][] = $s;
            }
            $data['real_ringkasan'] = (object) [
                'masuk' => $realMasuk,
                'pulang' => $realPulang,
                'konflik' => $realKonflik,
                'telat' => $realTelat,
                'total' => count($students),
            ];
            // Tanpa absen pulang: masuk tapi jam pulang kosong. Label "bolos"
            // hanya bila sudah lewat jam pulang; sebelumnya "belum pulang".
            $data['tanpa_pulang'] = [];
            $data['bolos_resmi'] = false;
            try {
                $data['tanpa_pulang'] = $this->piketModel->getSiswaTanpaPulang($tanggal, $id_kelas);
                $data['bolos_resmi'] = $this->piketModel->sudahLewatJamPulang($tanggal);
            } catch (\Throwable $e) {
                Log::error('[Piket::absensi] tanpa pulang: '.$e->getMessage());
            }
        }

        return view('members.guru.piket_absensi_mobile', $data);
    }

    /** Status absensi siswa yang sah untuk jalur piket (selaras opsi UI). */
    private const ABSENSI_STATUS_VALID = ['H', 'S', 'I', 'A', 'T', 'B'];

    public function saveAbsensi(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $id_kelas = static::intVal($this->request->input('id_kelas'));
        $absensi = $this->request->input('absensi'); // Array of [id_siswa => status]

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (format YYYY-MM-DD, bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
        }
        if ($id_kelas <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak valid']);
        }
        if (! $absensi || ! is_array($absensi)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data yang diubah']);
        }
        if (count($absensi) > 500) {
            return $this->response->json(['status' => false, 'message' => 'Batch terlalu besar (maks 500 siswa)']);
        }

        // Sanitasi + whitelist status; kunci id ke integer
        $clean = [];
        foreach ($absensi as $id_siswa => $status) {
            $id = static::intVal($id_siswa);
            $st = strtoupper(trim(static::strVal($status)));
            if ($id <= 0) {
                continue;
            }
            if (! in_array($st, self::ABSENSI_STATUS_VALID, true)) {
                return $this->response->json(['status' => false, 'message' => 'Status tidak valid untuk siswa ID '.$id]);
            }
            $clean[$id] = $st;
        }
        if (empty($clean)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data yang valid']);
        }

        // Keanggotaan: semua id harus anggota kelas ini (TP/SMT aktif)
        try {
            $db = DB::connection();
            $qb = $db->table('kelas_siswa')->select('id_siswa')
                ->where('id_kelas', $id_kelas)
                ->whereIn('id_siswa', array_keys($clean));
            try {
                if (Schema::hasColumn('kelas_siswa', 'id_tp')) {
                    $qb->where('id_tp', ($this->tp->id_tp ?? 0));
                }
                if (Schema::hasColumn('kelas_siswa', 'id_smt')) {
                    $qb->where('id_smt', ($this->smt->id_smt ?? 0));
                }
            } catch (\Throwable $e) {
            }
            $anggota = [];
            foreach ($qb->get() as $r) {
                $anggota[static::intVal($r->id_siswa)] = true;
            }
            foreach (array_keys($clean) as $id) {
                if (! isset($anggota[$id])) {
                    return $this->response->json(['status' => false, 'message' => 'Siswa ID '.$id.' bukan anggota kelas ini']);
                }
            }
            // Tolak siswa non-AKTIF (LULUS/PINDAH/KELUAR).
            try {
                if (Schema::hasTable('buku_induk')) {
                    $stRows = $db->table('buku_induk')->select('id_siswa', 'status')
                        ->whereIn('id_siswa', array_keys($clean))->get();
                    foreach ($stRows as $sr) {
                        if (static::strVal($sr->status ?? '1') !== '1') {
                            unset($clean[static::intVal($sr->id_siswa)]);
                        }
                    }
                    if (empty($clean)) {
                        return $this->response->json(['status' => false, 'message' => 'Seluruh siswa yang dikirim sudah tidak aktif (lulus/pindah/keluar)']);
                    }
                }
            } catch (\Throwable $e2) {
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveAbsensi] cek anggota: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal memverifikasi data siswa']);
        }

        $pencatat = static::intVal($this->user->id ?? 0);
        $batch = [];
        foreach ($clean as $id => $st) {
            $batch[] = [
                'tanggal' => $tanggal,
                'id_kelas' => $id_kelas,
                'id_siswa' => $id,
                'status' => $st,
                'updated_by' => $pencatat > 0 ? $pencatat : null,
            ];
        }

        try {
            if (! $this->piketModel->saveAbsensiBatch($batch)) {
                return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan absensi']);
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveAbsensi] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan absensi']);
        }
        // Isian piket = patokan: S/I/A menimpa status formal (jam scan
        // dipertahankan). Best-effort — kegagalan sync tak menggagalkan simpan utama.
        $syncMsg = '';
        try {
            $sync = $this->piketModel->syncPiketKeFormal($batch, $tanggal);
            $n = static::intVal($sync['dibuat']) + static::intVal($sync['diupdate']);
            if ($n > 0) {
                $syncMsg = " + {$n} diselaraskan ke presensi formal (patokan piket)";
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveAbsensi] sync formal: '.$e->getMessage());
        }

        $this->catatAksiPiket($tanggal, 'Simpan absensi siswa');

        return $this->response->json(['status' => true, 'message' => 'Absensi '.count($batch).' siswa disimpan'.$syncMsg]);
    }

    /**
     * Simpan jam MASUK/PULANG manual siswa oleh piket (bulk maupun per orang).
     * POST: tanggal, id_kelas, jam[id_siswa][masuk|pulang] (HH:MM).
     * Aturan main di PiketModel::saveJamManual (cermin scan QR, authorship 'piket'):
     * scan tak pernah ditimpa, SAKIT/IZIN ditolak, pulang butuh masuk.
     */
    public function saveJam(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $id_kelas = static::intVal($this->request->input('id_kelas'));
        $jam = $this->request->input('jam'); // Array [id_siswa => ['masuk' => ?, 'pulang' => ?]]

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (format YYYY-MM-DD, bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
        }
        if ($id_kelas <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak valid']);
        }
        if (! $jam || ! is_array($jam)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada jam yang diubah']);
        }
        if (count($jam) > 500) {
            return $this->response->json(['status' => false, 'message' => 'Batch terlalu besar (maks 500 siswa)']);
        }

        // Normalisasi per sisi; sisi kosong = jangan sentuh, format ngawur = tolak.
        $rows = [];
        foreach ($jam as $id_siswa => $sisi) {
            $id = static::intVal($id_siswa);
            if ($id <= 0 || ! is_array($sisi)) {
                continue;
            }
            $masukRaw = isset($sisi['masuk']) ? trim(static::strVal($sisi['masuk'])) : '';
            $pulangRaw = isset($sisi['pulang']) ? trim(static::strVal($sisi['pulang'])) : '';
            $masuk = $masukRaw !== '' ? PiketModel::normalisasiJam($masukRaw) : null;
            $pulang = $pulangRaw !== '' ? PiketModel::normalisasiJam($pulangRaw) : null;
            if ($masukRaw !== '' && $masuk === null) {
                return $this->response->json(['status' => false, 'message' => 'Format jam masuk tidak valid untuk siswa ID '.$id.' (HH:MM)']);
            }
            if ($pulangRaw !== '' && $pulang === null) {
                return $this->response->json(['status' => false, 'message' => 'Format jam pulang tidak valid untuk siswa ID '.$id.' (HH:MM)']);
            }
            if ($masuk === null && $pulang === null) {
                continue;
            }
            $rows[] = ['id_siswa' => $id, 'masuk' => $masuk, 'pulang' => $pulang];
        }
        if (empty($rows)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada jam yang valid']);
        }

        Log::info('[Piket::saveJam] masuk: tanggal='.$tanggal.' kelas='.$id_kelas
            .' entri='.count($jam).' valid='.count($rows)
            .' user='.static::intVal($this->user->id ?? 0));

        // Keanggotaan: semua id harus anggota kelas ini (TP/SMT aktif)
        try {
            $db = DB::connection();
            $qb = $db->table('kelas_siswa')->select('id_siswa')
                ->where('id_kelas', $id_kelas)
                ->whereIn('id_siswa', array_column($rows, 'id_siswa'));
            try {
                if (Schema::hasColumn('kelas_siswa', 'id_tp')) {
                    $qb->where('id_tp', ($this->tp->id_tp ?? 0));
                }
                if (Schema::hasColumn('kelas_siswa', 'id_smt')) {
                    $qb->where('id_smt', ($this->smt->id_smt ?? 0));
                }
            } catch (\Throwable $e) {
            }
            $anggota = [];
            foreach ($qb->get() as $r) {
                $anggota[static::intVal($r->id_siswa)] = true;
            }
            foreach ($rows as $r) {
                if (! isset($anggota[static::intVal($r['id_siswa'])])) {
                    return $this->response->json(['status' => false, 'message' => 'Siswa ID '.static::intVal($r['id_siswa']).' bukan anggota kelas ini']);
                }
            }
            // Tolak siswa non-AKTIF (LULUS/PINDAH/KELUAR): keluarkan dari batch.
            try {
                if (Schema::hasTable('buku_induk')) {
                    $ids = array_values(array_unique(array_map(static fn ($r) => static::intVal($r['id_siswa']), $rows)));
                    $buang = [];
                    foreach (array_chunk($ids, 500) as $chunk) {
                        foreach ($db->table('buku_induk')->select('id_siswa', 'status')->whereIn('id_siswa', $chunk)->get() as $sr) {
                            if (static::strVal($sr->status ?? '1') !== '1') {
                                $buang[static::intVal($sr->id_siswa)] = true;
                            }
                        }
                    }
                    if (! empty($buang)) {
                        $rows = array_values(array_filter($rows, static fn ($r) => ! isset($buang[static::intVal($r['id_siswa'])])));
                        if (empty($rows)) {
                            return $this->response->json(['status' => false, 'message' => 'Seluruh siswa yang dikirim sudah tidak aktif (lulus/pindah/keluar)']);
                        }
                    }
                }
            } catch (\Throwable $e2) {
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveJam] cek anggota: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal memverifikasi data siswa']);
        }

        $pencatat = (! empty($this->guru) && ! empty($this->guru->id_guru)) ? static::intVal($this->guru->id_guru) : null;
        try {
            $ip = (string) $this->request->ip();
        } catch (\Throwable $e) {
            $ip = null;
        }
        try {
            $hasil = $this->piketModel->saveJamManual($rows, $tanggal, $id_kelas, $pencatat, $ip);
        } catch (\Throwable $e) {
            Log::error('[Piket::saveJam] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan jam']);
        }

        $n = count($hasil['disimpan']);
        if (! empty($hasil['gagal_total'])) {
            Log::error('[Piket::saveJam] transaksi dibatalkan: tanggal='.$tanggal.' kelas='.$id_kelas);

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan jam (transaksi dibatalkan). Coba lagi, bila berlanjut hubungi admin.']);
        }
        Log::info('[Piket::saveJam] hasil: tanggal='.$tanggal.' kelas='.$id_kelas
            .' disimpan='.$n.' dibuat='.static::intVal($hasil['dibuat'])
            .' diupdate='.static::intVal($hasil['diupdate'])
            .' dilewati='.count($hasil['dilewati']));
        if ($n === 0) {
            $alasan = isset($hasil['dilewati'][0]['alasan']) ? static::strVal($hasil['dilewati'][0]['alasan']) : '';

            return $this->response->json(['status' => false, 'message' => 'Tidak ada jam tersimpan'.($alasan !== '' ? ': '.$alasan : '')]);
        }
        $msg = 'Jam '.$n.' siswa disimpan';
        if (! empty($hasil['dilewati'])) {
            $msg .= ' ('.count($hasil['dilewati']).' dilewati)';
        }
        if (! empty($hasil['peringatan'])) {
            $msg .= ' — sebagian hanya mengisi 1 sisi';
        }

        return $this->response->json([
            'status' => true,
            'message' => $msg,
            'disimpan' => $n,
            'dilewati' => $hasil['dilewati'],
        ]);
    }

    /**
     * Resolusi satu konflik divergensi. Arah mengikuti status piket:
     * S/I/A piket = patokan → formal (presensi_siswa) yang diselaraskan
     * (jam scan dipertahankan); H/T tak mengalir ke formal sehingga untuk
     * kasus itu piket yang mengikuti sistem.
     * POST: tanggal, id_siswa.
     */
    public function selarasDivergensi(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $idSiswa = static::intVal($this->request->input('id_siswa'));
        if (! $this->validTanggalLaporan($tanggal) || $idSiswa <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak valid']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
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
            // S/I/A piket = patokan → formal yang mengikuti (jam dipertahankan).
            if (in_array($piketSt, ['S', 'I', 'A'], true)) {
                $targetFormal = PiketModel::piketKeFormal($piketSt);
                if ($targetFormal === null) {
                    return $this->response->json(['status' => false, 'message' => 'Status piket tidak valid']);
                }
                if ($formal !== null && strtoupper(trim(static::strVal($formal->status ?? ''))) === $targetFormal) {
                    return $this->response->json(['status' => true, 'message' => 'Sudah selaras']);
                }
                $sync = $this->piketModel->syncPiketKeFormal([[
                    'tanggal' => $tanggal,
                    'id_kelas' => static::intVal($piket->id_kelas),
                    'id_siswa' => $idSiswa,
                    'status' => $piketSt,
                ]], $tanggal);
                if (static::intVal($sync['dibuat']) + static::intVal($sync['diupdate']) <= 0) {
                    return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
                }

                return $this->response->json(['status' => true, 'message' => 'Diselaraskan mengikuti piket ('.$targetFormal.')']);
            }
            // H/T tak mengalir ke formal → piket yang mengikuti sistem.
            $target = PiketModel::formalKePiket(
                $formal->status ?? null, ! empty($formal->jam_masuk)
            );
            // Formal tercatat hadir TAPI scan-nya telat → selaraskan ke 'T',
            // bukan 'H', memakai ambang baku yang sama (jam_masuk + grace).
            if ($target === 'H' && $formal !== null) {
                try {
                    $telat = (new SiswaPoinService)->menitTerlambat(
                        $formal->jam_masuk ?? null, $formal->status ?? null, $formal->tgl ?? $tanggal
                    );
                    if ($telat > 0) {
                        $target = 'T';
                    }
                } catch (\Throwable $e) {
                }
            }
            if ($target === null) {
                return $this->response->json(['status' => false, 'message' => 'Sistem belum mencatat siswa ini — selaraskan via halaman Absensi']);
            }
            if (strtoupper(trim(static::strVal($piket->status ?? ''))) === $target) {
                return $this->response->json(['status' => true, 'message' => 'Sudah selaras']);
            }
            $pencatat = static::intVal($this->user->id ?? 0);
            $ok = $this->piketModel->saveAbsensiBatch([[
                'tanggal' => $tanggal,
                'id_kelas' => static::intVal($piket->id_kelas),
                'id_siswa' => $idSiswa,
                'status' => $target,
                'updated_by' => $pencatat > 0 ? $pencatat : null,
            ]]);
            if (! $ok) {
                return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::selarasDivergensi] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
        }

        return $this->response->json(['status' => true, 'message' => 'Diselaraskan mengikuti sistem ('.$target.')']);
    }

    // --- JURNAL DETAIL (dipakai modal di Laporan; halaman Monitoring sudah dilebur) ---
    public function jurnalDetail(int $id): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID tidak valid']);
        }

        $j = $this->piketModel->getJurnalById($id);
        if (! $j) {
            return $this->response->json(['status' => false, 'message' => 'Jurnal tidak ditemukan']);
        }

        $infoAbsen = $this->piketModel->infoAbsenJurnal($j);

        $totalSiswa = $this->piketModel->countSiswaKelas(static::intVal($j->id_kelas), isset($j->id_tp) ? static::intVal($j->id_tp) : null, isset($j->id_smt) ? static::intVal($j->id_smt) : null);
        $countAbsent = static::intVal($infoAbsen['jumlah']);
        $countHadir = max(0, $totalSiswa - $countAbsent);
        $absentNames = $infoAbsen['nama'];

        return $this->response->json([
            'status' => true,
            'data' => [
                'id_jurnal' => static::intVal($j->id_jurnal),
                'id_guru' => static::intVal($j->id_guru ?? 0),
                'nama_guru' => $j->nama_guru ?? '',
                'nama_mapel' => $j->nama_mapel ?? '',
                'nama_kelas' => $j->nama_kelas ?? '',
                'tanggal' => $j->tanggal ?? '',
                'jam_ke' => $j->jam_ke ?? '',
                'jam_mulai' => $j->jam_mulai_slot ?? null,
                'jam_selesai' => $j->jam_selesai_slot ?? null,
                'materi_pokok' => $j->materi_pokok ?? '',
                'tujuan_pembelajaran' => $j->tujuan_pembelajaran ?? '',
                'model_belajar' => $j->model_belajar ?? '',
                'media_alat' => $j->media_alat ?? '',
                'profil_pancasila' => $j->profil_pancasila ?? '[]',
                'kegiatan_belajar' => $j->kegiatan_belajar ?? '',
                'jenis_asesmen' => $j->jenis_asesmen ?? '',
                'refleksi' => $j->refleksi ?? '',
                'tindak_lanjut' => $j->tindak_lanjut ?? '',
                'catatan_khusus' => $j->catatan_khusus ?? '',
                'validasi_status' => (string) ($j->validasi_status ?? JurnalGuruModel::VALIDASI_PENDING) ?: JurnalGuruModel::VALIDASI_PENDING,
                'validasi_catatan' => static::strVal($j->validasi_catatan ?? ''),
                'validasi_pada' => static::strVal($j->validasi_pada ?? ''),
                'jumlah_siswa_total' => $totalSiswa,
                'jumlah_hadir' => $countHadir,
                'jumlah_tidak_hadir' => $countAbsent,
                'siswa_tidak_hadir' => $absentNames,
            ],
        ]);
    }

    public function jurnalPdf(int $id): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return redirect()->back()->with('error', 'ID tidak valid');
        }

        $j = $this->piketModel->getJurnalById($id);
        if (! $j) {
            return redirect()->back()->with('error', 'Jurnal tidak ditemukan');
        }

        $infoAbsen = $this->piketModel->infoAbsenJurnal($j);

        $totalSiswa = $this->piketModel->countSiswaKelas(static::intVal($j->id_kelas), isset($j->id_tp) ? static::intVal($j->id_tp) : null, isset($j->id_smt) ? static::intVal($j->id_smt) : null);
        $countAbsent = static::intVal($infoAbsen['jumlah']);
        $countHadir = max(0, $totalSiswa - $countAbsent);
        $absentNames = $infoAbsen['nama'];

        $html = view('members.guru.piket_jurnal_detail_pdf', [
            'j' => $j,
            'total_siswa' => $totalSiswa,
            'jumlah_hadir' => $countHadir,
            'jumlah_tidak_hadir' => $countAbsent,
            'siswa_tidak_hadir' => $absentNames,
            'tp_active' => $this->tp,
            'smt_active' => $this->smt,
        ]);

        $download = (int) ($this->request->query('download') ?? 0) === 1;
        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $safeGuru = preg_replace('/[^a-zA-Z0-9_-]+/', '_', static::strVal($j->nama_guru ?? 'Guru'));
        $safeTanggal = preg_replace('/[^0-9-]+/', '', (string) ($j->tanggal ?? date('Y-m-d')));
        $safeJam = preg_replace('/[^a-zA-Z0-9_-]+/', '_', static::strVal($j->jam_ke ?? ''));
        $filename = "Detail_Jurnal_{$safeGuru}_{$safeTanggal}_Jam_{$safeJam}.pdf";

        $dompdf->stream($filename, ['Attachment' => $download]);
        exit;
    }

    private function isAdminPiket(): bool
    {
        try {
            return $this->inGroup('admin');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Batas edit historis: piket hanya H-7 ke belakang; admin bebas.
     * Masa depan tetap ditolak oleh validTanggalLaporan.
     */
    private function bolehEditTanggal(string $tgl): bool
    {
        if ($this->isAdminPiket()) {
            return true;
        }
        $batas = date('Y-m-d', strtotime('-7 days'));

        return $tgl >= $batas;
    }

    /**
     * Cek hari libur mingguan/nasional (AttendancePolicy, sumber yang sama
     * dengan presensi siswa, guru, rekap, dan cron).
     * KBM tak dicatat saat libur kecuali admin override via jadwal.
     */
    private function isHariLiburPiket(string $tgl): ?string
    {
        try {
            $alasan = AttendancePolicy::alasanLibur($tgl);
            if ($alasan !== null) {
                return $alasan.' — KBM tidak dicatat';
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    /**
     * Validasi tanggal YYYY-MM-DD (tolak format ngawur & tanggal masa depan).
     */
    private function validTanggalLaporan(?string $tgl): bool
    {
        if (! is_string($tgl) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $tgl));
        if (! checkdate($m, $d, $y)) {
            return false;
        }

        return $tgl <= date('Y-m-d');
    }

    private function tanggalLaporanAktif(?string $tgl): string
    {
        $tgl = trim(static::strVal($tgl));
        if (! $this->validTanggalLaporan($tgl)) {
            return date('Y-m-d');
        }

        return $tgl;
    }

    /**
     * Peta guru pengampu: [id_kelas][id_mapel] => id_guru (+ nama guru).
     * Diekstrak agar laporan / PDF / input / save memakai satu sumber.
     *
     * @return array{0: array<int, array<int, mixed>>, 1: array<int, mixed>}
     */
    private function resolveTeacherMap(): array
    {
        $db = DB::connection();
        $assignments = $db->table('jabatan_guru')
            ->select('id_guru', 'mapel_kelas')
            ->where('id_tp', ($this->tp->id_tp ?? 0))
            ->where('id_smt', ($this->smt->id_smt ?? 0))
            ->get();

        $teacherMap = [];
        $guruNames = [];
        foreach ($this->elearningModel->getAllGuru() as $g) {
            $guruNames[static::intVal($g->id_guru)] = $g->nama_guru;
        }

        foreach ($assignments as $a) {
            $raw = static::strVal($a->mapel_kelas ?? '');
            $mapels = null;
            if ($raw !== '' && $raw !== 'b:0;') {
                // JSON dulu (format baru), lalu serialize (format lama) tanpa @
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $mapels = $decoded;
                } else {
                    try {
                        $tmp = unserialize($raw, ['allowed_classes' => false]);
                        if (is_array($tmp)) {
                            $mapels = $tmp;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('[Piket::resolveTeacherMap] mapel_kelas rusak id_guru={g}', ['g' => $a->id_guru ?? 0]);

                        continue;
                    }
                    if (! is_array($mapels)) {
                        continue;
                    }
                }
            } elseif ($raw === 'b:0;') {
                continue;
            } else {
                continue;
            }
            if ($mapels) {
                foreach ($mapels as $m) {
                    if (! is_array($m) || ! isset($m['kelas_mapel']) || ! is_array($m['kelas_mapel'])) {
                        continue;
                    }
                    foreach ($m['kelas_mapel'] as $km) {
                        if (is_array($km) && isset($km['kelas'])) {
                            $teacherMap[static::intVal($km['kelas'])][static::intVal($m['id_mapel'] ?? 0)] = $a->id_guru;
                        }
                    }
                }
            }
        }

        return [$teacherMap, $guruNames];
    }

    /**
     * Peta jurnal mengajar satu tanggal.
     *
     * - [id_kelas][id_mapel][jam_ke] => id_jurnal: fallback data lama.
     * - [id_jadwal] => id_jurnal: jurnal yang sudah di-set ke slot jadwal.
     *
     * Halaman input piket memakai peta id_jadwal agar jurnal hanya menempel
     * pada slot yang benar-benar di-set, bukan slot lain yang kebetulan sama
     * kelas/mapel/jam-nya. Slot ganda dihitung; id_jurnal terbesar dianggap
     * entri terbaru.
     *
     * @return array{0: array<array-key, array<array-key, array<array-key, int>>>, 1: array<int, object>, 2: int, 3: array<int, int>}
     */
    private function loadJurnalMap(string $tanggal): array
    {
        // Filter TP/SMT hanya untuk hari ini; tanggal lama tampil apa adanya.
        $isToday = ($tanggal === date('Y-m-d'));
        $journals = $this->piketModel->getJurnalHarian($tanggal, [
            'id_tp' => $isToday ? static::intVal($this->tp->id_tp ?? 0) : 0,
            'id_smt' => $isToday ? static::intVal($this->smt->id_smt ?? 0) : 0,
        ]);

        $journalMap = [];
        $journalByJadwal = [];
        $jurnalInfo = [];
        $duplikatJurnal = 0;
        foreach ($journals as $j) {
            $id = static::intVal($j->id_jurnal);

            // Jurnal baru selalu membawa id_jadwal. Peta ini yang dipakai
            // halaman input agar hanya jurnal hasil "set" slot yang muncul.
            $idJadwal = static::intVal($j->id_jadwal ?? 0);
            if ($idJadwal > 0) {
                $existingJadwal = static::intVal($journalByJadwal[$idJadwal] ?? 0);
                if ($existingJadwal > 0) {
                    $duplikatJurnal++;
                    if ($id < $existingJadwal) {
                        continue;
                    }
                }
                $journalByJadwal[$idJadwal] = $id;
            }

            // Fallback lama tetap dipertahankan untuk laporan/monitoring
            // historis yang belum punya tautan jadwal.
            $existing = static::intVal($journalMap[$j->id_kelas][$j->id_mapel][$j->jam_ke] ?? 0);
            if ($existing > 0 && $idJadwal <= 0) {
                $duplikatJurnal++;
                if ($id < $existing) {
                    continue;
                }
            }
            $journalMap[$j->id_kelas][$j->id_mapel][$j->jam_ke] = $id;
            $jurnalInfo[$id] = $j;
        }

        return [$journalMap, $jurnalInfo, $duplikatJurnal, $journalByJadwal];
    }

    /**
     * Nama penanda tangan validasi dari baris jurnal: [users.id] => nama.
     * Satu query untuk seluruh jurnal tanggal terpilih.
     *
     * @param  array<int, object>  $jurnalInfo
     * @return array<int, string>
     */
    private function loadValidatorNames(array $jurnalInfo): array
    {
        $ids = [];
        foreach ($jurnalInfo as $j) {
            $oleh = static::intVal($j->validasi_oleh ?? 0);
            if ($oleh > 0 && static::strVal($j->validasi_status ?? '') !== JurnalGuruModel::VALIDASI_PENDING) {
                $ids[$oleh] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        $nama = [];
        try {
            // users tidak punya kolom `name` — nama tampil dari first/last name.
            $rows = DB::connection()->table('users')
                ->select('id')
                ->selectRaw('TRIM(CONCAT_WS(" ", first_name, last_name)) AS nama')
                ->whereIn('id', array_keys($ids))
                ->get();
            foreach ($rows as $r) {
                $nama[static::intVal($r->id)] = trim(static::strVal($r->nama ?? ''));
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::loadValidatorNames] '.$e->getMessage());
        }

        return $nama;
    }

    /**
     * Peta check-in/out guru harian: [id_guru] => baris absensi_harian.
     * Baris lama ber-id_guru=0 dipetakan via master_guru.id_user.
     *
     * @return array<int, object>
     */
    private function loadAbsensiMap(string $tanggal): array
    {
        $rows = $this->piketModel->getAbsensiGuruHarian($tanggal);
        $userToGuru = [];
        try {
            foreach (DB::connection()->table('master_guru')->select('id_guru', 'id_user')->get() as $gr) {
                if (! empty($gr->id_user)) {
                    $userToGuru[static::intVal($gr->id_user)] = static::intVal($gr->id_guru);
                }
            }
        } catch (\Throwable $e) {
        }

        $absensiMap = [];
        foreach ($rows as $a) {
            $gid = static::intVal($a->id_guru ?? 0);
            if ($gid <= 0 && ! empty($a->user_id) && isset($userToGuru[static::intVal($a->user_id)])) {
                $gid = $userToGuru[static::intVal($a->user_id)];
            }
            if ($gid > 0 && ! isset($absensiMap[$gid])) {
                $absensiMap[$gid] = $a;
            }
        }

        return $absensiMap;
    }

    /**
     * Ringkasan monitoring KBM satu tanggal untuk dashboard piket.
     * Definisi angka (jurnal, tanpa scan, pengganti, absen siswa) sengaja
     * disamakan dengan inputLaporan() supaya kedua halaman tidak berbeda.
     *
     * @return array<string,int>
     */
    private function buildMonitoringRingkas(string $tanggal): array
    {
        $ringkas = [
            'total_slot' => 0,
            'jurnal_isi' => 0,
            'jurnal_kosong' => 0,
            'belum_dicek' => 0,
            'pengganti' => 0,
            'tanpa_scan' => 0,
            'siswa_absen' => 0,
            'persen_jurnal' => 0,
            'perlu_validasi' => 0,
        ];
        if (empty($this->tp) || empty($this->smt)) {
            return $ringkas;
        }

        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);
        if (empty($schedules)) {
            return $ringkas;
        }

        [$teacherMap] = $this->resolveTeacherMap();
        [$journalMap, $jurnalInfo, , $journalByJadwal] = $this->loadJurnalMap($tanggal);
        $absensiMap = $this->loadAbsensiMap($tanggal);

        $sudahDicek = [];
        try {
            foreach ($this->piketModel->getPresensiGuru($tanggal) as $m) {
                $sudahDicek[static::intVal($m->id_kelas)][static::intVal($m->jam_ke)] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::buildMonitoringRingkas] presensi: '.$e->getMessage());
        }

        foreach ($schedules as $idKls => $slots) {
            foreach ($slots as $s) {
                // Slot tanpa guru pengampu belum di-set; tidak dihitung
                // sebagai jurnal yang seharusnya ada.
                $guruId = $teacherMap[$idKls][static::intVal($s->id_mapel)] ?? null;
                if (empty($guruId)) {
                    continue;
                }

                $ringkas['total_slot']++;
                if (empty($sudahDicek[$idKls][$s->jam_ke])) {
                    $ringkas['belum_dicek']++;
                }

                // Samakan dengan halaman input: hanya jurnal yang sudah
                // di-set ke slot jadwal ini yang dihitung terisi.
                $idJadwalSlot = static::intVal($s->id_jadwal ?? 0);
                $jurnalId = $idJadwalSlot > 0 ? static::intVal($journalByJadwal[$idJadwalSlot] ?? 0) : 0;
                $jurnalRow = $jurnalId > 0 ? ($jurnalInfo[$jurnalId] ?? null) : null;
                if (! $jurnalRow) {
                    $ringkas['jurnal_kosong']++;

                    continue;
                }
                $ringkas['jurnal_isi']++;

                // Jurnal warisan (kolom validasi belum terisi) dihitung sebagai
                // antrean, sama seperti normalisasi di inputLaporan().
                $statusVal = static::strVal($jurnalRow->validasi_status ?? '');
                if (! in_array($statusVal, JurnalGuruModel::validasiStatusList(), true) || $statusVal === JurnalGuruModel::VALIDASI_PENDING) {
                    $ringkas['perlu_validasi']++;
                }

                // Pelaksana = guru pengampu slot, kecuali jurnal ditulis guru
                // lain (pengganti). Scan yang dinilai adalah scan pelaksana.
                $guruId = static::intVal($teacherMap[$idKls][static::intVal($s->id_mapel)] ?? 0);
                $pelaksanaId = static::intVal($jurnalRow->id_guru ?? 0);
                $pengganti = $guruId > 0 && $pelaksanaId > 0 && $pelaksanaId !== $guruId;
                if ($pengganti) {
                    $ringkas['pengganti']++;
                }
                $scanId = $pengganti ? $pelaksanaId : $guruId;
                if ($scanId <= 0 || empty($absensiMap[$scanId]->jam_masuk)) {
                    $ringkas['tanpa_scan']++;
                }

                $absen = PiketModel::parseSiswaAbsent($jurnalRow->siswa_absent ?? null);
                $ringkas['siswa_absen'] += ! empty($absen['ids']) ? count($absen['ids']) : count($absen['nama']);
            }
        }

        if ($ringkas['total_slot'] > 0) {
            $ringkas['persen_jurnal'] = (int) round($ringkas['jurnal_isi'] / $ringkas['total_slot'] * 100);
        }

        return $ringkas;
    }

    /**
     * Bangun data laporan harian (dipakai laporan() & laporanPdf() agar tak duplikasi).
     *
     * @return array{0: array<array-key, mixed>, 1: array<string, mixed>, 2: array<array-key, mixed>, 3: array<int, array<int, mixed>>, 4: array<int, mixed>, 5: array{siswa: array{kelas: array<int, \stdClass>, total: array<string, int>}, guru: array{total: int, tepat: int, telat: int, belum: int, list: array<int, \stdClass>}, belajar: array{kelas: array<int, \stdClass>, total_slot: int, terisi: int, persen: int, materi_count: int}}}
     */
    private function buildLaporanReport(string $tanggal, int $filterKelas, int $filterMapel): array
    {
        [$teacherMap, $guruNames] = $this->resolveTeacherMap();

        // Jadwal hari berjalan apa adanya (Minggu = hari 7; kosong bila tak ada jadwal)
        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);

        // Journals (Auto) — slot ganda terdeteksi, entri terbaru menang.
        [$journalMap, $jurnalInfo, $duplikatJurnal, $journalByJadwal] = $this->loadJurnalMap($tanggal);

        // Piket Manual Input (Manual Cross-check) — kunci per (kelas, jam, mapel)
        $manuals = $this->piketModel->getPresensiGuru($tanggal);
        $manualMap = [];
        foreach ($manuals as $m) {
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)][is_numeric($m->id_mapel ?? null) ? (int) $m->id_mapel : '*'] = $m;
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)]['*'] ??= $m;
        }

        // Absensi Harian Guru (Check-in/out) — baris lama bisa ber-id_guru=0
        // (hanya user_id), petakan ulang via master_guru.id_user.
        $absensiMap = $this->loadAbsensiMap($tanggal);

        // Build Report
        $report = [];
        $classList = $this->elearningModel->getAllKelasSort(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));

        foreach ($classList as $idKls => $namaKls) {
            if ($filterKelas > 0 && static::intVal($idKls) !== $filterKelas) {
                continue;
            }
            if (! isset($schedules[$idKls])) {
                continue;
            }
            $report[$idKls] = ['nama_kelas' => $namaKls, 'slots' => []];
            foreach ($schedules[$idKls] as $s) {
                if ($filterMapel > 0 && static::intVal($s->id_mapel) !== $filterMapel) {
                    continue;
                }
                $guruId = $teacherMap[$idKls][static::intVal($s->id_mapel)] ?? null;
                // Slot tanpa guru pengampu belum di-set; lewati agar rekap
                // tidak menghitung "tanpa jurnal" untuk slot yang mustahil diisi.
                if (empty($guruId)) {
                    continue;
                }
                // Jurnal hanya dihitung bila sudah di-set ke slot jadwal ini.
                $idJadwalSlot = static::intVal($s->id_jadwal ?? 0);
                $jurnalId = $idJadwalSlot > 0 ? static::intVal($journalByJadwal[$idJadwalSlot] ?? 0) : 0;
                $jurnalRow = $jurnalId ? ($jurnalInfo[$jurnalId] ?? null) : null;
                $manualRow = $manualMap[$idKls][static::strVal($s->jam_ke)][static::intVal($s->id_mapel)]
                    ?? $manualMap[$idKls][static::strVal($s->jam_ke)]['*']
                    ?? null;

                // Monitoring: pengganti = jurnal ditulis guru lain; scan yang
                // dinilai adalah scan pelaksana (sama seperti inputLaporan).
                $jurnalGuruId = static::intVal($jurnalRow->id_guru ?? 0);
                $pengganti = false;
                if ($jurnalRow) {
                    $pengganti = $jurnalGuruId !== static::intVal($guruId);
                }
                $absensiGuru = $absensiMap[static::intVal($guruId)] ?? null;
                $absensiJurnal = $pengganti ? ($absensiMap[$jurnalGuruId] ?? null) : null;
                $scanMasuk = ! empty($absensiGuru->jam_masuk);
                $penggantiScanMasuk = $pengganti && ! empty($absensiJurnal->jam_masuk);
                $siswaAbsen = $jurnalRow
                    ? $this->piketModel->infoAbsenJurnal($jurnalRow)
                    : ['jumlah' => 0, 'nama' => []];

                $report[$idKls]['slots'][] = [
                    'jam_ke' => $s->jam_ke,
                    'id_mapel' => $s->id_mapel,
                    'nama_mapel' => $s->nama_mapel,
                    'id_guru' => $guruId,
                    'nama_guru' => $guruNames[static::intVal($guruId)] ?? 'Guru Tidak Ditemukan',
                    'jurnal' => $jurnalId ? true : false,
                    'jurnal_id' => $jurnalId,
                    'materi' => ($jurnalId && isset($jurnalInfo[$jurnalId]))
                        ? trim(static::strVal($jurnalInfo[$jurnalId]->materi_pokok ?? ''))
                        : '',
                    'piket' => $manualRow,
                    // Alias untuk view lama yang membaca kunci 'manual'.
                    'manual' => $manualRow,
                    'absensi' => $absensiGuru,
                    'jurnal_guru_id' => $jurnalGuruId,
                    'jurnal_guru_nama' => $jurnalRow ? trim(static::strVal($jurnalRow->nama_guru ?? '')) : '',
                    'pengganti' => $pengganti,
                    'scan_masuk' => $scanMasuk,
                    'scan_jam' => $scanMasuk ? substr(static::strVal($absensiGuru->jam_masuk), 0, 5) : '',
                    'pengganti_scan_masuk' => $penggantiScanMasuk,
                    'pengganti_scan_jam' => $penggantiScanMasuk ? substr(static::strVal($absensiJurnal->jam_masuk), 0, 5) : '',
                    'tanpa_scan' => $jurnalRow && ! ($pengganti ? $penggantiScanMasuk : $scanMasuk),
                    'validasi_status' => $jurnalRow ? static::strVal($jurnalRow->validasi_status ?? '') : '',
                    'siswa_absen_jumlah' => static::intVal($siswaAbsen['jumlah']),
                    'siswa_absen_nama' => $siswaAbsen['nama'],
                ];
            }
            if (empty($report[$idKls]['slots'])) {
                unset($report[$idKls]);
            }
        }

        $summary = [
            'total_slot' => 0,
            'jurnal_isi' => 0,
            'jurnal_kosong' => 0,
            'piket_isi' => 0,
            'belum_dicek' => 0,
            'pengganti' => 0,
            'tanpa_scan' => 0,
            'siswa_absen' => 0,
            'perlu_validasi' => 0,
            'absen_masuk' => 0,
            'mismatch' => 0,
            'kejadian' => 0,
            'duplikat_jurnal' => $duplikatJurnal,
        ];
        try {
            $stats = $this->piketModel->getStats($tanggal);
            $summary['kejadian'] = static::intVal($stats['kejadian']);
        } catch (\Throwable $e) {
            Log::error('[Piket::buildLaporanReport] getStats: '.$e->getMessage());
        }
        $uniqueGuruAbsen = [];
        foreach ($report as $kls) {
            foreach ($kls['slots'] as $s) {
                $summary['total_slot']++;
                if (! empty($s['jurnal'])) {
                    $summary['jurnal_isi']++;
                } else {
                    $summary['jurnal_kosong']++;
                }
                if (! empty($s['jurnal'])) {
                    $st = static::strVal($s['validasi_status']);
                    if ($st !== JurnalGuruModel::VALIDASI_APPROVED && $st !== JurnalGuruModel::VALIDASI_REJECTED) {
                        $summary['perlu_validasi']++;
                    }
                }
                if (! empty($s['piket'])) {
                    $summary['piket_isi']++;
                } else {
                    $summary['belum_dicek']++;
                }
                if (! empty($s['pengganti'])) {
                    $summary['pengganti']++;
                }
                if (! empty($s['tanpa_scan'])) {
                    $summary['tanpa_scan']++;
                }
                $summary['siswa_absen'] += static::intVal($s['siswa_absen_jumlah']);
                if (! empty($s['absensi']) && ! empty($s['absensi']->jam_masuk) && ! empty($s['absensi']->id_guru)) {
                    $uniqueGuruAbsen[static::intVal($s['absensi']->id_guru)] = true;
                }
                $piket = $s['piket'];
                if ($piket) {
                    $isFilled = (bool) $s['jurnal'];
                    $isPiketHadir = ($piket->status == 'H');
                    if ($isFilled !== $isPiketHadir) {
                        $summary['mismatch']++;
                    }
                }
            }
        }
        $summary['absen_masuk'] = count($uniqueGuruAbsen);

        // ── Seksi tambahan laporan piket (siswa + guru + pembelajaran) ──
        // 1. Rekap kehadiran SISWA per kelas (status piket + scan real).
        $siswaRekap = ['kelas' => [], 'total' => []];
        try {
            $siswaRekap = $this->piketModel->getRekapSiswaLaporan(
                $tanggal, static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0), $filterKelas
            );
        } catch (\Throwable $e) {
            Log::error('[Piket::buildLaporanReport] siswa: '.$e->getMessage());
        }

        // 2. Rekap kehadiran GURU (check-in/out real).
        $guruRekap = ['total' => 0, 'tepat' => 0, 'telat' => 0, 'belum' => 0, 'list' => []];
        try {
            foreach ($this->piketModel->getAllGuruWithAbsensi($tanggal) as $g) {
                $masuk = ! empty($g->jam_masuk);
                $telat = $masuk && strtolower(static::strVal($g->status_masuk ?? '')) === 'late';
                $guruRekap['total']++;
                if (! $masuk) {
                    $guruRekap['belum']++;
                    $g->hadir_kat = 'Belum';
                } elseif ($telat) {
                    $guruRekap['telat']++;
                    $g->hadir_kat = 'Telat';
                } else {
                    $guruRekap['tepat']++;
                    $g->hadir_kat = 'Tepat';
                }
                $guruRekap['list'][] = $g;
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::buildLaporanReport] guru: '.$e->getMessage());
        }

        // 3. Rekap PEMBELAJARAN per kelas (slot KBM vs jurnal + materi).
        $belajarKelas = [];
        $belajarTerisi = 0;
        $belajarSlot = 0;
        $belajarMateri = 0;
        foreach ($report as $idKls => $kls) {
            $isi = 0;
            $materi = [];
            foreach ($kls['slots'] as $s) {
                if (! empty($s['jurnal'])) {
                    $isi++;
                    if (trim(static::strVal($s['materi'])) !== '') {
                        $materi[] = 'Jam '.$s['jam_ke'].' '.$s['nama_mapel'].': '.$s['materi'];
                    }
                }
            }
            $nSlot = count($kls['slots']);
            $belajarSlot += $nSlot;
            $belajarTerisi += $isi;
            $belajarMateri += count($materi);
            $belajarKelas[] = (object) [
                'id_kelas' => static::intVal($idKls),
                'nama_kelas' => $kls['nama_kelas'],
                'total_slot' => $nSlot,
                'jurnal_isi' => $isi,
                'materi' => $materi,
            ];
        }
        $belajarRekap = [
            'kelas' => $belajarKelas,
            'total_slot' => $belajarSlot,
            'terisi' => $belajarTerisi,
            'persen' => $belajarSlot > 0 ? (int) round($belajarTerisi / $belajarSlot * 100) : 0,
            'materi_count' => $belajarMateri,
        ];

        $plus = ['siswa' => $siswaRekap, 'guru' => $guruRekap, 'belajar' => $belajarRekap];

        return [$report, $summary, $classList, $teacherMap, $guruNames, $plus];
    }

    public function laporan(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Rekap Kehadiran Guru');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $filterKelas = (int) ($this->request->query('kelas') ?? 0);
        $filterMapel = (int) ($this->request->query('mapel') ?? 0);
        $data['tanggal'] = $tanggal;
        $data['filter_kelas'] = $filterKelas;
        $data['filter_mapel'] = $filterMapel;

        [$report, $summary, $classList, , , $plus] = $this->buildLaporanReport($tanggal, $filterKelas, $filterMapel);

        $data['kelas_list'] = $classList;
        $data['mapel_list'] = $this->elearningModel->getMapelArray();
        $data['summary'] = $summary;
        $data['report'] = $report;
        $data['siswa_rekap'] = $plus['siswa'];
        $data['guru_rekap'] = $plus['guru'];
        $data['belajar_rekap'] = $plus['belajar'];
        // Monitoring KBM memakai ringkasan report agar angkanya persis sama
        // dengan daftar slot yang tampil (termasuk filter kelas/mapel).
        $data['monitoring'] = [
            'total_slot' => static::intVal($summary['total_slot']),
            'jurnal_isi' => static::intVal($summary['jurnal_isi']),
            'jurnal_kosong' => static::intVal($summary['jurnal_kosong']),
            'belum_dicek' => static::intVal($summary['belum_dicek']),
            'pengganti' => static::intVal($summary['pengganti']),
            'tanpa_scan' => static::intVal($summary['tanpa_scan']),
            'siswa_absen' => static::intVal($summary['siswa_absen']),
            'perlu_validasi' => static::intVal($summary['perlu_validasi']),
            'persen_jurnal' => static::intVal($summary['total_slot']) > 0
                ? (int) round(static::floatVal($summary['jurnal_isi'] ?? 0) / static::floatVal($summary['total_slot'] ?? 0) * 100)
                : 0,
        ];
        // Seluruh sekolah BDR pada tanggal ini: tombol kirim rekap diganti
        // keterangan, karena rekap piket memang tidak perlu masuk grup.
        $data['bdr_seluruh'] = null;
        try {
            $data['bdr_seluruh'] = (new PresensiBdrService)->seluruhSekolahBdr($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Piket::laporan] BDR: '.$e->getMessage());
        }

        // Selisih piket vs presensi formal (pindahan halaman Monitoring yang dilebur).
        $data['divergensi'] = [];
        try {
            $data['divergensi'] = $this->piketModel->getDivergensi($tanggal, $filterKelas > 0 ? $filterKelas : null, 50);
        } catch (\Throwable $e) {
            Log::error('[Piket::laporan] divergensi: '.$e->getMessage());
        }

        return view('members.guru.piket_laporan_mobile', $data);
    }

    public function laporanPdf(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $filterKelas = (int) ($this->request->query('kelas') ?? 0);
        $filterMapel = (int) ($this->request->query('mapel') ?? 0);

        [$report, $summary, , , , $plus] = $this->buildLaporanReport($tanggal, $filterKelas, $filterMapel);

        // Stats & Piket crew
        $hari_ini = $this->getHariIndo(date('l', (strtotime(static::strVal($tanggal)) ?: time())));
        $piket_crew = $this->piketJadwalModel->getPiketHariIni($hari_ini, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $tamu = $this->piketModel->getTamu($tanggal);
        $kejadian = $this->piketModel->getKejadian($tanggal, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $stats = $this->piketModel->getStats($tanggal);
        $setting = $this->getSettingRow();

        // Render PDF HTML
        $html = view('members.guru.piket_laporan_pdf', [
            'tanggal' => $tanggal,
            'hari_ini' => $hari_ini,
            'report' => $report,
            'summary' => $summary,
            'siswa_rekap' => $plus['siswa'],
            'guru_rekap' => $plus['guru'],
            'belajar_rekap' => $plus['belajar'],
            'piket_crew' => $piket_crew,
            'tamu' => $tamu,
            'kejadian' => $kejadian,
            'stats' => $stats,
            'setting' => $setting,
            'tp_active' => $this->tp,
            'smt_active' => $this->smt,
            'guru' => $this->guru,
        ]);

        $download = (int) ($this->request->query('download') ?? 0) === 1;
        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'Laporan_Piket_'.date('Y-m-d', (strtotime(static::strVal($tanggal)) ?: time())).'.pdf';
        $dompdf->stream($filename, ['Attachment' => $download]);
        exit;
    }

    /**
     * Kirim rekap piket harian ke grup WhatsApp/Telegram.
     * POST: tanggal. Hanya petugas piket hari ini (atau admin).
     */
    public function kirimRekap(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $tanggal = $this->tanggalLaporanAktif(trim(static::strVal($this->request->input('tanggal'))));

        // Seluruh sekolah BDR (jadwal /admin/bdr): rekap piket tidak perlu
        // dikirim ke grup WA/Telegram pada tanggal itu.
        $bdrSeluruh = null;
        try {
            $bdrSeluruh = (new PresensiBdrService)->seluruhSekolahBdr($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] BDR: '.$e->getMessage());
        }
        if ($bdrSeluruh !== null) {
            return $this->response->json([
                'status' => false,
                'skipped' => true,
                'message' => 'Rekap tidak perlu dikirim: seluruh sekolah belajar dari rumah ('.$bdrSeluruh.') pada tanggal ini.',
            ]);
        }

        $isToday = ($tanggal === date('Y-m-d'));
        $tpId = $isToday ? static::intVal($this->tp->id_tp ?? 0) : 0;
        $smtId = $isToday ? static::intVal($this->smt->id_smt ?? 0) : 0;

        try {
            [$report, $summary, , , , $plus] = $this->buildLaporanReport($tanggal, 0, 0);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] build: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyusun rekap']);
        }

        // Label tanggal Indonesia.
        $bulan = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
            7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];
        $ts = (strtotime(static::strVal($tanggal)) ?: time());
        $labelTgl = $this->getHariIndo(date('l', $ts)).', '.date('j', $ts).' '.$bulan[(int) date('n', $ts)].' '.date('Y', $ts);

        // Petugas piket tanggal tersebut.
        $petugas = [];
        try {
            foreach ($this->piketJadwalModel->getPiketHariIni($this->getHariIndo(date('l', $ts)), static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0)) as $c) {
                if (! empty($c->nama_guru)) {
                    $petugas[] = static::strVal($c->nama_guru);
                }
            }
        } catch (\Throwable $e) {
        }

        // Siswa per kelas + subtotal.
        $siswaRows = [];
        foreach (($plus['siswa']['kelas']) as $rk) {
            $siswaRows[] = [
                'nama_kelas' => static::strVal($rk->nama_kelas ?? '-'),
                'total' => static::intVal($rk->total ?? 0),
                'H' => static::intVal($rk->r_hadir ?? 0), 'S' => static::intVal($rk->r_sakit ?? 0),
                'I' => static::intVal($rk->r_izin ?? 0), 'A' => static::intVal($rk->r_alpha ?? 0),
                'B' => static::intVal($rk->r_bdr ?? 0),
                'T' => static::intVal($rk->r_telat ?? 0), 'masuk' => static::intVal($rk->masuk ?? 0),
                'pulang' => static::intVal($rk->pulang ?? 0),
                'tanpa_pulang' => static::intVal($rk->r_tanpa_pulang ?? 0),
                'belum' => static::intVal($rk->r_belum ?? 0),
            ];
        }
        $st = [];
        foreach (['total', 'H', 'S', 'I', 'A', 'B', 'T', 'masuk', 'pulang', 'tanpa_pulang', 'belum'] as $kk) {
            $map = ['H' => 'r_hadir', 'S' => 'r_sakit', 'I' => 'r_izin', 'A' => 'r_alpha', 'B' => 'r_bdr',
                'T' => 'r_telat', 'masuk' => 'masuk', 'pulang' => 'pulang', 'tanpa_pulang' => 'r_tanpa_pulang',
                'belum' => 'r_belum', 'total' => 'total'];
            $st[$kk] = (int) (($plus['siswa']['total'][$map[$kk]] ?? 0));
        }

        // Guru tidak hadir (+ alasan). Yang hadir tak ditampilkan di pesan.
        $absen = [];
        $alasanMap = [];
        try {
            $alasanMap = $this->piketModel->getAlasanGuruMap($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] alasan: '.$e->getMessage());
        }
        foreach (($plus['guru']['list']) as $g) {
            if (! empty($g->jam_masuk)) {
                continue;
            }
            $nama = static::strVal($g->nama_guru ?? 'Guru');
            $als = $alasanMap[static::intVal($g->id_guru ?? 0)] ?? 'Tanpa keterangan';
            $absen[] = [
                'nama' => $nama,
                'alasan' => $als,
                'alpha' => strncasecmp(trim(static::strVal($als)), 'alpha', 5) === 0,
            ];
        }

        $namaPengirim = static::strVal($this->guru->nama_guru ?? '');
        $pengirim = trim($namaPengirim !== '' ? $namaPengirim : static::strVal($this->user->username ?? ''));

        // Bolos: masuk tanpa absen pulang. Nama tampil di pesan hanya bila
        // sudah lewat jam pulang; sebelumnya masih wajar belum pulang.
        $bolosRows = [];
        $bolosResmi = false;
        try {
            $bolosResmi = $this->piketModel->sudahLewatJamPulang($tanggal);
            if ($bolosResmi) {
                foreach ($this->piketModel->getSiswaTanpaPulang($tanggal, null, $tpId, $smtId) as $b) {
                    $bolosRows[] = [
                        'nama' => static::strVal($b->nama ?? 'Siswa'),
                        'kelas' => static::strVal($b->nama_kelas ?? ''),
                        'jam' => substr(static::strVal($b->jam_masuk ?? ''), 0, 5),
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] bolos: '.$e->getMessage());
        }

        try {
            $notif = new NotificationService;
            if ($notif->isGrupDisabled('rekap_piket')) {
                return $this->response->json(['status' => false, 'message' => 'Kedua kanal grup (TG + WA) dinonaktifkan untuk Rekap Piket di Pengaturan → Channel Notifikasi.']);
            }
            $ok = $notif->notifyRekapPiket([
                'tanggal' => $labelTgl,
                'petugas' => $petugas,
                'siswa' => $siswaRows,
                'siswa_total' => $st,
                'siswa_bolos' => $bolosRows,
                'bolos_resmi' => $bolosResmi,
                'guru_absen' => $absen,
                'pengirim' => $pengirim,
            ]);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] kirim: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mengirim — periksa log aplikasi.']);
        }

        if (! $ok) {
            $err = trim(static::strVal($notif->lastError));
            Log::error('[Piket::kirimRekap] gateway: '.$err);

            return $this->response->json(['status' => false, 'message' => 'Gagal terkirim. '.$err]);
        }

        try {
            $db = DB::connection();
            if (Schema::hasTable('cron_notifikasi_log')) {
                $db->table('cron_notifikasi_log')->insert([
                    'jenis' => 'rekap_piket',
                    'periode' => $tanggal,
                    'terkirim' => 1,
                    'percobaan' => 1,
                    'catatan' => 'Manual oleh '.($pengirim !== '' ? $pengirim : 'piket'),
                ]);
            }
        } catch (\Throwable $e) {
        }

        $this->catatAksiPiket($tanggal, 'Kirim rekap piket');

        return $this->response->json(['status' => true, 'message' => 'Rekap terkirim ke grup ('.count($absen).' guru tidak hadir)']);
    }

    public function inputLaporan(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Input Kehadiran Guru (Piket)');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $filterKelas = (int) ($this->request->query('kelas') ?? 0);
        $data['tanggal'] = $tanggal;
        $data['filter_kelas'] = $filterKelas;

        // Deep link filter temuan dari dashboard piket (?issue=...)
        $issue = (string) ($this->request->query('issue') ?? '');
        $data['issue_filter'] = in_array($issue, ['tanpa_jurnal', 'tanpa_scan', 'pengganti', 'mismatch', 'belum', 'absen_siswa', 'perlu_validasi', 'jurnal_valid', 'jurnal_perlu_perbaikan'], true)
            ? $issue : '';

        // Guru piket yang ikut mengajar tidak menilai jurnalnya sendiri — sama
        // seperti larangan di validasiJurnal(). UI memakai angka ini untuk
        // menyembunyikan tombolnya, bukan hanya mengandalkan penolakan server.
        $data['val_guru_sendiri'] = ($this->isKepsek() || $this->isAdminPiket() || empty($this->guru->id_guru))
            ? 0
            : static::intVal($this->guru->id_guru);

        // Assignments & Names (satu sumber via helper)
        [$teacherMap, $guruNames] = $this->resolveTeacherMap();

        // Schedule
        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);

        // Manual Input — kunci per (kelas, jam, mapel); '*' = fallback baris lama
        // sebelum migrasi unique per mapel.
        $manuals = $this->piketModel->getPresensiGuru($tanggal);
        $manualMap = [];
        foreach ($manuals as $m) {
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)][is_numeric($m->id_mapel ?? null) ? (int) $m->id_mapel : '*'] = $m;
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)]['*'] ??= $m;
        }

        // Sumber monitoring KBM: jurnal mengajar + check-in guru.
        // Kehadiran siswa per jam hanya bisa diturunkan dari jurnal
        // (kolom siswa_absent) karena presensi siswa tidak disimpan per jam.
        [$journalMap, $jurnalInfo, $duplikatJurnal, $journalByJadwal] = $this->loadJurnalMap($tanggal);
        $absensiMap = $this->loadAbsensiMap($tanggal);
        // Nama penanda tangan validasi, satu query untuk semua jurnal hari itu.
        $namaValidator = $this->loadValidatorNames($jurnalInfo);

        // Summary Counters
        $statSummary = [
            'total_slot' => 0,
            'sudah_dicek' => 0,
            'belum_dicek' => 0,
            'hadir' => 0,
            'sakit' => 0,
            'izin' => 0,
            'alpa' => 0,
            'jurnal_isi' => 0,
            'jurnal_kosong' => 0,
            'pengganti' => 0,
            'hadir_tanpa_jurnal' => 0,
            'tanpa_scan' => 0,
            'scan_guru' => 0,
            'siswa_absen_jurnal' => 0,
            'siswa_hadir_jurnal' => 0,
            'duplikat_jurnal' => $duplikatJurnal,
            'perlu_validasi' => 0,
            'jurnal_valid' => 0,
            'jurnal_perlu_perbaikan' => 0,
        ];
        $scanGuruIds = [];

        $report = [];
        $classList = $this->elearningModel->getAllKelasSort(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $data['kelas_list'] = $classList;

        foreach ($classList as $idKls => $namaKls) {
            if (! isset($schedules[$idKls])) {
                continue;
            }

            // Ringkasan mengikuti filter kelas yang tampil (dulu dihitung
            // sebelum filter sehingga angka tak cocok dengan daftar).
            if ($filterKelas > 0 && static::intVal($idKls) !== $filterKelas) {
                continue;
            }

            // Pembagi kehadiran per jam: siswa AKTIF di kelas ini.
            $jumlahSiswa = 0;
            try {
                $jumlahSiswa = $this->piketModel->countSiswaAktifKelas(static::intVal($idKls), static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0));
            } catch (\Throwable $e) {
                Log::error('[Piket::inputLaporan] countSiswaAktifKelas: '.$e->getMessage());
            }

            $slots = [];
            foreach ($schedules[$idKls] as $s) {
                $guruId = $teacherMap[$idKls][static::intVal($s->id_mapel)] ?? null;
                // Slot tanpa guru pengampu belum "di-set" dan tidak bisa
                // diisi piket. Jangan tampilkan sebagai baris jurnal.
                if (empty($guruId)) {
                    continue;
                }
                $manualEntry = $manualMap[$idKls][static::strVal($s->jam_ke)][static::intVal($s->id_mapel)]
                    ?? $manualMap[$idKls][static::strVal($s->jam_ke)]['*']
                    ?? null;

                // Jurnal hanya ditampilkan bila sudah di-set ke slot jadwal
                // ini. Jangan fallback ke kelas/mapel/jam: jurnal lama yang
                // belum tertaut bisa muncul di slot yang bukan miliknya.
                $idJadwalSlot = static::intVal($s->id_jadwal ?? 0);
                $jurnalId = $idJadwalSlot > 0 ? static::intVal($journalByJadwal[$idJadwalSlot] ?? 0) : 0;
                $jurnalRow = $jurnalId > 0 ? ($jurnalInfo[$jurnalId] ?? null) : null;
                $jurnalGuruId = static::intVal($jurnalRow->id_guru ?? 0);

                // Status validasi dinormalkan: jurnal warisan (kolom baru
                // belum terisi) dianggap PENDING, bukan ditampilkan kosong.
                $validasiStatus = '';
                if ($jurnalRow) {
                    $validasiStatus = static::strVal($jurnalRow->validasi_status ?? '');
                    if (! in_array($validasiStatus, JurnalGuruModel::validasiStatusList(), true)) {
                        $validasiStatus = JurnalGuruModel::VALIDASI_PENDING;
                    }
                }
                $pengganti = false;
                if ($jurnalRow) {
                    $pengganti = $jurnalGuruId !== static::intVal($guruId);
                }

                $absensiGuru = $absensiMap[static::intVal($guruId)] ?? null;
                $absensiJurnal = $absensiMap[$jurnalGuruId] ?? null;

                $scanMasuk = ! empty($absensiGuru->jam_masuk);
                $penggantiScanMasuk = $pengganti && ! empty($absensiJurnal->jam_masuk);

                $siswaAbsen = $jurnalRow
                    ? $this->piketModel->infoAbsenJurnal($jurnalRow)
                    : ['jumlah' => 0, 'nama' => [], 'ada' => false];
                $siswaHadir = $jurnalRow ? max(0, $jumlahSiswa - static::intVal($siswaAbsen['jumlah'])) : null;

                $statSummary['total_slot']++;
                if ($manualEntry) {
                    $statSummary['sudah_dicek']++;
                    if ($manualEntry->status === 'H') {
                        $statSummary['hadir']++;
                    } elseif ($manualEntry->status === 'S') {
                        $statSummary['sakit']++;
                    } elseif ($manualEntry->status === 'I') {
                        $statSummary['izin']++;
                    } elseif ($manualEntry->status === 'A') {
                        $statSummary['alpa']++;
                    }
                } else {
                    $statSummary['belum_dicek']++;
                }
                if ($jurnalRow) {
                    $statSummary['jurnal_isi']++;
                    $statSummary['siswa_absen_jurnal'] += static::intVal($siswaAbsen['jumlah']);
                    $statSummary['siswa_hadir_jurnal'] += static::intVal($siswaHadir);
                    if ($pengganti) {
                        $statSummary['pengganti']++;
                    }
                    if (! ($pengganti ? $penggantiScanMasuk : $scanMasuk)) {
                        $statSummary['tanpa_scan']++;
                    }
                    if ($validasiStatus === JurnalGuruModel::VALIDASI_PENDING) {
                        $statSummary['perlu_validasi']++;
                    } elseif ($validasiStatus === JurnalGuruModel::VALIDASI_APPROVED) {
                        $statSummary['jurnal_valid']++;
                    } elseif ($validasiStatus === JurnalGuruModel::VALIDASI_REJECTED) {
                        $statSummary['jurnal_perlu_perbaikan']++;
                    }
                } else {
                    $statSummary['jurnal_kosong']++;
                    if ($manualEntry && $manualEntry->status === 'H') {
                        $statSummary['hadir_tanpa_jurnal']++;
                    }
                }
                if ($scanMasuk) {
                    $scanGuruIds[static::intVal($guruId)] = true;
                }

                $slots[] = [
                    'jam_ke' => $s->jam_ke,
                    'id_mapel' => $s->id_mapel,
                    'nama_mapel' => $s->nama_mapel,
                    'id_guru' => $guruId,
                    'nama_guru' => $guruNames[static::intVal($guruId)] ?? 'Guru Tidak Ditemukan',
                    'manual' => $manualEntry,
                    'jurnal' => $jurnalRow,
                    'jurnal_id' => $jurnalRow ? static::intVal($jurnalId) : null,
                    // Pemilik jurnal — BEDA dari 'id_guru' (guru yang terjadwal),
                    // dipakai untuk melarang piket menilai jurnalnya sendiri.
                    'jurnal_id_guru' => $jurnalGuruId,
                    'jurnal_guru_nama' => $jurnalRow ? trim(static::strVal($jurnalRow->nama_guru ?? '')) : '',
                    'pengganti' => $pengganti,
                    'pengganti_scan_masuk' => $penggantiScanMasuk,
                    'pengganti_scan_jam' => $penggantiScanMasuk ? substr(static::strVal($absensiJurnal->jam_masuk), 0, 5) : '',
                    'materi' => $jurnalRow ? trim(static::strVal($jurnalRow->materi_pokok ?? '')) : '',
                    'siswa_total' => $jumlahSiswa,
                    'siswa_hadir' => $siswaHadir,
                    'siswa_absen_jumlah' => static::intVal($siswaAbsen['jumlah']),
                    'siswa_absen_nama' => $siswaAbsen['nama'],
                    'absensi' => $absensiGuru,
                    'scan_masuk' => $scanMasuk,
                    'scan_jam' => $scanMasuk ? substr(static::strVal($absensiGuru->jam_masuk), 0, 5) : '',
                    // Piket menyatakan Hadir padahal jurnal kosong, atau sebaliknya.
                    'piket_mismatch' => $manualEntry
                        ? (($manualEntry->status === 'H' && ! $jurnalRow) || ($manualEntry->status !== 'H' && $jurnalRow))
                        : false,
                    'validasi_status' => $validasiStatus,
                    'validasi_catatan' => $jurnalRow ? trim(static::strVal($jurnalRow->validasi_catatan ?? '')) : '',
                    'validasi_pada' => $jurnalRow ? static::strVal($jurnalRow->validasi_pada ?? '') : '',
                    'validasi_nama' => $jurnalRow ? ($namaValidator[static::intVal($jurnalRow->validasi_oleh ?? 0)] ?? '') : '',
                ];
            }

            if (! empty($slots)) {
                $report[$idKls] = [
                    'nama_kelas' => $namaKls,
                    'jumlah_siswa' => $jumlahSiswa,
                    'slots' => $slots,
                ];
            }
        }

        $statSummary['scan_guru'] = count($scanGuruIds);
        $data['summary'] = $statSummary;
        $data['report'] = $report;

        return view('members.guru.piket_input_laporan_mobile', $data);
    }

    public function saveLaporanGuru(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $idKelas = static::intVal($this->request->input('id_kelas'));
        $jamKe = static::intVal($this->request->input('jam_ke'));
        $idMapel = static::intVal($this->request->input('id_mapel'));
        $status = trim(static::strVal($this->request->input('status')));
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 500);
        if ($keterangan === '') {
            $keterangan = null;
        }

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (format YYYY-MM-DD, bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
        }
        if ($idKelas <= 0 || $jamKe <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Data kelas dan jam pelajaran harus valid']);
        }
        $allowedStatus = ['H', 'S', 'I', 'A'];
        if (! in_array($status, $allowedStatus, true)) {
            return $this->response->json(['status' => false, 'message' => 'Status tidak valid']);
        }

        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);
        $slotFound = null;
        if (isset($schedules[$idKelas])) {
            foreach ($schedules[$idKelas] as $s) {
                if (static::intVal($s->jam_ke) === $jamKe) {
                    $slotFound = $s;
                    break;
                }
            }
        }

        // Slot wajib ada di jadwal — cegah baris yatim untuk jam tak terjadwal
        if (! $slotFound) {
            return $this->response->json(['status' => false, 'message' => 'Slot jam ke-'.$jamKe.' tidak ada di jadwal kelas ini']);
        }

        // Mapel & guru bersifat otoritatif dari jadwal + penugasan (abaikan kiriman client bila beda)
        $idMapelSlot = static::intVal($slotFound->id_mapel);
        if ($idMapel > 0 && $idMapel !== $idMapelSlot) {
            return $this->response->json(['status' => false, 'message' => 'Mapel tidak sesuai jadwal jam ini']);
        }
        $idMapel = $idMapelSlot;

        [$teacherMap] = $this->resolveTeacherMap();
        $idGuru = static::intVal($teacherMap[$idKelas][$idMapel] ?? 0);
        if ($idGuru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Guru pengampu mapel ini belum diset. Hubungi admin/kurikulum.']);
        }

        $pencatat = static::intVal($this->user->id ?? 0);
        $data = [
            'tanggal' => $tanggal,
            'id_kelas' => $idKelas,
            'jam_ke' => $jamKe,
            'id_mapel' => $idMapel,
            'id_guru' => $idGuru,
            'status' => $status,
            'keterangan' => $keterangan,
            'is_auto' => 0,
            'updated_by' => $pencatat > 0 ? $pencatat : null,
        ];

        try {
            if ($this->piketModel->savePresensiGuru($data)) {
                $this->catatAksiPiket($tanggal, 'Cek kehadiran guru');

                return $this->response->json(['status' => true, 'message' => 'Data kehadiran berhasil disimpan']);
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveLaporanGuru] '.$e->getMessage());
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan data ke database']);
    }

    /**
     * Validasi isian jurnal mengajar — guru piket hari itu, kepala sekolah,
     * atau admin.
     *
     * Menolak jurnal berarti "perbaiki isinya", bukan hukuman: catatan
     * perbaikan wajib diisi, hasilnya diarsip ke audit trail, dan guru
     * pemilik jurnal diberitahu lewat kanal personalnya (bukan grup, supaya
     * nilai satu guru tidak disiarkan ke seluruh sekolah).
     */
    public function validasiJurnal(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405)->json(['status' => false, 'message' => 'Metode tidak diizinkan']);
        }

        $idJurnal = static::intVal($this->request->input('id_jurnal'));
        $aksi = strtolower(trim(static::strVal($this->request->input('aksi'))));
        $catatan = mb_substr(trim(static::strVal($this->request->input('catatan'))), 0, 500);

        $statusBaru = [
            'setujui' => JurnalGuruModel::VALIDASI_APPROVED,
            'tolak' => JurnalGuruModel::VALIDASI_REJECTED,
            'batalkan' => JurnalGuruModel::VALIDASI_PENDING,
        ][$aksi] ?? null;

        if ($statusBaru === null) {
            return $this->gagalValidasi('Aksi tidak dikenal. Gunakan setujui, tolak, atau batalkan.');
        }
        if ($idJurnal <= 0) {
            return $this->gagalValidasi('Jurnal tidak ditemukan.');
        }
        if ($aksi === 'tolak' && $catatan === '') {
            return $this->gagalValidasi('Tulis dulu catatan perbaikannya — guru perlu tahu apa yang harus diubah.');
        }

        $jurnalModel = new JurnalGuruModel;
        $jurnalModel->initialize();
        $jurnal = $this->piketModel->getJurnalById($idJurnal);
        if (! $jurnal) {
            return $this->gagalValidasi('Jurnal tidak ditemukan.');
        }

        $tanggal = static::strVal($jurnal->tanggal ?? '');
        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->gagalValidasi('Tanggal jurnal tidak valid.');
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->gagalValidasi('Validasi historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.');
        }

        // Guru piket yang ikut mengajar tidak menilai jurnalnya sendiri —
        // sama seperti larangan menyetujui izin/dinas milik sendiri.
        $idGuruPemilik = static::intVal($jurnal->id_guru ?? 0);
        if (! $this->isAdminPiket() && $this->guru && $idGuruPemilik === static::intVal($this->guru->id_guru ?? 0)) {
            return $this->gagalValidasi('Anda tidak dapat memvalidasi jurnal Anda sendiri.');
        }

        $lama = static::strVal($jurnal->validasi_status ?? '');
        if (! in_array($lama, JurnalGuruModel::validasiStatusList(), true)) {
            $lama = JurnalGuruModel::VALIDASI_PENDING;
        }
        if ($lama === $statusBaru) {
            return $this->response->json([
                'status' => true,
                'message' => $this->labelValidasi($statusBaru).' sudah tercatat.',
                'validasi_status' => $statusBaru,
            ]);
        }

        $actorId = static::intVal($this->user->id ?? 0);
        $catatanSimpan = $catatan !== '' ? $catatan : null;

        try {
            $hasil = $jurnalModel->setValidasi($idJurnal, $statusBaru, $actorId, $catatanSimpan, [$lama]);
        } catch (\Throwable $e) {
            Log::error('[Piket::validasiJurnal] '.$e->getMessage());

            return $this->gagalValidasi('Validasi gagal tersimpan. Coba lagi sebentar.');
        }

        if ($hasil['kode'] === 'hilang') {
            return $this->gagalValidasi('Jurnal tidak ditemukan lagi.');
        }
        if ($hasil['kode'] === 'berubah') {
            return $this->gagalValidasi(
                'Status jurnal baru saja diubah validator lain. Muat ulang halaman untuk melihat kondisi terakhir.',
                ['validasi_status' => $hasil['status']]
            );
        }

        $labelKelasMapel = trim(static::strVal($jurnal->nama_kelas ?? '')).' · '.trim(static::strVal($jurnal->nama_mapel ?? ''));

        try {
            $idUserGuru = $this->idUserGuru($idGuruPemilik);
            (new AuditLogModel)->log(
                'guru_jurnal',
                $idJurnal,
                'JURNAL_'.strtoupper(static::strVal($aksi)),
                $idUserGuru ?: null,
                $actorId,
                ['validasi_status' => $lama],
                ['validasi_status' => $statusBaru, 'validasi_catatan' => $catatanSimpan],
                'Validasi jurnal '.$labelKelasMapel.' ('.$tanggal.', jam ke-'.$jurnal->jam_ke.')'
            );
        } catch (\Throwable $e) {
            Log::error('[Piket::validasiJurnal] audit gagal: '.$e->getMessage());
        }

        // Beri tahu guru pemiliknya. Notifikasi tidak boleh membatalkan
        // keputusan yang sudah tersimpan, jadi kegagalan hanya dicatat.
        if ($aksi !== 'batalkan') {
            try {
                $idUserGuru = $this->idUserGuru($idGuruPemilik);
                if ($idUserGuru > 0) {
                    $pengesah = $this->pengesahValidasi();
                    $namaPenerima = trim(static::strVal($jurnal->nama_guru ?? ''));
                    $sapaan = $namaPenerima !== ''
                        ? 'Yth. Bapak/Ibu <b>'.htmlspecialchars($namaPenerima, ENT_QUOTES, 'UTF-8').'</b>,'
                        : 'Yth. Bapak/Ibu Guru,';
                    $pesan = "<b>VALIDASI JURNAL MENGAJAR</b>\n\n"
                        .$sapaan."\n\n"
                        .'Jurnal mengajar Bapak/Ibu pada tanggal <b>'.date('d/m/Y', (strtotime(static::strVal($tanggal)) ?: time())).'</b>, jam ke-<b>'.$jurnal->jam_ke.'</b> ('.$labelKelasMapel.') telah '
                        .($aksi === 'setujui' ? '<b>divalidasi dan dinyatakan valid</b>' : '<b>dikembalikan untuk diperbaiki</b>')
                        .' oleh '.$pengesah.'.';
                    if ($catatanSimpan !== null) {
                        $pesan .= "\n\nCatatan: ".$catatanSimpan;
                    }
                    $pesan .= "\n\n".($aksi === 'setujui' ? 'Terima kasih atas pelaksanaan pembelajaran yang telah tercatat dengan baik.' : 'Mohon Bapak/Ibu memeriksa kembali jurnal tersebut melalui aplikasi.')
                        ."\n\nDikirim pada ".date('d/m/Y H:i');
                    $pushTitle = 'Validasi Jurnal Mengajar';
                    $pushBody = 'Jurnal '.$labelKelasMapel.' tanggal '.date('d/m/Y', (strtotime(static::strVal($tanggal)) ?: time())).' telah '
                        .($aksi === 'setujui' ? 'divalidasi.' : 'dikembalikan untuk diperbaiki.');
                    (new NotificationService)->notifyUser($idUserGuru, $pesan, $pushTitle, $pushBody, '', false);
                }
            } catch (\Throwable $e) {
                Log::error('[Piket::validasiJurnal] notifikasi gagal: '.$e->getMessage());
            }
        }

        $this->catatAksiPiket($tanggal, 'Validasi jurnal');

        return $this->response->json([
            'status' => true,
            'message' => $this->labelValidasi($statusBaru)
                .($catatanSimpan !== null ? ' — '.$catatanSimpan : ''),
            'validasi_status' => $statusBaru,
            'validasi_catatan' => $catatanSimpan,
            'validasi_pada' => date('Y-m-d H:i:s'),
            'validasi_nama' => $this->namaAktor(),
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function gagalValidasi(string $pesan, array $extra = []): mixed
    {
        return $this->response->json(array_merge(['status' => false, 'message' => $pesan], $extra));
    }

    private function labelValidasi(string $status): string
    {
        return match ($status) {
            JurnalGuruModel::VALIDASI_APPROVED => 'Jurnal tervalidasi',
            JurnalGuruModel::VALIDASI_REJECTED => 'Jurnal perlu perbaikan',
            default => 'Validasi dibatalkan',
        };
    }

    /**
     * Nama orang yang mengesahkan validasi, untuk pesan notifikasi jurnal.
     * Urutan: nama guru dari data guru (`master_guru`) bila akun ini guru,
     * lalu nama akun (`namaAktor()`), lalu peran saja bila keduanya kosong
     * — supaya pesan tidak pernah berbunyi "oleh ." .
     */
    private function pengesahValidasi(): string
    {
        $namaGuru = trim(static::strVal($this->guru->nama_guru ?? ''));
        $nama = $namaGuru !== '' ? $namaGuru : $this->namaAktor();
        $peran = $this->isKepsek() ? 'Kepala Sekolah' : 'Guru Piket';

        return $nama !== '' ? $nama.' ('.$peran.')' : $peran;
    }

    /** Nama penanda tangan untuk balasan AJAX (users tidak punya kolom `name`). */
    private function namaAktor(): string
    {
        $namaRaw = $this->authUserModel()?->nama;
        $nama = trim(static::strVal($namaRaw));
        if ($nama !== '') {
            return $nama;
        }

        return trim(static::strVal($this->user->first_name ?? '').' '.static::strVal($this->user->last_name ?? ''));
    }

    /** users.id milik seorang guru (0 bila tidak bertaut akun). */
    private function idUserGuru(int $idGuru): int
    {
        if ($idGuru <= 0) {
            return 0;
        }
        try {
            $row = DB::connection()->table('master_guru')
                ->select('id_user')->where('id_guru', $idGuru)->first();

            return static::intVal($row->id_user ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function autofillPresensiGuru(): mixed
    {
        if (! $this->initUser()) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
            }

            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
            }

            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $tanggal = $this->tanggalLaporanAktif(
            static::strVal($this->request->input('tanggal') ?? $this->request->query('tanggal'))
        );
        if (! $this->bolehEditTanggal($tanggal)) {
            $msg = 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.';
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => $msg]);
            }

            return redirect()->back()->with('error', $msg);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => $libur]);
            }

            return redirect()->back()->with('error', $libur);
        }
        $filterKelas = static::intVal($this->request->input('kelas') ?? $this->request->query('kelas') ?? 0);
        $filterMapel = static::intVal($this->request->input('mapel') ?? $this->request->query('mapel') ?? 0);

        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0), $idHari);

        [$teacherMapAuto] = $this->resolveTeacherMap();
        $pencatatAuto = static::intVal($this->user->id ?? 0);
        $scheduleSlotMap = [];
        foreach ($schedules as $idKls => $slots) {
            foreach ($slots as $s) {
                // Kunci per (jam, mapel) agar jadwal paralel tak saling menimpa
                $scheduleSlotMap[static::intVal($idKls)][static::intVal($s->jam_ke)][static::intVal($s->id_mapel)] = $s;
                $scheduleSlotMap[static::intVal($idKls)][static::intVal($s->jam_ke)]['*'] ??= $s;
            }
        }

        $journals = $this->piketModel->getJurnalHarian($tanggal, [
            'id_tp' => static::intVal($this->tp->id_tp ?? 0),
            'id_smt' => static::intVal($this->smt->id_smt ?? 0),
            'id_kelas' => $filterKelas,
            'id_mapel' => $filterMapel,
        ]);

        $absensiRows = $this->piketModel->getAbsensiGuruHarian($tanggal);
        $absensiMap = [];
        foreach ($absensiRows as $a) {
            if (! empty($a->jam_masuk)) {
                $absensiMap[static::intVal($a->id_guru)] = $a;
            }
        }

        $existingMap = $this->piketModel->getPresensiGuruMap($tanggal);

        $result = [
            'inserted' => 0,
            'updated' => 0,
            'skipped_manual' => 0,
            'skipped_no_checkin' => 0,
            'skipped_no_schedule' => 0,
            'skipped_mismatch_schedule' => 0,
        ];

        foreach ($journals as $j) {
            $idKelas = static::intVal($j->id_kelas ?? 0);
            $jamKe = static::intVal($j->jam_ke ?? 0);
            $idMapel = static::intVal($j->id_mapel ?? 0);
            $idGuru = static::intVal($j->id_guru ?? 0);
            if ($idKelas <= 0 || $jamKe <= 0 || $idMapel <= 0 || $idGuru <= 0) {
                continue;
            }
            if ($filterKelas > 0 && $idKelas !== $filterKelas) {
                continue;
            }
            if ($filterMapel > 0 && $idMapel !== $filterMapel) {
                continue;
            }

            if (! isset($absensiMap[$idGuru])) {
                $result['skipped_no_checkin']++;

                continue;
            }

            $slot = $scheduleSlotMap[$idKelas][$jamKe][$idMapel]
                ?? $scheduleSlotMap[$idKelas][$jamKe]['*']
                ?? null;
            if (! $slot) {
                $result['skipped_no_schedule']++;

                continue;
            }
            if (static::intVal($slot->id_mapel) !== $idMapel) {
                $result['skipped_mismatch_schedule']++;

                continue;
            }

            $existing = $existingMap[$idKelas][$jamKe][$idMapel]
                ?? $existingMap[$idKelas][$jamKe]['*']
                ?? null;
            if ($existing && static::intVal($existing->is_auto ?? 0) === 0) {
                $result['skipped_manual']++;

                continue;
            }

            // Atribusi: bila penulis jurnal ≠ pengampu jadwal, catat sebagai
            // pengganti agar tak dikira pengampu yang hadir.
            $pengampu = static::intVal($teacherMapAuto[$idKelas][$idMapel] ?? 0);
            $ket = 'Auto: jurnal + absensi masuk';
            if ($pengampu > 0 && $pengampu !== $idGuru) {
                $ket = 'Auto: jurnal pengganti + absensi masuk';
            }

            $payload = [
                'tanggal' => $tanggal,
                'id_kelas' => $idKelas,
                'jam_ke' => $jamKe,
                'id_mapel' => $idMapel,
                'id_guru' => $idGuru,
                'status' => 'H',
                'keterangan' => $ket,
                'is_auto' => 1,
                'updated_by' => $pencatatAuto > 0 ? $pencatatAuto : null,
            ];

            $ok = $this->piketModel->savePresensiGuru($payload);
            if ($ok) {
                if ($existing) {
                    $result['updated']++;
                } else {
                    $result['inserted']++;
                }
                $existingMap[$idKelas][$jamKe][$idMapel] = (object) array_merge((array) ($existing ?? []), $payload);
                $existingMap[$idKelas][$jamKe]['*'] ??= $existingMap[$idKelas][$jamKe][$idMapel];
            }
        }

        $message = "Auto-fill selesai. Insert: {$result['inserted']}, Update: {$result['updated']}, Skip manual: {$result['skipped_manual']}.";
        if ($this->request->ajax()) {
            return $this->response->json(['status' => true, 'message' => $message, 'result' => $result]);
        }

        return redirect()->to(url('guru/piket/laporan').'?tanggal='.urlencode($tanggal).'&kelas='.$filterKelas.'&mapel='.$filterMapel)
            ->with('success', $message);
    }

    // --- IZIN PULANG AWAL GURU (PETUGAS PIKET) ---

    public function izinPulang(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $izinData = (new IzinPulangService)->listData();
        $data = $this->getCommonData('Izin Pulang Awal');
        $data['pending'] = $izinData['pending'];
        $data['history'] = $izinData['history'];
        $data['current_user_id'] = static::intVal($this->user->id ?? 0);
        $data['is_admin_piket'] = $this->inGroup('admin');

        return view('members.guru.piket_izin_pulang_mobile', $data);
    }

    public function approveIzinPulang(int $id): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login ulang.']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $result = (new IzinPulangService)->approve(
            static::intVal($id),
            static::intVal($this->user->id ?? 0),
            $this->inGroup('admin')
        );
        if (! empty($result['status'])) {
            $this->catatAksiPiket(date('Y-m-d'), 'Setujui izin pulang guru');
        }

        return $this->response->statusCode($result['code'])->json([
            'status' => $result['status'],
            'message' => $result['message'],
        ]);
    }

    public function rejectIzinPulang(int $id): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login ulang.']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $alasan = static::strVal($this->request->input('alasan') ?? '');
        $result = (new IzinPulangService)->reject(
            static::intVal($id),
            static::intVal($this->user->id ?? 0),
            $alasan,
            $this->inGroup('admin')
        );
        if (! empty($result['status'])) {
            $this->catatAksiPiket(date('Y-m-d'), 'Tolak izin pulang guru');
        }

        return $this->response->statusCode($result['code'])->json([
            'status' => $result['status'],
            'message' => $result['message'],
        ]);
    }

    // --- IZIN/SAKIT SISWA DARI PORTAL ORANG TUA (PETUGAS PIKET) ---

    public function izinSiswa(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $pengajuan = [];
        try {
            if (Schema::hasTable('izin_siswa_pengajuan')) {
                $pengajuan = DB::table('izin_siswa_pengajuan as p')
                    ->join('master_siswa as s', 's.id_siswa', '=', 'p.id_siswa')
                    ->leftJoin('users as u', 'u.id', '=', 'p.user_ortu_id')
                    ->select('p.*', 's.nama as nama_siswa', 's.nis', 'u.username as username_ortu')
                    ->orderByDesc('p.created_at')
                    ->limit(50)
                    ->get()
                    ->all();
            }
        } catch (\Throwable $e) {
            Log::error('[Piket] muat pengajuan izin siswa gagal: '.$e->getMessage());
        }

        $data = $this->getCommonData('Izin Siswa Orang Tua');
        $data['pengajuan'] = $pengajuan;
        $data['current_user_id'] = static::intVal($this->user->id ?? 0);

        return view('members.guru.piket_izin_siswa_mobile', $data);
    }

    public function approveIzinSiswa(int $id): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        try {
            $hasil = (new IzinSiswaService)->approve(static::intVal($id), static::intVal($this->user->id ?? 0));
        } catch (\Throwable $e) {
            return redirect()->to('guru/piket/izin-siswa')->with('error', $e->getMessage());
        }
        $this->catatAksiPiket(date('Y-m-d'), 'Setujui izin siswa');

        $pesan = 'Pengajuan disetujui. Presensi diperbarui untuk '.$hasil['ditulis'].' hari';
        if ($hasil['dilewati'] > 0) {
            $pesan .= ' ('.$hasil['dilewati'].' hari dilewati karena sudah tercatat hadir / kelas aktif tidak ditemukan)';
        }

        return redirect()->to('guru/piket/izin-siswa')->with('success', $pesan.'.');
    }

    public function rejectIzinSiswa(int $id): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        try {
            (new IzinSiswaService)->reject(
                static::intVal($id),
                static::intVal($this->user->id ?? 0),
                static::strVal($this->request->input('admin_note') ?? $this->request->input('alasan'))
            );
        } catch (\Throwable $e) {
            return redirect()->to('guru/piket/izin-siswa')->with('error', $e->getMessage());
        }
        $this->catatAksiPiket(date('Y-m-d'), 'Tolak izin siswa');

        return redirect()->to('guru/piket/izin-siswa')->with('success', 'Pengajuan ditolak.');
    }

    /**
     * Catat satu aksi operasional piket manual untuk guru yang sedang login.
     */
    private function catatAksiPiket(string $tanggal, ?string $catatan = null): void
    {
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return;
        }
        PiketPelaksanaanModel::catatAksi(
            $tanggal,
            static::intVal($this->guru->id_guru),
            static::intVal($this->tp->id_tp ?? 0),
            static::intVal($this->smt->id_smt ?? 0),
            static::intVal($this->user->id ?? 0) ?: null,
            $catatan
        );
    }

    /**
     * Mulai sesi tugas piket hari ini (check-in tugas piket).
     * POST /guru/piket/mulai
     */
    public function mulaiPiket(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Data guru tidak ditemukan']);
        }

        $tanggal = date('Y-m-d');
        $pelModel = new PiketPelaksanaanModel;
        $pelModel->initialize();
        $row = $pelModel->mulai(
            $tanggal,
            static::intVal($this->guru->id_guru),
            static::intVal($this->tp->id_tp ?? 0),
            static::intVal($this->smt->id_smt ?? 0),
            static::intVal($this->user->id ?? 0) ?: null
        );

        return $this->response->json([
            'status' => true,
            'message' => 'Tugas piket dimulai',
            'data' => $row,
        ]);
    }

    /**
     * Tutup sesi tugas piket hari ini (termasuk opsi konfirmasi nihil).
     * POST /guru/piket/selesai
     */
    public function selesaiPiket(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Data guru tidak ditemukan']);
        }

        $tanggal = date('Y-m-d');
        $konfirmasiNihil = (int) ($this->request->input('konfirmasi_nihil') ?? 0) === 1;
        $catatan = mb_substr(trim(static::strVal($this->request->input('catatan'))), 0, 1000);
        $userId = static::intVal($this->user->id ?? 0);

        $aktivitas = PiketPelaksanaanModel::hitungAktivitasManual($tanggal, $userId);
        if ($aktivitas['total'] <= 0 && ! $konfirmasiNihil) {
            return $this->response->statusCode(422)->json([
                'status' => false,
                'message' => 'Belum ada aktivitas piket tercatat hari ini. Centang "Konfirmasi Nihil" jika tidak ada tamu/kejadian yang perlu dicatat.',
                'need_nihil_confirmation' => true,
            ]);
        }

        // Cegah konfirmasi nihil terlalu pagi agar tugas piket tidak ditutup sebelum jam kerja berjalan.
        if ($konfirmasiNihil && $aktivitas['total'] <= 0) {
            try {
                $jamPulang = substr(AttendancePolicy::jadwalGuru($tanggal)['jam_pulang'] ?? '15:00:00', 0, 8);
                $batasNihilTs = strtotime($tanggal.' '.$jamPulang) - (60 * 60);
                if ($batasNihilTs > 0 && time() < $batasNihilTs) {
                    $jamBatas = date('H:i', $batasNihilTs);

                    return $this->response->statusCode(422)->json([
                        'status' => false,
                        'message' => 'Konfirmasi nihil baru dapat dilakukan mulai pukul '.$jamBatas.' (60 menit sebelum jam pulang).',
                    ]);
                }
            } catch (\Throwable $e) {
            }
        }

        $terlambat = false;
        try {
            $terlambat = $this->piketModel->sudahLewatJamPulang($tanggal);
        } catch (\Throwable $e) {
            $terlambat = false;
        }

        $pelModel = new PiketPelaksanaanModel;
        $pelModel->initialize();
        $row = $pelModel->selesai(
            $tanggal,
            static::intVal($this->guru->id_guru),
            static::intVal($this->tp->id_tp ?? 0),
            static::intVal($this->smt->id_smt ?? 0),
            $userId ?: null,
            $konfirmasiNihil,
            $catatan !== '' ? $catatan : null,
            $terlambat
        );

        return $this->response->json([
            'status' => true,
            'message' => $terlambat
                ? 'Tugas piket berhasil ditutup (tercatat selesai terlambat).'
                : 'Terima kasih, tugas piket hari ini telah selesai dicatat.',
            'data' => $row,
        ]);
    }

    /**
     * Pengajuan pengganti / tukar piket oleh guru.
     * POST /guru/piket/ajukan-pengganti
     */
    public function ajukanPengganti(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Hanya guru yang dapat mengajukan pengganti piket']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $idPengganti = static::intVal($this->request->input('id_guru_pengganti'));
        $alasan = mb_substr(trim(static::strVal($this->request->input('alasan'))), 0, 500);
        $idGuruAsli = static::intVal($this->guru->id_guru);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || $tanggal < date('Y-m-d')) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tanggal pengganti harus hari ini atau yang akan datang']);
        }
        if ($idPengganti <= 0 || $idPengganti === $idGuruAsli) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Guru pengganti tidak valid']);
        }

        $model = new PiketPenggantiModel;
        $model->initialize();

        $adaGuru = DB::table('master_guru')->where('id_guru', $idPengganti)->exists();
        if (! $adaGuru) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Data guru pengganti tidak ditemukan']);
        }

        $terjadwal = \App\Services\WajibPiketPulangService::punyaKewajibanPiket(
            $idGuruAsli,
            $tanggal,
            static::intVal($this->tp->id_tp ?? 0) ?: null,
            static::intVal($this->smt->id_smt ?? 0) ?: null
        );
        if (! $terjadwal) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Anda tidak memiliki jadwal piket aktif pada tanggal tersebut']);
        }

        $duplikat = DB::table('piket_pengganti')
            ->where('tanggal', $tanggal)
            ->where('id_guru_asli', $idGuruAsli)
            ->whereIn('status', [PiketPenggantiModel::STATUS_PENDING, PiketPenggantiModel::STATUS_DISETUJUI])
            ->exists();
        if ($duplikat) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Sudah ada pengajuan atau penunjukan pengganti untuk tanggal tersebut']);
        }

        DB::table('piket_pengganti')->insert([
            'tanggal' => $tanggal,
            'id_guru_asli' => $idGuruAsli,
            'id_guru_pengganti' => $idPengganti,
            'alasan' => $alasan !== '' ? $alasan : null,
            'status' => PiketPenggantiModel::STATUS_PENDING,
            'diminta_oleh' => static::intVal($this->user->id ?? 0) ?: null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->response->json([
            'status' => true,
            'message' => 'Pengajuan pengganti piket terkirim dan menunggu persetujuan admin.',
        ]);
    }

    protected function getTpSmt(): \stdClass
    {
        return (object) [
            'tp' => DB::table('master_tp')->where('active', 1)->first(),
            'smt' => DB::table('master_smt')->where('active', 1)->first(),
        ];
    }

    private function getHariIndo(string $day): string
    {
        $days = [
            'Sunday' => 'Minggu',
            'Monday' => 'Senin',
            'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu',
            'Thursday' => 'Kamis',
            'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
        ];

        return $days[$day] ?? $day;
    }
}

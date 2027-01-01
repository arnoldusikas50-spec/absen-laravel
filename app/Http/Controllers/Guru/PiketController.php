<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\PiketAbsensiHelpers;
use App\Http\Controllers\Guru\Concerns\PiketInputLaporanHelpers;
use App\Http\Controllers\Guru\Concerns\PiketIzinHelpers;
use App\Http\Controllers\Guru\Concerns\PiketJadwalHelpers;
use App\Http\Controllers\Guru\Concerns\PiketKejadianHelpers;
use App\Http\Controllers\Guru\Concerns\PiketLaporanHelpers;
use App\Http\Controllers\Guru\Concerns\PiketReportHelpers;
use App\Http\Controllers\Guru\Concerns\PiketTamuHelpers;
use App\Http\Controllers\Guru\Concerns\PiketTanggalHelpers;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\PiketJadwalModel;
use App\Models\PiketModel;
use App\Models\PiketPelaksanaanModel;
use App\Models\PiketPenggantiModel;
use App\Services\AttendancePolicy;
use App\Services\HariSekolahService;
use App\Services\IzinPulangService;
use Illuminate\Support\Facades\Log;

class PiketController extends BaseController
{
    use PiketAbsensiHelpers;
    use PiketInputLaporanHelpers;
    use PiketIzinHelpers;
    use PiketJadwalHelpers;
    use PiketKejadianHelpers;
    use PiketLaporanHelpers;
    use PiketReportHelpers;
    use PiketTamuHelpers;
    use PiketTanggalHelpers;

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
        $this->piketJadwalModel = new PiketJadwalModel;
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

    // --- ABSENSI HANDLERS ---

    /** Status absensi siswa yang sah untuk jalur piket (selaras opsi UI). */
    private const ABSENSI_STATUS_VALID = ['H', 'S', 'I', 'A', 'T', 'B'];

    // --- JURNAL DETAIL (dipakai modal di Laporan; halaman Monitoring sudah dilebur) ---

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
}

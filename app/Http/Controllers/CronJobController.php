<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CronAttendanceHelpers;
use App\Http\Controllers\Concerns\CronSupportHelpers;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\BelGantiJamPushService;
use App\Services\HariSekolahService;
use App\Services\NotificationService;
use App\Services\PiketKepatuhanService;
use App\Services\RekapPdfService;
use App\Services\SiswaPoinService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * CronController — Proses otomatis harian/periodik untuk sistem presensi.
 *
 * Endpoint dilindungi dengan secret key dari .env (CRON_SECRET_KEY).
 * Konfigurasi cron di server (contoh, jalankan jam 18:00 setiap hari):
 *   0 18 * * * curl --silent -H "Authorization: Bearer YOUR_SECRET" "https://yourdomain.com/cron/daily"
 */
class CronJobController extends BaseController
{
    use CronAttendanceHelpers;
    use CronSupportHelpers;

    protected AttendanceModel $attendanceModel;

    protected AttendanceSettingModel $settingModel;

    protected NotificationService $notification;

    protected AttendancePenaltyService $penaltyService;

    /** Dipakai `cron:run`: memanggil handler langsung tanpa HTTP/secret. */
    protected bool $internalRun = false;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->settingModel = new AttendanceSettingModel;
        $this->notification = new NotificationService;
        $this->penaltyService = new AttendancePenaltyService;
    }

    // ----------------------------------------------------------------
    // ENDPOINT PUBLIK (dilindungi key)
    // ----------------------------------------------------------------

    public function index(): mixed
    {
        return redirect()->to('dashboard');
    }

    /**
     * Jalankan handler cron di dalam proses tanpa HTTP.
     *
     * Dipakai Artisan `cron:run` (scheduler Laravel) supaya job yang dulu
     * hanya bisa dipicu curl kini tidak lagi bergantung pada web server,
     * DNS, dan CRON_SECRET_KEY. Hanya method yang memang endpoint cron
     * yang boleh dipanggil.
     *
     * @param  array<string, string>  $params  query string yang sama seperti endpoint HTTP
     */
    public function runInternal(string $method, array $params = []): mixed
    {
        $diizinkan = [
            'dailyProcess', 'rekapPiket', 'markAlpha', 'poinSiswa',
            'semesterRecap', 'weeklyDendaRecap', 'monthlyPdf',
            'ucapanPagi', 'ucapanSore', 'apelKesadaran',
            'piketReminder', 'piketFinalisasi', 'belGantiJam',
        ];
        if (! in_array($method, $diizinkan, true)) {
            throw new \InvalidArgumentException('Method cron tidak dikenal: '.$method);
        }

        $this->internalRun = true;
        $this->request = Request::create('/', 'GET', $params);

        return $this->{$method}();
    }

    /**
     * Proses harian lengkap — dijalankan lewat cron jam 18:00.
     * GET /cron/daily (Authorization: Bearer <key>)
     */
    public function dailyProcess(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        // Kunci yang sama dipakai /cron/mark-alpha: keduanya menulis alpha
        // harian, jadi tidak boleh berjalan berdampingan.
        if (! $this->cobaKunci('absen-cron-alpha-harian')) {
            return $this->response->statusCode(409)->body('SKIP: cron harian/alpha masih berjalan.');
        }

        $db = DB::connection();
        $setting = $this->settingModel->first();

        if (! $setting) {
            return $this->response->body('Setting not found');
        }

        $log = [];

        // Rapikan tautan jurnal lebih dulu: semua langkah di bawah (dan
        // monitoring admin) membaca status "sudah dijurnal" dari tautan itu.
        $log[] = $this->selarasJurnalJadwal($db);
        $log[] = $this->markAbsentTeachers($db, $setting);
        $log[] = $this->markAbsentStudents($db, $setting);
        $log[] = $this->markSiswaBelumPulang($db, $setting);
        // Konversi antrean verifikasi yang mangkrak HARUS sebelum surat
        // teguran dibuat, supaya level surat memakai jumlah alpha yang sama
        // dengan yang baru saja ditulis ke absensi_harian.
        $log[] = $this->finalisasiPendingVerifikasi($db, $setting);
        $log[] = $this->generateWarningLetters($db, $setting);
        $log[] = $this->generateSuratPanggilan($db, $setting);
        $log[] = $this->checkKehadiranThreshold($db, $setting);
        // Rekap presensi harian ke grup tidak lagi dikirim dari sini:
        // digantikan /cron/rekap-piket (18:30) yang menyusun payload sama
        // lengkap dengan konteks piket. Lihat sendPiketRecap().
        $log[] = $this->markForgotCheckout($db, $setting);
        // Penalti menyusul pengingat: guru masih punya seluruh jam kerja hari
        // itu untuk absen pulang, dan yang dipotong hanya hari-hari sebelum ini.
        $log[] = $this->penaltiGuruLupaPulang($db, $setting);

        // Catatan: setiap langkah mengembalikan string yang sudah jujur soal
        // sukses/gagalnya — isSendFailure() membaca kata 'GAGAL' di dalamnya.
        // Sebelumnya method ini selalu balas "OK: ..." walau rekap gagal,
        // tidak pernah masuk ke cabang kedua: pemantau mengira sehat.
        $adaGagal = false;
        foreach ($log as $baris) {
            if ($this->isSendFailure($baris)) {
                $adaGagal = true;
                break;
            }
        }

        $prefix = $adaGagal ? 'GAGAL: ' : 'OK: ';

        // 500 bukan 200 bila ada gagal: pemantau cron berbasis HTTP (curl --fail)
        // hinges-nya di sini.
        $response = $this->response->statusCode($adaGagal ? 500 : 200)->body($prefix.date('Y-m-d H:i:s')."\n".implode("\n", array_filter($log)));

        return $response;
    }

    /**
     * Kirim rekap laporan piket harian ke grup WA/Telegram.
     * GET /cron/rekap-piket (Authorization: Bearer <key>)
     * Opsional: &tanggal=YYYY-MM-DD (default hari ini), &force=1 kirim ulang.
     *
     * Menyusun payload yang sama dengan tombol manual "Kirim Rekap"
     * (Guru\Piket::kirimRekap) tapi tanpa sesi petugas piket: pengirim
     * dicatat "Cron otomatis". Idempotensi memakai cron_notifikasi_log,
     * jadi kirim manual petugas hari ini membuat cron sore selewati hari itu.
     */
    public function rekapPiket(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = trim((string) $this->request->query('tanggal'));
        if ($tanggal !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return $this->response->statusCode(400)
                ->body('Format tanggal harus YYYY-MM-DD');
        }

        $force = $this->dimintaForce();
        $result = $this->sendPiketRecap($tanggal !== '' ? $tanggal : null, $force);
        $failed = $this->isSendFailure($result);

        // Kegagalan kirim harus terlihat oleh pemantau cron — HTTP 200 yang
        // merem semua akan menyembunyikan gateway yang down berhari-hari.
        return $this->response
            ->statusCode($failed ? 500 : 200)
            ->body($result.' — '.date('Y-m-d H:i:s'));
    }

    /**
     * Kirim pengingat personal ke guru piket yang belum mulai / menutup tugas.
     * GET /cron/piket-reminder?tahap=pagi|siang|sore&tanggal=YYYY-MM-DD&force=1 (Authorization: Bearer <key>)
     */
    public function piketReminder(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = trim((string) $this->request->query('tanggal')) ?: date('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return $this->response->statusCode(400)->body('Format tanggal harus YYYY-MM-DD');
        }

        $tahap = strtolower(trim((string) $this->request->query('tahap') ?: 'siang'));
        if (! in_array($tahap, ['pagi', 'siang', 'sore'], true)) {
            $tahap = 'siang';
        }

        if (AttendancePolicy::isLibur($tanggal)) {
            return $this->response->statusCode(200)->body('Hari libur — pengingat piket dilewati');
        }

        $force = $this->dimintaForce();
        $jenisLog = 'piket_reminder_'.$tahap;
        if (! $force && $this->notifikasiCronTerkirim($jenisLog, $tanggal)) {
            return $this->response->statusCode(200)->body("Pengingat piket ({$tahap}) {$tanggal} sudah terkirim sebelumnya, dilewati.");
        }

        $belum = (new PiketKepatuhanService)->getPetugasBelumTuntas($tanggal);
        if (empty($belum)) {
            $this->catatNotifikasiCron($jenisLog, $tanggal, true, 'Semua petugas sudah tuntas / tidak ada jadwal');

            return $this->response->statusCode(200)->body('Semua petugas piket sudah tuntas — tidak ada pengingat dikirim.');
        }

        $terkirim = 0;
        $gagal = 0;
        foreach ($belum as $p) {
            $idUser = (int) ($p->id_user ?? 0);
            if ($idUser <= 0) {
                continue;
            }
            $nama = trim((string) ($p->nama_guru ?? ''));
            $status = (string) ($p->status_label ?? 'Belum Mulai');
            [$pesan, $pushTitle, $pushBody] = match ($tahap) {
                'pagi' => [
                    "<b>PENGINGAT TUGAS PIKET HARI INI</b>\n\nYth. Bapak/Ibu <b>{$nama}</b>,\nAnda dijadwalkan bertugas piket hari ini ({$tanggal}). Mohon membuka menu Piket untuk klik <b>Mulai Piket</b> dan menjalankan tugas seperti biasa.",
                    'Pengingat Tugas Piket Hari Ini',
                    "Anda dijadwalkan bertugas piket hari ini ({$tanggal}).",
                ],
                'sore' => [
                    "<b>PERINGATAN AKHIR TUGAS PIKET</b>\n\nYth. Bapak/Ibu <b>{$nama}</b>,\nTugas piket Anda hari ini ({$tanggal}) masih berstatus <b>{$status}</b>. Mohon segera lengkapi atau tutup tugas piket di aplikasi sebelum pulang.",
                    'Peringatan Akhir Tugas Piket',
                    "Tugas piket hari ini ({$tanggal}) masih berstatus {$status}.",
                ],
                default => [
                    "<b>PENGINGAT PELAKSANAAN PIKET</b>\n\nYth. Bapak/Ibu <b>{$nama}</b>,\nTugas piket Anda hari ini ({$tanggal}) masih berstatus <b>{$status}</b>. Mohon mencatat aktivitas piket melalui menu Piket.",
                    'Pengingat Pelaksanaan Piket',
                    "Tugas piket hari ini ({$tanggal}) masih berstatus {$status}.",
                ],
            };

            try {
                if ($this->notification->notifyUser($idUser, $pesan, $pushTitle, $pushBody, '', false)) {
                    $terkirim++;
                } else {
                    $gagal++;
                }
            } catch (\Throwable $e) {
                $gagal++;
                Log::error('[Cron] piketReminder gagal user='.$idUser.': '.$e->getMessage());
            }
        }

        $ok = $terkirim > 0 || $gagal === 0;
        $this->catatNotifikasiCron($jenisLog, $tanggal, $ok, "terkirim={$terkirim}, gagal={$gagal}");

        return $this->response
            ->statusCode($ok ? 200 : 500)
            ->body("Pengingat piket ({$tahap}) {$tanggal}: {$terkirim} terkirim, {$gagal} gagal.");
    }

    /**
     * Push web saat bel sekolah jenis ganti_jam berbunyi: jadwal mengajar
     * guru, guru piket hari itu, dan pengumuman bel ke guru berlangganan.
     * GET /cron/bel-ganti-jam?tanggal=YYYY-MM-DD&jam=HH:MM&force=1 (Authorization: Bearer <key>)
     */
    public function belGantiJam(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = trim((string) $this->request->query('tanggal')) ?: date('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return $this->response->statusCode(400)->body('Format tanggal harus YYYY-MM-DD');
        }

        $jam = trim((string) $this->request->query('jam')) ?: date('H:i');
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jam)) {
            return $this->response->statusCode(400)->body('Format jam harus HH:MM');
        }

        $hasil = (new BelGantiJamPushService)->proses($tanggal, $jam, $this->dimintaForce());

        return $this->response->statusCode(200)->body(
            "Bel ganti jam {$tanggal} {$jam}: {$hasil['bells']} bel, jadwal={$hasil['jadwal']}, piket={$hasil['piket']}, pengumuman={$hasil['pengumuman']}, push terkirim={$hasil['terkirim']}"
        );
    }

    /**
     * Finalisasi status harian pelaksanaan piket (SELESAI / MANGKIR / DIGANTIKAN / DIKECUALIKAN).
     * GET /cron/piket-finalisasi?tanggal=YYYY-MM-DD (Authorization: Bearer <key>)
     */
    public function piketFinalisasi(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = trim((string) $this->request->query('tanggal')) ?: date('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return $this->response->statusCode(400)->body('Format tanggal harus YYYY-MM-DD');
        }

        $hasil = (new PiketKepatuhanService)->finalisasiHarian($tanggal);

        return $this->response->statusCode(200)->body(
            "Finalisasi piket {$tanggal}: total={$hasil['total']}, selesai={$hasil['selesai']}, mangkir={$hasil['mangkir']}, digantikan={$hasil['digantikan']}, dikecualikan={$hasil['dikecualikan']}"
        );
    }

    /**
     * Tandai guru yang tidak hadir sebagai ALPHA.
     * GET /cron/mark-alpha (Authorization: Bearer <key>)
     */
    public function markAlpha(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        if (! $this->cobaKunci('absen-cron-alpha-harian')) {
            return $this->response->statusCode(409)->body('SKIP: cron harian/alpha masih berjalan.');
        }

        $db = DB::connection();
        $setting = $this->settingModel->first();

        if (! $setting) {
            return $this->response->body('Setting not found');
        }

        $result = $this->markAbsentTeachers($db, $setting);

        return $this->response->body('Alpha marked: '.date('Y-m-d H:i:s').' | '.$result);
    }

    /**
     * Hitung ulang poin disiplin siswa untuk satu bulan.
     * Catch-up kalau ada presensi yang terlewat atau admin menandai alpha
     * setelah jam kerjanya selesai.
     * GET /cron/poin-siswa?bulan=9&tahun=2026 (Authorization: Bearer <key>)
     */
    public function poinSiswa(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $bulan = (int) ($this->request->query('bulan') ?? date('n'));
        $tahun = (int) ($this->request->query('tahun') ?? date('Y'));
        if ($bulan < 1 || $bulan > 12 || $tahun < 2020 || $tahun > (int) date('Y') + 1) {
            return $this->response->statusCode(400)->body(
                'PARAM: bulan harus 1-12 dan tahun antara 2020 dan '.((int) date('Y') + 1).'.'
            );
        }

        if (! $this->cobaKunci('absen-cron-poin-siswa')) {
            return $this->response->statusCode(409)->body('SKIP: recalc poin siswa masih berjalan.');
        }

        $res = (new SiswaPoinService)->recalcBulan($bulan, $tahun);

        return $this->response->body(
            'Poin siswa '.date('Y-m-d H:i:s').' | '.$res['message']
        );
    }

    /**
     * Generate rekap kehadiran per semester (simpan ke absensi_rekap_semester).
     * GET /cron/semester-recap (Authorization: Bearer <key>)
     */
    public function semesterRecap(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        if (! $this->cobaKunci('absen-cron-semester-recap')) {
            return $this->response->statusCode(409)->body('SKIP: rekap semester masih berjalan.');
        }

        $tahun = (int) ($this->request->query('tahun') ?? date('Y'));
        $semester = (int) ($this->request->query('semester') ?? ((date('m') >= 7) ? 1 : 2));

        $result = $this->runSemesterRecap($tahun, $semester);

        // Tiga kondisi yang mungkin: parameter salah (400), kegagalan
        // sistem (500), atau sukses (200). Semula semuanya balas 200,
        // sehingga `?tahun=abc` terlihat sama sehatnya dengan rekap yang
        // benar-benar berhasil.
        if (str_starts_with($result, 'PARAM:')) {
            return $this->response->statusCode(400)->body('Semester rekap: '.$result);
        }
        if ($this->isSendFailure($result)) {
            return $this->response->statusCode(500)->body(
                'Semester rekap: '.date('Y-m-d H:i:s').' | '.$result
            );
        }

        return $this->response->body('Semester rekap: '.date('Y-m-d H:i:s').' | '.$result);
    }

    /**
     * Jalankan generate rekap untuk tahun/semester tertentu (tanpa validasi key).
     * Dipakai oleh cron (semesterRecap) dan fallback langsung dari admin.
     */
    public function runSemesterRecap(int $tahun, int $semester): string
    {
        if ($tahun < 2000 || $tahun > 2100) {
            // Prefix "PARAM:" membedakannya dari kegagalan sistem: ini
            // kesalahan pemanggil, bukan kegagalan internal.
            // Endpoint-nya membalas 400, bukan 200.
            return 'PARAM: tahun harus antara 2000 dan 2100.';
        }
        if (! in_array($semester, [1, 2], true)) {
            return 'PARAM: semester harus 1 atau 2.';
        }

        $db = DB::connection();
        $setting = $this->settingModel->first();

        if (! $setting) {
            return 'GAGAL: tabel absensi_setting kosong — konfigurasi presensi belum dibuat, jalankan php artisan migrate dan isi lewat Pengaturan.';
        }

        return $this->generateSemesterRekap($db, $setting, $tahun, $semester);
    }

    // ----------------------------------------------------------------
    // PRIVATE METHODS
    // ----------------------------------------------------------------

    // ── idempotensi notifikasi cron ───────────────────────────────────

    // ----------------------------------------------------------------
    // REKAP DENDA (MINGGUAN & BULANAN)
    // ----------------------------------------------------------------

    /**
     * Kirim rekap denda mingguan — dijalankan setiap Sabtu.
     * GET /cron/weekly-denda (Authorization: Bearer <key>)
     */
    public function weeklyDendaRecap(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        // Pastikan hari Sabtu (opsional: tetap bisa dipanggil manual)
        $today = date('Y-m-d');
        $dayName = date('D');

        // Periode: Senin – Sabtu minggu ini
        $saturday = ($dayName === 'Sat') ? $today : date('Y-m-d', strtotime('last Saturday'));
        $monday = date('Y-m-d', strtotime('-5 days', (strtotime(static::strVal($saturday)) ?: time())));
        $periode = date('d/m/Y', (strtotime(static::strVal($monday)) ?: time())).' — '.date('d/m/Y', ((strtotime(static::strVal($saturday)) ?: time()) ?: time()));

        // Pengamanan: periode tidak boleh kosong / tidak ter-parse agar
        // kunci idempotensi (`denda_mingguan_<tgl>`) selalu valid dan unik.
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $monday)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $saturday)
            || strtotime(static::strVal($monday)) === false
            || strtotime(static::strVal($saturday)) === false) {
            Log::error('[Cron] weeklyDendaRecap periode tidak valid: monday='.$monday.', saturday='.$saturday);

            return $this->response
                ->statusCode(500)
                ->body('Weekly denda recap: GAGAL menentukan periode Sabtu (tanggal tidak valid).');
        }

        $result = $this->sendDendaRecap($monday, $saturday, $periode, $this->dimintaForce());
        $failed = $this->isSendFailure($result);

        return $this->response
            ->statusCode($failed ? 500 : 200)
            ->body('Weekly denda recap: '.date('Y-m-d H:i:s').' | '.$result);
    }

    /**
     * Kirim PDF rekap bulanan (presensi + denda) untuk bulan lalu.
     * Dijadwalkan tiap tanggal 1 lewat `cron:run monthly-pdf`.
     * GET /cron/monthly-pdf?bulan=9&tahun=2026&force=1 (Authorization: Bearer <key>)
     *
     * Tanpa ?bulan=&tahun=, periode = bulan kalender sebelumnya (dipanggil
     * tgl 1 Oktober → PDF September). Parameter eksplisit untuk backfill
     * manual (mis. bulan yang terlewat karena gateway down).
     *
     * PDF yang dikirim adalah render yang SAMA dengan tombol manual
     * "Kirim ke WA & TG" (RekapPdfService) — bukan dokumen terpisah.
     * Masing-masing PDF menghormati switch channel-nya sendiri di
     * notif-config ('rekap_bulanan' vs 'rekap_denda_bulanan').
     */
    public function monthlyPdf(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        [$bulan, $tahun, $paramError] = $this->targetPeriodePdf();
        if ($paramError !== null) {
            return $this->response->statusCode(400)->body('PARAM: '.$paramError);
        }

        $force = $this->dimintaForce();
        $periode = sprintf('%04d-%02d', $tahun, $bulan);
        $label = $this->namaBulanIndonesia(static::intVal($bulan)).' '.$tahun;

        $pdfService = new RekapPdfService;
        $baris = [];

        // Presensi — PDF landscape per guru
        $baris[] = $this->kirimSatuPdfBulanan(
            $pdfService,
            'pdf_rekap_bulanan',   // kunci idempotensi di cron_notifikasi_log
            'rekap_bulanan',       // switch channel di notif-config
            $periode,
            $label,
            'presensi',
            static fn () => $pdfService->buildRekapBulananPdf($bulan, $tahun),
            "<b>📋 REKAP PRESENSI GURU</b>\nPeriode: {$label}",
            'rekap_presensi_',
            $force
        );

        // Denda — PDF portrait per guru
        $baris[] = $this->kirimSatuPdfBulanan(
            $pdfService,
            'pdf_denda_bulanan',
            'rekap_denda_bulanan',
            $periode,
            $label,
            'denda',
            static fn () => $pdfService->buildDendaPdf($bulan, $tahun),
            "<b>📄 REKAP DENDA PRESENSI</b>\nPeriode: {$label}",
            'rekap_denda_',
            $force
        );

        $gabungan = implode("\n", $baris);
        $gagal = $this->isSendFailure($gabungan);

        return $this->response
            ->statusCode($gagal ? 500 : 200)
            ->body('Monthly PDF '.$label.': '.date('Y-m-d H:i:s')."\n".$gabungan);
    }

    /**
     * Tentukan periode PDF: eksplisit (?bulan=&tahun=) atau bulan lalu.
     *
     * @return array{string,string,string|null} [bulan 'm', tahun 'Y', error]
     */
    private function targetPeriodePdf(): array
    {
        $b = $this->request->query('bulan');
        $t = $this->request->query('tahun');

        if ($b === null && $t === null) {
            return [...self::bulanLaluDari(date('Y-m-d')), null];
        }

        if ($b === null || $t === null) {
            return ['', '', 'isi ?bulan= dan ?tahun= sekaligus, atau kosongkan keduanya untuk bulan lalu.'];
        }

        $bulan = static::intVal($b);
        $tahun = static::intVal($t);
        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > 2100) {
            return ['', '', 'bulan harus 1-12 dan tahun antara 2000 dan 2100.'];
        }

        return [sprintf('%02d', $bulan), static::strVal($tahun), null];
    }

    /**
     * Bulan kalender sebelum tanggal acuan. Murni (tanpa I/O) supaya bisa
     * diuji unit: '2026-01-15' → ['12', '2025'], '2026-03-31' → ['02', '2026'].
     *
     * Jangkar ke tgl 1 dulu: strtotime('-1 month') pada tgl 31 melompat
     * (31 Mar − 1 bulan = 3 Mar, bukan Februari).
     *
     * @return array{string,string} [bulan 'm', tahun 'Y']
     */
    public static function bulanLaluDari(string $ymd): array
    {
        $jangkar = date('Y-m-01', (strtotime(static::strVal($ymd)) ?: time()));
        $prev = (strtotime($jangkar.' -1 month') ?: time());

        return [date('m', $prev), date('Y', $prev)];
    }

    /**
     * Bangun + kirim SATU pdf bulanan, dengan idempotensi + channel guard.
     *
     * @param  callable  $bangun  Tanpa argumen, mengembalikan array hasil builder
     *                            ['pdf'=>string,'filename'=>string,'jumlah_guru'=>int]
     * @return string Satu baris log (jujur: GAGAL hanya bila benar-benar gagal)
     */
    private function kirimSatuPdfBulanan(
        RekapPdfService $pdfService,
        string $jenisLog,
        string $jenisChannel,
        string $periode,
        string $label,
        string $namaJenis,
        callable $bangun,
        string $caption,
        string $prefixFile,
        bool $force
    ): string {
        if ($skip = $this->grupDinonaktifkan($jenisChannel, 'PDF '.$namaJenis.' '.$label)) {
            return $skip;
        }

        if (! $force && $this->notifikasiCronTerkirim($jenisLog, $periode)) {
            return "PDF {$namaJenis} {$label} sudah terkirim sebelumnya, dilewati. "
                .'Gunakan /cron/monthly-pdf?force=1 untuk mengirim ulang.';
        }

        try {
            $hasil = $bangun();
        } catch (\Throwable $e) {
            $this->logCronFailure('PDF '.$namaJenis.' '.$label, $e->getMessage());
            $this->catatNotifikasiCron($jenisLog, $periode, false, $e->getMessage());

            return "PDF {$namaJenis} {$label} GAGAL disusun: ".$e->getMessage();
        }

        if (($hasil['jumlah_guru'] ?? 0) === 0) {
            $alasan = 'tidak ada guru aktif — PDF kosong, tidak dikirim';
            $this->logCronFailure('PDF '.$namaJenis.' '.$label, $alasan);
            $this->catatNotifikasiCron($jenisLog, $periode, false, $alasan);

            return "PDF {$namaJenis} {$label} GAGAL: ".$alasan.'.';
        }

        // PDF perlu file di disk: Telegram multipart dan OpenWA membaca
        // dari path, bukan dari string. Nama acak supaya tidak bisa ditebak
        // dari luar dan tidak bentrok antar request.
        $dir = storage_path('app').'/'.'uploads';
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $path = $dir.'/'.$prefixFile.bin2hex(random_bytes(8)).'.pdf';

        try {
            if (@file_put_contents($path, $hasil['pdf']) === false) {
                throw new \RuntimeException('tidak bisa menulis PDF sementara ke disk.');
            }

            $kirim = $this->notification->sendDokumenToGrup(
                $jenisChannel,
                $path,
                $hasil['filename'],
                $caption."\n".'Total guru: '.$hasil['jumlah_guru'].' orang'
            );
        } catch (\Throwable $e) {
            $this->logCronFailure('PDF '.$namaJenis.' '.$label, $e->getMessage());
            $this->catatNotifikasiCron($jenisLog, $periode, false, $e->getMessage());

            return "PDF {$namaJenis} {$label} GAGAL: ".$e->getMessage();
        } finally {
            // PDF memuat data tiap guru — hapus segera, di semua jalur.
            if (is_file($path)) {
                @unlink($path);
            }
        }

        if (! ($kirim['telegram'] || $kirim['whatsapp'])) {
            $alasan = 'Telegram: '.$kirim['telegram_error']
                .' | WhatsApp: '.$kirim['whatsapp_error'];
            $this->logCronFailure('PDF '.$namaJenis.' '.$label, $alasan);
            $this->catatNotifikasiCron($jenisLog, $periode, false, $alasan);

            return "PDF {$namaJenis} {$label} GAGAL: ".$alasan;
        }

        $this->catatNotifikasiCron($jenisLog, $periode, true);

        $lewat = [];
        if ($kirim['telegram']) {
            $lewat[] = 'Telegram';
        }
        if ($kirim['whatsapp']) {
            $lewat[] = 'WhatsApp';
        }

        return "PDF {$namaJenis} {$label} terkirim via ".implode(' + ', $lewat)
            ." ({$hasil['jumlah_guru']} guru).";
    }

    /**
     * Ucapan pagi pukul 06:00 — SELALU kirim, kalimat menyesuaikan hari.
     * GET /cron/ucapan-pagi (Authorization: Bearer <key>)
     *
     * Status hari dari HariSekolahService (sumber yang SAMA dengan ucapan
     * sore dan markAbsentTeachers): hari kerja / Minggu / libur.
     * Bedanya dengan sore: pagi tetap dikirim di hari libur (dengan
     * kalimat libur), sore dilewati total.
     * Param `?tanggal=YYYY-MM-DD` dipakai untuk menguji varian lain tanpa
     * harus menunggu hari tersebut — tetap mengirim pesan sungguhan.
     */
    public function ucapanPagi(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = $this->request->query('tanggal');
        $tanggal = is_string($tanggal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1
            ? $tanggal
            : date('Y-m-d');

        if ($skip = $this->grupDinonaktifkan('ucapan_pagi', 'Ucapan pagi')) {
            return $this->response->body($skip);
        }

        // `?tanggal=` membuat endpoint ini bisa diputar ulang untuk tanggal
        // mana pun, dan setiap pemanggilan tetap mengirim pesan sungguhan.
        // Penjaga idempotensi mencegah pengulangan yang tidak disengaja;
        // ?force=1 tetap tersedia untuk uji varian yang memang dimaksudkan.
        if (! $this->dimintaForce() && $this->notifikasiCronTerkirim('ucapan_pagi', $tanggal)) {
            return $this->response->body('Ucapan pagi untuk '.$tanggal
                .' sudah terkirim sebelumnya, dilewati. Gunakan ?force=1 untuk mengirim ulang.');
        }

        $svc = new HariSekolahService;
        $info = $svc->status($tanggal);

        $info['tanggal_panjang'] = $svc->tanggalPanjang($tanggal);
        $info['jam_masuk'] = $this->jamMasukHariIni($tanggal);

        $peringatan = $svc->peringatanKalender($tanggal);
        if ($peringatan !== null) {
            Log::warning('[UcapanPagi] '.$peringatan);
        }

        try {
            $sent = $this->notification->notifyUcapanPagi($info);
        } catch (\Throwable $e) {
            $this->logCronFailure('Ucapan pagi', $e->getMessage());
            $this->catatNotifikasiCron('ucapan_pagi', $tanggal, false, $e->getMessage());

            return $this->response->statusCode(500)->body('Ucapan pagi GAGAL: '.$e->getMessage());
        }

        if ($sent !== true) {
            $reason = $this->notification->lastError !== ''
                ? $this->notification->lastError
                : 'Telegram tidak menerima (tanpa keterangan)';
            $this->logCronFailure('Ucapan pagi', $reason);
            $this->catatNotifikasiCron('ucapan_pagi', $tanggal, false, $reason);

            return $this->response->statusCode(500)->body('Ucapan pagi GAGAL: '.$reason);
        }

        $this->catatNotifikasiCron('ucapan_pagi', $tanggal, true);

        return $this->response->body(sprintf(
            'Ucapan pagi terkirim — %s (%s) %s',
            $info['tanggal_panjang'],
            $info['status'],
            $peringatan !== null ? '| PERINGATAN: '.$peringatan : ''
        ));
    }

    /**
     * Ucapan pulang pukul 15:00 — HANYA di hari kerja sekolah.
     * GET /cron/ucapan-sore (Authorization: Bearer <key>)
     *
     * Tidak ada "selamat jalan / hati-hati pulang" di hari libur atau
     * akhir pekan: tidak ada kegiatan sekolah yang selesai hari itu,
     * jadi pesannya salah alamat. Aturan bisnis (bukan teknis), karena
     * itu `?force=1` tidak bisa melewatinya — force hanya melewati
     * penjaga "sudah terkirim", sama seperti skip tanggal evaluasi
     * surat teguran.
     */
    public function ucapanSore(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = date('Y-m-d');
        $svc = new HariSekolahService;
        $info = ['tanggal_panjang' => $svc->tanggalPanjang($tanggal)];

        // Sumber status yang SAMA dengan ucapan pagi (mingguan → jadwal →
        // kalender). Bukan hari kerja = tidak ada yang perlu dipulangkan.
        $statusHari = $svc->status($tanggal);
        if ($statusHari['status'] !== HariSekolahService::AKTIF) {
            return $this->response->body(
                'Ucapan sore dilewati: '.$info['tanggal_panjang']
                .' bukan hari kerja sekolah ('.$statusHari['keterangan'].').'
            );
        }

        if ($skip = $this->grupDinonaktifkan('ucapan_sore', 'Ucapan sore')) {
            return $this->response->body($skip);
        }

        if (! $this->dimintaForce() && $this->notifikasiCronTerkirim('ucapan_sore', $tanggal)) {
            return $this->response->body('Ucapan sore untuk '.$tanggal
                .' sudah terkirim sebelumnya, dilewati. Gunakan ?force=1 untuk mengirim ulang.');
        }

        try {
            $sent = $this->notification->notifyUcapanSore($info);
        } catch (\Throwable $e) {
            $this->logCronFailure('Ucapan sore', $e->getMessage());
            $this->catatNotifikasiCron('ucapan_sore', $tanggal, false, $e->getMessage());

            return $this->response->statusCode(500)->body('Ucapan sore GAGAL: '.$e->getMessage());
        }

        if ($sent !== true) {
            $reason = $this->notification->lastError !== ''
                ? $this->notification->lastError
                : 'Telegram tidak menerima (tanpa keterangan)';
            $this->logCronFailure('Ucapan sore', $reason);
            $this->catatNotifikasiCron('ucapan_sore', $tanggal, false, $reason);

            return $this->response->statusCode(500)->body('Ucapan sore GAGAL: '.$reason);
        }

        $this->catatNotifikasiCron('ucapan_sore', $tanggal, true);

        return $this->response->body('Ucapan sore terkirim — '.$info['tanggal_panjang']);
    }

    /**
     * Pengingat Apel Kesadaran KORPRI tanggal 17 setiap bulan.
     * Dijadwalkan tanggal 16 pukul 19:00 WITA.
     * GET /cron/apel-kesadaran (Authorization: Bearer <key>)
     * Opsional: &force=1 untuk pengujian atau pengiriman ulang.
     */
    public function apelKesadaran(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = date('Y-m-d');
        $tglHariIni = (int) date('j', (strtotime(static::strVal($tanggal)) ?: time()));

        // Hanya dikirim pada tanggal 16 (kecuali dengan ?force=1 untuk pengujian manual)
        if ($tglHariIni !== 16 && ! $this->dimintaForce()) {
            return $this->response->body(
                'Pengingat Apel Kesadaran hanya dijalankan pada tanggal 16 setiap bulan (hari ini tanggal '.$tglHariIni.'). Gunakan ?force=1 untuk pengujian.'
            );
        }

        // Tentukan tanggal 17 untuk teks pesan (besok atau bulan ini bila force)
        $tsBesok = (strtotime('+1 day', (strtotime(static::strVal($tanggal)) ?: time())) ?: time());
        if ($tglHariIni !== 16 && $this->dimintaForce()) {
            $tsBesok = (strtotime(date('Y-m-17')) ?: time());
        }

        $bulanNum = (int) date('n', $tsBesok);
        $tahun = date('Y', $tsBesok);
        $namaBulan = $this->namaBulanIndonesia($bulanNum);
        $tgl17Text = '17 '.$namaBulan.' '.$tahun;
        $kunciPeriode = 'apel_kesadaran_'.date('Y-m', $tsBesok);

        if ($skip = $this->grupDinonaktifkan('apel_kesadaran', 'Pengingat Apel Kesadaran')) {
            return $this->response->body($skip);
        }

        if (! $this->dimintaForce() && $this->notifikasiCronTerkirim('apel_kesadaran', $kunciPeriode)) {
            return $this->response->body(
                'Pengingat Apel Kesadaran KORPRI untuk '.$tgl17Text
                .' sudah terkirim sebelumnya, dilewati. Gunakan ?force=1 untuk mengirim ulang.'
            );
        }

        $info = [
            'tanggal_17' => $tgl17Text,
            'jam' => '07.15 WITA',
        ];

        try {
            $sent = $this->notification->notifyApelKesadaran($info);
        } catch (\Throwable $e) {
            $this->logCronFailure('Apel kesadaran', $e->getMessage());
            $this->catatNotifikasiCron('apel_kesadaran', $kunciPeriode, false, $e->getMessage());

            return $this->response->statusCode(500)->body('Pengingat Apel Kesadaran GAGAL: '.$e->getMessage());
        }

        if ($sent !== true) {
            $reason = $this->notification->lastError !== ''
                ? $this->notification->lastError
                : 'Kanal Telegram/WhatsApp grup tidak menerima pesan.';
            $this->logCronFailure('Apel kesadaran', $reason);
            $this->catatNotifikasiCron('apel_kesadaran', $kunciPeriode, false, $reason);

            return $this->response->statusCode(500)->body('Pengingat Apel Kesadaran GAGAL: '.$reason);
        }

        $this->catatNotifikasiCron('apel_kesadaran', $kunciPeriode, true);

        return $this->response->body('Pengingat Apel Kesadaran KORPRI terkirim — '.$tgl17Text);
    }

    /**
     * Ucapan selamat ulang tahun untuk guru yang berulang tahun.
     * GET /cron/ulang-tahun (Authorization: Bearer <key>)
     * Opsional: ?tanggal=YYYY-MM-DD (untuk testing/replay), ?force=1 (bypass idempotensi)
     */
    public function ulangTahun(): mixed
    {
        if (! $this->validateKey()) {
            return $this->response->statusCode(403)->body('Invalid key');
        }

        $tanggal = $this->request->query('tanggal');
        $tanggal = is_string($tanggal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1
            ? $tanggal
            : date('Y-m-d');

        if ($this->notification->isAllChannelsDisabled('ulang_tahun')) {
            return $this->response->body('Ucapan ulang tahun dilewati: seluruh channel (grup & personal) dinonaktifkan di Pengaturan → Channel Notifikasi.');
        }

        if (! $this->dimintaForce() && $this->notifikasiCronTerkirim('ulang_tahun', $tanggal)) {
            return $this->response->body('Ucapan ulang tahun untuk '.$tanggal
                .' sudah terkirim sebelumnya, dilewati. Gunakan ?force=1 untuk mengirim ulang.');
        }

        $guruList = $this->getGuruUlangTahun($tanggal);

        if (empty($guruList)) {
            return $this->response->body('Ucapan ulang tahun dilewati: tidak ada guru yang berulang tahun pada tanggal '.$tanggal.'.');
        }

        $svc = new HariSekolahService;
        $tanggalPanjang = $svc->tanggalPanjang($tanggal);

        try {
            $hasil = $this->notification->notifyUlangTahun($guruList, $tanggalPanjang);
        } catch (\Throwable $e) {
            $this->logCronFailure('Ucapan ulang tahun', $e->getMessage());
            $this->catatNotifikasiCron('ulang_tahun', $tanggal, false, $e->getMessage());

            return $this->response->statusCode(500)->body('Ucapan ulang tahun GAGAL: '.$e->getMessage());
        }

        $daftarNama = array_map(static fn ($g) => $g->nama_guru, $guruList);
        $namaStr = implode(', ', $daftarNama);

        if (! $hasil['grup'] && $hasil['personal'] === 0) {
            $reason = $this->notification->lastError !== ''
                ? $this->notification->lastError
                : 'Tidak ada pesan yang berhasil dikirim ke grup maupun personal';
            $this->logCronFailure('Ucapan ulang tahun', $reason);
            $this->catatNotifikasiCron('ulang_tahun', $tanggal, false, $reason);

            return $this->response->statusCode(500)->body('Ucapan ulang tahun GAGAL: '.$reason);
        }

        $this->catatNotifikasiCron('ulang_tahun', $tanggal, true, 'Guru: '.$namaStr);

        return $this->response->body(sprintf(
            'Ucapan ulang tahun terkirim untuk %d guru (%s) — Grup: %s, Personal: %d terkirim',
            count($guruList),
            $namaStr,
            $hasil['grup'] ? 'OK' : 'Dilewati/Gagal',
            $hasil['personal']
        ));
    }

    /**
     * Cari daftar guru yang berulang tahun pada tanggal target.
     *
     * @return array<int, \stdClass>
     */
    public function getGuruUlangTahun(string $tanggal): array
    {
        $time = strtotime(static::strVal($tanggal));
        if ($time === false) {
            $time = time();
            $tanggal = date('Y-m-d');
        }

        $bulan = (int) date('m', $time);
        $hari = (int) date('d', $time);
        $tahunSekarang = (int) date('Y', $time);

        $db = DB::connection();

        $rows = $db->table('master_guru as g')
            ->leftJoin('users as u', 'u.id', '=', 'g.id_user')
            ->whereNull('g.deleted_at')
            ->where(function ($q) {
                $q->whereNull('u.active')->orWhere('u.active', 1);
            })
            ->whereNotNull('g.tgl_lahir')
            ->where(function ($q) use ($bulan, $hari, $time) {
                $q->where(function ($sub) use ($bulan, $hari) {
                    $sub->whereMonth('g.tgl_lahir', $bulan)
                        ->whereDay('g.tgl_lahir', $hari);
                });

                // Bila tahun ini bukan tahun kabisat, yang lahir 29 Februari dirayakan tanggal 28 Februari
                $isLeap = (int) date('L', $time) === 1;
                if ($bulan === 2 && $hari === 28 && ! $isLeap) {
                    $q->orWhere(function ($sub) {
                        $sub->whereMonth('g.tgl_lahir', 2)
                            ->whereDay('g.tgl_lahir', 29);
                    });
                }
            })
            ->select([
                'g.id_guru',
                'g.id_user',
                'g.nama_guru',
                'g.nip',
                'g.tgl_lahir',
                'g.no_hp',
                'g.wa_number',
                'g.telegram_id',
            ])
            ->orderBy('g.nama_guru', 'asc')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $usia = null;
            if (! empty($row->tgl_lahir)) {
                $birthYear = (int) date('Y', (strtotime(static::strVal($row->tgl_lahir)) ?: time()));
                if ($birthYear > 1900 && $birthYear <= $tahunSekarang) {
                    $usia = $tahunSekarang - $birthYear;
                }
            }

            $result[] = (object) [
                'id_guru' => $row->id_guru,
                'id_user' => $row->id_user ? static::intVal($row->id_user) : null,
                'nama_guru' => $row->nama_guru,
                'nip' => $row->nip,
                'tgl_lahir' => $row->tgl_lahir,
                'usia' => $usia,
                'wa_number' => $row->wa_number,
                'telegram_id' => $row->telegram_id,
            ];
        }

        return $result;
    }

    /**
     * Jam masuk efektif pada tanggal tertentu (dari jadwal per hari, atau
     * jam_masuk bawaan bila jadwal tidak ada).
     */
    private function jamMasukHariIni(string $tanggal): string
    {
        try {
            $db = DB::connection();
            $iso = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
            if (Schema::hasTable('absensi_jadwal_kerja')) {
                $row = $db->table('absensi_jadwal_kerja')->where('hari', $iso)->first();
                if ($row !== null && ! empty($row->jam_masuk)) {
                    return substr(static::strVal($row->jam_masuk), 0, 5);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[UcapanPagi] gagal membaca jam masuk: '.$e->getMessage());
        }

        $setting = $this->settingModel->first();

        return ! empty($setting->jam_masuk) ? substr(static::strVal($setting->jam_masuk), 0, 5) : '';
    }

    /**
     * Hitung dan kirim rekap denda mingguan (Senin–Sabtu).
     *
     * Rekap denda teks BULANAN (tgl 28) sudah dihapus: versi PDF-nya
     * (tgl 1 via monthlyPdf) yang dipakai. Method ini khusus mingguan.
     *
     * @param  string  $startDate  Format Y-m-d (Senin)
     * @param  string  $endDate  Format Y-m-d (Sabtu)
     * @param  string  $periode  Label periode untuk ditampilkan
     * @return string Log message
     */
    private function sendDendaRecap(string $startDate, string $endDate, string $periode, bool $force = false): string
    {
        $db = DB::connection();
        $setting = $this->settingModel->first();

        if (! $setting) {
            return 'GAGAL: tabel absensi_setting kosong — konfigurasi presensi belum dibuat, jalankan php artisan migrate dan isi lewat Pengaturan.';
        }

        if ($skip = $this->grupDinonaktifkan('rekap_denda_mingguan', 'Rekap denda mingguan')) {
            return $skip;
        }

        // Penanda periode memakai tanggal akhir, bukan label yang dikirim ke
        // pesan: label bisa berisi nama bulan bahasa Inggris untuk periode
        // yang tidak valid, sehingga tidak bisa dipakai sebagai kunci unik
        // yang stabil.
        $kunciPeriode = 'denda_mingguan_'.$endDate;

        if (! $force && $this->notifikasiCronTerkirim('rekap_denda', $kunciPeriode)) {
            return "Rekap denda mingguan untuk periode {$periode} sudah terkirim sebelumnya, dilewati.";
        }

        // Ambil semua guru aktif beserta nama
        $guruList = $db->table('users as u')
            ->select('u.id', 'g.nama_guru')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->get();

        if ($guruList->isEmpty()) {
            return 'GAGAL: tidak ada guru aktif di akun ini — cek filter group pengguna.';
        }

        // 1. Denda timbul minggu ini, kanonik: harian tercatat + estimasi
        //    alpha bolong (satu estimator batch, anti double-count, cap
        //    konsisten dengan tabel admin/YTD). Tanpa ini, alpha yang belum
        //    dicatat cron tidak masuk rekap sehingga total selalu lebih kecil
        //    dari daftar denda.
        $dendaHarianRaw = $db->select('
            SELECT user_id, SUM(COALESCE(denda, 0)) as total
            FROM absensi_harian
            WHERE tgl >= ? AND tgl <= ?
            GROUP BY user_id
        ', [$startDate, $endDate]);
        $dendaHarianMap = [];
        foreach ($dendaHarianRaw as $r) {
            $dendaHarianMap[static::intVal($r->user_id)] = static::floatVal($r->total);
        }

        $estimasiMingguMap = [];
        try {
            $uidsEstimasi = array_map(static fn ($g) => static::intVal($g->id), $guruList->all());
            $estimasiBatch = (new AttendancePenaltyService)
                ->missingAlphaFinesBatch($uidsEstimasi, $startDate, $endDate, $setting, false);
            foreach ($estimasiBatch as $uidEstimasi => $ringkasEstimasi) {
                $estimasiMingguMap[static::intVal($uidEstimasi)] = static::floatVal($ringkasEstimasi['total']);
            }
        } catch (\Throwable $e) {
            Log::error('[RekapDendaMingguan] estimasi alpha gagal: '.$e->getMessage());
        }

        // 2. Total pembayaran per guru dalam periode (kas: tanggal bayar).
        //    Sama dengan laporan pembayaran (basis kas). Voucher yang sudah
        //    menjadi baris pembayaran ikut terhitung di sini; APPROVED yang
        //    belum di-apply BUKAN pembayaran — sebelumnya dihitung ganda
        //    (di pembayaran + di redemption) sehingga dibayar terlihat
        //    lebih besar dari kas sebenarnya.
        //    Split: TUNAI → saldo cash, POIN → potong dari poin.
        $dibayarMap = [];
        $cashMap = [];
        $poinMap = [];
        if (Schema::hasTable('absensi_pembayaran_denda')) {
            $hasTglBayar = Schema::hasColumn('absensi_pembayaran_denda', 'tanggal_bayar');
            $hasNominalBayar = Schema::hasColumn('absensi_pembayaran_denda', 'nominal_bayar');

            if ($hasTglBayar) {
                $nominalCol = $hasNominalBayar
                    ? 'COALESCE(NULLIF(nominal_bayar, 0), total_denda, 0)'
                    : 'COALESCE(total_denda, 0)';
                $bayarRaw = $db->select("
                    SELECT user_id, metode_bayar, SUM({$nominalCol}) as total
                    FROM absensi_pembayaran_denda
                    WHERE tanggal_bayar >= ? AND tanggal_bayar <= ?
                      AND status != 'batal'
                    GROUP BY user_id, metode_bayar
                ", [$startDate, $endDate]);
            } else {
                // Fallback: gunakan bulan/tahun
                $bln = (int) date('m', (strtotime(static::strVal($startDate)) ?: time()));
                $thn = (int) date('Y', (strtotime(static::strVal($startDate)) ?: time()));
                $nominalCol = $hasNominalBayar
                    ? 'COALESCE(NULLIF(nominal_bayar, 0), total_denda, 0)'
                    : 'COALESCE(total_denda, 0)';
                $bayarRaw = $db->select("
                    SELECT user_id, metode_bayar, SUM({$nominalCol}) as total
                    FROM absensi_pembayaran_denda
                    WHERE bulan = ? AND tahun = ? AND status != 'batal'
                    GROUP BY user_id, metode_bayar
                ", [$bln, $thn]);
            }

            foreach ($bayarRaw as $r) {
                $uid = static::intVal($r->user_id);
                $nominal = static::floatVal($r->total);
                $kelasBayar = AttendancePenaltyService::kelasPembayaranDenda(
                    $r->metode_bayar ?? null, null
                );
                $dibayarMap[$uid] = ($dibayarMap[$uid] ?? 0.0) + $nominal;
                if ($kelasBayar === 'POIN') {
                    $poinMap[$uid] = ($poinMap[$uid] ?? 0.0) + $nominal;
                } else {
                    $cashMap[$uid] = ($cashMap[$uid] ?? 0.0) + $nominal;
                }
            }
        }

        // 3. Sisa kanonik lintas tahun per guru (sumber tunggal yang sama
        //    dengan tabel admin & bayar nominal): harian + estimasi bolong
        //    dikurangi pembayaran, kredit FIFO. Satu estimator batch untuk
        //    semua guru, bukan N× pindai penuh.
        $sisaKanonikMap = [];
        try {
            $uidsSisa = array_map(static fn ($g) => static::intVal($g->id), $guruList->all());
            $sisaKanonikMap = (new AttendancePenaltyService)->sisaDendaBatch($uidsSisa);
        } catch (\Throwable $e) {
            Log::error('[RekapDendaMingguan] sisa kanonik gagal: '.$e->getMessage());
        }

        // 4. Compile per guru (tanpa daftar sisa per guru di pesan — cukup
        //    agregat minggu ini + sisa akumulasi total).
        $globalTotalDenda = 0.0;
        $globalTotalDibayar = 0.0;
        $globalCash = 0.0;
        $globalPoin = 0.0;
        $globalSisa = 0.0;
        $details = [];

        foreach ($guruList as $guru) {
            $uid = static::intVal($guru->id);
            // Timbul minggu ini (kanonik) vs dibayar minggu ini (kas) vs
            // sisa akumulasi (kanonik lintas tahun, sama dengan tabel admin).
            $totalDenda = ($dendaHarianMap[$uid] ?? 0.0) + ($estimasiMingguMap[$uid] ?? 0.0);
            $totalDibayar = $dibayarMap[$uid] ?? 0.0;
            $totalCash = $cashMap[$uid] ?? 0.0;
            $totalPoin = $poinMap[$uid] ?? 0.0;
            // Fallback minggu (basis lama) hanya bila hitung kanonik gagal.
            $sisa = array_key_exists($uid, $sisaKanonikMap)
                ? static::floatVal($sisaKanonikMap[$uid])
                : max(0.0, $totalDenda - $totalDibayar);

            $globalTotalDenda += $totalDenda;
            $globalTotalDibayar += $totalDibayar;
            $globalCash += $totalCash;
            $globalPoin += $totalPoin;
            $globalSisa += $sisa;

            $details[] = [
                'nama' => $guru->nama_guru ?? 'Guru',
                'total_denda' => $totalDenda,
                'total_dibayar' => $totalDibayar,
                'total_cash' => $totalCash,
                'total_poin' => $totalPoin,
                'sisa' => $sisa,
            ];
        }

        $summary = [
            'total_denda' => $globalTotalDenda,
            'total_dibayar' => $globalTotalDibayar,
            'total_cash' => $globalCash,
            'total_poin' => $globalPoin,
            'sisa' => $globalSisa,
        ];

        // 5. Kirim notifikasi
        try {
            $sent = $this->notification->notifyRekapDendaMingguan($summary, $details, $periode);
        } catch (\Throwable $e) {
            $this->logCronFailure('Rekap denda mingguan', $e->getMessage());
            $this->catatNotifikasiCron('rekap_denda', $kunciPeriode, false, $e->getMessage());

            return 'Notifikasi gagal: '.$e->getMessage();
        }

        $guruDenda = count(array_filter($details, static fn ($d) => $d['total_denda'] > 0));
        $ringkasan = "rekap denda mingguan ({$guruDenda} guru kena denda, "
            .'timbul Rp '.number_format($globalTotalDenda, 0, ',', '.').', '
            .'dibayar Rp '.number_format($globalTotalDibayar, 0, ',', '.').', '
            .'sisa Rp '.number_format($globalSisa, 0, ',', '.').')';

        if ($sent !== true) {
            $reason = $this->notification->lastError !== ''
                ? $this->notification->lastError
                : 'Telegram tidak menerima (tanpa keterangan)';
            $this->logCronFailure('Rekap denda mingguan', $reason);
            $this->catatNotifikasiCron('rekap_denda', $kunciPeriode, false, $reason);

            return "GAGAL kirim {$ringkasan} — {$reason}";
        }

        $this->catatNotifikasiCron('rekap_denda', $kunciPeriode, true);

        return "Terkirim {$ringkasan}";
    }
}

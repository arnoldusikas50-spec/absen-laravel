<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\AttendanceSettingsHelper;
use App\Http\Controllers\Guru\Concerns\ResolveIdGuruHelper;
use App\Http\Controllers\Guru\Concerns\TeguranHelpers;
use App\Libraries\CetakGambar;
use App\Libraries\SuratNomor;
use App\Libraries\SuratTeguranLevel;
use App\Libraries\TteQr;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\DashboardModel;
use App\Models\LeaveModel;
use App\Services\AttendancePenaltyService;
use App\Services\SuratTeguranService;
use App\Support\SchemaForge;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk surat teguran milik guru yang sedang login.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class TeguranController extends BaseController
{
    use AttendanceSettingsHelper;
    use ResolveIdGuruHelper;
    use TeguranHelpers;

    protected AttendanceModel $attendanceModel;

    protected AttendanceSettingModel $settingModel;

    protected LeaveModel $leaveModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->settingModel = new AttendanceSettingModel;
        $this->leaveModel = new LeaveModel;
        $this->authModel = new AuthModel;
    }

    /**
     * Download Surat Teguran PDF
     */
    public function downloadTeguran(int $level): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $userId = (int) auth()->id();
        $idGuru = $this->resolveIdGuru($userId);
        $db = DB::connection();

        // Models
        $dashboardModel = new DashboardModel;

        // 1. Get Settings
        $attSetting = $this->settingModel->first();
        if (! $attSetting) {
            $attSetting = $this->getDefaultSettings();
        }

        // Global Setting (for logo, school name, kepsek)
        $globalSetting = $this->getSettingRow();
        // Merge settings
        // stdClass dari atribut model: pemakai hanya membaca properti.
        $setting = (object) ($attSetting instanceof AttendanceSettingModel ? $attSetting->getAttributes() : (array) $attSetting);
        if ($globalSetting) {
            foreach (get_object_vars($globalSetting) as $key => $val) {
                if (! isset($setting->$key)) {
                    $setting->$key = $val;
                }
            }
        }
        // Ensure defaults if missing from global
        if (! isset($setting->logo_kiri)) {
            $setting->logo_kiri = null;
        }
        if (! isset($setting->nama_sekolah)) {
            $setting->nama_sekolah = 'Sekolah';
        }
        if (! isset($setting->kota)) {
            $setting->kota = 'Kota';
        }

        $currentMonth = (int) date('n');
        $currentYear = (int) date('Y');

        // Hitung alpha bulan berjalan secara kanonik (single source of truth)
        $penaltyService = new AttendancePenaltyService;
        $calcAlpha = $penaltyService->calculateTeacherMonthlyAlpha(static::intVal($userId), $currentMonth, $currentYear, $setting);

        // Get Teacher Data
        $guru = $db->table('master_guru')->where('id_guru', $idGuru)->first();
        if (! $guru) {
            $guru = $db->table('master_guru')->where('id_user', $userId)->first();
        }

        if (! $guru) {
            return redirect()->to('presensi')->with('error', 'Data profil guru tidak ditemukan. Hubungi operator.');
        }

        // Get Kepsek Data
        $kepsekNama = $setting->kepsek ?? ($setting->nama_kepsek ?? '..........................');
        $kepsekNip = $setting->nip_kepsek ?? '..........................';

        // Determine Teguran Level Text
        $teguranText = SuratTeguranLevel::label(static::intVal($level));

        // Lazy Migration — hanya kalau tabel belum ada sama sekali.
        // Skema yang dibuat di sini sengaja SINGKAP dengan versi migrasi
        // (tanpa unique key, tanpa kolom ack/dibatalkan_otomatis), jadi ini
        // hanya jaring pengaman untuk instalasi yang belum migrate; jalur
        if (! Schema::hasTable('absensi_surat_teguran')) {
            $forge = (new SchemaForge);
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'id_guru' => ['type' => 'INT', 'constraint' => 11],
                'bulan' => ['type' => 'INT', 'constraint' => 2],
                'tahun' => ['type' => 'INT', 'constraint' => 4],
                'level' => ['type' => 'INT', 'constraint' => 2],
                'jumlah_alpha' => ['type' => 'INT', 'constraint' => 11, 'null' => true, 'default' => 0],
                'nomor_urut' => ['type' => 'INT', 'constraint' => 11],
                'status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'aktif'],
                'created_at' => ['type' => 'DATETIME'],
            ]);
            $forge->addKey('id', true);
            $forge->createTable('absensi_surat_teguran', true);
        }

        // Alur penerbitan lewat service — aturan monotonic dan slot
        // permanen berlaku sama seperti cron. Versi lama memakai DOWNLOAD
        // dari sisi guru sebagai pemicu penerbitan: guru yang meminta
        // level lebih rendah dari yang sudah terbit tetap bisa membuat
        // surat baru, dan slot yang sudah dibatalkan bisa diisi lagi.
        $svcTeguran = new SuratTeguranService;
        $svcTeguran->sinkronkan(static::intVal($guru->id_guru), $calcAlpha, static::strVal($currentMonth), static::strVal($currentYear));

        $existingLetter = $db->table('absensi_surat_teguran')
            ->where('id_guru', $guru->id_guru)
            ->where('bulan', $currentMonth)
            ->where('tahun', $currentYear)
            ->where('level', $level)
            ->first();

        if ($existingLetter) {
            // Surat yang dibatalkan tidak boleh diunduh sebagai surat aktif.
            if (($existingLetter->status ?? 'aktif') === 'dibatalkan') {
                return redirect()->to('presensi')->with('error', 'Surat teguran ini telah dibatalkan karena dispensasi/izin resmi disetujui.');
            }

            $noUrut = $existingLetter->nomor_urut;

            // Pakai snapshot jumlah_alpha yang tersimpan (isi arsip tidak
            // boleh ikut berubah). Kalau 0 — surat lama yang tidak
            // olerının mengisi kolomnya — pakai angka kanonik.
            $jumlahAlpha = static::intVal($existingLetter->jumlah_alpha ?? 0);
            if ($jumlahAlpha <= 0) {
                $jumlahAlpha = max(static::intVal($level), $calcAlpha);
            }
        } else {
            // Cegah penerbitan liar: alpha riil harus memenuhi ambang level
            // yang DIMINTA. Level lebih ringan dari yang berhak ditolak.
            if ($calcAlpha < static::intVal($level)) {
                return redirect()->to('presensi')->with('error', "Anda tidak memiliki Surat Teguran {$teguranText}.");
            }

            // Terbitkan lewat service. Kalau level yang diminta bukan slot
            // yang bebas (mis. sudah terisi surat yang lebih berat), service
            // menolak — dan yang dimuat adalah surat yang sebenarnya ada.
            $terbit = $svcTeguran->terbitkan(
                static::intVal($guru->id_guru),
                $calcAlpha,
                static::strVal($currentMonth),
                static::strVal($currentYear)
            );

            $baris = $terbit !== null
                ? $db->table('absensi_surat_teguran')->where('id', $terbit['id'])->first()
                : $db->table('absensi_surat_teguran')
                    ->where('id_guru', $guru->id_guru)
                    ->where('bulan', $currentMonth)
                    ->where('tahun', $currentYear)
                    ->orderBy('level', 'desc')
                    ->first();

            if ($baris === null) {
                return redirect()->to('presensi')->with('error', 'Surat teguran gagal diterbitkan. Hubungi operator.');
            }

            // Level yang terbit boleh berbeda dari yang diminta (mis. guru
            // minta tingkat I padahal sudah punya tingkat II). Muat yang
            // benar supaya PDF tidak berlabel_level keliru.
            $level = static::intVal($baris->level);
            $teguranText = SuratTeguranLevel::label($level);
            $noUrut = static::intVal($baris->nomor_urut);
            $jumlahAlpha = static::intVal($baris->jumlah_alpha ?? 0);
            if ($jumlahAlpha <= 0) {
                $jumlahAlpha = max($level, $calcAlpha);
            }
        }

        // Baris surat yang dipakai PDF: yang sudah ada, atau yang baru
        // diterbitkan/diambil pada cabang di atas. Tanggalnya dipakai untuk
        // nomor surat ({tanggal}) dan tanggal surat — selalu tanggal terbit
        // arsip, bukan tanggal cetak.
        $barisTerbit = $existingLetter ?? $baris;
        $tglTerbitSurat = ! empty($barisTerbit->created_at) ? date('d-m-Y', (strtotime(static::strVal($barisTerbit->created_at)) ?: time())) : null;

        // Format Number (template dapat dikonfigurasi di /settings)
        $nomorSurat = SuratNomor::build(
            static::intVal($noUrut),
            static::intVal($currentMonth),
            static::intVal($currentYear),
            $setting,
            static::intVal($level),
            $tglTerbitSurat
        );

        // Rincian tanggal alpha untuk kalimat rincian di badan surat.
        $alphaDates = [];
        try {
            $alphaDates = (new AttendancePenaltyService)->teacherMonthlyAlphaDates(
                static::intVal($userId), static::intVal($currentMonth), static::intVal($currentYear), $setting
            );
        } catch (\Throwable $e) {
            Log::error('downloadTeguran alpha dates gagal: '.$e->getMessage());
        }

        // QR TTE pengganti tanda tangan basah Kepsek
        $tteKode = TteQr::verificationCode(
            $nomorSurat, static::intVal($guru->id_guru), static::intVal($level), static::intVal($currentMonth), static::intVal($currentYear)
        );
        $tteQr = TteQr::dataUri(
            TteQr::payload(
                $nomorSurat, static::strVal($guru->nama_guru ?? '-'), static::strVal($guru->nip ?? '-'),
                $teguranText, static::intVal($jumlahAlpha), $tteKode,
                static::strVal($kepsekNama), $kepsekNip,
                static::strVal($setting->sekolah ?? '')
            )
        );

        // Logo & kop sekolah untuk kepala surat
        $logoBase64 = CetakGambar::dataUri($setting->logo_kiri ?? null);
        $kopBase64 = CetakGambar::dataUri($setting->kopsekolah ?? null);

        // Baris surat yang dipakai PDF sudah ditentukan di atas
        // ($barisTerbit): tanggal surat = tanggal terbit arsip.
        $data = [
            'setting' => $setting,
            'guru' => $guru,
            'jumlah_alpha' => $jumlahAlpha,
            'tingkat_teguran' => $teguranText,
            'kepsek_nama' => $kepsekNama,
            'kepsek_nip' => $kepsekNip,
            'logo_base64' => $logoBase64,
            'kop_base64' => $kopBase64,
            'nomor_surat' => $nomorSurat,
            'tte_kode' => $tteKode,
            'tte_qr' => $tteQr,
            'periode_bulan' => static::intVal($currentMonth),
            'periode_tahun' => static::intVal($currentYear),
            // Tanggal surat = tanggal terbit arsip, bukan tanggal cetak.
            'tanggal_terbit' => ! empty($barisTerbit->created_at) ? static::strVal($barisTerbit->created_at) : null,
            // Daftar tanggal alpha periode surat untuk rincian di badan surat.
            'alpha_dates' => $alphaDates,
        ];

        $html = view('members.guru.surat_teguran_pdf', $data);

        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->set_option('isRemoteEnabled', true);

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = "Surat_Teguran_{$level}_Hari_{$guru->nama_guru}.pdf";

        $dompdf->stream($filename, ['Attachment' => false]);
        exit;
    }

    /**
     * Download Surat Teguran PDF berbasis ID surat (milik sendiri).
     * Jumlah alpha + label bulan selalu mengikuti periode surat tersebut,
     * dan memakai nomor surat yang sudah tersimpan (tidak menerbitkan baru).
     * GET /presensi/surat/(:num)
     */
    public function downloadTeguranSurat(int $id): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $userId = (int) auth()->id();
        $idGuru = $this->resolveIdGuru($userId);
        $db = DB::connection();

        if (! Schema::hasTable('absensi_surat_teguran')) {
            return redirect()->to('presensi')->with('error', 'Data surat tidak ditemukan.');
        }

        $letter = $db->table('absensi_surat_teguran as a')
            ->select('a.*', 'g.nama_guru', 'g.nip')
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'a.id_guru')
            ->where('a.id', static::intVal($id))
            ->first();

        if (! $letter || static::intVal($letter->id_guru ?? 0) !== $idGuru) {
            return redirect()->to('presensi')->with('error', 'Data surat tidak ditemukan.');
        }

        if (($letter->status ?? 'aktif') === 'dibatalkan') {
            return redirect()->to('presensi')->with('error', 'Surat teguran ini telah dibatalkan karena dispensasi/izin resmi disetujui.');
        }

        $level = static::intVal($letter->level ?? 0);
        $bulan = (int) ($letter->bulan ?? date('n'));
        $tahun = (int) ($letter->tahun ?? date('Y'));

        // Models & settings (sama seperti downloadTeguran level)
        $dashboardModel = new DashboardModel;
        $attSetting = $this->settingModel->first();
        if (! $attSetting) {
            $attSetting = $this->getDefaultSettings();
        }
        $globalSetting = $this->getSettingRow();
        // stdClass dari atribut model: pemakai hanya membaca properti.
        $setting = (object) ($attSetting instanceof AttendanceSettingModel ? $attSetting->getAttributes() : (array) $attSetting);
        if ($globalSetting) {
            foreach (get_object_vars($globalSetting) as $key => $val) {
                if (! isset($setting->$key)) {
                    $setting->$key = $val;
                }
            }
        }
        if (! isset($setting->logo_kiri)) {
            $setting->logo_kiri = null;
        }
        if (! isset($setting->nama_sekolah)) {
            $setting->nama_sekolah = 'Sekolah';
        }
        if (! isset($setting->kota)) {
            $setting->kota = 'Kota';
        }

        // Alpha sesuai snapshot surat agar dokumen arsip berkekuatan tetap (immutable)
        $jumlahAlpha = static::intVal($letter->jumlah_alpha ?? 0);
        if ($jumlahAlpha <= 0) {
            $calcAlpha = $this->alphaForLetterPeriod($userId, $bulan, $tahun, $setting);
            $jumlahAlpha = max($level, $calcAlpha);
        }

        // Rincian tanggal alpha untuk kalimat rincian di badan surat.
        $alphaDates = [];
        try {
            $alphaDates = (new AttendancePenaltyService)->teacherMonthlyAlphaDates(
                $userId, $bulan, $tahun, $setting
            );
        } catch (\Throwable $e) {
            Log::error('downloadTeguranSurat alpha dates gagal: '.$e->getMessage());
        }

        // Data guru untuk kop surat
        $guru = $db->table('master_guru')->where('id_guru', $idGuru)->first();
        if (! $guru) {
            return redirect()->to('presensi')->with('error', 'Data profil guru tidak ditemukan. Hubungi operator.');
        }
        if (! empty($letter->nama_guru)) {
            $guru->nama_guru = $letter->nama_guru;
        }
        if (! empty($letter->nip)) {
            $guru->nip = $letter->nip;
        }

        $kepsekNama = $setting->kepsek ?? ($setting->nama_kepsek ?? '..........................');
        $kepsekNip = $setting->nip_kepsek ?? '..........................';

        $teguranText = SuratTeguranLevel::label(static::intVal($level));

        // Nomor surat yang SUDAH tersimpan — jangan menerbitkan nomor baru
        $nomorSurat = SuratNomor::build(
            static::intVal($letter->nomor_urut ?? 0),
            static::intVal($bulan),
            static::intVal($tahun),
            $setting,
            static::intVal($level),
            ! empty($letter->created_at) ? date('d-m-Y', (strtotime(static::strVal($letter->created_at)) ?: time())) : null
        );

        $tteKode = TteQr::verificationCode(
            $nomorSurat, static::intVal($guru->id_guru), static::intVal($level), static::intVal($bulan), static::intVal($tahun)
        );
        $tteQr = TteQr::dataUri(
            TteQr::payload(
                $nomorSurat, static::strVal($guru->nama_guru ?? '-'), static::strVal($guru->nip ?? '-'),
                $teguranText, static::intVal($jumlahAlpha), $tteKode,
                static::strVal($kepsekNama), $kepsekNip,
                static::strVal($setting->sekolah ?? '')
            )
        );

        $logoBase64 = CetakGambar::dataUri($setting->logo_kiri ?? null);
        $kopBase64 = CetakGambar::dataUri($setting->kopsekolah ?? null);

        $data = [
            'setting' => $setting,
            'guru' => $guru,
            'jumlah_alpha' => $jumlahAlpha,
            'tingkat_teguran' => $teguranText,
            'kepsek_nama' => $kepsekNama,
            'kepsek_nip' => $kepsekNip,
            'logo_base64' => $logoBase64,
            'kop_base64' => $kopBase64,
            'nomor_surat' => $nomorSurat,
            'tte_kode' => $tteKode,
            'tte_qr' => $tteQr,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            // Tanggal surat = tanggal terbit arsip, bukan tanggal cetak.
            'tanggal_terbit' => ! empty($letter->created_at) ? static::strVal($letter->created_at) : null,
            // Daftar tanggal alpha periode surat untuk rincian di badan surat.
            'alpha_dates' => $alphaDates,
        ];

        $html = view('members.guru.surat_teguran_pdf', $data);

        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->set_option('isRemoteEnabled', true);

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = "Surat_Teguran_{$level}_Hari_{$guru->nama_guru}.pdf";

        $dompdf->stream($filename, ['Attachment' => false]);
        exit;
    }

    /**
     * Daftar surat teguran milik guru yang BELUM dikonfirmasi baca.
     * GET /presensi/surat-saya — dipakai gate modal wajib sebelum absen.
     */
    public function myTeguran(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = (int) auth()->id();
        $idGuru = $this->resolveIdGuru($userId);
        if ($idGuru <= 0) {
            return $this->respond(true, 'Tidak ada surat', []);
        }

        $db = DB::connection();

        $rows = $this->pendingTeguranGate($idGuru, (int) date('n'), (int) date('Y'), $db);

        return $this->respond(true, 'OK', $this->teguranListPayload($rows));
    }

    /**
     * Konfirmasi baca surat teguran dengan mengetik frasa wajib.
     * POST /presensi/surat-ack { ids: [], konfirmasi: "ya, saya akan meningkatkan disiplin" }
     */
    public function ackTeguran(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        try {

            $ipKey = 'teguran_ack_'.md5($this->request->ip().auth()->id());
            if ($this->throttleCheck($ipKey, 10, 60) === false) {
                return $this->respond(false, 'Terlalu banyak permintaan. Coba lagi sebentar.', null, null, 429);
            }

            $frasaWajib = 'ya, saya akan meningkatkan disiplin';
            $konfirmasi = strtolower(trim(static::strVal($this->request->input('konfirmasi'))));
            if ($konfirmasi !== $frasaWajib) {
                return $this->respond(false, 'Konfirmasi salah. Ketik persis: "ya, saya akan meningkatkan disiplin".');
            }

            $ids = $this->request->input('ids');
            if (! is_array($ids)) {
                $ids = $ids !== null ? [static::intVal($ids)] : [];
            }
            $ids = array_values(array_unique(array_filter(array_map(static fn ($v): int => static::intVal($v), $ids))));
            if (empty($ids)) {
                return $this->respond(false, 'Tidak ada surat yang dikonfirmasi.');
            }

            $userId = (int) auth()->id();
            $idGuru = $this->resolveIdGuru($userId);
            if ($idGuru <= 0) {
                return $this->respond(false, 'Data guru tidak ditemukan.', null, null, 403);
            }

            $db = DB::connection();
            if (! Schema::hasTable('absensi_surat_teguran') || ! Schema::hasColumn('absensi_surat_teguran', 'ack_at')) {
                return $this->respond(false, 'Fitur konfirmasi belum tersedia.', null, null, 500);
            }

            $updated = $db->table('absensi_surat_teguran')
                ->where('id_guru', $idGuru)
                ->whereIn('id', $ids)
                ->whereNull('ack_at')
                ->update([
                    'ack_at' => date('Y-m-d H:i:s'),
                    'ack_text' => substr(static::strVal($this->request->input('konfirmasi')), 0, 60),
                ]);

            if (! $updated) {
                return $this->respond(false, 'Surat tidak ditemukan atau sudah dikonfirmasi.');
            }

            return $this->respond(true, 'Terima kasih. Konfirmasi Anda telah dicatat. Silakan lanjutkan absensi.');
        } catch (\Throwable $e) {
            Log::error('ackTeguran gagal: '.$e->getMessage());

            return $this->respond(false, 'Terjadi kesalahan sistem.', null, null, 500);
        }
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\PatchAbsensiHarianTable;
use App\Http\Controllers\Admin\Concerns\PatchAbsensiSettingTable;
use App\Http\Controllers\Admin\Concerns\RecalculatePresensiHelpers;
use App\Http\Controllers\BaseController;
use App\Libraries\SuratNomor;
use App\Libraries\Theme;
use App\Models\AttendanceLocationModel;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\IzinKuotaService;
use App\Services\OpenWAService;
use App\Support\SchemaForge;
use App\Support\UrlGuard;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk pengaturan presensi sekolah.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class SettingController extends BaseController
{
    use PatchAbsensiHarianTable;
    use PatchAbsensiSettingTable;
    use RecalculatePresensiHelpers;

    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Attendance Settings Page
     */
    public function setting(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        // Ensure table schema is up to date
        $this->patchAbsensiSettingTable();
        $this->patchAbsensiJadwalTable();
        $this->patchAbsensiHarianTable();

        // --- AUTO UGRADE DB (MAX IZIN/CUTI) ---
        $db = DB::connection();
        $forge = (new SchemaForge);
        if (Schema::hasTable('absensi_setting')) {
            $fields = Schema::getColumnListing('absensi_setting');
            if (! in_array('max_izin_hari', $fields)) {
                $forge->addColumn('absensi_setting', [
                    'max_izin_hari' => ['type' => 'INT', 'constraint' => 3, 'default' => 3, 'null' => true],
                    'max_cuti_hari' => ['type' => 'INT', 'constraint' => 3, 'default' => 12, 'null' => true],
                ]);
            }

            // Kolom kuota yang dipisah dari batas durasi per pengajuan.
            // Default sengaja dibuat sama dengan nilai lama supaya
            // instalasi yang sudah ada tidak berubah perilaku saat upgrade.
            $tambahanKuota = [
                'max_izin_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 3, 'null' => true],
                'max_cuti_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 12, 'null' => true],
                'max_sakit_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 3, 'null' => true],
                'max_dinas_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 30, 'null' => true],
                'max_sakit_hari' => ['type' => 'INT', 'constraint' => 3, 'default' => 12, 'null' => true],
                'kuota_hari_kerja' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'null' => true],
            ];
            $baru = [];
            foreach ($tambahanKuota as $kolom => $def) {
                if (! in_array($kolom, $fields, true)) {
                    $baru[$kolom] = $def;
                }
            }
            if ($baru !== []) {
                $forge->addColumn('absensi_setting', $baru);
            }
        }
        // --- END UPGRADE ---

        $settingModel = new AttendanceSettingModel;
        $locationModel = new AttendanceLocationModel;

        $setting = $settingModel->first();
        if (! $setting) {
            // Create default if not exists
            $settingModel->newQuery()->insert([
                'jam_masuk' => '07:30:00',
                'jam_pulang' => '15:00:00',
                'radius_meter' => 100,
            ]);
            $setting = $settingModel->first();
        }

        $locations = $locationModel->newQuery()->get();
        $jadwal = $db->table('absensi_jadwal_kerja')->orderBy('hari', 'asc')->get();

        $this->patchSettingNomorTable();

        $appSetting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $appSetting) {
            $appSetting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        $tp = DB::table('master_tp')->orderBy('id_tp', 'desc')->get();
        $smt = DB::table('master_smt')->get();

        return view('admin.presensi.setting', [
            'title' => 'Pengaturan & Konfigurasi Sistem',
            'judul' => 'Pengaturan & Konfigurasi Sistem',
            'subjudul' => 'Profil Sekolah & Kebijakan Presensi',
            'setting' => $appSetting,
            'tp' => $tp,
            'tp_active' => $tp_active,
            'smt' => $smt,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'absenSetting' => $setting,
            'locations' => $locations,
            'jadwal' => $jadwal,
            // Kartu "Tema Warna Aplikasi" di view ini butuh keduanya; sebelumnya
            // hanya Settings::index yang mengirim, sehingga route ini fatal.
            'theme' => Theme::current(),
            'themePresets' => Theme::presetCards(),
        ]);
    }

    /**
     * Save Settings
     */
    public function saveSetting(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        // Ensure table schema is up to date
        $this->patchAbsensiSettingTable();

        $settingModel = new AttendanceSettingModel;
        $db = DB::connection();

        // Nilai lama dipakai hanya supaya kolom hari_libur_mingguan tidak
        // ikut ter-reset jadi kosong sebelum sync dari jadwal dijalankan.
        $absenSettingRow = $db->table('absensi_setting')->where('id', 1)->first();

        // 1. Save Global Setting
        $data = [
            'radius_meter' => static::intVal($this->request->input('radius_meter')),
            'foto_wajib' => $this->request->input('foto_wajib') ? 1 : 0,
            'libur_kalender' => $this->request->input('libur_kalender') ? 1 : 0,
            // Sakelar basis hitung kuota. Checkbox, jadi 0 (tidak dikirim)
            // berarti "hitung hari kalender" — itu/default nilai yang disengaja,
            // bukan POST parsial yang harus diabaikan.
            'kuota_hari_kerja' => $this->request->input('kuota_hari_kerja') ? 1 : 0,
            // hari_libur_mingguan TIDAK lagi dikirim dari form. Nilainya diturunkan
            // dari absensi_jadwal_kerja.is_libur di syncWeeklyHolidayFromJadwal(),
            // jadi kolom ini tidak lagi punya jalur edit yang bisa menggagalkan.
            'hari_libur_mingguan' => $absenSettingRow->hari_libur_mingguan ?? 'Sun',
            'max_izin_hari' => static::intVal($this->request->input('max_izin_hari')),
            'max_cuti_hari' => static::intVal($this->request->input('max_cuti_hari')),
            'max_sakit_hari' => static::intVal($this->request->input('max_sakit_hari')),
            'max_izin_per_pengajuan' => static::intVal($this->request->input('max_izin_per_pengajuan')),
            'max_cuti_per_pengajuan' => static::intVal($this->request->input('max_cuti_per_pengajuan')),
            'max_sakit_per_pengajuan' => static::intVal($this->request->input('max_sakit_per_pengajuan')),
            'max_dinas_per_pengajuan' => static::intVal($this->request->input('max_dinas_per_pengajuan')),
            // point_telat & point_pulang_awal adalah setting mati dan tidak
            // lagi ditulis: poin telat/pulang awal mengikuti tier progresif
            // (denda_tier_*/point_tier_*). Kolomnya dipertahankan di database.
            'point_alpa' => max(0, static::intVal($this->request->input('point_alpa'))),
            // Pengurang poin guru yang masuk tapi tidak absen pulang. 0 = sekolah
            // tidak menerapkan aturan ini; cron membaca nilai ini dan melewat
            // seluruh langkahnya bila 0. Batas atas 100 cuma penjaga salah ketik
            // (satu digit_extra membuat poin setahun guru anjlok drastis).
            'point_lupa_pulang' => max(0, min(100, static::intVal($this->request->input('point_lupa_pulang')))),
            'denda_alpha_per_hari' => max(0, static::intVal($this->request->input('denda_alpha_per_hari'))),
            // Denda siswa: alpha (tidak masuk tanpa keterangan) dan bolos (masuk
            // tanpa absen pulang). 0 = tidak ditagih. Nominal negatif akan membuat
            // total bulanan siswa berkurang, jadi dipangkas di sisi server.
            'denda_alpha_siswa_per_hari' => max(0, static::intVal($this->request->input('denda_alpha_siswa_per_hari'))),
            'denda_bolos_siswa_per_hari' => max(0, static::intVal($this->request->input('denda_bolos_siswa_per_hari'))),
            'max_denda_siswa_bulan' => max(0.0, static::floatVal($this->request->input('max_denda_siswa_bulan'))),

            // New Point Fields
            'point_hadir' => static::intVal($this->request->input('point_hadir')),
            'point_izin' => static::intVal($this->request->input('point_izin')),
            'point_sakit' => static::intVal($this->request->input('point_sakit')),
            'point_cuti' => static::intVal($this->request->input('point_cuti')),

            'grace_period' => max(0, static::intVal($this->request->input('grace_period'))),
            'denda_per_point' => max(0.0, static::floatVal($this->request->input('denda_per_point'))),
            'max_denda_bulan' => max(0.0, static::floatVal($this->request->input('max_denda_bulan'))),
            'denda_tier_1' => max(0, static::intVal($this->request->input('denda_tier_1'))),
            'denda_tier_2' => max(0, static::intVal($this->request->input('denda_tier_2'))),
            'denda_tier_3' => max(0, static::intVal($this->request->input('denda_tier_3'))),
            'point_tier_1' => max(0, static::intVal($this->request->input('point_tier_1') ?: 1)),
            'point_tier_2' => max(0, static::intVal($this->request->input('point_tier_2') ?: 2)),
            'point_tier_3' => max(0, static::intVal($this->request->input('point_tier_3') ?: 5)),
            'reward_point_tier_1' => max(0, static::intVal($this->request->input('reward_point_tier_1') ?: 1)),
            'reward_point_tier_2' => max(0, static::intVal($this->request->input('reward_point_tier_2') ?: 1)),
            'reward_point_tier_3' => max(0, static::intVal($this->request->input('reward_point_tier_3') ?: 2)),
            'reward_cap_menit' => max(0, static::intVal($this->request->input('reward_cap_menit') ?: 30)),
            // denda_per_menit & denda_pulang_awal SENGAJA tidak ikut ditulis lagi.
            // Keduanya tidak punya input di /settings dan tidak pernah dipakai
            // perhitungan mana pun — tarif yang berlaku adalah denda_tier_1/2/3
            // (lihat AttendancePenaltyService::calculatePenalty). Dulu keduanya
            // masih ada di $data dengan fallback ?: 1000, sehingga setiap
            // penyimpanan /settings diam-diam menimpanya jadi 1000 walau
            // tidak ada yang mengubah. Kolomnya sengaja dibiarkan di database
            // supaya data lama tidak rusak.
            // Notification Settings
            'telegram_bot_token' => $this->request->input('telegram_bot_token'),
            'telegram_chat_id' => $this->request->input('telegram_chat_id'),
            'wa_gateway_url' => $this->request->input('wa_gateway_url') ?: 'https://api.fonnte.com/send',
            'wa_token' => $this->request->input('wa_token'),
            'wa_target_number' => $this->request->input('wa_target_number'),
            // Gateway WhatsApp OpenWA. Default 'off' supaya instalasi lama yang
            // tidak menyentuhnya tidak tiba-tiba menembak gateway baru.
            'wa_gateway_mode' => $this->normalizeWaModeInput(),
            'wa_base_url' => trim(static::strVal($this->request->input('wa_base_url') ?? '')),
            'wa_api_key' => trim(static::strVal($this->request->input('wa_api_key') ?? '')),
            'wa_session_name' => trim(static::strVal($this->request->input('wa_session_name') ?? '')),
            // Standar SMA — persentase kehadiran minimum
            'min_kehadiran_persen' => static::floatVal($this->request->input('min_kehadiran_persen') ?: 90),
            'alert_kehadiran_enabled' => $this->request->input('alert_kehadiran_enabled') ? 1 : 0,
            // Tidak ada form control bernama ini, jadi getPost() selalu null dan
            // nilainya lama ditulis 0 di setiap penyimpanan — yang membuat cron
            // kehadiran rendah mati permanen tanpa cara menghidupkannya lagi.
            // Sekalian disinkronkan dari checkbox yang benar-benar ada di form.
            'notif_kehadiran_rendah' => $this->kehadiranRendahFromRequest(),
            // WFH Settings
            'wfh_enabled' => $this->request->input('wfh_enabled') ? 1 : 0,
            'wfh_mulai' => $this->request->input('wfh_mulai') ?: '08:00:00',
            'wfh_selesai' => $this->request->input('wfh_selesai') ?: '16:00:00',
            'wfh_max_per_bulan' => static::intVal($this->request->input('wfh_max_per_bulan') ?: 5),
            'wfh_wajib_wajah' => $this->request->input('wfh_wajib_wajah') ? 1 : 0,
            // Syarat jurnal sebelum absen pulang (checkbox)
            'wajib_jurnal_sebelum_pulang' => $this->request->input('wajib_jurnal_sebelum_pulang') ? 1 : 0,
            // Jurnal harus tervalidasi (hanya berlaku bila syarat jurnal di atas aktif)
            'wajib_jurnal_tervalidasi_sebelum_pulang' => $this->request->input('wajib_jurnal_tervalidasi_sebelum_pulang') ? 1 : 0,
            // Syarat tugas piket selesai sebelum absen pulang (opt-in)
            'wajib_piket_sebelum_pulang' => $this->request->input('wajib_piket_sebelum_pulang') ? 1 : 0,
            'piket_mode_sanksi' => $this->request->input('piket_mode_sanksi') === 'peringatan' ? 'peringatan' : 'blokir',
            // Lembur
            'point_lembur_per_jam' => max(0, static::intVal($this->request->input('point_lembur_per_jam') ?: 5)),
            // Jam operasional scanner QR siswa (scan masuk di luar jendela ditolak)
            'qr_scan_aktif' => $this->request->input('qr_scan_aktif') ? 1 : 0,
            'qr_scan_mulai' => $this->normalizeScanTime($this->request->input('qr_scan_mulai'), '05:30:00'),
            'qr_scan_selesai' => $this->normalizeScanTime($this->request->input('qr_scan_selesai'), '18:00:00'),
            // Biometric Face Match
            'face_threshold' => static::floatVal($this->request->input('face_threshold') ?: 0.72),
            'face_match_mode' => $this->request->input('face_match_mode') ?: 'ai_match',
            // Google OAuth Integration
            'google_client_id' => trim(static::strVal($this->request->input('google_client_id') ?? '')),
            'google_client_secret' => trim(static::strVal($this->request->input('google_client_secret') ?? '')),
            'google_login_enabled' => $this->request->input('google_login_enabled') ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        // URL gateway WA adalah tujuan request bertoken dari server: tolak
        // skema asing dan alamat metadata/link-local (SSRF). Gateway lokal
        // (localhost/LAN untuk OpenWA self-hosted) tetap diizinkan.
        foreach (['wa_gateway_url', 'wa_base_url'] as $fieldUrl) {
            $nilaiUrl = trim(static::strVal($data[$fieldUrl]));
            if ($nilaiUrl !== '' && ! UrlGuard::isSafeGatewayUrl($nilaiUrl)) {
                return $this->respond(false, 'URL gateway WhatsApp tidak valid atau mengarah ke alamat metadata internal. Gunakan URL http/https gateway yang sah.');
            }
        }

        // Token kiosk: kolomnya write-only (nilainya tidak pernah ditampilkan ke
        // form, lihat Views/admin/presensi/setting.php). Karena field-nya ikut
        // terkirim dengan nilai kosong setiap kali form disimpan, "kosong" tidak
        // boleh berarti "hapus" — kalau ya, setiap penyimpanan lain diam-diam
        // membuka kembali /scanner untuk umum. Mengosongkan sekarang harus lewat
        // checkbox khusus.
        $hapusToken = $this->request->input('qr_kiosk_token_hapus') !== null;
        $tokenBaru = substr(trim(static::strVal($this->request->input('qr_kiosk_token') ?? '')), 0, 64);

        if ($hapusToken && $tokenBaru !== '') {
            return $this->respond(false, 'Pilih salah satu: ganti token kiosk, atau hapus token kiosk.');
        }

        if ($tokenBaru !== '' && strlen($tokenBaru) < 16) {
            return $this->respond(false, 'Token kiosk minimal 16 karakter agar tidak mudah ditebak. Gunakan tombol Buat Token di form untuk membuat token acak yang aman.');
        }

        if ($tokenBaru !== '' && ! preg_match('/^[A-Za-z0-9\-_]+$/', $tokenBaru)) {
            return $this->respond(false, 'Token kiosk hanya boleh huruf, angka, dash, underscore (maks 64).');
        }

        if ($hapusToken) {
            $data['qr_kiosk_token'] = null;
        } elseif ($tokenBaru !== '') {
            $data['qr_kiosk_token'] = $tokenBaru;
        }
        // Keduanya kosong & tidak dicentang → tidak dihapus dari $data? Tidak:
        // key-nya belum pernah ada, jadi kolom lama tidak tersentuh.

        // Jaga-jaga nilai numerik dan teks: kalau field tidak ikut terkirim di
        // POST, jangan menimpanya dengan 0 atau string kosong.
        //
        // Tanpa ini, satu POST parsial (curl, integrasi lain, atau form yang
        // gagal load sebagian) akan meng-nol-kan semua tarif sekaligus — termasuk
        // denda_tier_1/2/3, grace_period, dan radius_meter. Denda keterlambatan
        // yang tadinya Rp 100/200/500 per menit diam-diam jadi nol, padahal
        // _setting_ baru saja disimpan dengan "sukses".
        //
        // Sejak blok ini ada, kolom teks ikut dijaga dengan alasan yang sama:
        // telegram_bot_token, wa_token dan google_client_secret diambil mentah
        // dari POST, jadi POST parsial menghapus kredensial itu tanpa pernah
        // ada yang meminta. Form /settings mengirim kesemuanya (satu <form>),
        // jadi mengisi kolom lalu menghapus isinya secara sadar tetap bekerja
        // seperti sebelumnya — yang dibedakan hanya "tidak terkirim" vs "kosong".
        //
        // Checkbox TIDAK ikut daftar ini: memang sudah benar 0 saat tidak dicentang.
        foreach ([
            'radius_meter', 'max_izin_hari', 'max_cuti_hari', 'max_sakit_hari',
            'max_izin_per_pengajuan', 'max_cuti_per_pengajuan',
            'max_sakit_per_pengajuan', 'max_dinas_per_pengajuan',
            'point_alpa', 'point_lupa_pulang',
            'point_hadir', 'point_izin', 'point_sakit', 'point_cuti',
            'denda_alpha_per_hari', 'grace_period', 'denda_per_point', 'max_denda_bulan',
            'denda_alpha_siswa_per_hari', 'denda_bolos_siswa_per_hari', 'max_denda_siswa_bulan',
            'denda_tier_1', 'denda_tier_2', 'denda_tier_3',
            'wfh_max_per_bulan', 'point_lembur_per_jam',
            'min_kehadiran_persen', 'face_threshold', 'reward_cap_menit',
            // Teks & kredensial
            'telegram_bot_token', 'telegram_chat_id', 'wa_token', 'wa_target_number',
            'wa_gateway_url', 'wa_base_url', 'wa_api_key', 'wa_session_name',
            'google_client_id', 'google_client_secret', 'face_match_mode',
            'wfh_mulai', 'wfh_selesai',
            'point_tier_1', 'point_tier_2', 'point_tier_3',
            'reward_point_tier_1', 'reward_point_tier_2', 'reward_point_tier_3',
        ] as $kunci) {
            if ($this->request->input($kunci) === null) {
                unset($data[$kunci]); // biarkan nilai lama di database
            }
        }

        // Clamp batas kuota izin di sisi server.
        //
        // Atribut min="1" pada <input type="number"> hanya berlaku di browser;
        // POST langsung (curl, form lama, integrasi) bisa mengirim angka
        // negatif atau teks. Semuanya tanpa exception berakhir sebagai
        // `$batas > 0` bernilai false di IzinKuotaService — artinya batas
        // MATI SENYAP tanpa pesan apa pun. Kuota 3 hari/tahun yang diam-diam
        // berubah jadi "tanpa batas" adalah kegagalan bisnis, bukan
        // preferensi yang bisa dibiarkan lewat UI saja.
        //
        // 0 tetap sah sebagai "tanpa batas" untuk jenis yang memang tidak
        // -shelf consumed sebagai hak (dinas), tapi tidak boleh negatif.
        foreach ([
            'max_izin_hari', 'max_cuti_hari', 'max_sakit_hari',
            'max_izin_per_pengajuan', 'max_cuti_per_pengajuan',
            'max_sakit_per_pengajuan', 'max_dinas_per_pengajuan',
        ] as $kunci) {
            if (! array_key_exists($kunci, $data)) {
                continue;
            }
            $nilai = static::intVal($data[$kunci]);
            $data[$kunci] = max(0, min(365, $nilai));
        }

        // kuota_hari_kerja sudah diproses di atas sebagai checkbox; di sini
        // hanya dijaga tetap 0/1 kalau form mengirim nilai aneh.

        // Sama untuk kolom gateway OpenWA: form lama / tab lain yang tidak
        // mengirimnya harus tidak menghapus konfigurasi yang sudah tersimpan.
        foreach (['wa_gateway_mode', 'wa_base_url', 'wa_api_key', 'wa_session_name'] as $kunci) {
            if ($this->request->input($kunci) === null) {
                unset($data[$kunci]);
            }
        }

        $jadwalRaw = $this->request->input('jadwal');
        $jadwalData = is_array($jadwalRaw) ? $jadwalRaw : [];
        $jadwalData1 = is_array($jadwalData[1] ?? null) ? $jadwalData[1] : [];
        if ($this->request->input('jam_masuk')) {
            $data['jam_masuk'] = $this->request->input('jam_masuk');
        } elseif (! empty($jadwalData1['jam_masuk'])) {
            $data['jam_masuk'] = $jadwalData1['jam_masuk'];
        }
        if ($this->request->input('jam_pulang')) {
            $data['jam_pulang'] = $this->request->input('jam_pulang');
        } elseif (! empty($jadwalData1['jam_pulang'])) {
            $data['jam_pulang'] = $jadwalData1['jam_pulang'];
        }

        // Jendela scan harus kronologis (tak dukung overnight)
        if ($data['qr_scan_mulai'] >= $data['qr_scan_selesai']) {
            return $this->respond(false, 'Jam mulai scan harus lebih awal dari jam selesai.');
        }

        $current = $settingModel->first();
        if ($current) {
            $settingModel->where('id', $current->id)->update($data);
        } else {
            $settingModel->newQuery()->insert($data);
        }

        // Catatan keamanan: perubahan token kiosk dicatat, tapi nilainya tidak
        // pernah ditulis ke audit log — tabel audit dibaca banyak orang.
        if (array_key_exists('qr_kiosk_token', $data)) {
            try {
                (new AuditLogModel)->log(
                    'absensi_setting',
                    static::intVal($current->id ?? 0),
                    'UPDATE',
                    null,
                    $this->getUserId(),
                    ['qr_kiosk_token' => '(tersimpan, tidak ditampilkan)'],
                    ['qr_kiosk_token' => $data['qr_kiosk_token'] === null ? '(dikosongkan)' : '(diganti)'],
                    'Perubahan token kiosk endpoint /scanner'
                );
            } catch (\Throwable $ex) {
            }
        }

        $this->flushOpenwaCache();

        // 2. Save Daily Schedule
        // Data posted: jadwal[1][jam_masuk], jadwal[1][jam_pulang], jadwal[1][is_libur]
        // Ini sumber kebenaran status libur mingguan. Setelah ditulis,
        // hari_libur_mingguan diturunkan ulang supaya tidak ada lagi
        // dua tempat yang bisa berbeda pendapat soal "hari ini libur?"
        if ($jadwalData) {
            foreach ($jadwalData as $hari => $val) {
                if (! is_array($val)) {
                    continue;
                }
                // Kolom TIME tidak boleh menerima '': sql_mode sengaja tidak
                // strict di sini (MySQLi Connection men-SRET STRICT_*), jadi ''
                // disimpan sebagai '00:00:00' tanpa error — jadwal jadi "masuk
                // tengah malam" dan semua scan tercatat telat. Kolom yang
                // kosong/rusak dibiarkan seperti adanya; hari libur boleh
                // memang tidak punya jam.
                $mas = AttendancePolicy::pickTime($val['jam_masuk'] ?? null);
                $pul = AttendancePolicy::pickTime($val['jam_pulang'] ?? null);
                $upd = ['is_libur' => isset($val['is_libur']) ? 1 : 0];
                if ($mas !== null && $mas !== '00:00:00') {
                    $upd['jam_masuk'] = $mas;
                }
                if ($pul !== null && $pul !== '00:00:00') {
                    $upd['jam_pulang'] = $pul;
                }
                $db->table('absensi_jadwal_kerja')->where('hari', static::intVal($hari))->update($upd);
            }
        }
        $this->syncWeeklyHolidayFromJadwal($db);

        // Auto-recalculate presensi hari ini mengikuti toleransi & jadwal terbaru
        try {
            $this->doRecalculateDate(date('Y-m-d'));
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::saveSetting] doRecalculateDate error: '.$e->getMessage());
        }

        return $this->respond(true, 'Pengaturan berhasil disimpan');
    }

    /**
     * Sanitasi input hari libur mingguan: hanya nama hari valid (Sun..Sat),
     * gabung koma. Fallback 'Sun' bila kosong/tak valid.
     */
    /**
     * Normalisasi jam HH:MM[:SS] → HH:MM:SS, fallback bila tak valid.
     */
    private function normalizeScanTime(mixed $input, string $fallback): string
    {
        $s = trim(static::strVal($input ?? ''));
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:([0-5]\d))?$/', $s, $m)) {
            return $m[1].':'.$m[2].':'.($m[4] ?? '00');
        }

        return $fallback;
    }

    /**
     * Turunkan absensi_setting.hari_libur_mingguan dari
     * absensi_jadwal_kerja.is_libur (sumber kebenaran tunggal).
     *
     * Dipanggil setiap kali jadwal mingguan disimpan supaya kolom lama —
     * yang masih dibaca sebagian kode lama — tidak pernah menyimpang dan
     * membuat satu hari dianggap libur di satu layar, hari kerja di layar lain.
     */
    /**
     * Nilai untuk kolom `notif_kehadiran_rendah` dari form.
     *
     * Dua sumber, dalam urutan prioritas:
     *   1. Field `notif_kehadiran_rendah` — dipakai kalau suatu saat
     *      form-nya ditambah.
     *   2. Field `alert_kehadiran_enabled` — checkbox yang BENAR-BENAR
     *      ada di form sekarang (Presensi/Setting).
     *
     * Kenapa tidak sekadar `getPost(...) ? 1 : 0`: field yang pertama
     * tidak ada di form mana pun, jadi nilainya selalu null dan checkbox
     * kedua selalu tertimpa 0 setiap kali admin menekan Simpan.
     * Akibatnya CronController::checkKehadiranThreshold() melewati
     * pemeriksaan kehadiran rendah selamanya, tanpa ada UI untuk
     * menghidupkannya kembali.
     */
    private function kehadiranRendahFromRequest(): int
    {
        if ($this->request->input('notif_kehadiran_rendah') !== null) {
            return $this->request->input('notif_kehadiran_rendah') ? 1 : 0;
        }

        return $this->request->input('alert_kehadiran_enabled') ? 1 : 0;
    }

    /**
     * Kanal WhatsApp aktif. Nilai tak dikenal (atau select yang tidak ada
     * di form) diturunkan ke 'off' supaya tidak pernah menembak gateway
     * yang tidak sengaja.
     */
    private function normalizeWaModeInput(): string
    {
        $mode = strtolower(trim(static::strVal($this->request->input('wa_gateway_mode') ?? '')));

        return in_array($mode, ['off', 'openwa', 'fonnte'], true) ? $mode : 'off';
    }

    /**
     * Buang cache resolusi sesi OpenWA.
     *
     * Id sesi di-cache 60 detik supaya setiap notifikasi tidak memanggil
     * GET /sessions. Setelah admin mengganti Base URL / API Key / nama sesi,
     * cache lama bisa menunjuk sesi di gateway yang salah.
     */
    private function flushOpenwaCache(): void
    {
        (new OpenWAService)->flushCache();
    }

    private function syncWeeklyHolidayFromJadwal(Connection $db): void
    {
        try {
            if (! Schema::hasTable('absensi_jadwal_kerja')) {
                return;
            }
            $isoDariNama = ['Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6, 'Sun' => 7];
            $jadwal = [];
            foreach ($db->table('absensi_jadwal_kerja')->select('hari', 'is_libur')->get() as $r) {
                $jadwal[static::intVal($r->hari)] = (static::intVal($r->is_libur) === 1);
            }
            $turunan = [];
            foreach ($isoDariNama as $nama => $iso) {
                if (! empty($jadwal[$iso])) {
                    $turunan[] = $nama;
                }
            }
            $csv = implode(',', $turunan);
            foreach (['absensi_setting', 'pengaturan'] as $tabel) {
                if (Schema::hasTable($tabel) && Schema::hasColumn($tabel, 'hari_libur_mingguan')) {
                    $db->table($tabel)->where('id', 1)->update(['hari_libur_mingguan' => $csv]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::syncWeeklyHolidayFromJadwal] '.$e->getMessage());
        }
    }

    /**
     * Lazy migration kolom penomoran Surat Teguran pada tabel `setting`
     * (lihat migration AddSuratTeguranNomorSetting).
     */
    private function patchSettingNomorTable(): void
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('setting')) {
                return;
            }

            $wanted = [
                'kode_sekolah' => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true, 'default' => SuratNomor::DEFAULT_KODE_SEKOLAH],
                'surat_teguran_format' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true, 'default' => SuratNomor::DEFAULT_FORMAT],
                'surat_teguran_padding' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true, 'default' => SuratNomor::DEFAULT_PADDING],
            ];

            $add = [];
            foreach ($wanted as $col => $def) {
                if (! Schema::hasColumn('setting', $col)) {
                    $add[$col] = $def;
                }
            }
            if ($add !== []) {
                (new SchemaForge)->addColumn('setting', $add);
            }

            SuratNomor::flushCache();
        } catch (\Throwable $e) {
            Log::error('patchSettingNomorTable gagal: '.$e->getMessage());
        }
    }

    private function patchAbsensiJadwalTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_jadwal_kerja')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'hari' => ['type' => 'INT', 'constraint' => 11], // 1=Senin, 7=Minggu
                'jam_masuk' => ['type' => 'TIME', 'default' => '07:30:00'],
                'jam_pulang' => ['type' => 'TIME', 'default' => '15:00:00'],
                'is_libur' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_jadwal_kerja', true);

            // Seed default data
            $data = [];
            for ($i = 1; $i <= 7; $i++) {
                $isLibur = ($i == 7) ? 1 : 0; // Default Minggu libur
                $data[] = [
                    'hari' => $i,
                    'jam_masuk' => '07:30:00',
                    'jam_pulang' => '15:00:00',
                    'is_libur' => $isLibur,
                ];
            }
            $db->table('absensi_jadwal_kerja')->insert($data);
        }
    }
}

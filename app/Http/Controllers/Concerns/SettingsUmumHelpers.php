<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Controllers\Admin\ManualController;
use App\Libraries\SuratNomor;
use App\Libraries\Theme;
use App\Models\AttendanceLocationModel;
use App\Models\AttendanceSettingModel;
use App\Services\OpenWAService;
use App\Support\UrlGuard;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper settings untuk SettingsController (SettingsUmumHelpers).
 */
trait SettingsUmumHelpers
{
    public function index(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            abort(404);
        }

        $user = $this->getUser();
        $settingModel = new AttendanceSettingModel;
        $locationModel = new AttendanceLocationModel;
        $db = DB::connection();

        $absenSetting = $settingModel->first();
        if (! $absenSetting) {
            $settingModel->newQuery()->insert([
                'jam_masuk' => '07:30:00',
                'jam_pulang' => '15:00:00',
                'radius_meter' => 100,
            ]);
            $absenSetting = $settingModel->first();
        }

        $locations = $locationModel->newQuery()->get();
        $jadwal = $db->table('absensi_jadwal_kerja')->orderBy('hari', 'asc')->get();

        SuratNomor::flushCache();

        $appSetting = $this->getSettingRow();
        if (! $appSetting) {
            $appSetting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        $data = [
            'title' => 'Pengaturan & Konfigurasi Sistem',
            'judul' => 'Pengaturan & Konfigurasi Sistem',
            'subjudul' => 'Profil Sekolah & Kebijakan Presensi',
            'user' => $user,
            'setting' => $appSetting,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt' => DB::table('master_smt')->get(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'absenSetting' => $absenSetting,
            'locations' => $locations,
            'jadwal' => $jadwal,
            'theme' => Theme::current(),
            'themePresets' => Theme::presetCards(),
        ];

        return view('admin.presensi.setting', $data);
    }

    public function saveSetting(): mixed
    {
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $input = $this->request->all();

        // Handle ba_waktu transformation
        $ba_waktu = null;
        if (! empty($input['ba_waktu'])) {
            // Usually datetime-local input sends format like '2025-01-01T12:00'
            // We want to store as 'Y-m-d H:i:s'
            try {
                $dt = new \DateTime(static::strVal($input['ba_waktu']));
                $ba_waktu = $dt->format('Y-m-d H:i:s');
            } catch (\Exception $e) {
                // Ignore parsing error or set to null
            }
        }

        // Sanitize phone and postal code
        $telp = isset($input['tlp']) ? preg_replace('/[^0-9]/', '', static::strVal($input['tlp'])) : null;
        $kodepos = isset($input['kode_pos']) ? preg_replace('/[^0-9]/', '', static::strVal($input['kode_pos'])) : null;

        $updateData = [
            'nama_aplikasi' => $input['nama_aplikasi'] ?? '',
            'web' => $input['web'] ?? '',
            'fax' => $input['fax'] ?? '',
            'email' => $input['email'] ?? '',
            'telp' => $telp,
            'kepsek' => $input['kepsek'] ?? '',
            'nip' => $input['nip'] ?? '',
            'proktor' => $input['proktor'] ?? '',
            'nip_proktor' => $input['nip_proktor'] ?? '',
            'tkn_siswa' => $input['tkn_siswa'] ?? '',
            'mode_app' => $input['mode_app'] ?? '',
            'api_key' => $input['api_key'] ?? '',
            'ba_aktif' => $input['ba_aktif'] ?? '0',
            'ba_waktu' => $ba_waktu,
            'jenjang' => $input['jenjang'] ?? '',
            'satuan_pendidikan' => $input['satuan_pendidikan'] ?? '',
            'sekolah' => $input['nama_sekolah'] ?? '',
            'nss' => $input['nss'] ?? '',
            'npsn' => $input['npsn'] ?? '',
            // Penomoran Surat Teguran
            'kode_sekolah' => trim(static::strVal($input['kode_sekolah'] ?? '')),
            'surat_teguran_format' => SuratNomor::sanitizeTemplate(is_scalar($input['surat_teguran_format'] ?? null) ? (string) $input['surat_teguran_format'] : null),
            'surat_teguran_padding' => $this->normalizeTeguranPadding($input['surat_teguran_padding'] ?? null),
            'alamat' => $input['alamat'] ?? '',
            'desa' => $input['desa'] ?? '',
            'kecamatan' => $input['kec'] ?? '',
            'kota' => $input['kota'] ?? '',
            'provinsi' => $input['provinsi'] ?? '',
            'kode_pos' => $kodepos,
            // Notification Settings
            'telegram_bot_token' => $input['telegram_bot_token'] ?? '',
            'telegram_chat_id' => $input['telegram_chat_id'] ?? '',
            'wa_gateway_url' => $input['wa_gateway_url'] ?? '',
            'wa_token' => $input['wa_token'] ?? '',
            'wa_target_number' => $input['wa_target_number'] ?? '',
            'wa_gateway_mode' => $this->normalizeWaMode($input['wa_gateway_mode'] ?? ''),
            'wa_base_url' => trim(static::strVal($input['wa_base_url'] ?? '')),
            'wa_api_key' => trim(static::strVal($input['wa_api_key'] ?? '')),
            'wa_session_name' => trim(static::strVal($input['wa_session_name'] ?? '')),
            // MikroTik Settings
            'mikrotik_host' => $input['mikrotik_host'] ?? '',
            'mikrotik_port' => $input['mikrotik_port'] ?? '8728',
            'mikrotik_user' => $input['mikrotik_user'] ?? '',
            'mikrotik_pass' => $input['mikrotik_pass'] ?? '',
        ];

        // URL gateway adalah tujuan server menembak request bertoken:
        // tolak skema asing dan alamat metadata/link-local (SSRF) sebelum
        // tersimpan. Gateway lokal (localhost/LAN) tetap diizinkan.
        foreach (['wa_gateway_url', 'wa_base_url'] as $fieldUrl) {
            $nilaiUrl = trim(static::strVal($updateData[$fieldUrl]));
            if ($nilaiUrl !== '' && ! UrlGuard::isSafeGatewayUrl($nilaiUrl)) {
                return $this->respond(false, 'URL gateway WhatsApp tidak valid atau mengarah ke alamat metadata internal. Gunakan URL http/https gateway yang sah.');
            }
        }

        // HANYA perbarui field media jika memang ada di input POST (mencegah form profil menghapus path gambar di DB)
        foreach (static::MEDIA_FIELDS as $mf) {
            if (array_key_exists($mf, $input)) {
                $updateData[$mf] = $this->normalizeMediaPath($input[$mf]);
            }
        }

        $updateData = $this->filterExistingSettingFields($updateData);

        $status = $this->updateSettingRow($updateData);
        SuratNomor::flushCache();
        // Base URL / API Key / nama sesi bisa berubah; resolutionsesi OpenWA
        // di-cache 60 detik dan harus tidak menunjuk gateway lama.
        (new OpenWAService)->flushCache();

        // Status sinkronisasi notifikasi ikut dilaporkan, supaya "Gagal" di
        // halaman profil tidak lagi menyembunyikan fakta bahwa kolom Telegram/WA
        // tidak pernah sampai ke absensi_setting yang dibaca NotificationService.
        $syncNotif = 'tidak_ada_perubahan';

        // Sinkronkan kolom notifikasi ke absensi_setting (sumber tunggal yang
        // dibaca NotificationService). SettingsModel::allowedFields TIDAK memuat
        // kolom-kolom ini sehingga tanpa sync ini konfigurasi Telegram/WA dari
        // halaman Profil Sekolah diam-diam tidak tersimpan.
        $notifKeys = [
            'telegram_bot_token', 'telegram_chat_id',
            'wa_gateway_url', 'wa_token', 'wa_target_number',
            'wa_gateway_mode', 'wa_base_url', 'wa_api_key', 'wa_session_name',
            // MikroTik: hanya ada di absensi_setting, bukan di tabel setting
            'mikrotik_host', 'mikrotik_port', 'mikrotik_user', 'mikrotik_pass',
        ];
        $notifData = [];
        foreach ($notifKeys as $k) {
            if (array_key_exists($k, $input)) {
                $v = is_string($input[$k]) ? trim(static::strVal($input[$k])) : $input[$k];
                // Kanal WA disamakan dengan nilai di form: mode tak dikenal
                // turun ke 'off'. Tanpa ini absensi_setting (sumber yang dibaca
                // NotificationService) bisa berisi 'modeAneh' dan menebak
                // gateway mana yang dipakai.
                if ($k === 'wa_gateway_mode') {
                    $v = $this->normalizeWaMode($v);
                }
                $notifData[$k] = $v;
            }
        }
        if ($notifData !== []) {
            try {
                $db = DB::connection();
                if (Schema::hasTable('absensi_setting')) {
                    $sync = [];
                    foreach ($notifData as $k => $v) {
                        if (Schema::hasColumn('absensi_setting', $k)) {
                            $sync[$k] = $v;
                        }
                    }
                    if ($sync !== []) {
                        $mainId = $this->mainAbsensiSettingId($db);
                        if ($mainId > 0) {
                            $db->table('absensi_setting')->where('id', $mainId)->update($sync);
                        } else {
                            $db->table('absensi_setting')->insert($sync);
                        }
                        // Kegagalan tulisan melempar QueryException dan ditangkap
                        // catch di bawah yang menyetel 'gagal'.
                        $syncNotif = 'ok';
                    } else {
                        $syncNotif = 'kolom_tidak_ada';
                    }
                } else {
                    $syncNotif = 'tabel_tidak_ada';
                }
            } catch (\Throwable $e) {
                $syncNotif = 'gagal';
                Log::error('[Settings::saveSetting] sync notifikasi gagal: '.$e->getMessage());
            }
        }

        // Dukung pembaruan grace_period jika dikirim ke endpoint ini
        $graceTersimpan = null;
        $dendaTersimpan = null;
        if (isset($input['grace_period'])) {
            $db = DB::connection();
            $gp = static::intVal($input['grace_period']);
            $mainId = Schema::hasTable('absensi_setting') ? $this->mainAbsensiSettingId($db) : 0;
            if ($mainId > 0) {
                $graceTersimpan = $db->table('absensi_setting')->where('id', $mainId)->update(['grace_period' => $gp]);
            } else {
                $graceTersimpan = false;
                Log::error('[Settings::saveSetting] grace_period tidak disimpan: baris utama absensi_setting tidak ditemukan');
            }

            try {
                (new ManualController)->doRecalculateDate(date('Y-m-d'));
            } catch (\Throwable $e) {
                Log::error('[Settings::saveSetting] doRecalculateDate error: '.$e->getMessage());
            }
        }

        if (isset($input['denda_alpha_per_hari'])) {
            $db = DB::connection();
            $alphaData = [
                'denda_alpha_per_hari' => static::intVal($input['denda_alpha_per_hari']),
            ];
            $mainId = Schema::hasTable('absensi_setting') ? $this->mainAbsensiSettingId($db) : 0;
            if ($mainId > 0) {
                $dendaTersimpan = $db->table('absensi_setting')->where('id', $mainId)->update($alphaData);
            } else {
                $dendaTersimpan = false;
                Log::error('[Settings::saveSetting] denda_alpha_per_hari tidak disimpan: baris utama absensi_setting tidak ditemukan');
            }
        }

        if (! $status) {
            Log::error('[Settings::saveSetting] updateSetting gagal');
        }

        $pesan = $status
            ? 'Pengaturan disimpan.'
            : 'Pengaturan GAGAL disimpan — data yang tampil di halaman ini belum tersimpan di database.';
        $catatan = [];
        if ($graceTersimpan === false) {
            $catatan[] = 'batas waktu telat (grace period)';
        }
        if ($dendaTersimpan === false) {
            $catatan[] = 'denda Alpha per hari';
        }
        if (in_array($syncNotif, ['gagal', 'tabel_tidak_ada', 'kolom_tidak_ada'], true)) {
            $catatan[] = 'pengaturan notifikasi Telegram/WhatsApp';
        }
        if ($catatan !== []) {
            $pesan .= ' Bagian yang TIDAK tersimpan: '.implode(', ', $catatan).'.';
        }

        return $this->response->json([
            'status' => $status && $catatan === [],
            'message' => $pesan,
            'notifSync' => $syncNotif,
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    /**
     * Baris utama absensi_setting = id terkecil, konvensi yang sama dengan
     * AttendanceSettingModel::first(). Update tanpa WHERE dulu menyapu semua
     * baris, termasuk duplikat sisa migrate yang berjalan ulang.
     */
    private function mainAbsensiSettingId(Connection $db): int
    {
        try {
            $row = $db->table('absensi_setting')->select('id')
                ->orderBy('id', 'asc')->limit(1)->first();

            return static::intVal($row->id ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Simpan preferensi tema tampilan (Theme Customizer).
     */
    public function saveTheme(): mixed
    {
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $input = null;
        if (stripos((string) $this->request->header('Content-Type'), 'application/json') !== false) {
            try {
                $input = $this->request->json()->all();
            } catch (\Throwable $e) {
                $input = null;
            }
        }
        if (! is_array($input)) {
            $input = $this->request->all();
        }

        $preset = strtolower(trim(static::strVal($input['preset'] ?? Theme::DEFAULT_PRESET)));
        if (! in_array($preset, Theme::presetKeys(), true)) {
            return $this->response->json(['status' => false, 'message' => 'Preset tema tidak dikenal']);
        }

        $custom = Theme::normalizeHex(is_scalar($input['custom'] ?? null) ? (string) $input['custom'] : null);
        if ($preset === 'custom' && $custom === null) {
            return $this->response->json(['status' => false, 'message' => 'Warna dasar custom tidak valid']);
        }

        $status = $this->updateSettingRow([
            'theme_preset' => $preset,
            'theme_custom' => $custom,
        ]);

        Theme::flushCache();
        $theme = Theme::resolve($preset, $custom);

        return $this->response->json([
            'status' => (bool) $status,
            'message' => $status ? 'Tema tampilan berhasil disimpan.' : 'Gagal menyimpan tema.',
            'theme' => [
                'preset' => $theme['preset'],
                'custom' => $theme['custom'],
                'label' => $theme['label'],
            ],
        ]);
    }

    /**
     * Buang key yang kolomnya belum tersedia agar update tidak gagal total.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function filterExistingSettingFields(array $data): array
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('setting')) {
                return $data;
            }
            foreach (array_keys($data) as $key) {
                if (! Schema::hasColumn('setting', $key)) {
                    unset($data[$key]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Settings::filterExistingSettingFields] '.$e->getMessage());
        }

        return $data;
    }

    /**
     * Validasi jumlah digit nomor urut (1-6).
     */
    private function normalizeTeguranPadding(mixed $value): int
    {
        $pad = static::intVal($value);
        if ($pad < 1 || $pad > 6) {
            return SuratNomor::DEFAULT_PADDING;
        }

        return $pad;
    }

    /**
     * Kanal WhatsApp aktif hanya boleh salah satu dari tiga nilai.
     * Nilai tak dikenal turunkan ke 'off' — lebih aman daripada menebak
     * dan diam-diam mengirim ke gateway yang tidak diinginkan.
     */
    private function normalizeWaMode(mixed $mode): string
    {
        $mode = strtolower(trim(static::strVal($mode)));

        return in_array($mode, ['off', 'openwa', 'fonnte'], true) ? $mode : 'off';
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\TelegramBotController;
use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Models\NotifChannelConfigModel;
use App\Models\UserNotifikasiModel;
use App\Services\NotificationService;
use App\Services\OpenWAService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk tautan dan konfigurasi notifikasi WhatsApp/Telegram.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class NotifikasiController extends BaseController
{
    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Test Notification (Telegram / WhatsApp)
     */
    public function testNotification(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $channel = static::strVal($this->request->input('channel'));
        $notifService = new NotificationService;

        $message = "✅ <b>UJI COBA NOTIFIKASI</b>\n\n"
                 ."Yth. Bapak/Ibu,\n\n"
                 ."Pesan ini merupakan uji coba pengiriman notifikasi sistem presensi.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i:s');

        $success = false;
        $detail = '';
        if ($channel === 'telegram') {
            // Dukung uji nilai yang sedang diketik (belum disimpan): override kredensial
            // khusus untuk pengiriman tes ini tanpa mengubah konfigurasi tersimpan.
            $tryToken = trim(static::strVal($this->request->input('telegram_bot_token') ?? ''));
            $tryChat = trim(static::strVal($this->request->input('telegram_chat_id') ?? ''));
            if ($tryToken !== '' || $tryChat !== '') {
                $ref = new \ReflectionClass($notifService);
                $prop = $ref->getProperty('setting');
                $prop->setAccessible(true);
                $cfgRaw = $prop->getValue($notifService);
                $cfg = $cfgRaw instanceof \stdClass || $cfgRaw instanceof AttendanceSettingModel ? $cfgRaw : (object) [];
                if ($tryToken !== '') {
                    $cfg->telegram_bot_token = $tryToken;
                }
                if ($tryChat !== '') {
                    $cfg->telegram_chat_id = $tryChat;
                }
                $prop->setValue($notifService, $cfg);
            }
            $success = $notifService->sendTelegram($message);
            if (! $success) {
                $detail = $notifService->lastError !== '' ? $notifService->lastError : 'Periksa konfigurasi.';
            }
        } elseif ($channel === 'whatsapp') {
            // Uji nilai yang sedang diketik (override config tersimpan),
            // sama seperti Telegram di atas. Tanpa ini, test WhatsApp hanya
            // bisa menguji konfigurasi yang SUDAH disimpan.
            $cfg = new \ReflectionClass($notifService);
            $prop = $cfg->getProperty('setting');
            $prop->setAccessible(true);
            $settingsRaw = $prop->getValue($notifService);
            $settings = $settingsRaw instanceof \stdClass || $settingsRaw instanceof AttendanceSettingModel ? $settingsRaw : (object) [];
            foreach ([
                'wa_gateway_mode', 'wa_base_url', 'wa_api_key',
                'wa_session_name', 'wa_target_number',
                'wa_gateway_url', 'wa_token',
            ] as $k) {
                $v = $this->request->input($k);
                if ($v !== null && trim(static::strVal($v)) !== '') {
                    $settings->$k = trim(static::strVal($v));
                }
            }
            $prop->setValue($notifService, $settings);

            // Id sesi OpenWA di-cache 60 detik berdasarkan gateway yang
            // sedang aktif. Kalau test memakai kredensial lain dari yang
            // tersimpan, cache itu bisa menunjuk sesi gateway lama.
            if (($settings->wa_gateway_mode ?? '') === 'openwa') {
                (new OpenWAService)->flushCache();
            }

            $success = $notifService->sendWhatsApp($message);
            if (! $success) {
                $detail = $notifService->lastError !== '' ? $notifService->lastError : 'Periksa konfigurasi gateway.';
            }
        }

        if ($success) {
            return $this->respond(true, "Notifikasi {$channel} berhasil dikirim");
        }

        return $this->respond(false, $detail !== '' ? $detail : "Gagal mengirim {$channel}. Periksa konfigurasi.");
    }

    /**
     * * Daftar akun WhatsApp guru + status gateway OpenWA.
     *
     * Nomor WA Unlike chat Telegram, hanya berstatus "terverifikasi" yang
     * benar-benar menerima kiriman (lihat UserNotifikasiModel::getVerifiedWaNumber).
     * Halaman ini tempat admin mengonfirmasi nomor yang diketik guru.
     */
    public function waLinks(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $linked = [];
        $verifiedCount = 0;
        try {
            $model = new UserNotifikasiModel;
            $linked = $model->getAllWaLinked();
            $verifiedCount = $model->countVerifiedWa();
        } catch (\Throwable $e) {
            Log::error('waLinks gagal: '.$e->getMessage());
            $linked = [];
        }

        // Status gateway untuk diagnosis "WA diam".
        $status = ['ok' => false, 'sessions' => [], 'error' => 'Belum diperiksa.'];
        try {
            $status = (new OpenWAService)->getStatus();
        } catch (\Throwable $e) {
            $status = ['ok' => false, 'sessions' => [], 'error' => $e->getMessage()];
        }

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.whatsapp', [
            'title' => 'Tautan WhatsApp Guru',
            'judul' => 'Tautan WhatsApp Guru',
            'setting' => $setting,
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'linked' => $linked,
            'verifiedCount' => $verifiedCount,
            'status' => $status,
        ]);
    }

    /**
     * Konfirmasi / batalkan nomor WhatsApp seorang guru.
     * POST admin/presensi/wa/verify {user_id, verify: 1|0}
     *
     * Konfirmasi admin adalah syarat aktif: OpenWA tidak bisa membedakan
     * nomor aktif dari nomor salah ketik, jadi satu digit keliru akan
     * membocorkan data absensi ke orang tak dikenal.
     */
    public function waVerifyUser(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $userId = static::intVal($this->request->input('user_id') ?? 0);
        $verify = static::intVal($this->request->input('verify') ?? 1) === 1;

        if ($userId <= 0) {
            return $this->respond(false, 'User tidak valid.');
        }

        try {
            $model = new UserNotifikasiModel;
            if ($model->getWaNumber($userId) === '') {
                return $this->respond(false, 'Nomor WhatsApp guru ini belum diisi.');
            }

            $ok = $verify
                ? $model->verifyWaNumber($userId)
                : $model->unbindWa($userId);

            if (! $ok) {
                return $this->respond(false, 'Gagal menyimpan status.');
            }

            // Endpoint ini mengubah kanal-notifikasi seorang guru, jadi
            // jejaknya harus ada — sama seperti aksi persetujuan izin/koreksi
            // di controller yang sama. Tanpa ini, kalau seorang guru
            // keberatan karena notifikasi teguran tidak sampai, tidak ada
            // bukti siapa yang memutus kanalnya dan kapan.
            $this->auditTautanNotifikasi(
                $verify ? 'verifikasi' : 'nonaktifkan',
                $userId,
                (string) $model->getWaNumber($userId)
            );

            return $this->respond(true, $verify ? 'Nomor dikonfirmasi dan aktif.' : 'Tautan dinonaktifkan.');
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::waVerifyUser] '.$e->getMessage());

            return $this->respond(false, 'Gagal mengubah status nomor WhatsApp — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Catat perubahan kanal notifikasi ke audit_logs.
     *
     * Pemanggil WA sudah pasti admin (isAdmin() dicek di atas), jadi
     * actor_id diambil dari session.
     */
    private function auditTautanNotifikasi(string $aksi, int $userId, string $nomor): void
    {
        try {
            $model = new AuditLogModel;
            $model->log(
                'user_notifikasi',
                $userId,
                'Admin '.$aksi.' kanal WhatsApp notifikasi',
                $userId,
                (int) auth()->id(),
                null,
                null,
                'user_id='.$userId.' nomor='.$nomor
            );
        } catch (\Throwable $e) {
            Log::error('Gagal menulis audit tautan notifikasi: '.$e->getMessage());
        }
    }

    /**
     * Papan kondisi notifikasi.
     *
     * Semua kegagalan notifikasi (cron maupun guru-terawal) selama ini hanya
     * ada di file log di server — tidak ada layar yang menunjukkannya. Admin
     * baru tahu masalahnya saat rekap tidak masuk, atau tidak sama sekali.
     *
     * Halaman ini menyatukan tiga sumber yang sudah ada:
     *   - cron_notifikasi_log    : hasil tiap pengiriman cron
     *   - absensi_pengumuman_harian : hasil DM guru-terawal (tabel ini tadinya
     *     hanya ditulis, tidak pernah dibaca)
     *   - status gateway         : OpenWA + webhook Telegram, live
     */
    public function notifikasiStatus(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();

        // ── pengiriman cron ─────────────────────────────────────────────
        $cron = [];
        $cronGagal = 0;
        if (Schema::hasTable('cron_notifikasi_log')) {
            $cron = $db->table('cron_notifikasi_log')
                ->orderBy('updated_at', 'desc')
                ->limit(30)
                ->get();
            $cronGagal = (int) $db->table('cron_notifikasi_log')
                ->where('terkirim', 0)->count();
        }

        // ── DM guru-terawal ─────────────────────────────────────────────
        $dmGagal = [];
        if (Schema::hasTable('absensi_pengumuman_harian')) {
            $dmGagal = $db->table('absensi_pengumuman_harian')
                ->select('tgl', 'nama_guru', 'dm_terkirim', 'grup_terkirim', 'catatan')
                ->where('dm_terkirim', 0)
                ->orderBy('tgl', 'desc')
                ->limit(15)
                ->get();
        }

        // ── status kanal ────────────────────────────────────────────────
        $wa = ['ok' => false, 'error' => 'Belum diperiksa.'];
        try {
            $wa = (new OpenWAService)->getStatus();
        } catch (\Throwable $e) {
            $wa = ['ok' => false, 'error' => $e->getMessage()];
        }

        $tg = ['ok' => false, 'error' => 'Belum diperiksa.'];
        try {
            $tg = (new NotificationService)->getWebhookInfo();
        } catch (\Throwable $e) {
            $tg = ['ok' => false, 'error' => $e->getMessage()];
        }

        $notif = new NotificationService;

        // ── state channel per jenis ─────────────────────────────────────
        // Supaya admin bisa membedakan "cron GAGAL (gateway)" dari "cron
        // dilewati karena channel dimatikan di notif-config". Tanpa ini,
        // baris Skip di cron.log tidak bisa dikorelasikan dari halaman ini.
        $chModel = new NotifChannelConfigModel;

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.notifikasi-status', [
            'title' => 'Status Notifikasi',
            'judul' => 'Status Notifikasi',
            'setting' => $setting,
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'cron' => $cron,
            'cronGagal' => $cronGagal,
            'dmGagal' => $dmGagal,
            'wa' => $wa,
            'tg' => $tg,
            'waMode' => $notif->waMode(),
            'chConfig' => $chModel->getConfig(),
            'chJenis' => NotifChannelConfigModel::JENIS_LIST,
            'chLabels' => NotifChannelConfigModel::CHANNEL_LABELS,
        ]);
    }

    /**
     * Daftar akun Telegram guru yang tertaut (notifikasi personal).
     */
    public function telegramLinks(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $linked = [];
        try {
            $linked = (new UserNotifikasiModel)->getAllLinked();
        } catch (\Throwable $e) {
            $linked = [];
        }

        // Total guru aktif sebagai pembanding
        $totalGuru = 0;
        try {
            $totalGuru = $db->table('users as u')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)
                ->where('u.active', 1)
                ->count();
        } catch (\Throwable $e) {
        }

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        // Status webhook Telegram untuk diagnosis "bot diam"
        $wh = ['ok' => false, 'error' => 'Belum diperiksa.'];
        $whExpected = '';
        $whSetUrl = '';
        try {
            $notifSvc = new NotificationService;
            $wh = $notifSvc->getWebhookInfo();
            $absenSet = (new AttendanceSettingModel)->first();
            $botToken = trim(static::strVal($absenSet->telegram_bot_token ?? ''));
            if ($botToken !== '') {
                $secret = TelegramBotController::webhookSecret($botToken);
                $whExpected = rtrim(url('/'), '/').'/api/telegram/webhook?secret='.$secret;
                $whSetUrl = 'https://api.telegram.org/bot'.$botToken.'/setWebhook?url='.urlencode($whExpected);
            }
        } catch (\Throwable $e) {
            $wh = ['ok' => false, 'error' => $e->getMessage()];
        }

        return view('admin.presensi.telegram', [
            'title' => 'Tautan Telegram Guru',
            'judul' => 'Tautan Telegram Guru',
            'setting' => $setting,
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'linked' => $linked,
            'totalGuru' => $totalGuru,
            'wh' => $wh,
            'whExpected' => $whExpected,
            'whSetUrl' => $whSetUrl,
        ]);
    }

    /**
     * Lepas tautan Telegram seorang guru (admin).
     */
    public function telegramUnlinkUser(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $userId = static::intVal($this->request->input('user_id') ?? 0);
        if ($userId <= 0) {
            return $this->respond(false, 'User tidak valid');
        }
        try {
            $model = new UserNotifikasiModel;
            $row = $model->getByUserId($userId);

            // Dulu endpoint ini selalu balas "Tautan dilepas" walau tidak
            // ada yang tertaut, jadi admin tidak bisa membedakan "saya
            // mencabut kanal aktif" dari "tidak ada kanal".
            if (! $row || empty($row->telegram_chat_id)) {
                return $this->respond(true, 'Tidak ada tautan Telegram pada akun ini.');
            }

            $chatId = static::strVal($row->telegram_chat_id);
            $model->unbindByChatId($chatId);

            $this->auditTautanNotifikasi('melepas', $userId, $chatId);

            return $this->respond(true, 'Tautan dilepas.');
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::telegramUnlinkUser] '.$e->getMessage());

            return $this->respond(false, 'Gagal melepas tautan — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Kirim pesan tes ke chat personal guru (admin).
     */
    public function telegramTestUser(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $userId = static::intVal($this->request->input('user_id') ?? 0);
        if ($userId <= 0) {
            return $this->respond(false, 'User tidak valid');
        }
        try {
            $ok = (new NotificationService)->notifyUser(
                $userId,
                "✅ <b>UJI COBA NOTIFIKASI</b>\n\nYth. Bapak/Ibu,\n\nAkun Telegram Bapak/Ibu telah tertaut dengan baik dan siap menerima notifikasi.\n\nDikirim pada ".date('d/m/Y H:i'),
                'Uji Coba Notifikasi',
                'Akun Telegram Bapak/Ibu telah tertaut dan siap menerima notifikasi.',
                '',
                false
            );

            return $ok
                ? $this->respond(true, 'Pesan tes terkirim.')
                : $this->respond(false, 'Gagal terkirim. Pastikan akun masih tertaut.');
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::telegramTestUser] '.$e->getMessage());

            return $this->respond(false, 'Gagal mengirim pesan tes — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Halaman pengaturan channel notifikasi per jenis.
     * GET /admin/presensi/notif-config
     */
    public function notifConfig(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $cfgModel = new NotifChannelConfigModel;
        $config = $cfgModel->getConfig();

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.notif_config', [
            'title' => 'Pengaturan Channel Notifikasi',
            'judul' => 'Pengaturan Channel Notifikasi',
            'subjudul' => 'Atur channel mana yang aktif untuk setiap jenis notifikasi',
            'setting' => $setting,
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'config' => $config,
            'jenisList' => NotifChannelConfigModel::JENIS_LIST,
            'channels' => NotifChannelConfigModel::CHANNELS,
            'chLabels' => NotifChannelConfigModel::CHANNEL_LABELS,
        ]);
    }

    /**
     * Simpan konfigurasi channel notifikasi.
     * POST /admin/presensi/notif-config/save
     */
    public function saveNotifConfig(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->statusCode(403)
                ->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405)
                ->json(['status' => false, 'message' => 'Method tidak diizinkan']);
        }

        $raw = $this->request->input('notif') ?? [];
        if (! is_array($raw)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak valid']);
        }

        // Sanitasi: pastikan hanya jenis dan channel yang dikenal yang diproses
        $allowed = array_keys(NotifChannelConfigModel::JENIS_LIST);
        $allowedCh = NotifChannelConfigModel::CHANNELS;
        $clean = [];
        foreach ($raw as $jenis => $channels) {
            if (! in_array($jenis, $allowed, true)) {
                continue;
            }
            if (! is_array($channels)) {
                continue;
            }
            $clean[$jenis] = [];
            foreach ($allowedCh as $ch) {
                // Checkbox yang tidak dicentang tidak dikirim POST sama
                // sekali. Yang menentukan nyala/mati adalah NILAINYA,
                // bukan keberadaan key: isset() selalu true untuk key yang
                // ada, jadi memakai isset() di sini membuat semua channel
                // nyala dan admin tidak pernah bisa mematikan satu pun.
                $clean[$jenis][$ch] = static::intVal($channels[$ch] ?? 0) === 1 ? 1 : 0;
            }
        }

        // Jenis yang tidak ada di POST (mungkin semua checkbox-nya tidak
        // dicentang) tetap perlu di-update agar semua channel = 0
        foreach ($allowed as $jenis) {
            if (! isset($clean[$jenis])) {
                $clean[$jenis] = array_fill_keys($allowedCh, 0);
            }
        }

        $cfgModel = new NotifChannelConfigModel;
        $ok = $cfgModel->saveConfig($clean);

        return $this->response->json([
            'status' => $ok,
            'message' => $ok ? 'Konfigurasi notifikasi berhasil disimpan.' : 'Gagal menyimpan sebagian konfigurasi.',
        ]);
    }

    // ── Surat panggilan orang tua/wali siswa ─────────────────────────
}

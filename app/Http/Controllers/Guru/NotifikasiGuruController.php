<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\KepsekAccessHelpers;
use App\Http\Controllers\Guru\Concerns\ResolveIdGuruHelper;
use App\Http\Controllers\Guru\Concerns\TeguranHelpers;
use App\Libraries\TelegramLink;
use App\Libraries\WhatsAppLink;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Models\UserNotifikasiModel;
use App\Models\WebPushSubscription;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use App\Services\OpenWAService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk notifikasi in-app guru dan tautan Telegram/WhatsApp.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class NotifikasiGuruController extends BaseController
{
    use KepsekAccessHelpers;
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

    public function notifPage(): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $showKepsekMenu = false;
        try {
            $showKepsekMenu = $this->isGuruKepalaSekolah();
        } catch (\Throwable $e) {
            $showKepsekMenu = false;
        }

        $kepsekPendingDinas = 0;
        $kepsekPendingIzin = 0;
        if ($showKepsekMenu) {
            try {
                $db = DB::connection();
                if (Schema::hasTable('absensi_harian')) {
                    $kepsekPendingDinas = (int) $db->table('absensi_harian')->where('status_masuk', 'DINAS_PENDING')->count();
                }
                if (Schema::hasTable('absensi_izin')) {
                    $kepsekPendingIzin = (int) $db->table('absensi_izin')->whereIn('status', LeaveModel::STATUS_PENDING)->count();
                }
            } catch (\Throwable $e) {
                $kepsekPendingDinas = 0;
                $kepsekPendingIzin = 0;
            }
        }

        return view('members.guru.absen_notif', [
            'showKepsekMenu' => $showKepsekMenu,
            'kepsekPendingDinas' => $kepsekPendingDinas,
            'kepsekPendingIzin' => $kepsekPendingIzin,
        ]);
    }

    /**
     * Terbitkan kode tautan Telegram 15 menit + deep-link bot.
     * POST presensi/telegram-link (guru, CSRF seperti endpoint lain).
     */
    public function telegramLink(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }
        $userId = (int) auth()->id();
        try {
            $model = new UserNotifikasiModel;
            $existing = $model->getByUserId($userId);
            if ($existing && ! empty($existing->telegram_chat_id)) {
                return $this->respond(true, 'Telegram sudah tertaut.', ['linked' => true]);
            }
            $token = $model->issueLinkToken($userId);
            if (! $token) {
                return $this->respond(false, 'Gagal membuat kode tautan.');
            }
            $bot = (new NotificationService)->getBotUsername();
            if ($bot === '') {
                return $this->respond(false, 'Bot Telegram belum dikonfigurasi admin.');
            }

            return $this->respond(true, 'Kode tautan dibuat (berlaku 15 menit).', [
                'linked' => false,
                'token' => $token,
                'link' => 'https://t.me/'.$bot.'?start='.$token,
            ]);
        } catch (\Throwable $e) {
            Log::error('[Attendance::buatKodeTautan] '.$e->getMessage());

            return $this->respond(false, 'Gagal membuat kode tautan — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Lepas tautan Telegram akun ini. POST presensi/telegram-unlink.
     */
    public function telegramUnlink(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }
        $userId = (int) auth()->id();
        try {
            $idGuru = $this->resolveIdGuru($userId);
            $ok = TelegramLink::detachFromGuru($idGuru, $userId);

            // detachFromGuru() dulu selalu true; sekarang hasilnya jujur.
            // Melaporkan sukses saat penulisan database gagal berarti guru
            // masih menerima pesan padahal mengira tautannya sudah dicabut.
            if (! $ok) {
                return $this->respond(
                    false,
                    'Gagal melepas tautan. Coba lagi; bila tetap gagal, hubungi admin.'
                );
            }

            return $this->respond(true, 'Tautan Telegram dilepas.');
        } catch (\Throwable $e) {
            Log::error('[Attendance::lepasTautan] '.$e->getMessage());

            return $this->respond(false, 'Gagal melepas tautan — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Simpan ID Telegram yang diketik guru sendiri.
     * Tidak memerlukan webhook bot — cukup chat id yang valid.
     * POST presensi/telegram-set-id {telegram_id: "123456789"}
     */
    public function telegramSetId(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }
        $userId = (int) auth()->id();
        try {
            $idGuru = $this->resolveIdGuru($userId);
            $raw = static::strVal($this->request->input('telegram_id') ?? '');

            if (trim(static::strVal($raw)) === '') {
                TelegramLink::detachFromGuru($idGuru, $userId);

                return $this->respond(true, 'Tautan Telegram dilepas.', ['chat_id' => '']);
            }

            $result = TelegramLink::attachToGuru($idGuru, $userId, $raw);
            if (! $result['ok']) {
                return $this->respond(false, $result['message']);
            }

            return $this->respond(true, $result['message'], ['chat_id' => $result['chat_id']]);
        } catch (\Throwable $e) {
            Log::error('telegramSetId gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyimpan ID Telegram.', null, null, 500);
        }
    }

    /**
     * Status tautan + preferensi notifikasi personal.
     * GET presensi/telegram-prefs.
     */
    public function telegramPrefs(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }
        $userId = (int) auth()->id();
        try {
            $model = new UserNotifikasiModel;
            $row = $model->getByUserId($userId);
            $idGuru = $this->resolveIdGuru($userId);

            return $this->respond(true, 'OK', [
                'linked' => ! empty($row->telegram_chat_id),
                'chat_id' => TelegramLink::chatIdForGuru($idGuru, $userId),
                'prefs' => $model->getPrefs($userId),
            ]);
        } catch (\Throwable $e) {
            Log::error('[Attendance::telegramPrefs] '.$e->getMessage());

            return $this->respond(false, 'Gagal memuat preferensi — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Uji kiriman pesan ke chat Telegram milik guru yang sedang login.
     *
     * Men-benar-benar memanggil Bot API, jadi ini satu-satunya cara memastikan
     * tautan bukan sekadar ada di database tapi juga bisa dikirimi pesan.
     * Endpoint ini TIDAK menghormati preferensi notifikasi — tujuannya diagnosis.
     *
     * POST presensi/telegram-test
     */
    public function telegramTest(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = (int) auth()->id();

        try {
            // Rate limit: 1 request / 20 detik per akun

            if ($this->throttleCheck('tg_test_'.$userId, 1, 20) === false) {
                return $this->respond(false, 'Terlalu sering. Tunggu 20 detik sebelum mengetes lagi.');
            }

            $idGuru = $this->resolveIdGuru($userId);
            $chatId = TelegramLink::chatIdForGuru($idGuru, $userId);

            if ($chatId === '') {
                return $this->respond(false, 'Belum ada ID Telegram tersimpan. Isi kolom ID Telegram di profil terlebih dahulu.', [
                    'stage' => 'belum-taut',
                ]);
            }

            $svc = new NotificationService;

            // Token bot harus ada; tanpa ini mustahil menguji apa pun.
            $setting = (new AttendanceSettingModel)->first();
            if (empty($setting->telegram_bot_token)) {
                return $this->respond(false, 'Bot Token belum diisi admin di Pengaturan → Notifikasi.', [
                    'stage' => 'tanpa-token',
                ]);
            }

            $nama = trim((string) auth()->user()?->nama);
            if ($nama === '') {
                $nama = 'Guru';
            }

            $msg = "✅ <b>UJI COBA NOTIFIKASI TELEGRAM</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.htmlspecialchars($nama, ENT_QUOTES, 'UTF-8')."</b>,\n\n"
                 ."Tautan Telegram Bapak/Ibu telah aktif. Notifikasi denda presensi, surat teguran, dan peringatan tidak hadir akan dikirim melalui chat ini.\n\n"
                 .'• ID percakapan: <code>'.htmlspecialchars($chatId, ENT_QUOTES, 'UTF-8')."</code>\n"
                 .'Dikirim pada '.date('d/m/Y H:i');

            $ok = $svc->sendTelegramTo($chatId, $msg);

            if ($ok) {
                return $this->respond(true, 'Pesan tes terkirim. Cek chat Telegram Anda.', [
                    'stage' => 'terkirim',
                    'chat_id' => $chatId,
                    'bot' => $svc->getBotUsername(),
                ]);
            }

            // Kegagalan selalu accompanied alasan yang bisa ditindaklanjuti.
            $reason = trim(static::strVal($svc->lastError)) !== '' ? $svc->lastError : 'Telegram menolak pengiriman tanpa keterangan.';
            Log::notice('[telegram-test] guru user_id='.$userId.' chat='.$chatId.' gagal: '.$reason);

            return $this->respond(false, $reason, [
                'stage' => 'gagal-kirim',
                'chat_id' => $chatId,
            ], null, 200);
        } catch (\Throwable $e) {
            Log::error('telegramTest gagal: '.$e->getMessage());

            return $this->respond(false, 'Terjadi kesalahan sistem.', null, null, 500);
        }
    }

    /**
     * Simpan preferensi notifikasi personal.
     * POST presensi/telegram-prefs {prefs: {denda, teguran, alpha, kehadiran}}.
     */
    public function telegramPrefsSave(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }
        $userId = (int) auth()->id();
        try {
            $raw = $this->request->input('prefs');
            if (is_string($raw)) {
                $raw = json_decode($raw, true);
            }
            if (! is_array($raw)) {
                return $this->respond(false, 'Format preferensi tidak valid.');
            }
            $prefs = [];
            foreach ($raw as $pk => $pv) {
                $prefs[static::strVal($pk)] = $pv;
            }
            $ok = (new UserNotifikasiModel)->setPrefs($userId, $prefs);

            return $ok
                ? $this->respond(true, 'Preferensi disimpan.')
                : $this->respond(false, 'Gagal menyimpan preferensi.');
        } catch (\Throwable $e) {
            Log::error('[Attendance::simpanTelegramPrefs] '.$e->getMessage());

            return $this->respond(false, 'Gagal menyimpan preferensi — periksa log aplikasi.', null, null, 500);
        }
    }

    // ── WhatsApp personal (OpenWA) ────────────────────────────────────

    /**
     * Simpan / lepas nomor WhatsApp guru.
     * POST presensi/wa-link {wa_number: "081234567890"}  (kosong = lepas)
     *
     * Berbeda dari Telegram tidak ada kode tautan: guru mengetik
     * nomornya sendiri. Nomornya TIDAK langsung aktif — menunggu
     * konfirmasi admin, karena OpenWA membalas sukses untuk nomor
     * format benar yang sebenarnya bukan miliknya, tanpa peringatan.
     */
    public function waLink(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = (int) auth()->id();

        try {
            $idGuru = $this->resolveIdGuru($userId);
            if ($idGuru <= 0) {
                return $this->respond(false, 'Data guru tidak ditemukan.');
            }

            // Kolom tidak terkirim = user menekan "Lepas".
            $raw = $this->request->input('wa_number');
            $raw = $raw === null ? '' : static::strVal($raw);

            $r = WhatsAppLink::attachToGuru($idGuru, $userId, $raw);
            if (! $r['ok']) {
                return $this->respond(false, $r['message']);
            }

            return $this->respond(true, $r['message'], [
                'number' => $r['number'],
                'verified' => $r['number'] !== '' && (new UserNotifikasiModel)->getVerifiedWaNumber($userId) !== '',
            ]);
        } catch (\Throwable $e) {
            Log::error('waLink gagal: '.$e->getMessage());

            return $this->respond(false, 'Terjadi kesalahan sistem.', null, null, 500);
        }
    }

    /**
     * POST presensi/wa-test
     *
     * Rate limited dan hanya jalan bila kanal OpenWA aktif.
     */
    public function waTest(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = (int) auth()->id();

        try {

            if ($this->throttleCheck('wa_test_'.$userId, 1, 20) === false) {
                return $this->respond(false, 'Terlalu sering. Tunggu 20 detik sebelum mengetes lagi.');
            }

            $idGuru = $this->resolveIdGuru($userId);
            $number = WhatsAppLink::numberForGuru($idGuru, $userId);

            if ($number === '') {
                return $this->respond(false, 'Belum ada nomor WhatsApp tersimpan. Isi kolomnya di halaman Notifikasi terlebih dahulu.', [
                    'stage' => 'belum-taut',
                ]);
            }

            $svc = new NotificationService;
            if ($svc->waMode() !== 'openwa') {
                return $this->respond(false, 'Gateway WhatsApp belum diaktifkan admin di Pengaturan → Notifikasi.', [
                    'stage' => 'kanal-off',
                ]);
            }

            // Nomor yang belum dikonfirmasi admin tetap boleh diuji: ini
            // justru gunanya, supaya guru memastikan nomornya benar sebelum
            // dinonaktifkan. Pesan tes tidak memuat data absensi pribadi.
            $nama = trim((string) (auth()->user()->nama ?? '')) ?: 'Guru';
            $msg = "✅ <b>UJI COBA NOTIFIKASI WHATSAPP</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.htmlspecialchars($nama, ENT_QUOTES, 'UTF-8')."</b>,\n\n"
                 ."Nomor WhatsApp Bapak/Ibu telah benar dan siap menerima notifikasi. Notifikasi denda presensi, surat teguran, dan peringatan tidak hadir akan dikirim melalui nomor ini.\n\n"
                 .'• Nomor WhatsApp: <code>'.htmlspecialchars($number, ENT_QUOTES, 'UTF-8')."</code>\n"
                 .'Dikirim pada '.date('d/m/Y H:i');

            $openwa = new OpenWAService;
            $ok = $openwa->sendText($number, $msg);

            if ($ok) {
                return $this->respond(true, 'Pesan tes terkirim. Cek WhatsApp Anda.', [
                    'stage' => 'terkirim',
                    'number' => $number,
                ]);
            }

            Log::notice('[wa-test] guru user_id='.$userId.' nomor='.$number.' gagal: '.$openwa->lastError);

            return $this->respond(false, $openwa->lastError !== '' ? $openwa->lastError : 'Gateway menolak pengiriman.', [
                'stage' => 'gagal-kirim',
                'number' => $number,
            ], null, 200);
        } catch (\Throwable $e) {
            Log::error('waTest gagal: '.$e->getMessage());

            return $this->respond(false, 'Terjadi kesalahan sistem.', null, null, 500);
        }
    }

    /**
     * Get Notifications API
     * Returns notifications for: leave requests, field duty, corrections, announcements, warnings
     */
    /** Kunci publik VAPID untuk subscribe dari browser guru. */
    public function webPushKey(): mixed
    {
        if (! $this->inGroup(['guru', 'admin'])) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $publicKey = config('webpush.public_key');
        if (! is_string($publicKey) || trim($publicKey) === '') {
            return $this->respond(false, 'Web push belum dikonfigurasi admin (WEBPUSH_PUBLIC_KEY).', null, null, 503);
        }

        return $this->respond(true, 'OK', ['publicKey' => trim($publicKey)]);
    }

    /**
     * Simpan langganan push browser perangkat ini.
     * POST presensi/webpush/subscribe {endpoint, keys:{p256dh, auth}}
     */
    public function webPushSubscribe(): mixed
    {
        if (! $this->inGroup(['guru', 'admin'])) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $endpoint = trim(static::strVal($this->request->input('endpoint')));
        $p256dh = trim(static::strVal($this->request->input('keys.p256dh')));
        $auth = trim(static::strVal($this->request->input('keys.auth')));

        $parts = parse_url($endpoint);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $lokalDev = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        if (($scheme !== 'https' && ! $lokalDev) || $host === '' || strlen($endpoint) > 2000) {
            return $this->respond(false, 'Endpoint push tidak valid.');
        }
        if ($p256dh === '' || strlen($p256dh) > 500 || $auth === '' || strlen($auth) > 200) {
            return $this->respond(false, 'Kunci langganan push tidak lengkap.');
        }

        $sub = WebPushSubscription::query()
            ->where('endpoint_hash', hash('sha256', $endpoint))
            ->first() ?? new WebPushSubscription;
        $sub->user_id = (int) $this->getUserId();
        $sub->endpoint = $endpoint;
        $sub->endpoint_hash = hash('sha256', $endpoint);
        $sub->p256dh = $p256dh;
        $sub->auth = $auth;
        $sub->user_agent = mb_substr((string) $this->request->userAgent(), 0, 500);
        $sub->save();

        return $this->respond(true, 'Notifikasi browser diaktifkan untuk perangkat ini.');
    }

    /** Cabut langganan push browser perangkat ini. */
    public function webPushUnsubscribe(): mixed
    {
        if (! $this->inGroup(['guru', 'admin'])) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $endpoint = trim(static::strVal($this->request->input('endpoint')));
        if ($endpoint !== '') {
            WebPushSubscription::query()
                ->where('user_id', (int) $this->getUserId())
                ->where('endpoint_hash', hash('sha256', $endpoint))
                ->delete();
        }

        return $this->respond(true, 'Langganan notifikasi browser dicabut.');
    }

    /** Uji pengiriman push ke perangkat yang sedang dipakai. */
    public function webPushTest(): mixed
    {
        if (! $this->inGroup(['guru', 'admin'])) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = (int) $this->getUserId();
        if ($this->throttleCheck('webpush_test_'.$userId, 1, 20) === false) {
            return $this->respond(false, 'Terlalu sering. Tunggu 20 detik sebelum mengetes lagi.');
        }

        $svc = new NotificationService;
        $sent = $svc->sendWebPushToUser($userId, 'Tes Notifikasi Browser', 'Notifikasi push browser berfungsi.', ['url' => 'presensi']);
        if ($sent > 0) {
            return $this->respond(true, 'Notifikasi tes terkirim ke '.$sent.' perangkat.');
        }

        return $this->respond(false, $svc->lastError !== '' ? $svc->lastError : 'Tidak ada langganan browser aktif. Aktifkan dulu dari tombol Notifikasi Browser di profil.');
    }

    public function getNotifications(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        try {
            $userId = auth()->id();
            $db = DB::connection();
            $notifications = [];

            // 1. Izin/Cuti Status Notifications
            if (Schema::hasTable('absensi_izin')) {
                $permits = $db->table('absensi_izin')
                    ->where('user_id', $userId)
                    ->orderBy('updated_at', 'desc')
                    ->limit(10)
                    ->get();

                foreach ($permits as $permit) {
                    $icon = 'bi-calendar-check-fill';
                    $bgClass = 'bg-blue-soft';
                    $title = '';

                    if ($permit->status === 'approved') {
                        $icon = 'bi-check-circle-fill';
                        $bgClass = 'bg-green-soft';
                        $title = 'Izin Disetujui';
                    } elseif ($permit->status === 'rejected') {
                        $icon = 'bi-x-circle-fill';
                        $bgClass = 'bg-red-soft';
                        $title = 'Izin Ditolak';
                    } else {
                        $title = 'Izin Menunggu Persetujuan';
                    }

                    $notifications[] = [
                        'type' => 'permit',
                        'icon' => $icon,
                        'bgClass' => $bgClass,
                        'title' => $title,
                        'text' => $permit->jenis.' dari '.date('d M', (strtotime(static::strVal($permit->tgl_mulai)) ?: time())).
                            ' - '.date('d M Y', (strtotime(static::strVal($permit->tgl_selesai)) ?: time())),
                        'time' => $this->timeAgo($permit->updated_at ?? $permit->created_at),
                        'status' => $permit->status,
                        'created_at' => $permit->created_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            // 2. Dinas Status Notifications
            $dinasRecords = $db->table('absensi_harian')
                ->where('user_id', $userId)
                ->where('status_masuk', 'LIKE', 'DINAS%')
                ->orderBy('updated_at', 'desc')
                ->limit(10)
                ->get();

            foreach ($dinasRecords as $dinas) {
                $icon = 'bi-geo-alt-fill';
                $bgClass = 'bg-blue-soft';
                $title = '';

                if ($dinas->status_masuk === 'DINAS_APPROVED') {
                    $icon = 'bi-check-circle-fill';
                    $bgClass = 'bg-green-soft';
                    $title = 'Dinas Luar Disetujui';
                } elseif ($dinas->status_masuk === 'DINAS_REJECTED') {
                    $icon = 'bi-x-circle-fill';
                    $bgClass = 'bg-red-soft';
                    $title = 'Dinas Luar Ditolak';
                } else {
                    $title = 'Dinas Luar Menunggu';
                }

                $notifications[] = [
                    'type' => 'dinas',
                    'icon' => $icon,
                    'bgClass' => $bgClass,
                    'title' => $title,
                    'text' => 'Absensi dinas luar pada '.date('d M Y', (strtotime(static::strVal($dinas->tgl)) ?: time())),
                    'time' => $this->timeAgo($dinas->updated_at ?? $dinas->created_at),
                    'status' => $dinas->status_masuk,
                    'created_at' => $dinas->created_at ?? date('Y-m-d H:i:s'),
                ];
            }

            // 3. Correction Status Notifications
            if (Schema::hasTable('absensi_koreksi')) {
                $corrections = $db->table('absensi_koreksi')
                    ->where('user_id', $userId)
                    ->orderBy('updated_at', 'desc')
                    ->limit(10)
                    ->get();

                foreach ($corrections as $corr) {
                    $icon = 'bi-pencil-square';
                    $bgClass = 'bg-purple-soft';
                    $title = '';

                    if ($corr->status === 'approved') {
                        $icon = 'bi-check-circle-fill';
                        $bgClass = 'bg-green-soft';
                        $title = 'Koreksi Disetujui';
                    } elseif ($corr->status === 'rejected') {
                        $icon = 'bi-x-circle-fill';
                        $bgClass = 'bg-red-soft';
                        $title = 'Koreksi Ditolak';
                    } else {
                        $title = 'Koreksi Menunggu';
                    }

                    $notifications[] = [
                        'type' => 'correction',
                        'icon' => $icon,
                        'bgClass' => $bgClass,
                        'title' => $title,
                        'text' => 'Koreksi '.str_replace('_', ' ', $corr->field_name).': '.
                            ($corr->admin_note ?? $corr->reason),
                        'time' => $this->timeAgo($corr->updated_at ?? $corr->created_at),
                        'status' => $corr->status,
                        'created_at' => $corr->created_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            $setting = $this->settingModel->first();
            $todayDate = date('Y-m-d');
            $today = $todayDate; // Restore $today variable for usage below
            $startOfMonth = date('Y-m-01');

            // A. Consecutive Absence Check (Check last 14 days)
            $mapRecent = [];
            $recs = $db->table('absensi_harian')
                ->where('user_id', $userId)
                ->where('tgl', '>=', date('Y-m-d', strtotime('-14 days')))
                ->get();
            foreach ($recs as $r) {
                $mapRecent[$r->tgl] = true;
            }

            $consecutiveAbsent = 0;
            // Check backward from yesterday to avoid crying about today if not yet checked in
            // Or check from today if it's already past check-in time? Let's check from yesterday to be safe/fair.
            // Actually user request implies current state. Let's check from TODAY if jamming > jam_pulang or check yesterday.
            // Safest is checking from yesterday backwards.
            for ($i = 0; $i < 14; $i++) {
                // Should we count today? If user hasn't checked in yet today, it counts as absent if we check today.
                // Let's assume we check up to yesterday for consecutive alerts to be fair.
                // UNLESS it's already night time.
                // Let's stick to $i=0 means TODAY.
                $d = date('Y-m-d', strtotime("-{$i} days"));

                // If today, and it's still morning, don't count as absent yet.
                if ($d == $todayDate && date('H:i') < ($setting->jam_pulang ?? '15:00')) {
                    continue;
                }

                // Skip hari libur (mingguan + jadwal sekolah + kalender).
                if (AttendancePolicy::isLibur($d)) {
                    continue;
                }

                if (! isset($mapRecent[$d])) {
                    $consecutiveAbsent++;
                } else {
                    // Stop if attended
                    break;
                }
            }

            if ($consecutiveAbsent >= 7) {
                $notifications[] = [
                    'type' => 'warning_severe',
                    'icon' => 'bi-exclamation-octagon-fill',
                    'bgClass' => 'bg-red-soft',
                    'title' => 'Peringatan Keras',
                    'text' => "Anda tidak hadir selama {$consecutiveAbsent} hari kerja berturut-turut. Mohon hubungi admin.",
                    'time' => 'Penting',
                    'status' => 'danger',
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            } elseif ($consecutiveAbsent >= 3) {
                $notifications[] = [
                    'type' => 'warning',
                    'icon' => 'bi-exclamation-triangle-fill',
                    'bgClass' => 'bg-orange-soft',
                    'title' => 'Peringatan Absensi',
                    'text' => "Anda tidak hadir {$consecutiveAbsent} hari kerja berturut-turut.",
                    'time' => 'Perhatian',
                    'status' => 'warning',
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            }

            // B. Monthly Accumulation Check
            $statsRecs = $db->table('absensi_harian')
                ->where('user_id', $userId)
                ->where('tgl', '>=', $startOfMonth)
                ->where('tgl', '<=', $todayDate) // Up to today
                ->get();

            $totalHadirBulanIni = count($statsRecs);
            $lateCount = 0;
            $hadirEfektifBulanIni = 0;
            foreach ($statsRecs as $s) {
                if ($s->status_masuk === 'LATE') {
                    $lateCount++;
                }
                // ALPHA/ALPA BUKAN kehadiran — jangan dihitung hadir
                if (! in_array($s->status_masuk ?? '', ['ALPHA', 'ALPA'], true)) {
                    $hadirEfektifBulanIni++;
                }
            }

            // Calculate Effective Working Days in this month so far
            $effectiveDays = 0;
            $startTs = (strtotime(static::strVal($startOfMonth)) ?: time());
            $endTs = strtotime(static::strVal($todayDate));
            // If today is not over (before jam pulang), maybe exclude today from effective days for fair calculation?
            // Let's include today for simplicity.

            while ($startTs <= $endTs) {
                $checkD = date('Y-m-d', $startTs);

                if (! AttendancePolicy::isLibur($checkD)) {
                    $effectiveDays++;
                }
                $startTs = (strtotime('+1 day', $startTs) ?: time());
            }

            $totalAbsentMonth = $effectiveDays - $hadirEfektifBulanIni;
            // Adjustment: If today is effective day but user hasn't clocked in yet (and it's morning),
            // effectiveDays counted it, totalHadir didn't. So absent++.
            // But if it's morning, we shouldn't scold them yet.
            // Let's reduce 1 absent day if today is effective AND time < jam_pulang AND user not present yet.
            if (! isset($mapRecent[$todayDate]) && date('H:i') < ($setting->jam_pulang ?? '15:00')) {
                if (! AttendancePolicy::isLibur($todayDate)) {
                    $totalAbsentMonth = max(0, $totalAbsentMonth - 1);
                }
            }

            // B2. Surat teguran resmi milik guru ini (sumber kebenaran: tabel resmi).
            // Ditampilkan apa pun hasil hitungan kasar di atas supaya guru yang
            // mendapatkan surat pasti melihat & bisa mengunduhnya.
            $bandLevel = 0;
            if ($totalAbsentMonth >= 10) {
                $bandLevel = 10;
            } elseif ($totalAbsentMonth >= 7) {
                $bandLevel = 7;
            } elseif ($totalAbsentMonth >= 3) {
                $bandLevel = 3;
            }

            try {
                $idGuruNotif = 0;
                if (Schema::hasTable('master_guru')) {
                    $grow = $db->table('master_guru')->select('id_guru')
                        ->where('id_user', $userId)->first();
                    if ($grow) {
                        $idGuruNotif = static::intVal($grow->id_guru ?? 0);
                    }
                }
                if ($idGuruNotif > 0 && Schema::hasTable('absensi_surat_teguran')) {
                    $blnIni = (int) date('n');
                    $thnIni = (int) date('Y');
                    $namaBulanPendek = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
                    $namaBulanPenuh = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];
                    $levelMap = [
                        10 => ['type' => 'warning_month_10', 'bgClass' => 'bg-red-soft', 'status' => 'danger', 'romawi' => 'III'],
                        7 => ['type' => 'warning_month_7', 'bgClass' => 'bg-orange-soft', 'status' => 'warning', 'romawi' => 'II'],
                        3 => ['type' => 'warning_month_3', 'bgClass' => 'bg-yellow-soft', 'status' => 'warning', 'romawi' => 'I'],
                    ];
                    $letters = $db->table('absensi_surat_teguran')
                        ->where('id_guru', $idGuruNotif)
                        ->where('tahun', $thnIni)
                        ->orderBy('bulan', 'desc')->orderBy('level', 'desc')
                        ->limit(3)->get();
                    foreach ($letters as $lt) {
                        $lvl = static::intVal($lt->level ?? 0);
                        if (! isset($levelMap[$lvl])) {
                            continue;
                        }

                        // Abaikan surat yang sudah dibatalkan
                        if (($lt->status ?? 'aktif') === 'dibatalkan') {
                            continue;
                        }

                        $blnSurat = (int) ($lt->bulan ?? $blnIni);
                        if ($lvl === $bandLevel && $blnSurat === $blnIni) {
                            $bandLevel = 0; // sudah diwakili surat resmi bulan ini
                        }
                        $meta = $levelMap[$lvl];
                        $blnLbl = $namaBulanPendek[$blnSurat] ?? '';
                        $periode = ($namaBulanPenuh[$blnSurat] ?? '').' '.$thnIni;

                        // Periksa alpha terkini untuk mendeteksi apakah izin disetujui retroaktif
                        $alphaSurat = $this->alphaForLetterPeriod(static::intVal($userId), $blnSurat, $thnIni, $setting);
                        if ($alphaSurat <= 0) {
                            // Jika alpha sudah 0 (izin resmi disetujui setelah surat terbit),
                            // otomatis tandai surat sebagai dibatalkan di DB agar arsip rapi
                            try {
                                if (Schema::hasColumn('absensi_surat_teguran', 'status')) {
                                    $db->table('absensi_surat_teguran')
                                        ->where('id', $lt->id)
                                        ->update([
                                            'status' => 'dibatalkan',
                                            'keterangan_batal' => 'Izin/dispensasi resmi disetujui',
                                        ]);
                                }
                            } catch (\Throwable $e) {
                            }

                            continue;
                        }

                        // Gunakan snapshot jumlah_alpha dari database agar angka konsisten dan berkekuatan tetap
                        $displayAlpha = static::intVal($lt->jumlah_alpha ?? 0);
                        if ($displayAlpha <= 0) {
                            $displayAlpha = max($lvl, $alphaSurat);
                        }

                        $notifications[] = [
                            'type' => $meta['type'],
                            'icon' => 'bi-file-earmark-pdf-fill',
                            'bgClass' => $meta['bgClass'],
                            'title' => "Teguran Tingkat {$meta['romawi']} ({$blnLbl})",
                            'text' => "{$displayAlpha} hari tidak hadir • {$periode}",
                            'time' => ($blnSurat === $blnIni) ? 'Bulan ini' : "{$blnLbl} {$thnIni}",
                            'status' => $meta['status'],
                            'action_label' => 'Unduh PDF',
                            'action_url' => url('presensi/surat/'.static::intVal($lt->id ?? 0)),
                            'action_icon' => 'bi-file-earmark-pdf-fill',
                            'created_at' => date('Y-m-d H:i:s'),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                // Surat resmi gagal dimuat — lanjut ke notifikasi hitungan kasar
            }

            // Fallback: hitungan kasar bila belum ada surat resmi selevel bulan ini
            if ($bandLevel >= 10) {
                $notifications[] = [
                    'type' => 'warning_month_10',
                    'icon' => 'bi-file-earmark-pdf-fill',
                    'bgClass' => 'bg-red-soft',
                    'title' => 'Surat Teguran (10 Hari)',
                    'text' => "Absensi Anda mencapai {$totalAbsentMonth} hari tidak hadir bulan ini.",
                    'time' => 'Bulan ini',
                    'status' => 'danger',
                    'action_label' => 'Unduh PDF',
                    'action_url' => url('presensi/download-teguran/10'),
                    'action_icon' => 'bi-file-earmark-pdf-fill',
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            } elseif ($bandLevel >= 7) {
                $notifications[] = [
                    'type' => 'warning_month_7',
                    'icon' => 'bi-file-earmark-pdf-fill',
                    'bgClass' => 'bg-orange-soft',
                    'title' => 'Surat Teguran (7 Hari)',
                    'text' => "Absensi Anda mencapai {$totalAbsentMonth} hari tidak hadir bulan ini.",
                    'time' => 'Bulan ini',
                    'status' => 'warning',
                    'action_label' => 'Unduh PDF',
                    'action_url' => url('presensi/download-teguran/7'),
                    'action_icon' => 'bi-file-earmark-pdf-fill',
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            } elseif ($bandLevel >= 3) {
                $notifications[] = [
                    'type' => 'warning_month_3',
                    'icon' => 'bi-file-earmark-pdf-fill',
                    'bgClass' => 'bg-yellow-soft',
                    'title' => 'Surat Teguran (3 Hari)',
                    'text' => "Absensi Anda mencapai {$totalAbsentMonth} hari tidak hadir bulan ini.",
                    'time' => 'Bulan ini',
                    'status' => 'warning',
                    'action_label' => 'Unduh PDF',
                    'action_url' => url('presensi/download-teguran/3'),
                    'action_icon' => 'bi-file-earmark-pdf-fill',
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            }

            // C. Late Warning (e.g. > 5 times a month)
            if ($lateCount >= 5) {
                $notifications[] = [
                    'type' => 'warning_late',
                    'icon' => 'bi-alarm-fill',
                    'bgClass' => 'bg-yellow-soft',
                    'title' => 'Sering Terlambat',
                    'text' => "Anda tercatat terlambat {$lateCount} kali bulan ini. Harap perbaiki ketepatan waktu.",
                    'time' => 'Bulan ini',
                    'status' => 'warning',
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            }

            // 5. Upcoming Holidays/Announcements from hari libur
            if (Schema::hasTable('absensi_hari_libur')) {
                $upcomingHolidays = $db->table('absensi_hari_libur')
                    ->where('tanggal', '>=', $today)
                    ->where('tanggal', '<=', date('Y-m-d', strtotime('+30 days')))
                    ->orderBy('tanggal', 'asc')
                    ->limit(5)
                    ->get();

                foreach ($upcomingHolidays as $holiday) {
                    $notifications[] = [
                        'type' => 'announcement',
                        'icon' => 'bi-calendar-event',
                        'bgClass' => 'bg-blue-soft',
                        'title' => 'Hari Libur',
                        'text' => $holiday->keterangan.' - '.date('d M Y', (strtotime(static::strVal($holiday->tanggal)) ?: time())),
                        'time' => $this->timeAgo($holiday->tanggal),
                        'status' => 'info',
                        'created_at' => $holiday->tanggal,
                    ];
                }
            }

            // Sort all notifications by created_at DESC
            usort($notifications, function ($a, $b) {
                return strtotime(static::strVal($b['created_at'])) - strtotime(static::strVal($a['created_at']));
            });

            // Limit to 50 most recent
            $notifications = array_slice($notifications, 0, 50);

            return $this->respond(true, 'Notifications fetched', $notifications);

        } catch (\Throwable $e) {
            Log::error('Get Notifications Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal mengambil notifikasi', null, null, 500);
        }
    }

    /**
     * Helper to convert datetime to "time ago" format
     */
    private function timeAgo(mixed $datetime): string
    {
        if (! $datetime) {
            return 'Baru saja';
        }

        $timestamp = (strtotime(static::strVal($datetime)) ?: time());
        $diff = time() - $timestamp;

        if ($diff < 60) {
            return 'Baru saja';
        } elseif ($diff < 3600) {
            $mins = floor($diff / 60);

            return $mins.' menit yang lalu';
        } elseif ($diff < 86400) {
            $hours = floor($diff / 3600);

            return $hours.' jam yang lalu';
        } elseif ($diff < 604800) {
            $days = floor($diff / 86400);

            return $days.' hari yang lalu';
        } elseif ($diff < 2592000) {
            $weeks = floor($diff / 604800);

            return $weeks.' minggu yang lalu';
        } else {
            return date('d M Y', $timestamp);
        }
    }

    /**
     * Ambil preferensi notifikasi personal guru saat ini (JSON untuk AJAX).
     * GET /presensi/notif/prefs
     */
    public function getNotifPrefs(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->response->statusCode(403)
                ->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $userId = (int) (auth()->id() ?? 0);
        if ($userId <= 0) {
            return $this->response->statusCode(401)
                ->json(['status' => false, 'message' => 'Sesi tidak valid']);
        }

        try {
            $model = new UserNotifikasiModel;
            $prefs = $model->getPrefs($userId);

            return $this->response->json(['status' => true, 'prefs' => $prefs]);
        } catch (\Throwable $e) {
            Log::error('[NotifPrefs] getNotifPrefs gagal: '.$e->getMessage());

            return $this->response->statusCode(500)
                ->json(['status' => false, 'message' => 'Gagal memuat preferensi']);
        }
    }

    /**
     * Simpan preferensi notifikasi personal guru (AJAX).
     * POST /presensi/notif/prefs/save
     *
     * Body POST: prefs[denda]=1, prefs[teguran]=0, dst.
     * Hanya kunci yang ada di PREF_DEFAULTS yang diproses;
     * kunci asing diabaikan.
     */
    public function saveNotifPrefs(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->response->statusCode(403)
                ->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405)
                ->json(['status' => false, 'message' => 'Method tidak diizinkan']);
        }

        $userId = (int) (auth()->id() ?? 0);
        if ($userId <= 0) {
            return $this->response->statusCode(401)
                ->json(['status' => false, 'message' => 'Sesi tidak valid']);
        }

        $raw = $this->request->input('prefs') ?? [];
        if (! is_array($raw)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak valid']);
        }

        // Sanitasi: hanya kunci dari PREF_DEFAULTS yang diizinkan
        $allowed = array_keys(UserNotifikasiModel::PREF_DEFAULTS);
        $clean = [];
        foreach ($allowed as $key) {
            // Checkbox yang tidak dicentang tidak dikirim → default false
            $clean[$key] = isset($raw[$key]) && (static::intVal($raw[$key]) === 1 || $raw[$key] === 'on' || $raw[$key] === true);
        }

        try {
            $model = new UserNotifikasiModel;
            $ok = $model->setPrefs($userId, $clean);

            return $this->response->json([
                'status' => $ok,
                'message' => $ok
                    ? 'Preferensi notifikasi berhasil disimpan.'
                    : 'Gagal menyimpan preferensi.',
                'prefs' => $ok ? $clean : [],
            ]);
        } catch (\Throwable $e) {
            Log::error('[NotifPrefs] saveNotifPrefs gagal: '.$e->getMessage());

            return $this->response->statusCode(500)
                ->json(['status' => false, 'message' => 'Gagal menyimpan — periksa log aplikasi.']);
        }
    }
}

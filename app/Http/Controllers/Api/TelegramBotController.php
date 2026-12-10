<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceSettingModel;
use App\Models\DashboardModel;
use App\Models\UserNotifikasiModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Bot Telegram dua arah (inbound webhook + perintah personal).
 *
 * Setup sekali (admin):
 *   1. Isi Bot Token di Pengaturan → Notifikasi.
 *   2. Hitung secret: substr(hash_hmac('sha256','telegram-webhook',TOKEN),0,32)
 *      atau panggil GET /api/telegram/setup?key=API_KEY (butuh api_key terisi).
 *   3. Daftarkan webhook ke Telegram:
 *      https://api.telegram.org/bot<TOKEN>/setWebhook?url=<BASE>/api/telegram/webhook?secret=<SECRET>
 *
 * Perintah yang didukung: /start [token] · /rekap · /denda · /lepas · /bantuan
 */
class TelegramBotController extends BaseController
{
    public static function webhookSecret(string $botToken): string
    {
        return substr(hash_hmac('sha256', 'telegram-webhook', $botToken), 0, 32);
    }

    /**
     * Info setup (secret + URL webhook) untuk admin pemegang API key.
     * GET /api/telegram/setup?key=XXX  (atau header X-API-KEY)
     */
    public function setup(): mixed
    {
        $key = $this->extractKey();
        try {
            // Kunci API aplikasi tinggal satu tempat: kolom api_key pada
            // tabel setting (menu Pengaturan), sama seperti yang dipakai
            // endpoint rekap. absensi_setting tidak punya kolom itu, jadi
            // membacanya dari sana selalu berujung 401.
            $setting = (new DashboardModel)->getSettingRow();
        } catch (\Throwable $e) {
            return $this->json(false, 'Koneksi database gagal.', null, 500);
        }

        $expected = trim(static::strVal($setting->api_key ?? ''));
        if ($expected === '') {
            return $this->json(false, 'API key belum dikonfigurasi. Isi api_key di menu Pengaturan.', null, 503);
        }
        if ($key === '' || ! hash_equals($expected, $key)) {
            return $this->json(false, 'API key tidak valid.', null, 401);
        }

        try {
            $absensi = (new AttendanceSettingModel)->first();
        } catch (\Throwable $e) {
            return $this->json(false, 'Koneksi database gagal.', null, 500);
        }

        $botToken = trim(static::strVal($absensi->telegram_bot_token ?? ''));
        if ($botToken === '') {
            return $this->json(false, 'Bot token belum diisi di Pengaturan.', null, 503);
        }
        $secret = $this->webhookSecret($botToken);

        return $this->json(true, 'OK', [
            'secret' => $secret,
            'webhook_url' => rtrim(url('/'), '/').'/api/telegram/webhook?secret='.$secret,
            'bot' => (new NotificationService)->getBotUsername() ?: '(panggil setelah webhook aktif)',
        ]);
    }

    /**
     * Kunci API diterima lewat query (praktis untuk curl) atau header, supaya
     * admin bisa memakainya tanpa menaruh secret di URI yang tercacat di
     * access log.
     */
    private function extractKey(): string
    {
        $key = trim((string) ($this->request->query('key') ?? ''));
        if ($key === '') {
            $key = trim((string) $this->request->header('X-API-KEY'));
        }

        return $key;
    }

    private function json(bool $status, string $message, mixed $data, int $code = 200): JsonResponse
    {
        $body = ['status' => $status, 'message' => $message];
        if ($data !== null) {
            $body['data'] = $data;
        }

        return $this->response->statusCode($code)->json($body);
    }

    /**
     * POST /api/telegram/webhook?secret=XXX  (dipanggil server Telegram)
     */
    public function webhook(): mixed
    {
        try {
            $setting = (new AttendanceSettingModel)->first();
        } catch (\Throwable $e) {
            return $this->response->statusCode(200);
        }
        $botToken = trim(static::strVal($setting->telegram_bot_token ?? ''));
        if ($botToken === '') {
            return $this->response->statusCode(200);
        }
        // Header resmi Telegram (secret_token saat setWebhook) diutamakan;
        // query tetap diterima untuk instalasi lama yang belum memakai header.
        $secret = trim((string) ($this->request->header('X-Telegram-Bot-Api-Secret-Token') ?? ''));
        if ($secret === '') {
            $secret = trim((string) ($this->request->query('secret') ?? ''));
        }
        if ($secret === '' || ! hash_equals($this->webhookSecret($botToken), $secret)) {
            return $this->response->statusCode(403);
        }

        try {
            $update = $this->request->json()->all();
        } catch (\Throwable $e) {
            return $this->response->statusCode(200);
        }
        $message = $update['message'] ?? $update['edited_message'] ?? null;
        if (! is_array($message)) {
            return $this->response->statusCode(200);
        }
        // Payload datang dari jaringan dan bisa berbentuk apa pun: `chat`
        // yang bukan array membuat $message['chat']['id'] melempar TypeError
        // (500) sebelum switch, dan `text` array mencetuskan warning.
        $chat = $message['chat'] ?? null;
        $chatId = is_array($chat) ? $this->teks($chat['id'] ?? null) : '';
        $text = $this->teks($message['text'] ?? null);
        if ($chatId === '' || $text === '' || $text[0] !== '/') {
            return $this->response->statusCode(200);
        }

        $parts = preg_split('/\s+/', $text, 2);
        $command = strtolower(preg_replace('/@.*$/', '', $parts[0] ?? '') ?? '');
        $arg = trim(static::strVal($parts[1] ?? ''));

        $notify = new NotificationService;
        try {
            switch ($command) {
                case '/start':
                    $reply = $this->cmdStart($arg, $chatId);
                    break;
                case '/rekap':
                    $reply = $this->cmdRekap($chatId);
                    break;
                case '/denda':
                    $reply = $this->cmdDenda($chatId);
                    break;
                case '/lepas':
                    $reply = $this->cmdLepas($chatId);
                    break;
                default:
                    $reply = $this->cmdBantuan($chatId);
                    break;
            }
            if ($reply !== '') {
                $notify->sendTelegramTo($chatId, $reply);
            }
        } catch (\Throwable $e) {
            Log::error('[telegram-webhook] '.$e->getMessage());
        }

        // Selalu 200 agar Telegram tidak retry membabi-buta
        return $this->response->statusCode(200);
    }

    private function linkedUser(string $chatId): ?\stdClass
    {
        $model = new UserNotifikasiModel;
        $row = $model->getByChatId($chatId);
        if (! $row) {
            return null;
        }
        try {
            $user = DB::connection()->table('users')->where('id', $row->user_id)->first();

            return ($user && static::intVal($user->active ?? 0) === 1) ? $user : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function displayName(?object $user): string
    {
        if (! $user) {
            return 'Guru';
        }
        $name = trim(static::strVal($user->first_name ?? '').' '.static::strVal($user->last_name ?? ''));

        return $name !== '' ? $name : static::strVal($user->username ?? 'Guru');
    }

    private function cmdStart(string $arg, string $chatId): string
    {
        $model = new UserNotifikasiModel;
        if ($arg === '') {
            $user = $this->linkedUser($chatId);
            if ($user) {
                return "Yth. Bapak/Ibu <b>{$this->displayName($user)}</b>,\n\nAkun Telegram Bapak/Ibu telah tertaut dengan baik. Silakan ketik <b>/bantuan</b> untuk melihat daftar perintah yang tersedia.";
            }

            return "Yth. Bapak/Ibu Guru,\n\nUntuk menautkan akun, silakan buka aplikasi presensi → menu <b>Notifikasi</b> → <b>Tautkan Telegram</b>, lalu ketik ulang perintah /start diikuti kode yang tampil.\n\nContoh: <code>/start abc123</code>";
        }
        $userId = $model->bindChat($arg, $chatId);
        if (! $userId) {
            return 'Kode tautan tidak valid atau telah kedaluwarsa. Mohon buat kode baru melalui aplikasi (menu Notifikasi → Tautkan Telegram).';
        }
        $user = $this->linkedUser($chatId);

        return "✅ <b>AKUN BERHASIL DITAUTKAN</b>\n\nYth. Bapak/Ibu <b>{$this->displayName($user)}</b>,\n\nAkun Telegram Bapak/Ibu telah berhasil ditautkan. Silakan ketik <b>/bantuan</b> untuk melihat daftar perintah yang tersedia.";
    }

    private function cmdLepas(string $chatId): string
    {
        if (! (new UserNotifikasiModel)->unbindByChatId($chatId)) {
            return 'Tautan akun belum berhasil dilepas. Mohon coba lagi beberapa saat kemudian atau hubungi administrator.';
        }

        return 'Tautan akun Bapak/Ibu telah dilepas. Bapak/Ibu tidak akan lagi menerima notifikasi personal melalui Telegram.';
    }

    /**
     * Nilai payload Telegram bisa berbentuk apa pun. Diambil sebagai teks
     * pendek tanpa karakter kontrol (chat id dipakai di log dan query).
     */
    private function teks(mixed $nilai): string
    {
        if (! is_scalar($nilai)) {
            return '';
        }
        $teks = preg_replace('/[\x00-\x1F\x7F]/u', '', static::strVal($nilai)) ?? '';

        return mb_substr(trim(static::strVal($teks)), 0, 64);
    }

    private function cmdBantuan(string $chatId): string
    {
        $user = $this->linkedUser($chatId);
        $sapaan = $user ? $this->displayName($user) : 'Bapak/Ibu Guru';

        return "Yth. Bapak/Ibu <b>{$sapaan}</b>,\n\nBerikut daftar perintah yang tersedia:\n\n"
            ."• <b>/rekap</b> — Rekap presensi hari ini\n"
            ."• <b>/denda</b> — Sisa denda Bapak/Ibu tahun ini\n"
            ."• <b>/lepas</b> — Melepas tautan akun\n"
            .'• <b>/bantuan</b> — Menampilkan panduan ini';
    }

    private function cmdRekap(string $chatId): string
    {
        // Bot Telegram bersifat publik: tanpa memeriksa pengirim, siapa pun
        // yang tahu username bot bisa membaca agregat kehadiran sekolah.
        // Sama seperti /denda, hanya akun tertaut yang boleh meminta rekap.
        $user = $this->linkedUser($chatId);
        if (! $user) {
            return 'Akun Bapak/Ibu belum tertaut. Mohon tautkan terlebih dahulu melalui aplikasi (menu Notifikasi → Tautkan Telegram).';
        }

        try {
            $db = DB::connection();
            $today = date('Y-m-d');
            $row = $db->table('absensi_harian')
                ->selectRaw('COUNT(*) as total,'
                    // "Hadir" mengikuti definisi layar lain (ontime/late/WFH/dinas),
                    // bukan hanya yang tepat waktu — dulu guru yang telat/WFH/dinas
                    // tidak muncul di angka ini sama sekali.
                    .' '.AttendancePolicy::sqlTermHadir('absensi_harian').' as hadir,'
                    ." SUM(CASE WHEN status_masuk = 'LATE' THEN 1 ELSE 0 END) as telat,"
                    ." SUM(CASE WHEN status_masuk IN ('ALPHA','ALPA') THEN 1 ELSE 0 END) as alpha")
                ->where('tgl', $today)
                ->first();

            return "📊 <b>REKAP PRESENSI HARI INI</b>\n\n"
                .'Berikut rekap presensi tanggal <b>'.date('d/m/Y')."</b>:\n\n"
                .'• Hadir: <b>'.static::intVal($row->hadir ?? 0)."</b>\n"
                .'• Terlambat: <b>'.static::intVal($row->telat ?? 0)."</b>\n"
                .'• Tidak hadir tanpa keterangan: <b>'.static::intVal($row->alpha ?? 0)."</b>\n\n"
                .'Demikian rekap presensi kami sampaikan. Terima kasih.';
        } catch (\Throwable $e) {
            return 'Rekap presensi belum berhasil diambil. Mohon coba lagi beberapa saat kemudian.';
        }
    }

    private function cmdDenda(string $chatId): string
    {
        $user = $this->linkedUser($chatId);
        if (! $user) {
            return 'Akun Bapak/Ibu belum tertaut. Mohon tautkan terlebih dahulu melalui aplikasi (menu Notifikasi → Tautkan Telegram).';
        }
        $userId = static::intVal($user->id);
        try {
            $db = DB::connection();
            $year = date('Y');
            $setting = (new AttendanceSettingModel)->first() ?? (object) [];
            $start = $year.'-01-01';
            $end = date('Y-m-d');

            $row = $db->table('absensi_harian')
                ->selectRaw('SUM(COALESCE(denda, 0)) as total')
                ->where('user_id', $userId)
                ->where('tgl', '>=', $start)
                ->where('tgl', '<=', $end)
                ->first();
            $total = static::floatVal($row->total ?? 0);

            $miss = (new AttendancePenaltyService)->missingAlphaFines($userId, $start, $end, $setting, false);
            $total += static::floatVal($miss['total']);

            $bayar = 0.0;
            if (Schema::hasTable('absensi_pembayaran_denda')) {
                $pr = $db->table('absensi_pembayaran_denda')
                    ->selectRaw('SUM(COALESCE(NULLIF(nominal_bayar, 0), total_denda, 0)) as total')
                    ->where('user_id', $userId)
                    ->where('tahun', $year)
                    ->where('status', '!=', 'batal')
                    ->first();
                $bayar = static::floatVal($pr->total ?? 0);
            }

            $sisa = max(0.0, $total - $bayar);
            $fmt = static fn ($v) => 'Rp '.number_format($v, 0, ',', '.');

            return "💰 <b>INFORMASI DENDA PRESENSI</b>\n\n"
                ."Yth. Bapak/Ibu <b>{$this->displayName($user)}</b>,\n\n"
                ."Berikut rincian denda presensi Bapak/Ibu untuk tahun <b>{$year}</b>:\n\n"
                ."• Total denda: <b>{$fmt($total)}</b>\n"
                ."• Telah dibayar: <b>{$fmt($bayar)}</b>\n"
                ."• Sisa denda: <b>{$fmt($sisa)}</b>\n\n"
                .'Apabila terdapat pertanyaan, mohon menghubungi administrator. Terima kasih.';
        } catch (\Throwable $e) {
            return 'Data denda belum berhasil diambil. Mohon coba lagi beberapa saat kemudian.';
        }
    }
}

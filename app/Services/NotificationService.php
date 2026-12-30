<?php

namespace App\Services;

use App\Models\AttendanceSettingModel;
use App\Models\NotifChannelConfigModel;
use App\Models\SettingsModel;
use App\Models\UserNotifikasiModel;
use App\Models\WebPushSubscription;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Layanan notifikasi untuk berbagai kanal (WhatsApp, Telegram, email).
 */
class NotificationService
{
    /**
     * Kolom kredensial notifikasi yang boleh dicari ulang bila baris
     * pengaturan utama kosong. Satu-satunya sumber resmi tetap absensi_setting;
     * nilai di sini hanya daftar kolom yang dicoba.
     */
    private const NOTIFICATION_KEYS = [
        'telegram_bot_token',
        'telegram_chat_id',
        'wa_gateway_url',
        'wa_token',
        'wa_target_number',
        'wa_gateway_mode',
        'wa_base_url',
        'wa_api_key',
        'wa_session_name',
    ];

    protected AttendanceSettingModel|\stdClass $setting;

    /** Pesan error terakhir yang ramah (untuk ditampilkan ke admin). */
    public string $lastError = '';

    /** Jumlah WA langsung ke orang tua yang terkirim pada notifySuratPanggilan terakhir. */
    public int $lastPanggilanOrtuTerkirim = 0;

    // ── Channel config ────────────────────────────────────────────────

    /** Instance model config channel, di-lazy-load satu kali per request. */
    private ?NotifChannelConfigModel $channelConfigModel = null;

    /**
     * Pabrik model channel config (bisa di-override di test).
     */
    protected function channelConfig(): NotifChannelConfigModel
    {
        return $this->channelConfigModel ??= new NotifChannelConfigModel;
    }

    /**
     * Apakah channel tertentu aktif untuk suatu jenis notifikasi?
     *
     * Channel: 'tg_grup' | 'wa_grup' | 'tg_personal' | 'wa_personal'
     * Jenis  : 'keterlambatan' | 'denda' | 'izin' | 'koreksi' | 'alpha' |
     *          'teguran' | 'dinas' | 'guru_terawal' | 'rekap_harian' |
     *          'rekap_denda_mingguan' | 'rekap_denda_bulanan' |
     *          'rekap_bulanan' | 'ucapan_pagi' | 'ucapan_sore' |
     *          'lupa_checkout' | 'kehadiran_rendah' | 'rekap_piket'
     *
     * Fail-open: jenis/channel tidak dikenal → true (agar notifikasi baru
     * yang belum punya baris config tetap terkirim sampai admin mengaturnya).
     */
    public function isChannelEnabled(string $jenis, string $channel): bool
    {
        try {
            return $this->channelConfig()->isEnabled($jenis, $channel);
        } catch (\Throwable $e) {
            Log::error('[Notification] isChannelEnabled gagal: '.$e->getMessage());

            return true; // fail-open
        }
    }

    /**
     * Kirim ke WhatsApp grup hanya bila channel config mengizinkan.
     */
    private function sendWhatsAppGrup(string $jenis, string $message): bool
    {
        if (! $this->isChannelEnabled($jenis, 'wa_grup')) {
            Log::info("[Notification] WA Grup dinonaktifkan untuk jenis '{$jenis}', dilewati.");

            return false;
        }

        return $this->sendWhatsApp($message);
    }

    /**
     * Broadcast ke Telegram grup + WhatsApp grup dengan channel config.
     *
     * Menggantikan notify() untuk semua notify*() yang butuh kontrol per-jenis.
     *
     * Sukses = salah SATU kanal aktif berhasil. Ini yang membuat toggle di
     * /admin/presensi/notif-config bermakna: TG Grup mati + WA Grup nyala +
     * WA terkirim = berhasil, bukan GAGAL. Kegagalan WA tetap dicatat di
     * log supaya Telegram yang mati tidak tertutup.
     *
     * Bila KEDUA kanal grup dimatikan untuk jenis ini, tidak ada yang
     * dikirim dan lastError berisi kata 'dinonaktifkan' (bukan 'GAGAL'):
     * pemanggil cron harus melaporkannya sebagai Skip (HTTP 200), bukan
     * kegagalan. Lihat isGrupDisabled().
     */
    public function isGrupDisabled(string $jenis): bool
    {
        return ! $this->isChannelEnabled($jenis, 'tg_grup')
            && ! $this->isChannelEnabled($jenis, 'wa_grup');
    }

    public function isAllChannelsDisabled(string $jenis): bool
    {
        return ! $this->isChannelEnabled($jenis, 'tg_grup')
            && ! $this->isChannelEnabled($jenis, 'wa_grup')
            && ! $this->isChannelEnabled($jenis, 'tg_personal')
            && ! $this->isChannelEnabled($jenis, 'wa_personal');
    }

    private function notifyGrup(string $jenis, string $message): bool
    {
        if ($this->isGrupDisabled($jenis)) {
            $this->lastError = "Notifikasi jenis '{$jenis}' dinonaktifkan di Pengaturan → Channel Notifikasi (TG Grup + WA Grup mati).";
            Log::info('[Notification] '.$this->lastError.' Dilewati.');

            return false;
        }

        $tgAktif = $this->isChannelEnabled($jenis, 'tg_grup');
        $waAktif = $this->isChannelEnabled($jenis, 'wa_grup');

        $tgSent = false;
        $waSent = false;
        $telegramError = '';
        $waError = '';

        if ($tgAktif) {
            $tgSent = $this->sendTelegram($message);
            $telegramError = $this->lastError;
        }

        if ($waAktif) {
            $waSent = $this->sendWhatsAppGrup($jenis, $message);
            $waError = $this->lastError;
            if (! $waSent && $this->waMode() !== 'off' && $waError !== '') {
                Log::error('[Notification] WA Grup gagal ('.$jenis.'): '.$waError);
            }
        }

        if ($tgSent || $waSent) {
            $this->lastError = '';

            return true;
        }

        // Keduanya gagal (atau kanal yang aktif gagal): laporkan alasan
        // yang pertama tersedia supaya cron mencatatnya dengan jujur.
        $this->lastError = $telegramError !== '' ? $telegramError : $waError;

        return false;
    }

    /**
     * Kirim SATU BERKAS ke grup/channel sekolah.
     *
     * Berbeda dengan notifyGrup() yang mengirim teks, method ini mengirim
     * lampiran (rekap PDF, dsb). Motivasinya sama: admin menekan satu
     * tombol di aplikasi dan dokumennya sampai ke grup tanpa harus
     * mengunduh lalu mengunggah ulang.
     *
     * Hanya kanal grup yang dipakai (tg_grup / wa_grup) — dokumen rekap
     * tidak pernah dikirim ke individual. Filter channel config dihormati
     * supaya pengaturan admin berlaku sama seperti untuk teks: kalau
     * admin mematikan WA Grup untuk jenis ini, dokumen tidak dikirim ke WA
     * meski Telegram aktif.
     *
     * Kegagalan satu kanal tidak membatalkan kanal lain: Telegram dan WA
     * dicoba terpisah dan hasilnya dikembalikan per kanal supaya UI bisa
     * menyebut kanal mana yang gagal.
     *
     * @return array{telegram:bool, whatsapp:bool, telegram_error:string, whatsapp_error:string}
     */
    public function sendDokumenToGrup(
        string $jenis,
        string $filePath,
        string $filename = '',
        string $caption = ''
    ): array {
        $hasil = [
            'telegram' => false,
            'whatsapp' => false,
            'telegram_error' => '',
            'whatsapp_error' => '',
        ];

        // ── Telegram ────────────────────────────────────────────────
        if ($this->isChannelEnabled($jenis, 'tg_grup')) {
            $hasil['telegram'] = $this->sendTelegramDocument($filePath, $filename, $caption);
            $hasil['telegram_error'] = $this->lastError;
        } else {
            $hasil['telegram_error'] = 'Kanal Telegram Grup dimatikan untuk notifikasi jenis ini.';
            Log::info("[Notification] TG Grup dinonaktifkan untuk '{$jenis}', dokumen dilewati.");
        }

        // ── WhatsApp ────────────────────────────────────────────────
        if ($this->isChannelEnabled($jenis, 'wa_grup')) {
            if ($this->waMode() === 'off') {
                $hasil['whatsapp_error'] = 'Kanal WhatsApp sedang dimatikan di Pengaturan.';
            } else {
                $openwa = $this->openwaService();
                $hasil['whatsapp'] = $openwa->sendDocument(
                    $openwa->broadcastChatId(),
                    $filePath,
                    $filename,
                    $caption,
                    'application/pdf'
                );
                $hasil['whatsapp_error'] = $openwa->lastError;
            }
        } else {
            $hasil['whatsapp_error'] = 'Kanal WhatsApp Grup dimatikan untuk notifikasi jenis ini.';
            Log::info("[Notification] WA Grup dinonaktifkan untuk '{$jenis}', dokumen dilewati.");
        }

        return $hasil;
    }

    /**
     * Kirim satu berkas ke chat Telegram tujuan grup.
     *
     * Telegram menerima upload lewat multipart/form-data. Isi file dibaca
     * dari disk dan dikirim sebagai @-field; encode base64 di URL juga
     * diterima tapi multipart tidak membuat payload 33% lebih besar dan
     * tidak terkena batas panjang URL.
     *
     * Bot API menolak file > 50 MB; di sini dijaga lebih ketat supaya
     * error yang muncul bisa ditindaklanjuti admin.
     *
     * Dipisah jadi protected (bukan private) supaya test bisa men-stub
     * lapisan jaringan tanpa memalsukan respons Bot API — sama seperti
     * notifModel() dan openwaService().
     */
    protected function sendTelegramDocument(string $filePath, string $filename = '', string $caption = ''): bool
    {
        $chatId = trim((string) ($this->setting->telegram_chat_id ?? ''));

        if ($chatId === '') {
            $this->lastError = 'Chat ID tujuan kosong.';
            Log::error('[Notification] Dokumen DILEWATI: '.$this->lastError);

            return false;
        }

        return $this->sendTelegramDocumentTo($chatId, $filePath, $filename, $caption);
    }

    /**
     * Kirim berkas ke chat_id tertentu (grup maupun personal).
     */
    public function sendTelegramDocumentTo(string $chatId, string $filePath, string $filename = '', string $caption = ''): bool
    {
        $this->lastError = '';
        $token = trim((string) ($this->setting->telegram_bot_token ?? ''));
        $chatId = trim($chatId);

        if ($token === '' || $chatId === '') {
            $this->lastError = $token === ''
                ? 'Bot Token kosong pada baris absensi_setting id='.($this->setting->id ?? '?').'.'
                : 'Chat ID tujuan kosong.';
            Log::error('[Notification] Dokumen DILEWATI: '.$this->lastError);

            return false;
        }

        if (! is_file($filePath) || ! is_readable($filePath)) {
            $this->lastError = 'Berkas tidak bisa dibaca: '.$filePath;
            Log::error('[Notification] '.$this->lastError);

            return false;
        }

        $isi = file_get_contents($filePath);
        if ($isi === false || $isi === '') {
            $this->lastError = 'Berkas kosong atau gagal dibaca.';

            return false;
        }

        // Batas Bot API adalah 50 MB; sisakan ruang supaya tidak pernah
        // ditolak karena batas yang tidak bisa kita kendalikan.
        $batas = 45 * 1024 * 1024;
        if (strlen($isi) > $batas) {
            $mb = round(strlen($isi) / 1048576, 1);
            $this->lastError = "Berkas terlalu besar untuk Telegram ({$mb} MB, batas {$batas} byte).";
            Log::error('[Notification] '.$this->lastError);

            return false;
        }

        $nama = trim($filename) !== '' ? basename(trim($filename)) : basename($filePath);

        $fields = [
            'chat_id' => $chatId,
        ];
        if (trim($caption) !== '') {
            // Caption ikut parse_mode HTML supaya <b> dan <code> yang
            // dipakai teks notifikasi lain tidak tampil mentah.
            $fields['caption'] = $caption;
            $fields['parse_mode'] = 'HTML';
        }

        try {
            $url = "https://api.telegram.org/bot{$token}/sendDocument";
            $response = Http::attach('document', $isi, $nama, ['Content-Type' => 'application/pdf'])
                ->timeout(60)
                ->post($url, $fields);
            $code = $response->status();
            $body = $response->json();
            if (! is_array($body)) {
                $body = [];
            }
            if (($body['ok'] ?? false) === true) {
                Log::info('[Notification] Dokumen "'.$nama.'" terkirim ke Telegram.');

                return true;
            }
            $this->lastError = $this->translateTelegramError($code, is_scalar($body['description'] ?? null) ? (string) $body['description'] : '');
            Log::error('Telegram sendDocument gagal (HTTP '.$code.'): '.(is_scalar($body['description'] ?? null) ? (string) $body['description'] : 'tanpa keterangan'));

            return false;
        } catch (\Throwable $e) {
            $this->lastError = 'Server tidak bisa menghubungi api.telegram.org ('.$e->getMessage().')';
            Log::error('Telegram sendDocument failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Kirim personal (DM) ke guru dengan filter channel config.
     *
     * Sebelum memanggil notifyUser(), method ini memeriksa apakah kanal
     * personal (tg_personal / wa_personal) masing-masing aktif untuk jenis
     * ini. notifyUser() sendiri masih dipakai karena dia menangani fallback
     * urutan kanal dan preferensi per-guru — kita hanya perlu menyempitkan
     * kanal yang boleh dicoba.
     *
     * Strategi:
     *   1. Kedua kanal personal aktif   → panggil notifyUser() seperti biasa
     *   2. Hanya tg_personal aktif      → coba Telegram saja
     *   3. Hanya wa_personal aktif      → coba WA saja
     *   4. Keduanya mati                → skip DM WA/Telegram; web push tetap dikirim
     *
     * Web push selalu dikirim satu kali per notifikasi personal: lewat
     * notifyUser() bila kedua kanal aktif, atau langsung di sini pada jalur
     * lain.
     *
     * @param  string  $pushTitle  Judul notifikasi browser (teks polos, ditulis pemanggil).
     * @param  string  $pushBody  Ringkasan pendek notifikasi browser (teks polos).
     * @param  bool  $bolehGrup  Diteruskan ke notifyUser(). Hampir semua pemanggil
     *                           di file ini sudah meng-broadcast pesan yang sama
     *                           lewat notifyGrup() — untuk mereka WAJIB false:
     *                           fallback grup akan menduplikasi broadcast dan
     *                           melewati channel config jenis itu (notifyUser
     *                           memakai sendWhatsApp/sendTelegram mentah).
     */
    private function notifyPersonal(
        string $jenis,
        int $userId,
        string $message,
        string $pushTitle,
        string $pushBody,
        string $prefKey = '',
        bool $bolehGrup = true
    ): bool {
        $tgOk = $this->isChannelEnabled($jenis, 'tg_personal');
        $waOk = $this->isChannelEnabled($jenis, 'wa_personal');

        if (! $tgOk && ! $waOk) {
            Log::info("[Notification] Kedua kanal personal dinonaktifkan untuk '{$jenis}', skip DM user {$userId}.");
            // Web push tetap dikirim: kanal ini berdiri sendiri, tidak diatur
            // oleh toggle WA/TG di Channel Notifikasi.
            $this->pushForPersonal($userId, $pushTitle, $pushBody, $prefKey);

            return false;
        }

        if ($tgOk && $waOk) {
            // Kanal lengkap — biarkan notifyUser() memilih urutan normalnya.
            // Web push dikirim di dalam notifyUser() supaya tidak dobel.
            return $this->notifyUser($userId, $message, $pushTitle, $pushBody, $prefKey, $bolehGrup);
        }

        // Salah satu kanal mati — kita perlu sedikit trik:
        // Override personalChannels() tidak elegan; sebagai gantinya kita
        // kirim langsung ke kanal yang masih aktif.
        $model = $this->notifModel();

        // Cek preferensi guru terlebih dahulu
        if ($prefKey !== '') {
            $prefs = $model->getPrefs($userId);
            if (empty($prefs[$prefKey])) {
                $this->lastError = 'Guru mematikan preferensi "'.$prefKey.'".';
                $this->lastChannel = 'preferensi-mati';

                return false;
            }
        }

        // Jalur satu kanal tidak lewat notifyUser(), jadi push dikirim di sini.
        $this->pushForPersonal($userId, $pushTitle, $pushBody, $prefKey);

        if ($waOk) {
            $waNumber = $model->getVerifiedWaNumber($userId);
            if ($waNumber !== '' && $this->waMode() === 'openwa') {
                $openwa = $this->openwaService();
                if ($openwa->sendText($waNumber, $message)) {
                    $this->lastChannel = 'whatsapp';

                    return true;
                }
                $this->lastError = $openwa->lastError;
            }
        }

        if ($tgOk) {
            $row = $model->getByUserId($userId);
            $chatId = (string) ($row->telegram_chat_id ?? '');
            if ($chatId !== '' && $this->sendTelegramTo($chatId, $message)) {
                $this->lastChannel = 'telegram';

                return true;
            }
        }

        // Tidak berhasil — fallback ke grup jika diizinkan
        if ($bolehGrup) {
            if ($this->sendWhatsApp($message) || $this->sendTelegram($message)) {
                $this->lastChannel = 'grup';

                return true;
            }
        }

        $this->lastChannel = 'tidak-terkirim';

        return false;
    }

    /**
     * Kirim satu berkas (mis. PDF surat teguran) ke kanal PERSONAL guru.
     *
     * Berbeda dengan notifyPersonal()/notifyUser() yang mengirim TEKS dan
     * boleh jatuh ke grup, method ini:
     *   - hanya mengirim BERKAS,
     *   - hanya ke personal (WA nomor terverifikasi / chat Telegram guru),
     *   - TANPA fallback grup: dokumen pribadi tidak boleh terekspos ke grup.
     *
     * Urutan kanal: WhatsApp dulu, Telegram bila WA gagal/tak tersedia —
     * sama seperti teks personal. Preferensi guru dan config channel
     * personal (tg_personal / wa_personal) dihormati.
     *
     * @return array{ok:bool, channel:string, error:string} channel:
     *                                                      'whatsapp' | 'telegram' | 'preferensi-mati' | 'tidak-terkirim'
     */
    public function kirimDokumenPersonal(
        string $jenis,
        int $userId,
        string $filePath,
        string $filename = '',
        string $caption = '',
        string $prefKey = ''
    ): array {
        $gagal = static fn (string $channel, string $error) => ['ok' => false, 'channel' => $channel, 'error' => $error];

        $this->lastChannel = '';
        $this->lastError = '';

        if ($userId <= 0) {
            return $gagal('tidak-terkirim', 'user_id tidak valid.');
        }

        if (! is_file($filePath) || ! is_readable($filePath)) {
            $this->lastError = 'Berkas tidak bisa dibaca.';
            $this->lastChannel = 'tidak-terkirim';

            return $gagal('tidak-terkirim', $this->lastError);
        }

        try {
            $model = $this->notifModel();

            if ($prefKey !== '') {
                $prefs = $model->getPrefs($userId);
                if (empty($prefs[$prefKey])) {
                    $this->lastError = 'Guru mematikan preferensi "'.$prefKey.'".';
                    $this->lastChannel = 'preferensi-mati';

                    return $gagal('preferensi-mati', $this->lastError);
                }
            }

            $tgOk = $this->isChannelEnabled($jenis, 'tg_personal');
            $waOk = $this->isChannelEnabled($jenis, 'wa_personal');

            if (! $tgOk && ! $waOk) {
                $this->lastError = "Kedua kanal personal dinonaktifkan untuk '{$jenis}'.";
                $this->lastChannel = 'tidak-terkirim';
                Log::info('[Notification] '.$this->lastError);

                return $gagal('tidak-terkirim', $this->lastError);
            }

            $alasan = [];

            // 1. WhatsApp — kanal utama.
            if ($waOk) {
                $waNumber = $model->getVerifiedWaNumber($userId);
                if ($waNumber !== '' && $this->waMode() === 'openwa') {
                    $openwa = $this->openwaService();
                    if ($openwa->sendDocument($waNumber, $filePath, $filename, $caption, 'application/pdf')) {
                        $this->lastChannel = 'whatsapp';

                        return ['ok' => true, 'channel' => 'whatsapp', 'error' => ''];
                    }
                    $this->lastError = $openwa->lastError;
                    Log::error('[kirimDokumenPersonal] WA gagal, coba Telegram: '.$openwa->lastError);
                    $alasan[] = 'WhatsApp: '.$openwa->lastError;
                } else {
                    $alasan[] = $waNumber === ''
                        ? 'Nomor WA guru belum terverifikasi.'
                        : 'Kanal WhatsApp tidak aktif.';
                }
            } else {
                $alasan[] = 'Kanal WA personal dimatikan di Channel Notifikasi.';
            }

            // 2. Telegram — cadangan.
            if ($tgOk) {
                try {
                    $row = $model->getByUserId($userId);
                    $chatId = (string) ($row->telegram_chat_id ?? '');
                } catch (\Throwable $e) {
                    $chatId = '';
                    Log::error('Gagal membaca chat id Telegram: '.$e->getMessage());
                }
                if ($chatId !== '') {
                    if ($this->sendTelegramDocumentTo($chatId, $filePath, $filename, $caption)) {
                        $this->lastChannel = 'telegram';

                        return ['ok' => true, 'channel' => 'telegram', 'error' => ''];
                    }
                    $alasan[] = 'Telegram: '.($this->lastError !== '' ? $this->lastError : 'ditolak tanpa keterangan');
                } else {
                    $alasan[] = 'Chat Telegram guru belum tertaut (minta guru Start bot dan tautkan).';
                }
            } else {
                $alasan[] = 'Kanal Telegram personal dimatikan di Channel Notifikasi.';
            }

            // Sengaja TANPA fallback grup: dokumen personal tidak boleh
            // terekspos ke grup. Kegagalan dilaporkan apa adanya.
            $this->lastError = implode(' | ', $alasan);
            $this->lastChannel = 'tidak-terkirim';

            return $gagal('tidak-terkirim', $this->lastError);
        } catch (\Throwable $e) {
            Log::error('Kirim dokumen personal gagal: '.$e->getMessage());
            $this->lastChannel = 'tidak-terkirim';

            return $gagal('tidak-terkirim', 'Kesalahan sistem — periksa log aplikasi.');
        }
    }

    public function __construct()
    {
        $model = new AttendanceSettingModel;
        $this->setting = $model->first() ?? (object) [];
        // Baris utama (id terkecil) tetap dipakai untuk semua nilai pengaturan.
        // Hanya kredensial notifikasi yang dicari ulang bila kosong, karena
        // absensi_setting sempat terisi ganda: first() bisa mengambil baris
        // yang semua kolom notifikasinya NULL, sehingga rekap tidak terkirim
        // tanpa satu pun pesan di log.
        foreach (self::NOTIFICATION_KEYS as $k) {
            if (! empty($this->setting->$k)) {
                continue;
            }
            $fallback = $this->findNotificationValue($k);
            if ($fallback !== null) {
                $this->setting->$k = $fallback;
            }
        }
    }

    /**
     * Cari nilai kredensial notifikasi di luar baris pengaturan utama.
     *
     * Urutan sumber:
     *   1. Baris lain di absensi_setting (tabel bisa terisi ganda).
     *   2. Tabel setting — hanya bila kolomnya benar-benar ada. Dulu blok ini
     *      selecting kolom yang tidak pernah ada, jadi tidak pernah berguna.
     *
     * @return string|null null bila tidak ada sumber yang punya nilai
     */
    private function findNotificationValue(string $key): ?string
    {
        foreach (['absensi_setting', 'setting'] as $table) {
            try {
                if (! Schema::hasColumn($table, $key)) {
                    continue;
                }

                $row = DB::table($table)
                    ->select('*')
                    ->whereNotNull($key)
                    ->where($key, '!=', '')
                    ->orderBy('id', 'asc')
                    ->first();

                if ($row !== null) {
                    Log::debug('[Notification] '.$key.' diambil dari fallback tabel '.$table.' (id='.($row->id ?? '?').')');

                    return (string) $row->{$key};
                }
            } catch (\Throwable $e) {
                Log::error('[Notification] Gagal mencari '.$key.' di tabel '.$table.': '.$e->getMessage());
            }
        }

        // Sumber terakhir: config/notifications.php (env, default kosong).
        $cfg = config('notifications.'.$key);

        return is_scalar($cfg) && $cfg !== '' ? (string) $cfg : null;
    }

    public function sendTelegram(string $message): bool
    {
        $this->lastError = '';

        $token = trim((string) ($this->setting->telegram_bot_token ?? ''));
        $chatId = trim((string) ($this->setting->telegram_chat_id ?? ''));

        if ($token === '' || $chatId === '') {
            $this->lastError = $token === ''
                ? 'Bot Token kosong pada baris absensi_setting id='.($this->setting->id ?? '?')
                  .' — isi di Pengaturan > Presensi.'
                : 'Chat ID kosong pada baris absensi_setting id='.($this->setting->id ?? '?')
                  .' — isi di Pengaturan > Presensi.';
            Log::error('[Notification] Pesan DILEWATI, tidak ada kredensial Telegram: '.$this->lastError);

            return false;
        }

        return $this->sendTelegramTo($chatId, $message);
    }

    /**
     * Kirim ke chat_id tertentu (grup maupun personal).
     */
    public function sendTelegramTo(string $chatId, string $message): bool
    {
        $this->lastError = '';
        // Pelindung terakhir terhadap teks harfiah \n dari pemanggil.
        $message = WhatsAppFormatter::benerinLiteral($message);
        $token = trim((string) ($this->setting->telegram_bot_token ?? ''));

        if ($token === '' || $chatId === '') {
            $this->lastError = $token === ''
                ? 'Bot Token kosong pada baris absensi_setting id='.($this->setting->id ?? '?').'.'
                : 'Chat ID tujuan kosong.';
            Log::error('[Notification] Pesan DILEWATI: '.$this->lastError);

            return false;
        }

        try {
            $url = "https://api.telegram.org/bot{$token}/sendMessage";
            $response = Http::asJson()->timeout(10)->post($url, [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
            ]);
            $code = $response->status();
            $body = $response->json();
            if (! is_array($body)) {
                $body = [];
            }
            if (($body['ok'] ?? false) === true) {
                return true;
            }
            $this->lastError = $this->translateTelegramError($code, is_scalar($body['description'] ?? null) ? (string) $body['description'] : '');
            Log::error('Telegram send gagal (HTTP '.$code.'): '.(is_scalar($body['description'] ?? null) ? (string) $body['description'] : 'tanpa keterangan'));

            return false;
        } catch (\Throwable $e) {
            $this->lastError = 'Server tidak bisa menghubungi api.telegram.org ('.$e->getMessage().')';
            Log::error('Telegram notification failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Terjemahkan error Bot API menjadi instruksi yang bisa ditindaklanjuti.
     */
    private function translateTelegramError(int $code, string $description): string
    {
        $d = strtolower($description);
        if ($code === 401 || str_contains($d, 'unauthorized')) {
            return 'Bot Token tidak valid / dicabut. Buat ulang di @BotFather dan simpan ulang.';
        }
        if (str_contains($d, 'chat not found')) {
            return 'Chat ID tidak ditemukan. Grup kemungkinan sudah upgrade ke supergroup sehingga ID berubah (biasanya jadi -100...). Kirim pesan apa pun di grup lalu cek ID terbaru via @getmyid_bot, atau jadikan bot admin grup/channel.';
        }
        if (str_contains($d, 'bot was blocked') || str_contains($d, 'bot was kicked') || $code === 403) {
            return 'Bot diblokir / dikeluarkan / bukan anggota. Untuk user: Start bot dulu. Untuk grup/channel: masukkan bot dan jadikan admin bila perlu.';
        }
        if (str_contains($d, 'not enough rights') || str_contains($d, 'need administrator')) {
            return 'Bot kurang hak akses di grup/channel. Jadikan bot sebagai admin.';
        }
        if (str_contains($d, 'message is too long')) {
            return 'Pesan terlalu panjang untuk satu pengiriman Telegram.';
        }
        if ($description !== '') {
            return 'Telegram menolak (HTTP '.$code.'): '.$description;
        }

        return 'Telegram menolak pengiriman (HTTP '.$code.').';
    }

    /**
     * Pabrik model notifikasi.
     *
     * Dipisah supaya test bisa menyuntikkan model tiruan tanpa harus
     * menyiapkan tabel — logika pemilihan kanal yang diuji tetap yang
     * produksi, bukan versi terpisah.
     */
    protected function notifModel(): UserNotifikasiModel
    {
        return new UserNotifikasiModel;
    }

    /**
     * Pabrik klien OpenWA.
     *
     * Kiriman personal memakai instance sendiri (bukan sendWhatsApp(),
     * yang selalu menembak wa_target_number) karena tujuannya per-guru.
     * Pabriknya dipisah supaya test bisa menyuntikkan stub tanpa jaringan.
     */
    protected function openwaService(): OpenWAService
    {
        return new OpenWAService($this->setting);
    }

    /**
     * Kanal personal dalam urutan prioritas.
     *
     * WhatsAppdicoba lebih dulu, Telegram jadi cadangan. Alasannya: OpenWA
     * berjalan di server sekolah, jadi kanal itu yang paling stabil — tidak
     * bergantung pada token bot Telegram yang bisa dicabut atau kehabisan
     * masa berlaku. Telegram tetap dijaga sebagai jaring pengaman.
     *
     * @return array{ok:bool, kanal:string, alasan:string}|array{whatsapp?:array{nomor:string,aktif:bool,alasan?:string},telegram?:array{nomor:string,aktif:bool,alasan?:string}}
     */
    /** @return array<string, array{nomor: string, aktif: bool, alasan?: string}> */
    public function personalChannels(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $try = [];

        // 1. WhatsApp — kanal utama.
        try {
            $waNumber = $this->notifModel()->getVerifiedWaNumber($userId);
            if ($waNumber !== '') {
                if ($this->waMode() === 'openwa') {
                    $try['whatsapp'] = ['nomor' => $waNumber, 'aktif' => true];
                } else {
                    $try['whatsapp'] = ['nomor' => $waNumber, 'aktif' => false, 'alasan' => 'kanal WhatsApp tidak aktif'];
                }
            }
        } catch (\Throwable $e) {
            Log::error('Gagal membaca nomor WA personal: '.$e->getMessage());
        }

        // 2. Telegram — cadangan.
        try {
            $row = $this->notifModel()->getByUserId($userId);
            $chatId = (string) ($row->telegram_chat_id ?? '');
            if ($chatId !== '') {
                $try['telegram'] = ['nomor' => $chatId, 'aktif' => true];
            }
        } catch (\Throwable $e) {
            Log::error('Gagal membaca chat id Telegram: '.$e->getMessage());
        }

        return $try;
    }

    /**
     * Kirim personal ke kanal tertaut user (hormati preferensi).
     * Tetap kirim broadcast grup via notify() oleh pemanggil bila perlu.
     *
     * Urutan kanal sesuai aturan fallback:
     *   1. Ada WA dan Telegram  → WhatsApp dulu, Telegram kalau WA gagal
     *   2. Hanya WA             → langsung WhatsApp
     *   3. Hanya Telegram       → langsung Telegram
     *   4. Tidak ada keduanya   → grup (bila $bolehGrup)
     *
     * Kalau kanal pertama menolak, method ini mencoba kanal berikutnya —
     * bukan berhenti di kegagalan pertama — supaya notifikasi tidak hilang.
     *
     * Catatan pada kasus 4: pesan yang tadinya pribadi akan ikut terekpos ke
     * grup, jadi seluruh guru bisa membacanya — dan lewat sendTelegram/
     * sendWhatsApp mentah, artinya menembus channel config jenis itu.
     * Karena itu semua notify*() di file ini yang sudah memanggil notifyGrup()
     * lebih dulu untuk pesan yang sama memakai $bolehGrup=false; fallback grup
     * hanya untuk pemanggil luar yang memang tidak punya jalur broadcast
     * sendiri.
     *
     * @param  string  $pushTitle  Judul notifikasi browser (teks polos).
     * @param  string  $pushBody  Ringkasan pendek notifikasi browser (teks polos).
     * @param  bool  $bolehGrup  true = boleh jatuh ke grup saat tidak ada
     *                           kanal personal. False untuk pesan
     *                           diagnostik (tombol "tes kirim") yang tidak
     *                           boleh menyiarkan apa pun ke grup.
     * @return bool true bila terkirim ke kanal personal atau ke grup
     */
    public function notifyUser(int $userId, string $message, string $pushTitle, string $pushBody, string $prefKey = '', bool $bolehGrup = true): bool
    {
        $this->lastChannel = '';

        if ($userId <= 0) {
            return false;
        }

        try {
            $model = $this->notifModel();

            if ($prefKey !== '') {
                $prefs = $model->getPrefs($userId);
                if (empty($prefs[$prefKey])) {
                    $this->lastError = 'Guru mematikan preferensi "'.$prefKey.'".';
                    $this->lastChannel = 'preferensi-mati';

                    return false;
                }
            }

            $alasan = [];

            // Web push (notifikasi browser) ke semua perangkat guru ini.
            // Dikirim lebih dulu dan berdiri sendiri: kegagalan WA/Telegram
            // tidak boleh menghalangi notifikasi browser.
            $this->pushForPersonal($userId, $pushTitle, $pushBody, $prefKey);

            foreach ($this->personalChannels($userId) as $kanal => $info) {
                if (! $info['aktif']) {
                    $alasan[] = ($info['alasan'] ?? ($kanal.' tidak terkonfigurasi'));

                    continue;
                }

                if ($kanal === 'whatsapp') {
                    $openwa = $this->openwaService();
                    if ($openwa->sendText($info['nomor'], $message)) {
                        $this->lastChannel = 'whatsapp';

                        return true;
                    }
                    $this->lastError = $openwa->lastError;
                    Log::error('[notifyUser] WA gagal, coba Telegram: '.$openwa->lastError);
                    $alasan[] = 'WhatsApp: '.$openwa->lastError;

                    continue;
                }

                if ($this->sendTelegramTo($info['nomor'], $message)) {
                    $this->lastChannel = 'telegram';

                    return true;
                }
                $alasan[] = 'Telegram: '.($this->lastError !== '' ? $this->lastError : 'ditolak tanpa keterangan');
                Log::error('[notifyUser] Telegram gagal: '.$this->lastError);
            }

            // Tidak ada kanal personal yang berhasil — atau memang tidak ada.
            if (! $bolehGrup) {
                $this->lastError = $alasan === []
                    ? 'Tidak ada kanal personal yang tertaut.'
                    : implode(' | ', $alasan);
                $this->lastChannel = 'tidak-terkirim';

                return false;
            }

            Log::info('[notifyUser] user '.$userId
                .' tidak punya kanal personal yang berhasil, pesan dialihkan ke grup.');

            $grupWa = $this->sendWhatsApp($message);
            $waErr = $this->lastError;

            if ($grupWa || $this->sendTelegram($message)) {
                $this->lastChannel = 'grup';
                $this->lastError = '';

                return true;
            }

            $this->lastError = implode(' | ', array_filter([
                $alasan === [] ? 'Tidak ada kanal personal yang tertaut.' : implode(' | ', $alasan),
                'WhatsApp grup: '.($waErr !== '' ? $waErr : 'ditolak'),
                'Telegram grup: '.($this->lastError !== '' ? $this->lastError : 'ditolak'),
            ], static fn ($v) => (bool) $v));
            $this->lastChannel = 'tidak-terkirim';

            return false;
        } catch (\Throwable $e) {
            Log::error('Notifikasi personal gagal: '.$e->getMessage());
            $this->lastChannel = 'tidak-terkirim';

            return false;
        }
    }

    /**
     * Kanal yang dipakai kiriman personal terakhir: 'whatsapp' | 'telegram'
     * | 'grup' | 'preferensi-mati' | 'tidak-terkirim' | '' (belum kirim).
     *
     * Dibedakan dari nilai balik bool karena keduanya sama-sama `true`,
     * sementara pemanggil perlu tahu pesan yang gagal terkirim ke DM
     * ternyata sampai sebagai pengumuman grup (lihat GuruTerawalService).
     */
    public string $lastChannel = '';

    /**
     * Username bot (tanpa @), di-cache 24 jam. Dipakai untuk deep-link t.me.
     */
    public function getBotUsername(): string
    {
        $token = $this->setting->telegram_bot_token ?? '';
        if (empty($token)) {
            return '';
        }
        try {
            $cached = Cache::get('tg_bot_username');
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
            $response = Http::timeout(10)->get("https://api.telegram.org/bot{$token}/getMe");
            $body = $response->json();
            if (! is_array($body)) {
                $body = [];
            }
            $resultMe = is_array($body['result'] ?? null) ? $body['result'] : [];
            $username = is_scalar($resultMe['username'] ?? null) ? (string) $resultMe['username'] : '';
            if ($username !== '') {
                Cache::put('tg_bot_username', $username, 86400);
            }

            return $username;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Status webhook dari sisi Telegram (url terdaftar, antrean, error terakhir).
     * Dipakai halaman admin untuk diagnosis "bot diam".
     *
     * @return array{ok: bool, url?: string, pending?: int, last_error?: string, error?: string}
     */
    public function getWebhookInfo(): array
    {
        $token = $this->setting->telegram_bot_token ?? '';
        if (empty($token)) {
            return ['ok' => false, 'error' => 'Bot Token belum diisi.'];
        }
        try {
            $response = Http::timeout(10)->get("https://api.telegram.org/bot{$token}/getWebhookInfo");
            $body = $response->json();
            if (! is_array($body)) {
                $body = [];
            }
            if (($body['ok'] ?? false) !== true) {
                return ['ok' => false, 'error' => 'Token ditolak Telegram: '.(is_scalar($body['description'] ?? null) ? (string) $body['description'] : 'Unauthorized')];
            }
            $r = is_array($body['result'] ?? null) ? $body['result'] : [];
            $err = '';
            if (! empty($r['last_error_message'])) {
                $err = is_scalar($r['last_error_message']) ? (string) $r['last_error_message'] : '';
                if (! empty($r['last_error_date'])) {
                    $err .= ' ('.date('d/m/Y H:i', is_numeric($r['last_error_date']) ? (int) $r['last_error_date'] : 0).')';
                }
            }

            return [
                'ok' => true,
                'url' => is_scalar($r['url'] ?? null) ? (string) $r['url'] : '',
                'pending' => is_numeric($r['pending_update_count'] ?? null) ? (int) $r['pending_update_count'] : 0,
                'last_error' => $err,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Server tidak bisa menghubungi api.telegram.org ('.$e->getMessage().')'];
        }
    }

    /**
     * Kanal WhatsApp aktif: 'off' | 'openwa' | 'fonnte'.
     *
     * Default 'fonnte' bila nilainya kosong, karena sebelum OpenWA ada
     * hanya Fonnte yang dipakai dan kolom mode belum pernah diisi —
     * installations lama tidak boleh kehilangan notifikasi WAnya.
     */
    public function waMode(): string
    {
        $mode = strtolower(trim((string) ($this->setting->wa_gateway_mode ?? '')));
        if ($mode === '') {
            $mode = $this->hasLegacyFonnte() ? 'fonnte' : 'off';
        }

        return in_array($mode, ['off', 'openwa', 'fonnte'], true) ? $mode : 'off';
    }

    private function hasLegacyFonnte(): bool
    {
        return trim((string) ($this->setting->wa_token ?? '')) !== ''
            && trim((string) ($this->setting->wa_target_number ?? '')) !== '';
    }

    /**
     * Kirim ke WhatsApp sesuai kanal aktif di Pengaturan.
     *
     * Mode 'openwa' memakai OpenWAService (session-aware, HTML dikonversi ke
     * markup WhatsApp). Mode 'fonnte' memakai jalur HTTP lama apa adanya.
     * Best-effort: kegagalan tidak pernah dilempar ke pemanggil.
     */
    public function sendWhatsApp(string $message): bool
    {
        $mode = $this->waMode();

        if ($mode === 'off') {
            return false;
        }

        if ($mode === 'openwa') {
            $target = trim((string) ($this->setting->wa_target_number ?? ''));
            if ($target === '') {
                $this->lastError = 'Nomor/grup tujuan WhatsApp belum diisi di Pengaturan > Notifikasi.';
                Log::error('[Notification] WhatsApp DILEWATI: '.$this->lastError);

                return false;
            }
            $openwa = $this->openwaService();
            $ok = $openwa->sendText($target, $message);
            if (! $ok) {
                $this->lastError = $openwa->lastError;
            }

            return $ok;
        }

        return $this->sendFonnte($message);
    }

    /**
     * Kirim WhatsApp ke nomor tertentu (bukan wa_target_number grup).
     * Dipakai untuk pesan langsung ke orang tua siswa. Best-effort.
     */
    public function sendWhatsAppToNumber(string $number, string $message): bool
    {
        $number = trim($number);
        if ($number === '') {
            return false;
        }

        $mode = $this->waMode();
        if ($mode === 'off') {
            return false;
        }

        if ($mode === 'openwa') {
            $openwa = $this->openwaService();
            $ok = $openwa->sendText($number, $message);
            if (! $ok) {
                $this->lastError = $openwa->lastError;
            }

            return $ok;
        }

        return $this->sendFonnte($message, $number);
    }

    /**
     * Kirim notifikasi browser (Web Push/VAPID) ke semua langganan perangkat
     * milik satu pengguna. Langganan yang ditolak permanen (404/410 dari
     * push service) dihapus otomatis. Menghormati preferensi notifikasi
     * pengguna bila $prefKey diberikan. Mengembalikan jumlah langganan
     * yang berhasil dikirimi pesan.
     *
     * @param  array<string, mixed>  $data  Opsi payload: url, tag
     */
    public function sendWebPushToUser(int $userId, string $title, string $body, array $data = [], string $prefKey = ''): int
    {
        if ($userId <= 0 || ! Schema::hasTable('web_push_subscriptions')) {
            return 0;
        }

        if ($prefKey !== '') {
            try {
                $prefs = $this->notifModel()->getPrefs($userId);
                if (empty($prefs[$prefKey])) {
                    return 0;
                }
            } catch (\Throwable $e) {
                Log::error('[Notification] cek preferensi web push gagal: '.$e->getMessage());
            }
        }

        $subs = WebPushSubscription::query()->where('user_id', $userId)->get();
        if ($subs->isEmpty()) {
            return 0;
        }

        $payload = json_encode([
            'title' => $title,
            'body' => $body,
            'url' => isset($data['url']) && is_string($data['url']) && $data['url'] !== '' ? $data['url'] : 'presensi',
            'tag' => isset($data['tag']) && is_string($data['tag']) ? $data['tag'] : null,
        ]);
        if ($payload === false) {
            return 0;
        }

        $svc = new WebPushService;
        $sent = 0;
        foreach ($subs as $sub) {
            try {
                if ($svc->send((string) $sub->endpoint, (string) $sub->p256dh, (string) $sub->auth, $payload)) {
                    $sent++;
                } elseif (in_array($svc->lastStatus, [404, 410], true)) {
                    $sub->delete();
                }
            } catch (\Throwable $e) {
                Log::error('[Notification] web push ke langganan gagal: '.$e->getMessage());
            }
        }

        if ($sent === 0 && $svc->lastError !== '') {
            $this->lastError = $svc->lastError;
        }

        return $sent;
    }

    /**
     * Kirim notifikasi browser (web push) untuk sebuah pesan personal.
     *
     * Judul dan isi adalah teks polos yang ditulis pemanggil (bukan hasil
     * potong pesan HTML Telegram). Bila salah satunya kosong, push dilewati.
     * Best-effort: kegagalan tidak pernah menghentikan pengiriman kanal lain.
     * Preferensi guru tetap dihormati lewat $prefKey.
     */
    private function pushForPersonal(int $userId, string $pushTitle, string $pushBody, string $prefKey = ''): void
    {
        $title = trim($pushTitle);
        $body = trim($pushBody);
        if ($userId <= 0 || $title === '' || $body === '') {
            return;
        }

        try {
            $this->sendWebPushToUser($userId, $title, $body, ['url' => 'presensi'], $prefKey);
        } catch (\Throwable $e) {
            Log::error('[Notification] web push personal gagal: '.$e->getMessage());
        }
    }

    /**
     * Jalur Fonnte yang sudah ada sebelumnya, dipertahankan supaya
     * instalasi yang tidak pindah ke OpenWA tidak ikut rusak.
     */
    private function sendFonnte(string $message, ?string $targetOverride = null): bool
    {
        $url = trim((string) ($this->setting->wa_gateway_url ?? ''));
        $token = trim((string) ($this->setting->wa_token ?? ''));
        $target = $targetOverride !== null && trim($targetOverride) !== ''
            ? trim($targetOverride)
            : trim((string) ($this->setting->wa_target_number ?? ''));

        if ($url === '' || $token === '' || $target === '') {
            $this->lastError = 'Kredensial Fonnte (URL / token / nomor tujuan) belum lengkap.';
            Log::error('[Notification] WhatsApp DILEWATI: '.$this->lastError);

            return false;
        }

        try {
            // Fonnte selalu balas 200 walau isinya menandai gagal.
            $response = Http::withHeaders(['Authorization' => $token])
                ->asJson()
                ->timeout(10)
                ->post($url, [
                    'target' => $target,
                    'message' => WhatsAppFormatter::toWhatsApp($message, false),
                    'countryCode' => '62',
                ]);
            $body = $response->json();
            if (! is_array($body)) {
                $body = [];
            }
            if (($body['status'] ?? false) === true) {
                return true;
            }
            $this->lastError = 'Fonnte menolak: '.(is_scalar($body['reason'] ?? null) ? (string) $body['reason'] : 'tanpa keterangan');
            Log::error('WhatsApp notification failed: '.$this->lastError);

            return false;
        } catch (\Throwable $e) {
            $this->lastError = 'Tidak bisa menghubungi gateway Fonnte ('.$e->getMessage().')';
            Log::error('WhatsApp notification failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Broadcast ke grup/channel Telegram (bila dikonfigurasi) dan WhatsApp.
     *
     * Nilai balik tetap mengikuti Telegram, bukan "kanal mana pun yang
     * berhasil": pemanggil cron memakai nilai ini untuk mencatat apakah
     * notifikasi benar-benar sampai, dan membiarkannya jadi longgar
     * akan menutupi Telegram yang sedang mati.
     *
     * @return bool true bila Telegram menerimanya. $lastError diisi bila gagal
     *              supaya pemanggil (cron) bisa mencatat kegagalan yang jujur.
     */
    public function notify(string $message): bool
    {
        $sent = $this->sendTelegram($message);
        $telegramError = $this->lastError;

        $waSent = $this->sendWhatsApp($message);
        if (! $waSent && $this->waMode() !== 'off' && $this->lastError !== '') {
            // Jangan timpa lastError Telegram — pemanggil membacanya sebagai
            // alasan kegagalan utama.
            Log::error('[Notification] WhatsApp gagal: '.$this->lastError);
        }
        $this->lastError = $telegramError;

        return $sent;
    }

    /**
     * Guru check-in melewati batas toleransi.
     *
     * @param  int|null  $userId  Bila diisi, guru itu juga diberi tahu
     *                            secara personal. Parameter ini pernah ada di
     *                            signature tapi TIDAK pernah dipakai di badan
     *                            method — jadi guru yang telat tidak pernah
     *                            diberi tahu meski pemanggil sudah mengirim
     *                            user_id-nya.
     */
    public function notifyLateCheckin(string $namaGuru, string $jam, int $menitTelat, ?int $userId = null): void
    {
        $msg = "⚠️ <b>KETERLAMBATAN PRESENSI</b>\n\n"
             ."Presensi masuk atas nama <b>{$this->plain($namaGuru)}</b> tercatat pada pukul <b>{$this->plain($jam)}</b>, "
             ."dengan keterlambatan <b>{$menitTelat} menit</b>.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        $this->notifyGrup('keterlambatan', $msg);

        // Personal tidak boleh fallback ke grup: pesan keterlambatan bisa
        // terjadi belasan kali sehari, membanjiri grup.
        if ($userId) {
            $msgPribadi = "⚠️ <b>KETERLAMBATAN PRESENSI</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Kami sampaikan bahwa presensi masuk Bapak/Ibu telah tercatat pada pukul <b>{$this->plain($jam)}</b>, "
                 ."dengan keterlambatan <b>{$menitTelat} menit</b>.\n\n"
                 ."Semoga ke depan kehadiran dapat lebih tepat waktu. Terima kasih atas perhatiannya.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'keterlambatan',
                $userId,
                $msgPribadi,
                'Keterlambatan Presensi',
                "Presensi masuk tercatat pukul {$jam}, terlambat {$menitTelat} menit.",
                'kehadiran',
                false
            );
        }
    }

    public function notifyAlpha(string $namaGuru, int $hariAlpha, string $bulanTahun, ?int $userId = null): void
    {
        $msg = "🔴 <b>TIDAK HADIR TANPA KETERANGAN (ALPA)</b>\n\n"
             ."Berikut kami sampaikan bahwa guru atas nama <b>{$this->plain($namaGuru)}</b> tercatat tidak hadir selama <b>{$hariAlpha} hari</b> pada periode <b>{$this->plain($bulanTahun)}</b> tanpa keterangan.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('alpha', $msg);
        if ($userId) {
            $msgPribadi = "🔴 <b>TIDAK HADIR TANPA KETERANGAN (ALPA)</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Kami sampaikan bahwa Bapak/Ibu tercatat tidak hadir selama <b>{$hariAlpha} hari</b> pada periode <b>{$this->plain($bulanTahun)}</b> tanpa keterangan.\n\n"
                 ."Mohon segera menghubungi Tata Usaha apabila terdapat keterangan yang perlu disampaikan. Terima kasih.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'alpha',
                $userId,
                $msgPribadi,
                'Tidak Hadir Tanpa Keterangan (Alpa)',
                "Tercatat alpa {$hariAlpha} hari pada periode {$bulanTahun}.",
                'alpha',
                false
            );
        }
    }

    /**
     * Guru mengajukan izin/sakit/cuti — kabari grup agar admin tahu ada
     * antrean yang perlu ditinjau._best-effort: tidak boleh menggagalkan
     * pengajuan bila Telegram tidak bisa dihubungi.
     */
    public function notifyPermitSubmitted(string $namaGuru, string $jenis, string $tglMulai, string $tglSelesai, int $hari, ?string $keterangan = null, ?int $userId = null): void
    {
        $jenisLabel = $this->permitJenisLabel($jenis);

        $ket = trim((string) $keterangan);
        if (mb_strlen($ket) > 1000) {
            $ket = mb_substr($ket, 0, 999).'…';
        }

        // Versi grup: pemberitahuan antrean untuk pimpinan/admin yang memeriksa.
        // Versi pribadi: konfirmasi penerimaan untuk guru yang mengajukan.
        $msg = "📨 <b>PENGAJUAN {$this->permitJudul($jenis)} BARU</b>\n\n"
             ."Yth. Bapak/Ibu Pimpinan dan Administrator,\n\n"
             ."Terdapat pengajuan <b>{$jenisLabel}</b> baru atas nama <b>{$this->plain($namaGuru)}</b> untuk periode <b>{$this->tglLabel($tglMulai)} s/d {$this->tglLabel($tglSelesai)}</b> ({$hari} hari).\n";

        if ($ket !== '') {
            $msg .= "\nKeterangan: ".$this->plain($ket)."\n";
        }

        $msg .= "\nPengajuan ini menunggu persetujuan di aplikasi. Mohon berkenan menindaklanjuti.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        $this->notifyGrup('izin', $msg);

        if ($userId) {
            $msgPribadi = "📨 <b>PENGAJUAN {$this->permitJudul($jenis)} DITERIMA</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan <b>{$jenisLabel}</b> Bapak/Ibu telah kami terima untuk periode <b>{$this->tglLabel($tglMulai)} s/d {$this->tglLabel($tglSelesai)}</b> ({$hari} hari).\n";

            if ($ket !== '') {
                $msgPribadi .= "\nKeterangan: ".$this->plain($ket)."\n";
            }

            $msgPribadi .= "\nPengajuan ini sedang menunggu persetujuan pimpinan. Bapak/Ibu akan menerima pemberitahuan apabila pengajuan telah memperoleh keputusan.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'izin',
                $userId,
                $msgPribadi,
                'Pengajuan '.$jenisLabel.' Diterima',
                "Pengajuan {$jenisLabel} {$this->tglLabel($tglMulai)} s/d {$this->tglLabel($tglSelesai)} ({$hari} hari) menunggu persetujuan.",
                'izin',
                false
            );
        }
    }

    /**
     * Jurnal mengajar masuk antrean validasi → beri tahu guru piket yang
     * bertugas hari itu, supaya jurnal tidak menunggu tanpa kabar.
     *
     * Hanya kanal personal, tidak di-broadcast ke grup: isinya pekerjaan satu
     * guru dan grup berisi banyak orang. Kegagalan kirim tidak menghentikan
     * penyimpanan jurnal (dipanggil dalam try/catch oleh pemanggil).
     *
     * @param  list<int>  $idUserPiket
     * @return int banyak notifikasi terkirim
     */
    public function notifyJurnalMenungguValidasi(
        string $namaGuru,
        string $tanggal,
        int $jumlahSesi,
        array $idUserPiket,
        bool $validasiUlang = false
    ): int {
        $judul = $validasiUlang ? '🔁 <b>JURNAL PERLU DIVALIDASI ULANG</b>' : '📕 <b>JURNAL MENUNGGU VALIDASI</b>';
        $msg = $judul."\n\n"
             ."Yth. Bapak/Ibu Guru Piket,\n\n"
             ."Jurnal mengajar atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> menunggu validasi.\n\n"
             ."Jumlah sesi yang menunggu: <b>{$jumlahSesi} sesi</b>.\n\n"
             ."Mohon berkenan melakukan validasi melalui aplikasi pada menu <b>Piket → Laporan Harian</b>.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        $kirim = 0;
        foreach ($idUserPiket as $idUser) {
            $idUser = (int) $idUser;
            if ($idUser <= 0) {
                continue;
            }
            $pushTitle = $validasiUlang ? 'Jurnal Perlu Divalidasi Ulang' : 'Jurnal Menunggu Validasi';
            $pushBody = "Jurnal {$namaGuru} tanggal {$this->tglLabel($tanggal)} menunggu validasi ({$jumlahSesi} sesi).";
            if ($this->notifyUser($idUser, $msg, $pushTitle, $pushBody, '', false)) {
                $kirim++;
            }
        }

        return $kirim;
    }

    /**
     * Guru mengajukan koreksi jam absensi.
     */
    public function notifyKoreksiSubmitted(string $namaGuru, string $tanggal, string $fieldLabel, string $oldValue, string $newValue, ?string $reason = null, ?int $userId = null): void
    {
        $ket = trim((string) $reason);
        if (mb_strlen($ket) > 1000) {
            $ket = mb_substr($ket, 0, 999).'…';
        }

        $detail = "<b>{$this->plain($fieldLabel)}</b>\n"
            .'   • Nilai semula:  <code>'.$this->clip($this->plain($oldValue))."</code>\n"
            .'   • Nilai yang diajukan: <code>'.$this->clip($this->plain($newValue))."</code>\n";

        if ($ket !== '') {
            $detail .= 'Alasan: '.$this->plain($ket)."\n";
        }

        // Versi grup: antrean untuk administrator yang memeriksa.
        // Versi pribadi: konfirmasi penerimaan untuk guru yang mengajukan.
        $msg = "🛠 <b>PENGAJUAN KOREKSI PRESENSI BARU</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Terdapat pengajuan koreksi presensi atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> yang memerlukan pemeriksaan.\n\n"
             .$detail
             ."\nPengajuan ini menunggu persetujuan di aplikasi. Mohon berkenan menindaklanjuti.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        $this->notifyGrup('koreksi', $msg);

        if ($userId) {
            $msgPribadi = "🛠 <b>PENGAJUAN KOREKSI PRESENSI DITERIMA</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan koreksi presensi pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah kami terima. Berikut rinciannya:\n\n"
                 .$detail
                 ."\nPengajuan ini sedang menunggu persetujuan administrator. Bapak/Ibu akan menerima pemberitahuan apabila pengajuan telah memperoleh keputusan.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'koreksi',
                $userId,
                $msgPribadi,
                'Pengajuan Koreksi Presensi Diterima',
                "Koreksi presensi {$this->tglLabel($tanggal)} ({$fieldLabel}) menunggu persetujuan.",
                'koreksi',
                false
            );
        }
    }

    /**
     * Kurasi hasil koreksi (tanggal + jam) supaya muat di label Telegram.
     */
    public function normalizeKoreksiValue(string $value): string
    {
        $v = trim($value);
        if ($v === '' || $v === '0000-00-00 00:00:00') {
            return '(kosong)';
        }
        // Ambil bagian jam saja bila formatnya datetime.
        if (preg_match('/(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}(?::\d{2})?)/', $v, $m) === 1) {
            return date('d/m/Y', (strtotime($m[1]) ?: time())).' '.substr($m[2], 0, 5);
        }

        return $v;
    }

    /**
     * Label ramah untuk nama kolom absensi_harian.
     */
    public function koreksiFieldLabel(string $field): string
    {
        return match ($field) {
            'jam_masuk' => 'Jam Masuk',
            'jam_pulang' => 'Jam Pulang',
            default => $field,
        };
    }

    /**
     * Hilangkan karakter yang akan merusak parse_mode HTML Telegram.
     * Nama & alasan guru masih boleh bold/italic, sisanya di-escape.
     */
    private function plain(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function clip(string $text, int $max = 40): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max).'…';
    }

    /**
     * Normalisasi tanggal menjadi d/m/Y. Absen dari DB biasanya 'Y-m-d'
     * (atau 'Y-m-d H:i:s'), sementara notifikasi lain sudah d/m/Y —
     * tanpa ini satu pesan menampilkan 2026-09-30 di sebelah 30/09/2026.
     */
    private function tglLabel(?string $tanggal): string
    {
        $t = trim((string) $tanggal);
        if ($t === '') {
            return '-';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $t, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[3]}/{$m[2]}/{$m[1]}";
        }
        $ts = strtotime($t);

        return $ts !== false ? date('d/m/Y', $ts) : $this->plain($t);
    }

    public function notifyPermitApproved(string $namaGuru, string $jenis, string $tglMulai, string $tglSelesai, ?int $userId = null, ?string $catatan = null): void
    {
        $ringkasanGrup = "Pengajuan <b>{$this->permitJenisLabel($jenis)}</b> atas nama <b>{$this->plain($namaGuru)}</b> untuk periode <b>{$this->tglLabel($tglMulai)} s/d {$this->tglLabel($tglSelesai)}</b> telah disetujui.";
        $msg = '✅ <b>'.$this->permitJudul($jenis)." DISETUJUI</b>\n\n"
             ."Yth. Bapak/Ibu Pimpinan dan Administrator,\n\n"
             .$ringkasanGrup."\n\n"
             .$this->catatanBlock($catatan)
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('izin', $msg);
        if ($userId) {
            $msgPribadi = '✅ <b>'.$this->permitJudul($jenis)." DISETUJUI</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan <b>{$this->permitJenisLabel($jenis)}</b> Bapak/Ibu untuk periode <b>{$this->tglLabel($tglMulai)} s/d {$this->tglLabel($tglSelesai)}</b> telah disetujui.\n\n"
                 .$this->catatanBlock($catatan)
                 .'Dikirim pada '.date('d/m/Y H:i')
                 .$this->motivasiPermitDisetujui($jenis);
            $this->notifyPersonal(
                'izin',
                $userId,
                $msgPribadi,
                'Pengajuan '.$this->permitJenisLabel($jenis).' Disetujui',
                $this->permitJenisLabel($jenis).' periode '.$this->tglLabel($tglMulai).' s/d '.$this->tglLabel($tglSelesai).' telah disetujui.',
                'izin',
                false
            );
        }
    }

    public function notifyPermitRejected(string $namaGuru, string $jenis, ?int $userId = null, ?string $catatan = null): void
    {
        $msg = '❌ <b>'.$this->permitJudul($jenis)." DITOLAK</b>\n\n"
             ."Yth. Bapak/Ibu Pimpinan dan Administrator,\n\n"
             ."Pengajuan <b>{$this->permitJenisLabel($jenis)}</b> atas nama <b>{$this->plain($namaGuru)}</b> dengan menyesal belum dapat disetujui.\n\n"
             .$this->catatanBlock($catatan, 'Alasan: ')
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('izin', $msg);
        if ($userId) {
            $msgPribadi = '❌ <b>'.$this->permitJudul($jenis)." DITOLAK</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan <b>{$this->permitJenisLabel($jenis)}</b> Bapak/Ibu dengan menyesal belum dapat disetujui.\n\n"
                 .$this->catatanBlock($catatan, 'Alasan: ')
                 ."\nMohon maaf atas ketidaknyamanan ini. Bapak/Ibu dapat menghubungi administrator untuk informasi lebih lanjut.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $pushBody = $this->permitJenisLabel($jenis).' belum dapat disetujui.';
            $alasanSingkat = $this->clip(trim((string) $catatan), 100);
            if ($alasanSingkat !== '') {
                $pushBody .= ' Alasan: '.$alasanSingkat;
            }
            $this->notifyPersonal(
                'izin',
                $userId,
                $msgPribadi,
                'Pengajuan '.$this->permitJenisLabel($jenis).' Ditolak',
                $pushBody,
                'izin',
                false
            );
        }
    }

    /**
     * Koreksi disetujui — absensi Guru sudah dikoreksi otomatis.
     */
    public function notifyKoreksiApproved(string $namaGuru, string $tanggal, string $fieldLabel, string $oldValue, string $newValue, ?int $userId = null, ?string $catatan = null): void
    {
        $detail = "<b>{$this->plain($fieldLabel)}</b>\n"
            .'   • Nilai semula:  <code>'.$this->clip($this->plain($oldValue))."</code>\n"
            .'   • Nilai yang disetujui: <code>'.$this->clip($this->plain($newValue))."</code>\n\n";

        $msg = "✅ <b>KOREKSI PRESENSI DISETUJUI</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Pengajuan koreksi presensi atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah disetujui dan data presensi telah diperbarui.\n\n"
             .$detail
             .$this->catatanBlock($catatan)
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('koreksi', $msg);
        if ($userId) {
            $msgPribadi = "✅ <b>KOREKSI PRESENSI DISETUJUI</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan koreksi presensi pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah disetujui dan data presensi Bapak/Ibu telah diperbarui.\n\n"
                 .$detail
                 .$this->catatanBlock($catatan)
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'koreksi',
                $userId,
                $msgPribadi,
                'Koreksi Presensi Disetujui',
                "Koreksi presensi {$this->tglLabel($tanggal)} ({$fieldLabel}) telah disetujui.",
                'koreksi',
                false
            );
        }
    }

    /**
     * Koreksi ditolak.
     */
    public function notifyKoreksiRejected(string $namaGuru, string $tanggal, string $fieldLabel, ?int $userId = null, ?string $catatan = null): void
    {
        $detail = "<b>{$this->plain($fieldLabel)}</b>\n";

        $msg = "❌ <b>KOREKSI PRESENSI DITOLAK</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Pengajuan koreksi presensi atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah ditolak.\n\n"
             .$detail
             .$this->catatanBlock($catatan, 'Alasan: ')
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('koreksi', $msg);
        if ($userId) {
            $msgPribadi = "❌ <b>KOREKSI PRESENSI DITOLAK</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan koreksi presensi pada tanggal <b>{$this->tglLabel($tanggal)}</b> dengan menyesal belum dapat disetujui.\n\n"
                 .$detail
                 .$this->catatanBlock($catatan, 'Alasan: ')
                 ."\nMohon maaf atas ketidaknyamanan ini. Bapak/Ibu dapat menghubungi administrator untuk informasi lebih lanjut.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'koreksi',
                $userId,
                $msgPribadi,
                'Koreksi Presensi Ditolak',
                "Koreksi presensi {$this->tglLabel($tanggal)} ({$fieldLabel}) ditolak.",
                'koreksi',
                false
            );
        }
    }

    /**
     * Verifikasi kehadiran (PENDING_VERIFICATION) diterima admin.
     */
    public function notifyVerifikasiDiterima(string $namaGuru, string $tanggal, string $statusBaru, ?int $userId = null, ?string $catatan = null): void
    {
        $msg = "✅ <b>VERIFIKASI KEHADIRAN DITERIMA</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Verifikasi kehadiran atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah diterima dengan status <b>{$this->plain($statusBaru)}</b>.\n\n"
             .$this->catatanBlock($catatan)
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('koreksi', $msg);
        if ($userId) {
            $msgPribadi = "✅ <b>VERIFIKASI KEHADIRAN DITERIMA</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Verifikasi kehadiran pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah diterima dengan status <b>{$this->plain($statusBaru)}</b>.\n\n"
                 .$this->catatanBlock($catatan)
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'koreksi',
                $userId,
                $msgPribadi,
                'Verifikasi Kehadiran Diterima',
                "Verifikasi kehadiran {$this->tglLabel($tanggal)} diterima dengan status {$statusBaru}.",
                'koreksi',
                false
            );
        }
    }

    /**
     * Verifikasi kehadiran (PENDING_VERIFICATION) ditolak admin → ALPHA.
     */
    public function notifyVerifikasiDitolak(string $namaGuru, string $tanggal, ?int $userId = null, ?string $catatan = null): void
    {
        $msg = "❌ <b>VERIFIKASI KEHADIRAN DITOLAK</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Verifikasi kehadiran atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah ditolak dan status kehadiran guru tersebut menjadi <b>tidak hadir tanpa keterangan (Alpa)</b>.\n\n"
             .$this->catatanBlock($catatan, 'Alasan: ')
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('koreksi', $msg);
        if ($userId) {
            $msgPribadi = "❌ <b>VERIFIKASI KEHADIRAN DITOLAK</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Verifikasi kehadiran pada tanggal <b>{$this->tglLabel($tanggal)}</b> dengan menyesal belum dapat diterima dan status kehadiran Bapak/Ibu menjadi <b>tidak hadir tanpa keterangan (Alpa)</b>.\n\n"
                 .$this->catatanBlock($catatan, 'Alasan: ')
                 ."\nMohon maaf atas ketidaknyamanan ini. Bapak/Ibu dapat menghubungi administrator untuk informasi lebih lanjut.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'koreksi',
                $userId,
                $msgPribadi,
                'Verifikasi Kehadiran Ditolak',
                "Verifikasi kehadiran {$this->tglLabel($tanggal)} ditolak, status menjadi Alpa.",
                'koreksi',
                false
            );
        }
    }

    /**
     * Verifikasi kehadiran tidak ditindak admin sampai batas tinjau lewat →
     * cron menjadikannya ALPHA. Hanya personal: antrean yang mangkrak bisa
     * menimpa banyak guru sekaligus, dan spam grup bukan cara yang sopan untuk
     * memberitahu satu orang bahwa dia dinilai alpa.
     */
    public function notifyVerifikasiKedaluwarsa(string $namaGuru, string $tanggal, int $hariTinjau, ?int $userId = null): void
    {
        $msgPribadi = "⏳ <b>VERIFIKASI KEHADIRAN MELEWATI BATAS WAKTU</b>\n\n"
             .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
             ."Verifikasi kehadiran pada tanggal <b>{$this->tglLabel($tanggal)}</b> belum ditindaklanjuti selama <b>{$hariTinjau} hari</b>, sehingga status kehadiran Bapak/Ibu otomatis menjadi <b>tidak hadir tanpa keterangan (Alpa)</b>.\n\n"
             ."Apabila terdapat keberatan, mohon segera menghubungi administrator. Terima kasih.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');
        if ($userId) {
            $this->notifyPersonal(
                'koreksi',
                $userId,
                $msgPribadi,
                'Verifikasi Kehadiran Kedaluwarsa',
                "Verifikasi kehadiran {$this->tglLabel($tanggal)} tidak ditindak {$hariTinjau} hari, status menjadi Alpa.",
                'koreksi',
                false
            );
        } else {
            $msgGrup = "⏳ <b>VERIFIKASI KEHADIRAN MELEWATI BATAS WAKTU</b>\n\n"
                 ."Yth. Bapak/Ibu Administrator,\n\n"
                 ."Verifikasi kehadiran atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> belum ditindaklanjuti selama <b>{$hariTinjau} hari</b>, sehingga status kehadiran guru tersebut otomatis menjadi <b>tidak hadir tanpa keterangan (Alpa)</b>.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyGrup('koreksi', $msgGrup);
        }
    }

    /**
     * Judul pesan sesuai jenis pengajuan, supaya pengajuan dinas yang
     * dibuat lewat form izin tidak berbunyi "IZIN DISETUJUI".
     */
    private function permitJudul(string $jenis): string
    {
        return match (strtolower(trim($jenis))) {
            'sakit' => 'SAKIT',
            'cuti' => 'CUTI',
            'dinas' => 'DINAS',
            default => 'IZIN',
        };
    }

    /**
     * Label jenis izin yang rapi (ENUM DB: ijin/sakit/cuti/dinas).
     */
    public function permitJenisLabel(string $jenis): string
    {
        return match (strtolower(trim($jenis))) {
            'sakit' => 'Sakit',
            'cuti' => 'Cuti',
            'dinas' => 'Dinas',
            'ijin', 'izin' => 'Izin',
            default => $jenis,
        };
    }

    /**
     * Pesan motivasi penutup untuk pengajuan yang disetujui.
     * Khusus Sakit: doa kesembuhan untuk guru yang sedang tidak sehat.
     * Jenis lain tidak ditambah apa pun agar pesan izin/cuti/dinas tetap ringkas.
     */
    private function motivasiPermitDisetujui(string $jenis): string
    {
        return match (strtolower(trim($jenis))) {
            'sakit' => "\n\nSemoga lekas sembuh dan segera pulih kembali. Kami mendoakan kesembuhan Bapak/Ibu serta menantikan kehadiran Bapak/Ibu kembali. 🙏",
            default => '',
        };
    }

    /**
     * Blok catatan admin / alasan keputusan.
     * Tidak memotong kalimat agar alasan penolakan dan catatan lengkap terbaca guru dan admin.
     * Diberi batas aman 1000 karakter agar tidak melebihi kuota pesan Telegram/WA.
     */
    private function catatanBlock(?string $catatan, string $prefix = 'Catatan: '): string
    {
        $c = trim((string) $catatan);
        if ($c === '') {
            return '';
        }

        if (mb_strlen($c) > 1000) {
            $c = mb_substr($c, 0, 999).'…';
        }

        return $prefix.$this->plain($c)."\n";
    }

    public function notifyDinasApproved(string $namaGuru, string $tanggal, ?int $userId = null, ?string $catatan = null): void
    {
        $msg = "✅ <b>TUGAS DINAS DISETUJUI</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Pengajuan tugas dinas atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah disetujui.\n\n"
             .$this->catatanBlock($catatan)
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('dinas', $msg);
        if ($userId) {
            $msgPribadi = "✅ <b>TUGAS DINAS DISETUJUI</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan tugas dinas Bapak/Ibu pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah disetujui.\n\n"
                 .$this->catatanBlock($catatan)
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'dinas',
                $userId,
                $msgPribadi,
                'Tugas Dinas Disetujui',
                "Tugas dinas tanggal {$this->tglLabel($tanggal)} telah disetujui.",
                'izin',
                false
            );
        }
    }

    public function notifyWarningLetter(string $namaGuru, int $tingkat, string $bulan, string $tahun, ?int $userId = null): void
    {
        $level = match ($tingkat) {
            10 => 'III', 7 => 'II', default => 'I'
        };
        $msg = "📋 <b>SURAT TEGURAN — TINGKAT {$level}</b>\n\n"
             ."Yth. Bapak/Ibu Pimpinan, Kepala Tata Usaha, dan Administrator,\n\n"
             ."Berikut kami sampaikan bahwa surat teguran tingkat <b>{$level}</b> telah diterbitkan kepada guru atas nama <b>{$this->plain($namaGuru)}</b> karena tercatat tidak hadir tanpa keterangan selama <b>{$tingkat} hari</b> pada periode <b>{$this->plain($bulan)}/{$this->plain($tahun)}</b>.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('teguran', $msg);
        if ($userId) {
            $msgPribadi = "📋 <b>SURAT TEGURAN — TINGKAT {$level}</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Kami sampaikan bahwa surat teguran tingkat <b>{$level}</b> telah diterbitkan kepada Bapak/Ibu karena tercatat tidak hadir tanpa keterangan selama <b>{$tingkat} hari</b> pada periode <b>{$this->plain($bulan)}/{$this->plain($tahun)}</b>.\n\n"
                 ."Surat teguran ini merupakan pengingat agar kehadiran ke depan dapat lebih ditingkatkan. Terima kasih atas perhatiannya.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'teguran',
                $userId,
                $msgPribadi,
                "Surat Teguran Tingkat {$level}",
                "Surat teguran diterbitkan karena alpa {$tingkat} hari pada periode {$bulan}/{$tahun}.",
                'teguran',
                false
            );
        }
    }

    /**
     * Surat panggilan siswa terbit — kirim ke grup sekolah dan wali kelas
     * terkait secara personal.
     *
     * Pesan selalu memuat NAMA siswa dan kelasnya. Sebelumnya yang tercetak
     * hanya "Tingkat 5 — Alpha 6" di grup dan "(siswa #12)" di DM: wali
     * kelas harus membuka aplikasi dulu untuk tahu murid mana yang dipanggil,
     * dan pesan grup tidak menyebut nama sama sekali.
     *
     * @param  array<int, array{id_siswa:int, level:int, alpha:int, terlambat:int, id_user_wali?:int}>  $daftar
     * @return int banyak notifikasi personal (ke wali kelas) yang terkirim
     */
    public function notifySuratPanggilan(array $daftar, string $bulan, string $tahun): int
    {
        $kirim = 0;
        $periode = $this->periodePanggilan($bulan, $tahun);
        $info = $this->infoSiswaPanggilan($daftar);

        // ── Grup sekolah ──────────────────────────────────
        $count = count($daftar);
        $msg = "📋 <b>SURAT PANGGILAN ORANG TUA/WALI SISWA</b>\n\n"
             ."Berikut kami sampaikan daftar siswa yang mendapat surat panggilan orang tua/wali untuk periode <b>{$periode}</b>. Jumlah siswa: <b>{$count}</b>.\n";

        foreach ($daftar as $d) {
            $msg .= "\n".$this->barisPanggilan($d, $info);
        }

        $msg .= "\n\nMohon Bapak/Ibu Wali Kelas segera menghubungi orang tua/wali siswa terkait. Terima kasih.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        $this->notifyGrup('panggilan', $msg);

        // ── Personal ke wali kelas ────────────────────────
        // Grupkan per wali agar satu DM berisi semua muridnya.
        $perWali = [];
        foreach ($daftar as $d) {
            $uid = (is_numeric($d['id_user_wali'] ?? null) ? (int) $d['id_user_wali'] : 0);
            if ($uid <= 0) {
                continue;
            }
            $perWali[$uid][] = $d;
        }

        foreach ($perWali as $idUser => $items) {
            $msg = "📋 <b>SURAT PANGGILAN ORANG TUA/WALI SISWA — Wali Kelas</b>\n\n"
                 ."Yth. Bapak/Ibu Wali Kelas,\n\n"
                 ."Berikut siswa di kelas Bapak/Ibu yang mendapat surat panggilan orang tua/wali untuk periode <b>{$periode}</b>:\n";

            foreach ($items as $it) {
                $msg .= "\n".$this->barisPanggilan($it, $info);
            }

            $msg .= "\n\nMohon Bapak/Ibu segera menghubungi orang tua/wali siswa terkait. Atas perhatiannya kami ucapkan terima kasih.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');

            $pushTitle = 'Surat Panggilan Orang Tua/Wali';
            $pushBody = count($items).' siswa di kelas Bapak/Ibu mendapat surat panggilan periode '.$periode.'.';
            if ($this->notifyPersonal('panggilan', $idUser, $msg, $pushTitle, $pushBody, 'panggilan', false)) {
                $kirim++;
            }
        }

        // ── WhatsApp langsung ke orang tua/wali siswa ─────
        // Nomor diambil dari master_siswa (nohp_ayah/ibu/wali yang selama
        // ini tersimpan tetapi tidak pernah jadi tujuan kirim). Menghormati
        // toggle kanal wa_personal jenis 'panggilan'.
        $this->notifyOrangTuaPanggilan($daftar, $periode, $info);

        return $kirim;
    }

    /**
     * WA langsung per siswa ke nomor ayah/ibu/wali yang tercatat.
     * Satu nomor yang sama (mis. ayah=ibu) hanya dikirimi satu pesan.
     * Mengembalikan jumlah pesan yang terkirim.
     *
     * @param  array<int, array{id_siswa:int, level:int, alpha:int, terlambat:int, id_user_wali?:int}>  $daftar
     * @param  array<int, array{nama:string, kelas:string}>  $info
     */
    private function notifyOrangTuaPanggilan(array $daftar, string $periode, array $info): int
    {
        $this->lastPanggilanOrtuTerkirim = 0;

        if (! $this->isChannelEnabled('panggilan', 'wa_personal')) {
            return 0;
        }
        if ($this->waMode() === 'off') {
            return 0;
        }

        $ids = [];
        foreach ($daftar as $d) {
            if ($d['id_siswa'] > 0) {
                $ids[] = $d['id_siswa'];
            }
        }
        if ($ids === []) {
            return 0;
        }

        $nomorBySiswa = [];
        try {
            if (! Schema::hasTable('master_siswa')) {
                return 0;
            }
            $cols = ['id_siswa'];
            foreach (['nohp_ayah', 'nohp_ibu', 'nohp_wali'] as $kolomHp) {
                if (Schema::hasColumn('master_siswa', $kolomHp)) {
                    $cols[] = $kolomHp;
                }
            }
            if (count($cols) < 2) {
                return 0;
            }
            foreach (DB::table('master_siswa')->select($cols)->whereIn('id_siswa', array_values(array_unique($ids)))->get() as $r) {
                $targets = [];
                foreach (['nohp_ayah', 'nohp_ibu', 'nohp_wali'] as $kolomHp) {
                    $nomor = $this->normalizeNomorWa((string) ($r->{$kolomHp} ?? ''));
                    if ($nomor !== '') {
                        $targets[$nomor] = true; // dedup per nomor
                    }
                }
                $nomorBySiswa[(int) $r->id_siswa] = array_keys($targets);
            }
        } catch (\Throwable $e) {
            Log::error('[Notification] gagal membaca nomor orang tua surat panggilan: '.$e->getMessage());

            return 0;
        }

        $terkirim = 0;
        foreach ($daftar as $d) {
            $id = $d['id_siswa'];
            $targets = $nomorBySiswa[$id] ?? [];
            if ($id <= 0 || $targets === []) {
                continue;
            }

            $nama = trim((string) ($info[$id]['nama'] ?? ''));
            $kelas = trim((string) ($info[$id]['kelas'] ?? ''));
            $labelAnak = $nama !== '' ? $this->plain($this->clip($nama, 40)) : 'putra/putri Bapak/Ibu';
            if ($kelas !== '') {
                $labelAnak .= ' ('.$this->plain($this->clip($kelas, 20)).')';
            }

            $msg = "📋 <b>SURAT PANGGILAN ORANG TUA/WALI SISWA</b>\n\n"
                ."Assalamu'alaikum Warahmatullahi Wabarakatuh.\n\n"
                ."Yth. Bapak/Ibu Orang Tua/Wali dari <b>{$labelAnak}</b>,\n\n"
                ."Berdasarkan rekap kehadiran periode <b>{$periode}</b>, ananda tidak hadir tanpa keterangan selama "
                .$d['alpha']
                .' hari dan terlambat '.$d['terlambat']
                .' kali, sehingga termasuk kategori Tingkat '.$this->tingkatPanggilan($d['level']).".\n\n"
                ."Mohon Bapak/Ibu dapat hadir ke sekolah untuk bertemu wali kelas dan/atau guru piket guna membicarakan hal ini. Terima kasih atas perhatiannya.\n\n"
                .'Dikirim pada '.date('d/m/Y H:i');

            foreach ($targets as $nomor) {
                if ($this->sendWhatsAppToNumber($nomor, $msg)) {
                    $terkirim++;
                }
            }
        }

        $this->lastPanggilanOrtuTerkirim = $terkirim;
        if ($terkirim > 0) {
            Log::info('[Notification] WA orang tua surat panggilan terkirim: '.$terkirim.' pesan');
        }

        return $terkirim;
    }

    /**
     * Normalisasi nomor HP Indonesia ke format internasional digit saja
     * (08… → 628…, 8… → 628…, +62… → 62…). Mengembalikan '' bila tidak
     * masuk akal sebagai nomor WA (terlalu pendek/panjang).
     */
    private function normalizeNomorWa(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '62')) {
            $hasil = $digits;
        } elseif (str_starts_with($digits, '0')) {
            $hasil = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $hasil = '62'.$digits;
        } else {
            return '';
        }

        return strlen($hasil) >= 10 && strlen($hasil) <= 15 ? $hasil : '';
    }

    /**
     * Satu entri siswa untuk notifikasi surat panggilan.
     *
     * Bentuk: nama (kelas) — Tingkat II, lalu baris kedua angka alpha dan
     * keterlambatan. Nama tetap muncul walau baris murid sudah tidak ada di
     * master_siswa (fallback "Siswa #id") supaya pesan tidak pernah kosong.
     *
     * @param  array<string, mixed>  $d
     * @param  array<int, array{nama: string, kelas: string}>  $info
     */
    private function barisPanggilan(array $d, array $info): string
    {
        $id = is_numeric($d['id_siswa'] ?? null) ? (int) $d['id_siswa'] : 0;
        $nama = trim((string) ($info[$id]['nama'] ?? ''));
        $kelas = trim((string) ($info[$id]['kelas'] ?? ''));

        $label = $nama !== ''
            ? '<b>'.$this->plain($this->clip($nama, 40)).'</b>'
            : 'Siswa #'.$id;

        if ($kelas !== '') {
            $label .= ' ('.$this->plain($this->clip($kelas, 20)).')';
        }

        return '• '.$label
            .' — '.$this->tingkatPanggilan(is_numeric($d['level'] ?? null) ? (int) $d['level'] : 0)."\n"
            .'   Tidak hadir tanpa keterangan: '.(is_numeric($d['alpha'] ?? null) ? (int) $d['alpha'] : 0).' hari; keterlambatan: '.(is_numeric($d['terlambat'] ?? null) ? (int) $d['terlambat'] : 0).' kali';
    }

    /**
     * Nama & kelas siswa untuk daftar panggilan — satu query untuk semua id.
     *
     * Kegagalan baca tidak boleh membatalkan notifikasi yang sudah layak
     * dikirim: pesan tetap berjalan dengan fallback "Siswa #id".
     *
     * @param  array<array-key, array<string, mixed>>  $daftar
     * @return array<int, array{nama:string, kelas:string}>
     */
    private function infoSiswaPanggilan(array $daftar): array
    {
        $ids = [];
        foreach ($daftar as $d) {
            $id = is_numeric($d['id_siswa'] ?? null) ? (int) $d['id_siswa'] : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        if (empty($ids)) {
            return [];
        }

        $info = [];
        try {
            $rows = DB::table('master_siswa as s')
                ->select('s.id_siswa', 's.nama', 'k.nama_kelas')
                ->leftJoin('kelas_siswa as ks', 'ks.id_siswa', '=', 's.id_siswa')
                ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'ks.id_kelas')
                ->whereIn('s.id_siswa', array_values(array_unique($ids)))
                ->get()->all();

            foreach ($rows as $r) {
                $id = (int) $r->id_siswa;
                $info[$id] ??= ['nama' => '', 'kelas' => ''];
                if ($info[$id]['nama'] === '') {
                    $info[$id]['nama'] = (string) ($r->nama ?? '');
                }
                if ($info[$id]['kelas'] === '' && ! empty($r->nama_kelas)) {
                    $info[$id]['kelas'] = (string) $r->nama_kelas;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Notification] gagal membaca nama siswa surat panggilan: '.$e->getMessage());
        }

        // Cadangan: bila query utama gagal atau barisnya tidak kembali,
        // baca nama langsung dari master_siswa tanpa join kelas. Nama
        // siswa adalah inti pesan ini — lebih baik tampil tanpa kelas
        // daripada jatuh ke "Siswa #139" dan wali kelas harus membuka
        // aplikasi dulu untuk tahu murid mana yang dipanggil.
        $hilang = [];
        foreach (array_unique($ids) as $id) {
            if (trim((string) ($info[$id]['nama'] ?? '')) === '') {
                $hilang[] = $id;
            }
        }
        if ($hilang !== []) {
            try {
                $rows = DB::table('master_siswa')
                    ->select('id_siswa', 'nama')
                    ->whereIn('id_siswa', $hilang)
                    ->get()->all();
                foreach ($rows as $r) {
                    $info[(int) $r->id_siswa] ??= ['nama' => '', 'kelas' => ''];
                    if (trim((string) ($r->nama ?? '')) !== '') {
                        $info[(int) $r->id_siswa]['nama'] = (string) $r->nama;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[Notification] gagal membaca nama siswa (cadangan) surat panggilan: '.$e->getMessage());
            }
        }

        return $info;
    }

    /** "November 2026" dari nomor bulan dan tahun. */
    private function periodePanggilan(string $bulan, string $tahun): string
    {
        $nama = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $n = (int) $bulan;

        return trim(($nama[$n] ?? $this->plain($bulan)).' '.(int) $tahun);
    }

    /** Tingkat panggilan dalam angka Romawi singkat (I/II/III). */
    private function tingkatPanggilan(int $level): string
    {
        if ($level <= 0) {
            return 'Tingkat -';
        }

        return 'Tingkat '.(SuratPanggilanService::LABEL_SINGKAT[$level] ?? $level);
    }

    /**
     * Guru masuk tapi belum check-out sampai akhir hari.
     *
     * @return bool true bila broadcast benar-benar diterima
     */
    public function notifyForgotCheckout(string $namaGuru, string $tanggal): bool
    {
        // Angka ini harus identik dengan yang dipakai cron memotong
        // (CronController::penaltiGuruLupaPulang) — pengingat yang menjanjikan
        // -5 lalu memotong -3 membuat guru berdebat dengan admin, dan
        // sebaliknya membuat peringatan ini tidak ditanggapi. 0 = aturan
        // dimatikan di Pengaturan Presensi, jadi tidak ada yang dikutip.
        $poin = max(0, (int) ($this->setting->point_lupa_pulang ?? 5));

        $msg = "⚠️ <b>PENGINGAT ABSENSI PULANG</b>\n\n"
             .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
             ."Kami sampaikan bahwa absensi pulang pada tanggal <b>{$this->tglLabel($tanggal)}</b> belum tercatat.\n\n";

        if ($poin > 0) {
            $msg .= "Apabila jam pulang tetap kosong, pengurangan poin sebesar <b>{$poin} poin</b> akan diterapkan.\n\n";
        }

        $msg .= "Mohon segera melakukan absensi pulang melalui aplikasi. Terima kasih.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        return $this->notifyGrup('lupa_checkout', $msg);
    }

    public function notifyDenda(string $namaGuru, float $jumlah, string $keterangan, ?int $userId = null): void
    {
        $msg = "💰 <b>PEMBEBANAN DENDA PRESENSI</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             .'Pembebanan denda presensi sebesar <b>Rp '.number_format($jumlah, 0, ',', '.')."</b> telah diterbitkan kepada guru atas nama <b>{$this->plain($namaGuru)}</b>.\n\n"
             .'<b>Keterangan:</b> '.$this->plain($keterangan)."\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('denda', $msg);
        if ($userId) {
            $msgPribadi = "💰 <b>PEMBEBANAN DENDA PRESENSI</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 .'Sehubungan dengan presensi Bapak/Ibu, telah diterbitkan pembebanan denda sebesar <b>Rp '.number_format($jumlah, 0, ',', '.')."</b>.\n\n"
                 .'<b>Keterangan:</b> '.$this->plain($keterangan)."\n\n"
                 ."Mohon Bapak/Ibu menindaklanjuti sesuai ketentuan yang berlaku. Terima kasih.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'denda',
                $userId,
                $msgPribadi,
                'Pembebanan Denda Presensi',
                'Denda Rp '.number_format($jumlah, 0, ',', '.').' dikenakan. Keterangan: '.$this->clip($keterangan, 100),
                'denda',
                false
            );
        }
    }

    public function notifyDinasRejected(string $namaGuru, string $tanggal, ?int $userId = null, ?string $catatan = null): void
    {
        $msg = "❌ <b>TUGAS DINAS DITOLAK</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Pengajuan tugas dinas atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah ditolak.\n\n"
             .$this->catatanBlock($catatan, 'Alasan: ')
             .'Dikirim pada '.date('d/m/Y H:i');
        $this->notifyGrup('dinas', $msg);
        if ($userId) {
            $msgPribadi = "❌ <b>TUGAS DINAS DITOLAK</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan tugas dinas pada tanggal <b>{$this->tglLabel($tanggal)}</b> dengan menyesal belum dapat disetujui.\n\n"
                 .$this->catatanBlock($catatan, 'Alasan: ')
                 ."\nMohon maaf atas ketidaknyamanan ini. Bapak/Ibu dapat menghubungi administrator untuk informasi lebih lanjut.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'dinas',
                $userId,
                $msgPribadi,
                'Tugas Dinas Ditolak',
                "Tugas dinas tanggal {$this->tglLabel($tanggal)} belum dapat disetujui.",
                'izin',
                false
            );
        }
    }

    /**
     * Guru absen dengan Mode Dinas (status DINAS_PENDING) — kabari grup agar
     * admin tahu ada antrean verifikasi dinas yang baru masuk.
     * Best-effort: kegagalan Telegram tidak boleh menggagalkan check-in.
     */
    public function notifyDinasSubmitted(string $namaGuru, string $tanggal, ?string $keterangan = null, ?int $userId = null): void
    {
        $ket = trim((string) $keterangan);
        if (mb_strlen($ket) > 1000) {
            $ket = mb_substr($ket, 0, 999).'…';
        }

        // Versi grup: antrean untuk administrator yang memverifikasi.
        // Versi pribadi: konfirmasi penerimaan untuk guru yang mengajukan.
        $msg = "🚗 <b>PENGAJUAN TUGAS DINAS BARU</b>\n\n"
             ."Yth. Bapak/Ibu Administrator,\n\n"
             ."Terdapat pengajuan tugas dinas atas nama <b>{$this->plain($namaGuru)}</b> pada tanggal <b>{$this->tglLabel($tanggal)}</b> yang memerlukan verifikasi.\n";

        if ($ket !== '') {
            $msg .= "\nKeterangan: ".$this->plain($ket)."\n";
        }

        $msg .= "\nPengajuan ini menunggu verifikasi di aplikasi. Mohon berkenan menindaklanjuti.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        $this->notifyGrup('dinas', $msg);
        if ($userId) {
            $msgPribadi = "🚗 <b>PENGAJUAN TUGAS DINAS DITERIMA</b>\n\n"
                 .'Yth. Bapak/Ibu <b>'.$this->plain($namaGuru)."</b>,\n\n"
                 ."Pengajuan tugas dinas Bapak/Ibu pada tanggal <b>{$this->tglLabel($tanggal)}</b> telah kami terima.\n";

            if ($ket !== '') {
                $msgPribadi .= "\nKeterangan: ".$this->plain($ket)."\n";
            }

            $msgPribadi .= "\nPengajuan ini sedang menunggu verifikasi administrator. Bapak/Ibu akan menerima pemberitahuan apabila pengajuan telah memperoleh keputusan.\n\n"
                 .'Dikirim pada '.date('d/m/Y H:i');
            $this->notifyPersonal(
                'dinas',
                $userId,
                $msgPribadi,
                'Pengajuan Tugas Dinas Diterima',
                "Pengajuan tugas dinas tanggal {$this->tglLabel($tanggal)} menunggu verifikasi.",
                'izin',
                false
            );
        }
    }

    /**
     * Daftar guru dengan kehadiran di bawah standar.
     *
     * @param  list<string>  $guruList
     * @return bool true bila broadcast benar-benar diterima
     */
    public function notifyKehadiranRendah(array $guruList, float $minPersen, string $periode): bool
    {
        if (empty($guruList)) {
            return true;
        }
        $lines = array_map(fn ($g) => '• '.$this->plain((string) $g), $guruList);
        $msg = "📉 <b>PEMANTAUAN KEHADIRAN GURU</b>\n\n"
             ."Berikut kami sampaikan guru dengan tingkat kehadiran di bawah standar minimal <b>{$minPersen}%</b> pada periode <b>{$this->plain($periode)}</b>:\n\n"
             .implode("\n", $lines)."\n\n"
             ."Mohon Bapak/Ibu pimpinan berkenan menindaklanjuti sesuai ketentuan sekolah. Terima kasih.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        return $this->notifyGrup('kehadiran_rendah', $msg);
    }

    /**
     * Pengumuman guru yang absen paling awal.
     *
     * Dikirim dua kanal: DM personal ke guru tersebut (Telegram bila
     * tertaut, WhatsApp sebagai gantinya) dan pengumuman ke grup/broadcast.
     * Keduanya dilaporkan terpisah supaya admin tahu bagian mana yang gagal.
     *
     * Sengaja memakai sendTelegram/sendWhatsApp langsung, bukan notify()/
     * notifyUser(): pesan ini punya TEKS BERBEDA untuk grup dan personal,
     * sedangkan notify() mengirim string yang sama ke keduanya.
     *
     * @param  object  $peminat  Baris berisi user_id, nama_guru, sapaan, jam_masuk
     * @param  string  $chatId  Chat id personal guru, string kosong bila belum tertaut
     * @return array{grup:bool,dm:bool,kanal_dm:string,alasan:string,alasan_dm:string}
     */
    public function notifyGuruTerawal(object $peminat, string $chatId = ''): array
    {
        $nama = $this->plain((string) ($peminat->nama_guru ?? 'Guru'));
        $sapaan = $this->plain((string) ($peminat->sapaan ?? 'Bapak atau Ibu'));
        $jam = substr((string) ($peminat->jam_masuk ?? ''), 11, 5);
        $jam = $this->plain($jam !== '' ? $jam : '-');
        $tgl = $this->plain($this->tglLabel(substr((string) ($peminat->jam_masuk ?? ''), 0, 10)));

        // --- Pesan personal (lebih hangat, langsung ke yang absen)
        $dmTeks = "⭐ <b>GURU PERTAMA HADIR HARI INI</b>\n\n"
            .'Yth. '.$sapaan.' <b>'.$nama."</b>,\n\n"
            ."Terima kasih kami sampaikan karena Bapak/Ibu tercatat sebagai guru yang pertama hadir pada hari ini, pukul <b>{$jam}</b>.\n\n"
            ."Ketepatan waktu Bapak/Ibu menjadi teladan dan semangat bagi seluruh warga sekolah. Semoga hari ini berjalan dengan lancar dan menyenangkan.\n\n"
            .'Atas dedikasi Bapak/Ibu, kami ucapkan terima kasih. 🙏';

        // --- Pesan grup (menyebut nama, tanpa memakai sapaan pribadi)
        $grupTeks = "⭐ <b>GURU PERTAMA HADIR HARI INI</b>\n\n"
            .'Pada hari ini, <b>'.$this->plain($tgl)."</b>, guru yang tercatat pertama hadir adalah <b>{$nama}</b> pada pukul <b>{$jam}</b>.\n\n"
            .'Terima kasih atas ketepatan waktu dan keteladanan yang telah diberikan. Semoga menjadi inspirasi bagi kita semua. 👏';

        // Grup: Telegram dulu, lalu WhatsApp ke wa_target_number.
        $grupTelegram = $this->isChannelEnabled('guru_terawal', 'tg_grup')
            ? $this->sendTelegram($grupTeks)
            : false;
        $grupWa = $this->isChannelEnabled('guru_terawal', 'wa_grup')
            ? $this->sendWhatsApp($grupTeks)
            : false;
        $grup = $grupTelegram || $grupWa;
        $alasanGrup = $this->lastError;

        // Personal: WhatsApp jadi kanal utama, Telegram cadangan. Diurutkan
        // lewat personalChannels() supaya aturan prioritasnya sama dengan
        // notifyUser() — bukan terpisah di dua tempat.
        $dm = false;
        $kanalDm = '';
        $alasanDm = '';
        $userId = (int) ($peminat->user_id ?? 0);
        $alasanList = [];

        $kanalList = $this->personalChannels($userId);

        // Parameter $chatId dari pemanggil dipakai kalau user_notifikasi
        // belum punya baris (mis. guru yang tautannya dibuat di luar app).
        if (trim($chatId) !== '' && ! isset($kanalList['telegram'])) {
            $kanalList['telegram'] = ['nomor' => trim($chatId), 'aktif' => true];
        }

        // Terapkan filter channel config untuk guru_terawal
        if (! $this->isChannelEnabled('guru_terawal', 'wa_personal') && isset($kanalList['whatsapp'])) {
            $kanalList['whatsapp']['aktif'] = false;
            $kanalList['whatsapp']['alasan'] = 'WA personal dinonaktifkan untuk jenis guru_terawal';
        }
        if (! $this->isChannelEnabled('guru_terawal', 'tg_personal') && isset($kanalList['telegram'])) {
            $kanalList['telegram']['aktif'] = false;
            $kanalList['telegram']['alasan'] = 'TG personal dinonaktifkan untuk jenis guru_terawal';
        }

        // "Belum menautkan apa pun" dan "sudah mencoba tapi gagal" itu dua
        // kondisi berbeda, dan operator membutuhkannya untuk membedakan
        // "fitur ini belum dipakai" dari "gateway sedang rusak".
        if ($kanalList === []) {
            $alasanDm = 'Guru belum menautkan akun WhatsApp maupun Telegram';
        }

        foreach ($kanalList as $kanal => $info) {
            if ($dm) {
                break;
            }
            if (! $info['aktif']) {
                $alasanList[] = ($info['alasan'] ?? ($kanal.' tidak aktif'));

                continue;
            }

            if ($kanal === 'whatsapp') {
                $openwa = $this->openwaService();
                if ($openwa->sendText($info['nomor'], $dmTeks)) {
                    $dm = true;
                    $kanalDm = 'whatsapp';

                    continue;
                }
                $alasanList[] = 'WhatsApp: '.$openwa->lastError;
                Log::error('[GuruTerawal] DM WA gagal, coba Telegram: '.$openwa->lastError
                    .' (user_id='.$userId.')');

                continue;
            }

            if ($this->sendTelegramTo($info['nomor'], $dmTeks)) {
                $dm = true;
                $kanalDm = 'telegram';

                continue;
            }
            $alasanList[] = 'Telegram: '.($this->lastError !== '' ? $this->lastError : 'ditolak');
        }

        // Aturan fallback ke-4 juga berlaku di sini: tanpa kanal personal,
        // pengumuman pribadi turun ke grup supaya guru tetap tahu dia
        // yang tercepat. Teksnya dibedakan supaya penerima tahu ini
        // pengumuman umum, bukan kiriman pribadi.
        if (! $dm) {
            $teksGrup = $dmTeks
                ."\n\n_(Dikirim ke grup karena belum ada kanal pribadi)_";

            if ($this->sendWhatsApp($teksGrup) || $this->sendTelegram($teksGrup)) {
                $dm = true;
                $kanalDm = 'grup';
                $alasanDm = '';
                Log::info('[GuruTerawal] DM guru '.$userId
                    .' tidak ada kanal personal, turun ke grup.');
            } elseif ($alasanDm === '') {
                $alasanDm = $alasanList === [] ? 'tidak terkirim' : implode(' | ', $alasanList);
            }
        }

        if (! $dm) {
            Log::info('[GuruTerawal] DM gagal: '.$alasanDm
                .' (user_id='.$userId.')');
        }

        return [
            'grup' => $grup,
            'dm' => $dm,
            // Kanal yang benar-benar dipakai untuk DM. 'grup' berarti
            // pesan pribadi turun ke broadcast karena guru tidak punya
            // kanal personal — pemanggil perlu tahu supaya tidak melapork
            // an sebagai "DM berhasil".
            'kanal_dm' => $kanalDm,
            'alasan' => $alasanGrup,
            'alasan_dm' => $alasanDm,
        ];
    }

    /**
     * Ucapan pagi pukul 06:00. Kalimatnya menyesuaikan status hari tersebut.
     *
     * @param  array<string, mixed>  $info  ['status' => 'aktif'|'akhir_pekan'|'libur',
     *                                      'keterangan' => mis. nama hari libur,
     *                                      'tanggal_panjang' => "Rabu, 30 September 2026"]
     * @return bool true bila Telegram menerimanya
     */
    public function notifyUcapanPagi(array $info): bool
    {
        $status = is_scalar($info['status'] ?? null) ? (string) $info['status'] : HariSekolahService::AKTIF;
        $keterangan = trim(is_scalar($info['keterangan'] ?? null) ? (string) $info['keterangan'] : '');
        $tanggal = trim(is_scalar($info['tanggal_panjang'] ?? null) ? (string) $info['tanggal_panjang'] : $this->tglLabel(null));
        $jamMasuk = trim(is_scalar($info['jam_masuk'] ?? null) ? (string) $info['jam_masuk'] : '');

        $kepala = "🌅 <b>SELAMAT PAGI</b>\n\n"
            .$this->plain($tanggal)."\n\n"
            ."Yth. Bapak/Ibu Guru,\n\n";

        if ($status === HariSekolahService::AKHIR_PEKAN) {
            $isi = 'Selamat beristirahat. Semoga akhir pekan Bapak/Ibu menyenangkan, sehat, dan penuh berkah bersama keluarga. 🤲';
        } elseif ($status === HariSekolahService::LIBUR) {
            $isi = 'Hari ini merupakan <b>hari libur</b>'
                 .($keterangan !== '' ? ' — '.$this->plain($keterangan) : '')
                 .'. Selamat beristirahat. Semoga waktu libur Bapak/Ibu menyenangkan, sehat, dan penuh kegembiraan. 🌿';
        } else {
            $isi = 'Hari ini merupakan <b>hari kerja sekolah</b>. Semoga kegiatan belajar mengajar berjalan dengan lancar, sehat, dan penuh semangat.'
                 .($jamMasuk !== '' ? "\n\nJam masuk sekolah hari ini pukul ".$this->plain($jamMasuk).'.' : '')
                 ."\n\nSemoga hari Bapak/Ibu menyenangkan. 🤲";
        }

        return $this->notifyGrup('ucapan_pagi', $kepala."\n\n".$isi);
    }

    /**
     * Ucapan pulang pukul 15:00.
     *
     * @param  array<string, mixed>  $info
     * @return bool true bila Telegram menerimanya
     */
    public function notifyUcapanSore(array $info = []): bool
    {
        $tanggal = trim(is_scalar($info['tanggal_panjang'] ?? null) ? (string) $info['tanggal_panjang'] : $this->tglLabel(null));

        $msg = "🌇 <b>SELAMAT JALAN</b>\n\n"
             .$this->plain($tanggal)."\n\n"
             ."Yth. Bapak/Ibu Guru,\n\n"
             .'Kegiatan sekolah hari ini telah selesai. Kami ucapkan terima kasih atas dedikasi Bapak/Ibu. Hati-hati di perjalanan pulang, dan semoga Bapak/Ibu tiba di rumah dengan selamat serta bertemu keluarga dalam keadaan sehat dan bahagia. 🤲';

        return $this->notifyGrup('ucapan_sore', $msg);
    }

    /**
     * Pengingat Apel Kesadaran KORPRI setiap tanggal 17.
     * Dikirim ke grup pada tanggal 16 pukul 19:00 WITA.
     *
     * @param  array<string, mixed>  $info  ['tanggal_17' => '17 November 2026', 'jam' => '07.15 WITA']
     * @return bool true bila pesan berhasil diterima minimal salah satu kanal grup yang aktif
     */
    public function notifyApelKesadaran(array $info): bool
    {
        $tgl17 = trim(is_scalar($info['tanggal_17'] ?? null) ? (string) $info['tanggal_17'] : '17');
        $jam = trim(is_scalar($info['jam'] ?? null) ? (string) $info['jam'] : '07.15 WITA');

        $msg = "🇮🇩 <b>PENGINGAT APEL KESADARAN KORPRI</b>\n\n"
             ."Yth. Bapak/Ibu Guru,\n\n"
             .'Kami sampaikan bahwa Apel Kesadaran KORPRI akan dilaksanakan besok pagi, tanggal '.$this->plain($tgl17).', pukul '.$this->plain($jam).".\n\n"
             .'Mohon kehadiran Bapak/Ibu tepat waktu dengan mengenakan seragam KORPRI lengkap. Atas perhatiannya kami ucapkan terima kasih. 🙏';

        return $this->notifyGrup('apel_kesadaran', $msg);
    }

    /**
     * Ucapan Selamat Ulang Tahun untuk guru yang berulang tahun hari ini.
     * Dikirim ke grup sekolah (TG Grup & WA Grup) dan/atau personal ke guru ybs.
     *
     * @param  array<int, object|array<string, mixed>>  $guruList
     * @return array{grup:bool, personal:int, total:int}
     */
    public function notifyUlangTahun(array $guruList, string $tanggalFormat = ''): array
    {
        if (empty($guruList)) {
            return ['grup' => false, 'personal' => 0, 'total' => 0];
        }

        $namaSekolah = $this->namaSekolahLengkap();

        if ($tanggalFormat === '') {
            $tanggalFormat = $this->tglLabel(date('Y-m-d'));
        }

        // 1. Susun Pesan Grup
        $daftarGuruTeks = [];
        foreach ($guruList as $guru) {
            $nama = is_array($guru) ? ($guru['nama_guru'] ?? '-') : ($guru->nama_guru ?? '-');
            $usia = is_array($guru) ? ($guru['usia'] ?? null) : ($guru->usia ?? null);
            $usiaTeks = $usia ? ' (ke-'.$usia.' tahun)' : '';
            $daftarGuruTeks[] = '• <b>'.$this->plain($nama).'</b>'.$usiaTeks;
        }

        $msgGrup = "🎂 <b>SELAMAT ULANG TAHUN</b> 🎉\n\n"
            .$this->plain($tanggalFormat)."\n\n"
            .'Keluarga besar <b>'.$this->plain($namaSekolah)."</b> dengan penuh syukur mengucapkan selamat ulang tahun kepada:\n\n"
            .implode("\n", $daftarGuruTeks)."\n\n"
            .'Semoga senantiasa dianugerahi kesehatan, umur yang berkah, kebahagiaan bersama keluarga, serta kelancaran dalam menjalankan tugas mulia mendidik generasi bangsa. 🤲✨';

        $grupSent = $this->notifyGrup('ulang_tahun', $msgGrup);

        // 2. Kirim Pesan Personal ke masing-masing guru (bila kanal personal aktif)
        $personalSentCount = 0;
        foreach ($guruList as $guru) {
            $userId = is_array($guru) ? (is_numeric($guru['id_user'] ?? null) ? (int) $guru['id_user'] : 0) : (is_numeric($guru->id_user ?? null) ? (int) $guru->id_user : 0);
            $nama = is_array($guru) ? ($guru['nama_guru'] ?? 'Bpk/Ibu Guru') : ($guru->nama_guru ?? 'Bpk/Ibu Guru');
            $usia = is_array($guru) ? ($guru['usia'] ?? null) : ($guru->usia ?? null);
            $keUsiaTeks = $usia ? ' yang ke-'.$usia : '';

            if ($userId <= 0) {
                continue;
            }

            $msgPersonal = "🎂 <b>SELAMAT ULANG TAHUN</b> 🎉\n\n"
                .'Yth. Bapak/Ibu <b>'.$this->plain($nama)."</b>,\n\n"
                .'Keluarga besar <b>'.$this->plain($namaSekolah).'</b> dengan penuh syukur mengucapkan selamat ulang tahun'.$keUsiaTeks.' pada hari ini ('.$this->plain($tanggalFormat).").\n\n"
                .'Semoga di usia yang baru ini Bapak/Ibu senantiasa dilimpahi kesehatan, umur yang berkah, kebahagiaan bersama keluarga tercinta, serta kemudahan dalam setiap langkah dan pengabdian. 🤲✨';

            $pushBody = "Selamat ulang tahun, Bapak/Ibu {$nama}.".($usia ? ' Usia ke-'.$usia.'.' : '');
            if ($this->notifyPersonal('ulang_tahun', $userId, $msgPersonal, 'Selamat Ulang Tahun', $pushBody, '', false)) {
                $personalSentCount++;
            }
        }

        return [
            'grup' => $grupSent,
            'personal' => $personalSentCount,
            'total' => count($guruList),
        ];
    }

    /**
     * Nama sekolah lengkap untuk ucapan ulang tahun.
     *
     * Sumber utama adalah tabel `setting` (kolom `sekolah`), tempat nama
     * sekolah lengkap seperti "SMA NEGERI 2 AMFOANG TIMUR" disimpan dan
     * dipakai halaman Pengaturan. Kolom itu tidak ada di `absensi_setting`,
     * jadi membaca dari sana selalu kosong dan pesan jatuh ke teks generik
     * "Sekolah" — misalnya terbaca "Keluarga besar Sekolah mengucapkan …".
     * Bila baris `setting` tidak ada atau kolomnya kosong, nilai dari
     * `absensi_setting` (nama_sekolah/sekolah) dipakai sebagai cadangan.
     */
    private function namaSekolahLengkap(): string
    {
        try {
            $nama = trim((string) (SettingsModel::current()->sekolah ?? ''));
            if ($nama !== '') {
                return $nama;
            }
        } catch (\Throwable $e) {
            Log::error('[Notification] Gagal membaca nama sekolah dari tabel setting: '.$e->getMessage());
        }

        $nama = trim((string) ($this->setting->nama_sekolah ?? $this->setting->sekolah ?? ''));

        return $nama !== '' ? $nama : 'Sekolah';
    }

    /**
     * Rekap kehadiran harian. Dikirim cron jam 18:00.
     *
     * @param  array<string, mixed>  $data
     * @return bool true bila Telegram menerimanya
     */
    public function notifyRekapHarian(array $data): bool
    {
        $hadir = is_numeric($data['hadir'] ?? null) ? (int) $data['hadir'] : 0;
        $telat = is_numeric($data['telat'] ?? null) ? (int) $data['telat'] : 0;
        $izin = is_numeric($data['izin'] ?? null) ? (int) $data['izin'] : 0;
        $sakit = is_numeric($data['sakit'] ?? null) ? (int) $data['sakit'] : 0;
        $alpha = is_numeric($data['alpha'] ?? null) ? (int) $data['alpha'] : 0;
        $dinas = is_numeric($data['dinas'] ?? null) ? (int) $data['dinas'] : 0;
        $total = is_numeric($data['total'] ?? null) ? (int) $data['total'] : 0;
        // Baris WFH & antrean verifikasi dulu tidak punya baris sendiri, jadi
        // jumlah baris di rekap ini tidak sama dengan Total Guru.
        $wfh = is_numeric($data['wfh'] ?? null) ? (int) $data['wfh'] : 0;
        $pending = is_numeric($data['pending'] ?? null) ? (int) $data['pending'] : 0;

        $msg = "📊 <b>REKAP PRESENSI HARIAN</b>\n\n"
             .'Berikut kami sampaikan rekap presensi guru pada tanggal <b>'.date('d/m/Y')."</b>:\n\n"
             ."• Total guru: <b>{$total}</b>\n"
             ."• Hadir tepat waktu: <b>{$hadir}</b>\n"
             ."• Terlambat: <b>{$telat}</b>\n"
             ."• Izin: <b>{$izin}</b>\n"
             ."• Sakit: <b>{$sakit}</b>\n"
             ."• Tugas dinas: <b>{$dinas}</b>\n"
             .($wfh > 0 ? "• Bekerja dari rumah (WFH): <b>{$wfh}</b>\n" : '')
             .($pending > 0 ? "• Menunggu verifikasi: <b>{$pending}</b>\n" : '')
             ."• Tidak hadir tanpa keterangan: <b>{$alpha}</b>\n\n"
             ."Demikian rekap presensi kami sampaikan. Terima kasih.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        return $this->notifyGrup('rekap_harian', $msg);
    }

    /**
     * Kirim rekap denda mingguan (setiap Sabtu).
     *
     * Rekap denda teks BULANAN sudah dihapus (diganti PDF tgl 1 via
     * monthlyPdf): method ini satu-satunya pengirim rekap denda teks.
     *
     * @param  array<string, mixed>  $data  Ringkasan global: total_denda, total_dibayar, sisa
     * @param  array<array-key, mixed>  $details  Detail per guru
     * @param  string  $periode  Label periode, mis. "22/09/2026 – 28/09/2026"
     * @return bool true bila Telegram menerimanya
     */
    public function notifyRekapDendaMingguan(array $data, array $details, string $periode): bool
    {
        $totalDenda = number_format((is_numeric($data['total_denda'] ?? null) ? (float) $data['total_denda'] : 0.0), 0, ',', '.');
        $totalDibayar = number_format((is_numeric($data['total_dibayar'] ?? null) ? (float) $data['total_dibayar'] : 0.0), 0, ',', '.');
        $totalCash = number_format((is_numeric($data['total_cash'] ?? null) ? (float) $data['total_cash'] : 0.0), 0, ',', '.');
        $totalPoin = number_format((is_numeric($data['total_poin'] ?? null) ? (float) $data['total_poin'] : 0.0), 0, ',', '.');
        $sisa = number_format((is_numeric($data['sisa'] ?? null) ? (float) $data['sisa'] : 0.0), 0, ',', '.');

        $msg = "💰 <b>REKAP DENDA PRESENSI MINGGUAN</b>\n\n"
             .'Berikut kami sampaikan rekap denda presensi untuk periode <b>'.$this->plain($periode)."</b>:\n\n"
             ."• Denda yang timbul minggu ini: <b>Rp {$totalDenda}</b>\n"
             ."• Pembayaran minggu ini: <b>Rp {$totalDibayar}</b>\n"
             ."   - Tunai: <b>Rp {$totalCash}</b>\n"
             ."   - Pemotongan poin: <b>Rp {$totalPoin}</b>\n"
             ."• Sisa denda akumulasi: <b>Rp {$sisa}</b>\n\n"
             ."Demikian rekap denda presensi kami sampaikan untuk menjadi perhatian Bapak/Ibu. Terima kasih.\n\n"
             .'Dikirim pada '.date('d/m/Y H:i');

        return $this->notifyGrup('rekap_denda_mingguan', $msg);
    }

    /**
     * Rekap piket harian. Dikirim manual dari tombol "Kirim ke Grup" di
     * /guru/piket/laporan oleh petugas piket hari itu.
     *
     * Kunci $data: tanggal (label tanggal, mis. "Jumat, 9 Oktober 2026"),
     * petugas (nama piket), siswa/siswa_total/siswa_bolos (per kelas,
     * angka REAL: nama_kelas,total,H,T,S,I,A,B,masuk,pulang,tanpa_pulang,
     * belum), bolos_resmi (gerbang label bolos), guru_hadir_total,
     * guru_hadir_tepat, guru_hadir_telat, guru_absen ({nama, alasan,
     * alpha}), pengirim (petugas yang menekan tombol).
     *
     * @param  array{tanggal?: string, petugas?: string[], siswa?: array<int, array<string, mixed>>, siswa_total?: array<string, mixed>, siswa_bolos?: array<int, array<string, mixed>>, bolos_resmi?: bool, guru_hadir_total?: int, guru_hadir_tepat?: int, guru_hadir_telat?: int, guru_absen?: array<int, array<string, mixed>>, pengirim?: string}  $data
     * @return bool true bila salah satu kanal grup berhasil
     */
    public function notifyRekapPiket(array $data): bool
    {
        return $this->notifyGrup('rekap_piket', $this->renderRekapPiket($data));
    }

    /**
     * Susun teks rekap piket (tanpa mengirim). Dipakai notifyRekapPiket()
     * dan bisa dipanggil untuk pratinjau/pengujian.
     *
     * @param  array{tanggal?: string, petugas?: string[], siswa?: array<int, array<string, mixed>>, siswa_total?: array<string, mixed>, siswa_bolos?: array<int, array<string, mixed>>, bolos_resmi?: bool, guru_hadir_total?: int, guru_hadir_tepat?: int, guru_hadir_telat?: int, guru_absen?: array<int, array<string, mixed>>, pengirim?: string}  $data
     */
    public function renderRekapPiket(array $data): string
    {
        $msg = "📋 <b>REKAP PIKET HARIAN</b>\n\n"
             .'Berikut kami sampaikan rekap pelaksanaan piket pada tanggal <b>'.$this->plain((string) ($data['tanggal'] ?? date('d/m/Y')))."</b>.\n";

        $petugas = array_values(array_filter(array_map('trim', (array) ($data['petugas'] ?? []))));
        if (! empty($petugas)) {
            $msg .= 'Petugas piket: '.$this->plain(implode(', ', array_slice($petugas, 0, 5)))."\n";
        }
        $msg .= "\n<b>PRESENSI SISWA PER KELAS</b>\n\n";

        $siswa = (array) ($data['siswa'] ?? []);
        if (empty($siswa)) {
            $msg .= "Belum terdapat data presensi siswa.\n";
        } else {
            foreach (array_slice($siswa, 0, 20) as $k) {
                $blmPlg = (is_numeric($k['tanpa_pulang'] ?? null) ? (int) $k['tanpa_pulang'] : 0);
                $blm = (is_numeric($k['belum'] ?? null) ? (int) $k['belum'] : 0);
                // BDR (belajar dari rumah) ditampilkan supaya total siswa
                // tidak terlihat tidak cocok dengan angka hadir.
                $bdr = (is_numeric($k['B'] ?? null) ? (int) $k['B'] : 0);
                $msg .= '• <b>'.$this->plain((is_scalar($k['nama_kelas'] ?? null) ? (string) $k['nama_kelas'] : '-')).'</b>'
                     .' ('.(is_numeric($k['total'] ?? null) ? (int) $k['total'] : 0)." siswa)\n"
                     .'   Hadir: '.(is_numeric($k['H'] ?? null) ? (int) $k['H'] : 0)
                     .' • Terlambat: '.(is_numeric($k['T'] ?? null) ? (int) $k['T'] : 0)
                     .' • Sakit: '.(is_numeric($k['S'] ?? null) ? (int) $k['S'] : 0)
                     .' • Izin: '.(is_numeric($k['I'] ?? null) ? (int) $k['I'] : 0)
                     .' • Alpa: '.(is_numeric($k['A'] ?? null) ? (int) $k['A'] : 0)
                     .($bdr > 0 ? ' • BDR: '.$bdr : '')."\n"
                     .'   Masuk: '.(is_numeric($k['masuk'] ?? null) ? (int) $k['masuk'] : 0)
                     .' • Pulang: '.(is_numeric($k['pulang'] ?? null) ? (int) $k['pulang'] : 0)
                     .($blmPlg > 0 ? " • Belum pulang: {$blmPlg}" : '')
                     .($blm > 0 ? " • Belum presensi masuk: {$blm}" : '')."\n";
            }
            if (count($siswa) > 20) {
                $msg .= '… dan '.(count($siswa) - 20)." kelas lainnya\n";
            }
            $t2 = (array) ($data['siswa_total'] ?? []);
            if (! empty($t2)) {
                $sBlmPlg = (is_numeric($t2['tanpa_pulang'] ?? null) ? (int) $t2['tanpa_pulang'] : 0);
                $sBlm = (is_numeric($t2['belum'] ?? null) ? (int) $t2['belum'] : 0);
                $sBdr = (is_numeric($t2['B'] ?? null) ? (int) $t2['B'] : 0);
                $msg .= '<b>Jumlah seluruh siswa:</b> Hadir '.(is_numeric($t2['H'] ?? null) ? (int) $t2['H'] : 0)
                     .' • Terlambat '.(is_numeric($t2['T'] ?? null) ? (int) $t2['T'] : 0)
                     .' • Sakit '.(is_numeric($t2['S'] ?? null) ? (int) $t2['S'] : 0)
                     .' • Izin '.(is_numeric($t2['I'] ?? null) ? (int) $t2['I'] : 0)
                     .' • Alpa '.(is_numeric($t2['A'] ?? null) ? (int) $t2['A'] : 0)
                     .($sBdr > 0 ? ' • BDR '.$sBdr : '')."\n"
                     .'Masuk '.(is_numeric($t2['masuk'] ?? null) ? (int) $t2['masuk'] : 0).'/'.(is_numeric($t2['total'] ?? null) ? (int) $t2['total'] : 0)
                     .' • Pulang '.(is_numeric($t2['pulang'] ?? null) ? (int) $t2['pulang'] : 0)
                     .($sBlmPlg > 0 ? " • Belum pulang {$sBlmPlg}" : '')
                     .($sBlm > 0 ? " • Belum presensi masuk {$sBlm}" : '')."\n";
            }
        }

        $bolos = array_values((array) ($data['siswa_bolos'] ?? []));
        if (! empty($bolos) && ! empty($data['bolos_resmi'])) {
            $msg .= "\n<b>SISWA MASUK TANPA ABSENSI PULANG (".count($bolos).")</b>\n\n";
            foreach (array_slice($bolos, 0, 20) as $s) {
                $msg .= '• <b>'.$this->plain((is_scalar($s['nama'] ?? null) ? (string) $s['nama'] : 'Siswa')).'</b>';
                if (trim((is_scalar($s['kelas'] ?? null) ? (string) $s['kelas'] : '')) !== '') {
                    $msg .= ' ('.$this->plain(is_scalar($s['kelas'] ?? null) ? (string) $s['kelas'] : '').')';
                }
                if (trim((is_scalar($s['jam'] ?? null) ? (string) $s['jam'] : '')) !== '') {
                    $msg .= ' — presensi masuk pukul '.$this->plain(substr(is_scalar($s['jam'] ?? null) ? (string) $s['jam'] : '', 0, 5));
                }
                $msg .= "\n";
            }
            if (count($bolos) > 20) {
                $msg .= '… dan '.(count($bolos) - 20)." siswa lainnya\n";
            }
        }

        $hadirTotal = (is_numeric($data['guru_hadir_total'] ?? null) ? (int) $data['guru_hadir_total'] : 0);
        $hadirTepat = (is_numeric($data['guru_hadir_tepat'] ?? null) ? (int) $data['guru_hadir_tepat'] : 0);
        $hadirTelat = (is_numeric($data['guru_hadir_telat'] ?? null) ? (int) $data['guru_hadir_telat'] : 0);
        $msg .= "\n<b>KEHADIRAN GURU ({$hadirTotal})</b>\n"
             .'   • Tepat waktu: '.$hadirTepat."\n"
             .'   • Terlambat: '.$hadirTelat."\n";

        $absen = array_values((array) ($data['guru_absen'] ?? []));
        $absenAlpha = [];
        $absenIzin = [];
        foreach ($absen as $g) {
            if (! empty($g['alpha'])) {
                $absenAlpha[] = $g;
            } else {
                $absenIzin[] = $g;
            }
        }
        $msg .= "\n<b>GURU TIDAK HADIR (".count($absen).")</b>\n";
        if (empty($absen)) {
            $msg .= "Seluruh guru hadir.\n";
        } else {
            if (! empty($absenAlpha)) {
                $msg .= '<b>Tidak hadir tanpa keterangan — mohon tindak lanjut ('.count($absenAlpha).")</b>\n";
                foreach (array_slice($absenAlpha, 0, 30) as $g) {
                    $msg .= '• <b>'.$this->plain((is_scalar($g['nama'] ?? null) ? (string) $g['nama'] : 'Guru'))."</b>\n";
                }
                if (count($absenAlpha) > 30) {
                    $msg .= '… dan '.(count($absenAlpha) - 30)." guru lainnya\n";
                }
            }
            foreach (array_slice($absenIzin, 0, 30) as $g) {
                $msg .= '• '.$this->plain((is_scalar($g['nama'] ?? null) ? (string) $g['nama'] : 'Guru'))
                     .' — '.$this->clip($this->plain((is_scalar($g['alasan'] ?? null) ? (string) $g['alasan'] : 'Tanpa keterangan')), 200)."\n";
            }
            if (count($absenIzin) > 30) {
                $msg .= '… dan '.(count($absenIzin) - 30)." guru lainnya\n";
            }
        }

        $msg .= "\nDemikian rekap piket hari ini kami sampaikan. Atas perhatiannya kami ucapkan terima kasih.";
        if (! empty($data['pengirim'])) {
            $msg .= "\n<i>Dikirim oleh ".$this->plain((string) $data['pengirim']).' via Laporan Piket</i>';
        }

        return $msg;
    }
}

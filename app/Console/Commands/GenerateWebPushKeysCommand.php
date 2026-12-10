<?php

namespace App\Console\Commands;

use App\Services\WebPushService;
use Illuminate\Console\Command;

/**
 * Hasilkan pasangan kunci VAPID untuk WEBPUSH_PUBLIC_KEY/WEBPUSH_PRIVATE_KEY.
 * Nilai dicetak untuk ditempel ke .env server — tidak pernah ditulis
 * otomatis ke berkas mana pun.
 */
class GenerateWebPushKeysCommand extends Command
{
    protected $signature = 'webpush:generate-keys';

    protected $description = 'Hasilkan pasangan kunci VAPID untuk web push';

    public function handle(): int
    {
        try {
            [$public, $private] = WebPushService::generateKeyPair();
        } catch (\Throwable $e) {
            $this->error('Gagal membuat kunci: '.$e->getMessage());

            return self::FAILURE;
        }

        $appUrl = config('app.url');
        $host = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;
        $subject = 'mailto:admin@'.(is_string($host) && $host !== '' ? $host : 'localhost');

        $this->line('Tambahkan ke .env server (jangan commit nilai privatnya):');
        $this->line('');
        $this->line('WEBPUSH_PUBLIC_KEY='.$public);
        $this->line('WEBPUSH_PRIVATE_KEY='.$private);
        $this->line('WEBPUSH_SUBJECT='.$subject);
        $this->line('');
        $this->warn('Simpan kunci privat di luar repo. Bila kunci berganti, semua langganan lama harus subscribe ulang.');

        return self::SUCCESS;
    }
}

<?php

namespace App\Jobs;

use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Notifikasi keterlambatan check-in.
 *
 * Scan presensi tidak boleh menunggu respons gateway WhatsApp/Telegram.
 * Bila NOTIFICATION_QUEUE_ENABLED=true (dan worker `queue:work` berjalan),
 * pengiriman dilakukan di background dengan retry; bila false, perilaku
 * lama dipertahankan (kirim langsung/sinkron di dalam request).
 */
class NotifyLateCheckinJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function __construct(
        public string $namaGuru,
        public string $jam,
        public int $menitTelat,
        public ?int $userId = null,
    ) {}

    /**
     * Titik masuk dari pemanggil (controller/service presensi):
     * dispatch ke antrean bila diaktifkan, selain itu kirim langsung.
     */
    public static function send(string $namaGuru, string $jam, int $menitTelat, ?int $userId = null): void
    {
        if ((bool) config('services.notifications.queue_enabled', false)) {
            self::dispatch($namaGuru, $jam, $menitTelat, $userId);

            return;
        }

        app(NotificationService::class)->notifyLateCheckin($namaGuru, $jam, $menitTelat, $userId);
    }

    public function handle(): void
    {
        app(NotificationService::class)->notifyLateCheckin(
            $this->namaGuru,
            $this->jam,
            $this->menitTelat,
            $this->userId,
        );
    }
}

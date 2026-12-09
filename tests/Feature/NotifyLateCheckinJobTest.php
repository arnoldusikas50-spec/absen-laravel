<?php

namespace Tests\Feature;

use App\Jobs\NotifyLateCheckinJob;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class NotifyLateCheckinJobTest extends TestCase
{
    public function test_send_dispatches_to_queue_when_queue_enabled(): void
    {
        config()->set('services.notifications.queue_enabled', true);
        Queue::fake();

        NotifyLateCheckinJob::send('Budi Santoso', '07:45', 15, 42);

        Queue::assertPushed(NotifyLateCheckinJob::class, function (NotifyLateCheckinJob $job): bool {
            return $job->namaGuru === 'Budi Santoso'
                && $job->jam === '07:45'
                && $job->menitTelat === 15
                && $job->userId === 42;
        });
    }

    public function test_send_calls_service_directly_when_queue_disabled(): void
    {
        config()->set('services.notifications.queue_enabled', false);

        $service = Mockery::mock(NotificationService::class);
        $service->shouldReceive('notifyLateCheckin')
            ->once()
            ->with('Siti Aminah', '08:00', 30, 7);
        $this->app->instance(NotificationService::class, $service);

        NotifyLateCheckinJob::send('Siti Aminah', '08:00', 30, 7);

        // Ekspektasi Mockery diverifikasi di tearDown() via Mockery::close().
        $this->addToAssertionCount(1);
    }

    public function test_handle_delegates_to_notification_service(): void
    {
        $service = Mockery::mock(NotificationService::class);
        $service->shouldReceive('notifyLateCheckin')
            ->once()
            ->with('Andi Wijaya', '07:31', 1, null);
        $this->app->instance(NotificationService::class, $service);

        (new NotifyLateCheckinJob('Andi Wijaya', '07:31', 1))->handle();

        // Ekspektasi Mockery diverifikasi di tearDown() via Mockery::close().
        $this->addToAssertionCount(1);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }
}

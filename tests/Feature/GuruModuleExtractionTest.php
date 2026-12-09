<?php

namespace Tests\Feature;

use App\Http\Controllers\Guru\AttendanceController;
use App\Http\Controllers\Guru\DendaGuruController;
use App\Http\Controllers\Guru\GoogleFaceController;
use App\Http\Controllers\Guru\IzinKoreksiController;
use App\Http\Controllers\Guru\KepsekController;
use App\Http\Controllers\Guru\NotifikasiGuruController;
use App\Http\Controllers\Guru\ProfilController;
use App\Http\Controllers\Guru\QrGuruController;
use App\Http\Controllers\Guru\RiwayatController;
use App\Http\Controllers\Guru\SesiGuruController;
use App\Http\Controllers\Guru\TeguranController;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use ReflectionException;
use Tests\TestCase;

class GuruModuleExtractionTest extends TestCase
{
    /**
     * @return array<string, array<int, string>>
     */
    private function modules(): array
    {
        return [
            GoogleFaceController::class => ['registerFace', 'getFaceRegistrationStatus', 'google', 'googleCallback'],
            KepsekController::class => ['kepsekDinasPage', 'kepsekApproveDinas', 'kepsekRejectDinas', 'kepsekPermitsPage', 'kepsekApprovePermit', 'kepsekRejectPermit', 'kepsekTeguranPage', 'kepsekDownloadTeguran'],
            TeguranController::class => ['myTeguran', 'ackTeguran', 'downloadTeguran', 'downloadTeguranSurat'],
            NotifikasiGuruController::class => ['getNotifications', 'notifPage', 'getNotifPrefs', 'saveNotifPrefs', 'telegramLink', 'telegramUnlink', 'telegramSetId', 'telegramPrefs', 'telegramTest', 'telegramPrefsSave', 'waLink', 'waTest'],
            ProfilController::class => ['profile', 'updateProfile', 'uploadFoto', 'updateLogin'],
            DendaGuruController::class => ['dendaDetail', 'dendaYtd', 'rekapDenda', 'rekapGuruPdf', 'ranking'],
            IzinKoreksiController::class => ['leaveRequest', 'getPendingLeaveCount', 'leaveQuota', 'getWfhQuota', 'correctionRequest', 'myCorrections', 'myAttendance'],
            RiwayatController::class => ['history', 'logPage', 'logPdf'],
            QrGuruController::class => ['qrCheckin', 'qrCheckout', 'qrPage', 'getActiveQrEvents'],
            SesiGuruController::class => ['loginPage', 'loginAuth', 'logoutApp', 'csrfRefresh'],
        ];
    }

    public function test_extracted_actions_live_on_new_guru_controllers_not_on_attendance_controller(): void
    {
        $god = new ReflectionClass(AttendanceController::class);

        foreach ($this->modules() as $controller => $actions) {
            $reflection = new ReflectionClass($controller);

            foreach ($actions as $action) {
                $this->assertTrue($reflection->hasMethod($action), $controller.'::'.$action);

                try {
                    $god->getMethod($action);
                    $this->fail($action.' masih ada di AttendanceController');
                } catch (ReflectionException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_shared_guru_helpers_available_via_traits(): void
    {
        $classes = [
            AttendanceController::class,
            KepsekController::class,
            TeguranController::class,
            NotifikasiGuruController::class,
            ProfilController::class,
        ];

        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);

            $this->assertTrue($reflection->hasMethod('resolveIdGuru'), $class.'::resolveIdGuru');
            $this->assertInstanceOf($class, new $class);
        }

        foreach ([AttendanceController::class, DendaGuruController::class, IzinKoreksiController::class] as $class) {
            $this->assertTrue((new ReflectionClass($class))->hasMethod('patchAbsensiHarianTable'), $class.'::patchAbsensiHarianTable');
        }

        $this->assertTrue((new ReflectionClass(QrGuruController::class))->hasMethod('bridgeQrCheckinToHarian'));
        $this->assertTrue((new ReflectionClass(QrGuruController::class))->hasMethod('calculateProgressivePenalty'));
        $this->assertTrue((new ReflectionClass(AttendanceController::class))->hasMethod('calculateProgressivePenalty'));
        $this->assertTrue((new ReflectionClass(AttendanceController::class))->hasMethod('storeCheckout'));

        $this->assertTrue((new ReflectionClass(KepsekController::class))->hasMethod('ensureKepsekAccess'));
        $this->assertTrue((new ReflectionClass(TeguranController::class))->hasMethod('pendingTeguranGate'));
        $this->assertTrue((new ReflectionClass(AttendanceController::class))->hasMethod('getDefaultSettings'));
    }

    public function test_guru_module_routes_point_to_new_controllers(): void
    {
        $expected = [
            'presensi.register-face.register_face' => GoogleFaceController::class.'@registerFace',
            'presensi.google' => GoogleFaceController::class.'@google',
            'presensi.kepsek.dinas.approve.kepsek_approve_dinas' => KepsekController::class.'@kepsekApproveDinas',
            'presensi.surat.download_teguran_surat' => TeguranController::class.'@downloadTeguranSurat',
            'presensi.get-notifications.get_notifications' => NotifikasiGuruController::class.'@getNotifications',
            'presensi.telegram-test.telegram_test' => NotifikasiGuruController::class.'@telegramTest',
            'presensi.profile' => ProfilController::class.'@profile',
            'presensi.update-profile.update_profile' => ProfilController::class.'@updateProfile',
            'presensi.denda-detail.denda_detail' => DendaGuruController::class.'@dendaDetail',
            'presensi.izin.leave_request' => IzinKoreksiController::class.'@leaveRequest',
            'presensi.history' => RiwayatController::class.'@history',
            'presensi.log.log_page' => RiwayatController::class.'@logPage',
            'presensi.qr-checkin.qr_checkin' => QrGuruController::class.'@qrCheckin',
            'presensi.qr-events.get_active_qr_events' => QrGuruController::class.'@getActiveQrEvents',
            'presensi.auth.login_auth' => SesiGuruController::class.'@loginAuth',
            'presensi.csrf-refresh.csrf_refresh' => SesiGuruController::class.'@csrfRefresh',
        ];

        foreach ($expected as $name => $action) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertSame($action, $route->getAction('controller'), $name);
        }
    }
}

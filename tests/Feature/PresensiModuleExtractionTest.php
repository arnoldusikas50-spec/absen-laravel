<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\LiburController;
use App\Http\Controllers\Admin\LokasiController;
use App\Http\Controllers\Admin\ManualController;
use App\Http\Controllers\Admin\NotifikasiController;
use App\Http\Controllers\Admin\PersetujuanController;
use App\Http\Controllers\Admin\PresensiAdminController;
use App\Http\Controllers\Admin\QrPresensiController;
use App\Http\Controllers\Admin\RekapController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\ShiftController;
use App\Http\Controllers\Admin\SuratController;
use App\Http\Controllers\Admin\WajahController;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use ReflectionException;
use Tests\TestCase;

class PresensiModuleExtractionTest extends TestCase
{
    /**
     * @return array<string, array<int, string>>
     */
    private function modules(): array
    {
        return [
            SuratController::class => ['suratTeguran', 'downloadTeguran', 'suratPanggilan', 'buatSuratTeguran', 'buatSuratPanggilan', 'kirimSuratTeguran', 'kirimNotifikasiPanggilan', 'batalkanSuratTeguran', 'batalkanSuratPanggilan', 'hitungUlangSuratPanggilan', 'downloadSuratPanggilan'],
            WajahController::class => ['pendingWajah', 'approveWajah', 'rejectWajah', 'deleteWajah', 'clearWajahHistory'],
            QrPresensiController::class => ['qrList', 'qrDelete', 'qrGenerate', 'qrToggle', 'qrCurrentToken', 'qrRekap'],
            ShiftController::class => ['shiftPage', 'saveShift', 'deleteShift', 'assignShift', 'unassignShift', 'toggleShift'],
            LokasiController::class => ['locations', 'saveLocation', 'setLocationUtama', 'deleteLocation'],
            LiburController::class => ['holidays', 'saveHoliday', 'deleteHoliday', 'syncHolidays'],
            BackupController::class => ['backupDatabase', 'backupDataJson', 'restoreDataJson', 'cleanOldPhotos'],
            NotifikasiController::class => ['testNotification', 'waLinks', 'waVerifyUser', 'notifikasiStatus', 'telegramLinks', 'telegramUnlinkUser', 'telegramTestUser', 'notifConfig', 'saveNotifConfig'],
            RekapController::class => ['rekap', 'exportRekap', 'exportPdf', 'rekapSemester', 'generateRekapSemester', 'exportRekapSemester', 'exportRekapSemesterPdf', 'kirimRekapBulanan'],
            PersetujuanController::class => ['pendingDinas', 'pendingPermits', 'approvePermit', 'rejectPermit', 'approveDinas', 'rejectDinas', 'permits', 'saveManualPermit', 'deletePermit', 'pendingKoreksi', 'approveKoreksi', 'rejectKoreksi', 'pendingVerifikasi', 'verifyVerifikasi', 'rejectVerifikasi', 'izinPulangPending', 'approveIzinPulang', 'rejectIzinPulang'],
            ManualController::class => ['manualAbsen', 'batchManualAbsen', 'processManualCheckin', 'processManualCheckout', 'getAttendanceStatus', 'deleteAttendance', 'batchAttendanceStatus', 'recalculateDayAttendance', 'doRecalculateDate'],
            SettingController::class => ['setting', 'saveSetting'],
        ];
    }

    public function test_extracted_actions_live_on_new_controllers_not_on_presensi_admin(): void
    {
        $god = new ReflectionClass(PresensiAdminController::class);

        foreach ($this->modules() as $controller => $actions) {
            $reflection = new ReflectionClass($controller);

            foreach ($actions as $action) {
                $this->assertTrue($reflection->hasMethod($action), $controller.'::'.$action);

                try {
                    $god->getMethod($action);
                    $this->fail($action.' masih ada di PresensiAdminController');
                } catch (ReflectionException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_absensi_alias_get_routes_redirect_to_presensi_canonical(): void
    {
        $response = $this->get('/admin/absensi/rekap?bulan=12&tahun=2026');

        $response->assertStatus(302);
        $this->assertStringContainsString('/admin/presensi/rekap', (string) $response->headers->get('Location'));

        $this->get('/admin/absensi/settings')
            ->assertRedirect('/admin/presensi/setting');
        $this->get('/admin/absensi/izin')
            ->assertRedirect('/admin/presensi/dinas');

        // POST alias lama sudah dihapus (tidak dipakai UI mana pun).
        $this->post('/admin/absensi/denda/recalculate')->assertNotFound();
    }

    public function test_short_admin_alias_get_routes_redirect_to_presensi_canonical(): void
    {
        $this->get('/admin/manual')->assertRedirect('/admin/presensi/manual');
        $this->get('/admin/setting')->assertRedirect('/admin/presensi/setting');
        // Alias pendek backup dihapus: endpoint kanonis kini POST-only,
        // redirect GET tidak lagi berguna.
        $this->get('/admin/backup')->assertNotFound();
        $this->get('/admin/libur')->assertRedirect('/admin/presensi/libur');

        // POST alias pendek sudah dihapus.
        $this->post('/admin/manual-checkin')->assertNotFound();
        $this->post('/admin/restore')->assertNotFound();
    }

    public function test_shared_presensi_helpers_available_via_traits_on_all_controllers(): void
    {
        $classes = [
            PresensiAdminController::class,
            PersetujuanController::class,
            ManualController::class,
            SettingController::class,
        ];

        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);

            $this->assertTrue($reflection->hasMethod('patchAbsensiHarianTable'), $class.'::patchAbsensiHarianTable');
            // Instansiasi membuktikan komposisi trait (RecalculatePresensiHelpers
            // memakai AttendancePenaltyHelpers) tidak konflik.
            $this->assertInstanceOf($class, new $class);
        }

        foreach ([PersetujuanController::class, ManualController::class] as $class) {
            $reflection = new ReflectionClass($class);

            $this->assertTrue($reflection->hasMethod('recalculateCheckin'), $class.'::recalculateCheckin');
            $this->assertTrue($reflection->hasMethod('recalculateCheckout'), $class.'::recalculateCheckout');
            $this->assertTrue($reflection->hasMethod('calculateProgressivePenalty'), $class.'::calculateProgressivePenalty');
        }
    }

    public function test_module_routes_point_to_new_controllers(): void
    {
        $expected = [
            'admin.presensi.surat-teguran.surat_teguran' => SuratController::class.'@suratTeguran',
            'admin.presensi.surat-panggilan.surat_panggilan' => SuratController::class.'@suratPanggilan',
            'admin.presensi.wajah.pending_wajah' => WajahController::class.'@pendingWajah',
            'admin.presensi.qr.qr_list' => QrPresensiController::class.'@qrList',
            'admin.presensi.shift.shift_page' => ShiftController::class.'@shiftPage',
            'admin.presensi.lokasi.locations' => LokasiController::class.'@locations',
            'admin.presensi.libur.holidays' => LiburController::class.'@holidays',
            'admin.presensi.libur.holidays' => LiburController::class.'@holidays',
            'admin.presensi.lokasi.locations' => LokasiController::class.'@locations',
            'admin.presensi.backup.backup_database' => BackupController::class.'@backupDatabase',
            'admin.presensi.notif-config.notif_config' => NotifikasiController::class.'@notifConfig',
            'admin.presensi.rekap.export.export_rekap' => RekapController::class.'@exportRekap',
            'admin.presensi.dinas.pending_dinas' => PersetujuanController::class.'@pendingDinas',
            'admin.presensi.izin-pulang.approve' => PersetujuanController::class.'@approveIzinPulang',
            'admin.presensi.manual.manual_absen' => ManualController::class.'@manualAbsen',
            'admin.presensi.recalculate-day.recalculate_day_attendance' => ManualController::class.'@recalculateDayAttendance',
            'admin.presensi.setting' => SettingController::class.'@setting',
            'admin.presensi.setting.save.save_setting' => SettingController::class.'@saveSetting',
        ];

        foreach ($expected as $name => $action) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertSame($action, $route->getAction('controller'), $name);
        }
    }
}

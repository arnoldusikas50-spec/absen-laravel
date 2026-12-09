<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DendaController;
use App\Http\Controllers\Admin\PresensiAdminController;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use ReflectionException;
use Tests\TestCase;

class DendaControllerExtractionTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function dendaActions(): array
    {
        return [
            'daftarDenda',
            'exportDendaPdf',
            'kirimRekapDenda',
            'recalculateMonthlyDenda',
            'markLunas',
            'batalLunas',
            'bayarDendaNominal',
            'previewDistribusi',
            'laporanPembayaran',
            'exportLaporanPdf',
        ];
    }

    public function test_denda_actions_live_on_denda_controller(): void
    {
        $reflection = new ReflectionClass(DendaController::class);

        foreach ($this->dendaActions() as $action) {
            $this->assertTrue($reflection->hasMethod($action), $action);
            $this->assertTrue($reflection->getMethod($action)->isPublic(), $action);
        }
    }

    public function test_denda_actions_removed_from_presensi_admin_controller(): void
    {
        $reflection = new ReflectionClass(PresensiAdminController::class);

        foreach ($this->dendaActions() as $action) {
            try {
                $reflection->getMethod($action);
                $this->fail($action.' masih ada di PresensiAdminController');
            } catch (ReflectionException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_shared_helpers_available_on_both_controllers_via_traits(): void
    {
        $shared = [
            'calculateProgressivePenalty',
            'calculateProgressiveRewardPoints',
            'izinPulangMenahanPenalti',
            'patchAbsensiSettingTable',
            'periodeRekap',
        ];

        foreach ($shared as $helper) {
            $this->assertTrue((new ReflectionClass(DendaController::class))->hasMethod($helper), 'Denda: '.$helper);
            $this->assertTrue((new ReflectionClass(PresensiAdminController::class))->hasMethod($helper), 'Presensi: '.$helper);
        }
    }

    public function test_denda_routes_point_to_denda_controller(): void
    {
        $expected = [
            'admin.presensi.denda.daftar_denda' => 'daftarDenda',
            'admin.presensi.denda.mark-lunas.mark_lunas' => 'markLunas',
            'admin.presensi.denda.recalculate.recalculate_monthly_denda' => 'recalculateMonthlyDenda',
            // Nama admin.absensi.denda.* kini redirect ke presensi
            // (diuji di PresensiModuleExtractionTest).
        ];

        foreach ($expected as $name => $action) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertSame(
                DendaController::class.'@'.$action,
                $route->getAction('controller'),
                $name,
            );
        }
    }
}

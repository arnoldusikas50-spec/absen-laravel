<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\Admin\Concerns\KoreksiApprovalHelpers;
use App\Http\Controllers\Admin\Concerns\PersetujuanDinasVerifikasiHelpers;
use App\Http\Controllers\Admin\Concerns\PersetujuanPermitHelpers;
use App\Http\Controllers\Admin\Concerns\RecalculatePresensiHelpers;
use App\Http\Controllers\Admin\Concerns\RekapPeriodeHelpers;
use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\DashboardModel;

/**
 * Admin Controller untuk persetujuan izin, dinas, koreksi, verifikasi, dan izin pulang awal.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class PersetujuanController extends BaseController
{
    use AttendancePenaltyHelpers;
    use KoreksiApprovalHelpers;
    use PersetujuanDinasVerifikasiHelpers;
    use PersetujuanPermitHelpers;
    use RecalculatePresensiHelpers;
    use RekapPeriodeHelpers;

    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }
}

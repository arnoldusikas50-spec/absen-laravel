<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\DashboardModel;
use App\Services\HariLiburService;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk hari libur (jalur presensi).
 *
 * Logika save/delete/sync berada di HariLiburService dan dipakai bersama
 * KalenderController (jalur kalender akademik).
 */
class LiburController extends BaseController
{
    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Holiday Management (Hari Libur)
     */
    public function holidays(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiLiburTable();

        $db = DB::connection();
        $holidays = $db->table('absensi_hari_libur')->orderBy('tanggal', 'desc')->get();

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.holidays', [
            'title' => 'Hari Libur Absensi',
            'judul' => 'Hari Libur',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'holidays' => $holidays,
        ]);
    }

    public function saveHoliday(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $result = (new HariLiburService)->save($this->request->all());

        return $this->respond($result['status'], $result['message']);
    }

    public function deleteHoliday(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $result = (new HariLiburService)->delete(static::intVal($this->request->input('id') ?? 0));

        return $this->respond($result['status'], $result['message']);
    }

    public function syncHolidays(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $result = (new HariLiburService)->sync(static::strVal($this->request->input('year') ?? ''));

        // Perilaku lama jalur presensi: status false bila ada entri yang dilewati.
        return $this->respond($result['status'] && $result['skipped'] === 0, $result['message']);
    }

    private function patchAbsensiLiburTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_hari_libur')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'tanggal' => ['type' => 'DATE'],
                'keterangan' => ['type' => 'VARCHAR', 'constraint' => 255],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_hari_libur', true);
        }
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceLocationModel;
use App\Models\AttendanceModel;
use App\Models\DashboardModel;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk lokasi/geofence presensi.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class LokasiController extends BaseController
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
     * Location Management Page
     */
    public function locations(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiLokasiTable();

        $locationModel = new AttendanceLocationModel;
        $locations = $locationModel->newQuery()->get();

        // Get setting & active year/semester
        $appSetting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $appSetting) {
            $appSetting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.locations', [
            'title' => 'Data Lokasi Kantor',
            'judul' => 'Lokasi Kantor',
            'setting' => $appSetting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'locations' => $locations,
        ]);
    }

    /**
     * Save Location
     */
    public function saveLocation(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiLokasiTable();
        $locationModel = new AttendanceLocationModel;

        $id = $this->request->input('id');
        $namaLokasi = trim(static::strVal($this->request->input('nama_lokasi') ?? ''));
        $lat = static::floatVal($this->request->input('lat'));
        $lng = static::floatVal($this->request->input('lng'));
        $radius = static::intVal($this->request->input('radius_meter'));
        $keterangan = trim(static::strVal($this->request->input('keterangan') ?? ''));

        // ── Validasi Input ──────────────────────────────────────────
        if (empty($namaLokasi)) {
            return $this->respond(false, 'Nama lokasi wajib diisi');
        }
        if (strlen(static::strVal($namaLokasi)) > 100) {
            return $this->respond(false, 'Nama lokasi maksimal 100 karakter');
        }
        if ($lat < -90 || $lat > 90 || ($lat == 0 && $lng == 0)) {
            return $this->respond(false, 'Latitude tidak valid (harus antara -90 dan 90, tidak boleh 0,0)');
        }
        if ($lng < -180 || $lng > 180) {
            return $this->respond(false, 'Longitude tidak valid (harus antara -180 dan 180)');
        }
        if ($radius < 10 || $radius > 5000) {
            return $this->respond(false, 'Radius harus antara 10 dan 5000 meter');
        }
        // ── End Validasi ────────────────────────────────────────────

        $data = [
            'nama_lokasi' => $namaLokasi,
            'lat' => $lat,
            'lng' => $lng,
            'radius_meter' => $radius,
            'keterangan' => $keterangan,
            'is_utama' => 0,   // diurus terpisah lewat setUtama() (hanya satu yang boleh utama)
        ];

        if ($id) {
            $locationModel->where('id', static::intVal($id))->update($data);
            $targetId = static::intVal($id);
            $msg = 'Lokasi berhasil diperbarui';
        } else {
            // baris baru diambil langsung dari insertGetId().
            $targetId = (int) $locationModel->insertGetId($data);
            $msg = 'Lokasi berhasil ditambahkan';
        }

        // ── Lokasi utama ────────────────────────────────────────────
        // Hanya boleh satu lokasi berflag is_utama=1. Operator bisa menandai
        // lewat checkbox di form, atau membatalkannya (is_utama=0).
        $isUtama = $this->request->input('is_utama');
        $ssoon = $this->request->input('set_utama');   // 1 = jadikan utama, 0 = lepas

        if ($ssoon !== null && trim(static::strVal($ssoon)) !== '') {
            $locationModel->setUtama((static::intVal($ssoon)) === 1 ? $targetId : 0);
        } elseif ($isUtama !== null && trim(static::strVal($isUtama)) !== '') {
            $locationModel->setUtama((static::intVal($isUtama)) === 1 ? $targetId : 0);
        } else {
            $locationModel->ensureAdaUtama();
        }

        $utama = $locationModel->getUtama();
        if ($utama && static::intVal($utama->id) === $targetId && (static::intVal($ssoon) === 1 || static::intVal($isUtama) === 1)) {
            $msg .= ' — ditandai sebagai lokasi utama';
        }

        // Row bisa saja sudah hilang (id kiriman lama/rusak) — first() null
        // akan fatal di produksi (DBDebug melempar), jadi aman-kan dulu.
        // find(), bukan first($id, true): first() Eloquent memperlakukan argumen
        // pertama sebagai daftar kolom sehingga query jadi `select 2 from ...`.
        $rowTersimpan = $targetId > 0 ? AttendanceLocationModel::query()->find($targetId) : null;

        return $this->respond(true, $msg, [
            'is_utama' => $rowTersimpan ? static::intVal($rowTersimpan->is_utama) : 0,
        ]);
    }

    /**
     * Tandai / lepas lokasi utama dari daftar (tombol bintang di kartu).
     * POST admin/presensi/lokasi/utama {id, aktif: 1|0}
     */
    public function setLocationUtama(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiLokasiTable();
        $locationModel = new AttendanceLocationModel;

        $id = static::intVal($this->request->input('id'));
        $aktif = static::intVal($this->request->input('aktif'));

        if ($id <= 0 || ! AttendanceLocationModel::query()->find($id)) {
            return $this->respond(false, 'Lokasi tidak ditemukan');
        }

        $utama = $locationModel->setUtama($aktif === 1 ? $id : 0);

        return $this->respond(true, $aktif === 1
            ? 'Lokasi ditandai sebagai utama'
            : 'Penandaan lokasi utama dilepas', [
                'is_utama' => $aktif === 1 ? 1 : 0,
                'utama_id' => $utama ? static::intVal($utama->id) : 0,
            ]);
    }

    /**
     * Delete Location
     */
    public function deleteLocation(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = $this->request->input('id');
        $locationModel = new AttendanceLocationModel;

        if ($id) {
            $locationModel->where('id', $id)->delete();
            // Bila yang terhapus adalah lokasi utama, pastikan ada satu lagi
            // yang menjadi acuan koordinat absen manual.
            $locationModel->ensureAdaUtama();

            return $this->respond(true, 'Lokasi berhasil dihapus');
        }

        return $this->respond(false, 'ID tidak valid');
    }

    /**
     * Helper to patch absensi_lokasi table if columns are missing
     */
    private function patchAbsensiLokasiTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        // If table doesn't exist, create it
        if (! Schema::hasTable('absensi_lokasi')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'nama_lokasi' => ['type' => 'VARCHAR', 'constraint' => 100],
                'is_utama' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => true],
                'lat' => ['type' => 'DECIMAL', 'constraint' => '10,8'],
                'lng' => ['type' => 'DECIMAL', 'constraint' => '11,8'],
                'radius_meter' => ['type' => 'INT', 'constraint' => 11, 'default' => 100],
                'keterangan' => ['type' => 'TEXT', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_lokasi', true);

            return;
        }

        // Check columns
        $cols = [
            'nama_lokasi' => ['type' => 'VARCHAR', 'constraint' => 100],
            'is_utama' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => true],
            'lat' => ['type' => 'DECIMAL', 'constraint' => '10,8'],
            'lng' => ['type' => 'DECIMAL', 'constraint' => '11,8'],
            'radius_meter' => ['type' => 'INT', 'constraint' => 11, 'default' => 100],
            'keterangan' => ['type' => 'TEXT', 'null' => true],
        ];

        foreach ($cols as $field => $def) {
            if (! Schema::hasColumn('absensi_lokasi', $field)) {
                $forge->addColumn('absensi_lokasi', [$field => $def]);
            }
        }
    }
}

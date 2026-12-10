<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\DashboardModel;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk shift kerja guru.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class ShiftController extends BaseController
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
     * Shift kerja per guru: daftar shift + penugasan.
     */
    public function shiftPage(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiShiftTables();
        $db = DB::connection();

        $shifts = $db->table('absensi_shift')->orderBy('jam_masuk', 'asc')->get();
        $anggota = [];
        $counts = [];
        if (Schema::hasTable('absensi_shift_anggota')) {
            $rows = $db->table('absensi_shift_anggota as a')
                ->select('a.*', 's.nama as shift_nama')->selectRaw('COALESCE(g.nama_guru, u.username) as nama_guru')
                ->join('absensi_shift as s', 's.id', '=', 'a.shift_id')
                ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
                ->orderBy('s.jam_masuk', 'asc')
                ->orderBy('nama_guru', 'asc')
                ->get();
            foreach ($rows as $r) {
                $anggota[$r->shift_id][] = $r;
                $counts[$r->shift_id] = ($counts[$r->shift_id] ?? 0) + 1;
            }
        }

        $guruList = [];
        if (Schema::hasTable('users_groups')) {
            $guruList = $db->table('users as u')
                ->select('u.id')->selectRaw('COALESCE(g.nama_guru, u.username) as nama')
                ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)
                ->where('u.active', 1)
                ->orderBy('nama', 'asc')
                ->get();
        }

        $appSetting = $this->getSettingRow();

        return view('admin.presensi.shift', [
            'title' => 'Shift Kerja Guru',
            'judul' => 'Shift Kerja Guru',
            'setting' => $appSetting ?: (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'],
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'shifts' => $shifts,
            'anggota' => $anggota,
            'counts' => $counts,
            'guruList' => $guruList,
        ]);
    }

    public function saveShift(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $this->patchAbsensiShiftTables();
        $db = DB::connection();

        $id = static::intVal($this->request->input('id') ?? 0);
        $nama = trim(static::strVal($this->request->input('nama') ?? ''));
        $jamMasuk = static::strVal($this->request->input('jam_masuk') ?? '');
        $jamPulang = static::strVal($this->request->input('jam_pulang') ?? '');
        $graceRaw = trim(static::strVal($this->request->input('grace_menit') ?? ''));

        if ($nama === '' || mb_strlen(static::strVal($nama)) > 100) {
            return $this->respond(false, 'Nama shift wajib diisi (maks 100 karakter).');
        }
        // Cegah nama shift kembar (case-insensitive, abaikan diri sendiri saat edit).
        $dupSql = 'SELECT COUNT(*) AS c FROM `absensi_shift` WHERE LOWER(nama) = ?'.($id > 0 ? ' AND id != ?' : '');
        $dupParams = $id > 0 ? [strtolower(static::strVal($nama)), $id] : [strtolower(static::strVal($nama))];
        $dupRow = $db->select($dupSql, $dupParams)[0] ?? null;
        $dupCount = static::intVal($dupRow->c ?? 0);
        if ($dupCount > 0) {
            return $this->respond(false, 'Nama shift "'.$nama.'" sudah dipakai. Gunakan nama lain.');
        }
        foreach (['jam_masuk' => $jamMasuk, 'jam_pulang' => $jamPulang] as $label => $val) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $val)) {
                return $this->respond(false, "Format $label tidak valid (HH:MM).");
            }
        }
        // Shift malam/overnight belum didukung threshold (jam_pulang harus >
        // jam_masuk di hari yang sama; dulu: lolos lalu merusak status).
        $masukLen = strlen(static::strVal($jamMasuk)) === 5 ? $jamMasuk.':00' : $jamMasuk;
        $pulangLen = strlen(static::strVal($jamPulang)) === 5 ? $jamPulang.':00' : $jamPulang;
        if (strtotime(static::strVal($pulangLen)) <= strtotime(static::strVal($masukLen))) {
            return $this->respond(false, 'Jam pulang harus setelah jam masuk (shift overnight belum didukung).');
        }
        $grace = null;
        if ($graceRaw !== '') {
            if (! ctype_digit($graceRaw) || static::intVal($graceRaw) > 120) {
                return $this->respond(false, 'Toleransi 0–120 menit, atau kosongkan untuk ikut global.');
            }
            $grace = static::intVal($graceRaw);
        }

        $data = [
            'nama' => $nama,
            'jam_masuk' => $masukLen,
            'jam_pulang' => $pulangLen,
            'grace_menit' => $grace,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($id > 0) {
            $exists = $db->table('absensi_shift')->where('id', $id)->first();
            if (! $exists) {
                return $this->respond(false, 'Shift tidak ditemukan.');
            }
            $db->table('absensi_shift')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            $db->table('absensi_shift')->insert($data);
            $id = DB::getPdo()->lastInsertId();
        }

        return $this->respond(true, 'Shift berhasil disimpan', ['id' => $id]);
    }

    public function deleteShift(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $this->patchAbsensiShiftTables();
        $db = DB::connection();
        $id = static::intVal($this->request->input('id') ?? 0);
        if ($id <= 0) {
            return $this->respond(false, 'ID shift tidak valid.');
        }

        $shift = $db->table('absensi_shift')->where('id', $id)->first();
        if (! $shift) {
            return $this->respond(false, 'Shift tidak ditemukan.');
        }
        $memberCount = $db->table('absensi_shift_anggota')->where('shift_id', $id)->count();

        DB::beginTransaction();
        try {
            $db->table('absensi_shift_anggota')->where('shift_id', $id)->delete();
            $db->table('absensi_shift')->where('id', $id)->delete();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->respond(false, 'Gagal menghapus shift.', null, null, 500);
        }

        $msg = 'Shift "'.($shift->nama ?? '').'" dihapus';
        if ($memberCount > 0) {
            $msg .= " beserta {$memberCount} penugasannya";
        }

        return $this->respond(true, $msg.'.');
    }

    public function assignShift(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $this->patchAbsensiShiftTables();
        $db = DB::connection();

        $shiftId = static::intVal($this->request->input('shift_id') ?? 0);
        $userId = static::intVal($this->request->input('user_id') ?? 0);
        $hari = static::intVal($this->request->input('hari') ?? 0);

        if ($shiftId <= 0 || $userId <= 0) {
            return $this->respond(false, 'Shift dan guru wajib dipilih.');
        }
        if ($hari < 0 || $hari > 7) {
            return $this->respond(false, 'Hari tidak valid (0=semua hari, 1–7=Senin–Minggu).');
        }
        $shift = $db->table('absensi_shift')->where('id', $shiftId)->where('active', 1)->first();
        if (! $shift) {
            return $this->respond(false, 'Shift tidak ditemukan / nonaktif.');
        }
        $user = $db->table('users')->where('id', $userId)->first();
        if (! $user) {
            return $this->respond(false, 'User tidak ditemukan.');
        }
        // Hanya guru (group 2) yang memakai jadwal shift; dropdown sudah
        // memfilter, tapi POST mentah bisa membawa user lain.
        if (Schema::hasTable('users_groups')) {
            $isGuru = $db->table('users_groups')->where('user_id', $userId)->where('group_id', 2)->count() > 0;
            if (! $isGuru) {
                return $this->respond(false, 'Hanya guru yang bisa ditugaskan ke shift.');
            }
        }
        $dup = $db->table('absensi_shift_anggota')
            ->where('shift_id', $shiftId)->where('user_id', $userId)->where('hari', $hari)
            ->count();
        if ($dup > 0) {
            return $this->respond(false, 'Penugasan ini sudah ada.');
        }
        // Tolak konflik: satu user tidak boleh punya 2 shift berbeda yang
        // tumpang tindih (hari sama, atau salah satunya hari=0/semua hari).
        // Resolver diam-diam memakai shift id terkecil → membingungkan.
        $conflict = $db->select(
            'SELECT a.hari, s.nama FROM absensi_shift_anggota a JOIN absensi_shift s ON s.id = a.shift_id WHERE a.user_id = ? AND a.shift_id != ? AND (a.hari = ? OR a.hari = 0 OR ? = 0) LIMIT 1',
            [$userId, $shiftId, $hari, $hari]
        )[0] ?? null;
        if ($conflict) {
            $namaHari = [0 => 'semua hari', 1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
            $hariTxt = $namaHari[$hari];

            return $this->respond(false, "Bentrok dengan shift \"{$conflict->nama}\" untuk {$hariTxt}. Lepaskan dulu penugasan lama.");
        }

        try {
            $db->table('absensi_shift_anggota')->insert([
                'shift_id' => $shiftId,
                'user_id' => $userId,
                'hari' => $hari,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // Race (klik ganda): UNIQUE(user_id, hari, shift_id) → pesan ramah
            if (stripos($e->getMessage(), 'uplicate') !== false || (int) $e->getCode() === 1062) {
                return $this->respond(false, 'Penugasan ini sudah ada.');
            }
            throw $e;
        }

        return $this->respond(true, 'Guru ditugaskan ke shift.');
    }

    public function unassignShift(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $this->patchAbsensiShiftTables();
        $db = DB::connection();
        $id = static::intVal($this->request->input('id') ?? 0);
        if ($id <= 0) {
            return $this->respond(false, 'ID penugasan tidak valid.');
        }
        $exists = $db->table('absensi_shift_anggota')->where('id', $id)->first();
        if (! $exists) {
            return $this->respond(false, 'Penugasan shift tidak ditemukan.');
        }
        $db->table('absensi_shift_anggota')->where('id', $id)->delete();

        return $this->respond(true, 'Penugasan shift dihapus.');
    }

    /**
     * Aktif/nonaktif shift (shift nonaktif diabaikan resolver & tak bisa ditugaskan).
     */
    public function toggleShift(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $this->patchAbsensiShiftTables();
        $db = DB::connection();
        $id = static::intVal($this->request->input('id') ?? 0);
        $active = $this->request->input('active') ? 1 : 0;
        if ($id <= 0) {
            return $this->respond(false, 'ID shift tidak valid.');
        }
        $exists = $db->table('absensi_shift')->where('id', $id)->first();
        if (! $exists) {
            return $this->respond(false, 'Shift tidak ditemukan.');
        }
        $db->table('absensi_shift')->where('id', $id)->update([
            'active' => $active,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->respond(true, $active ? 'Shift diaktifkan.' : 'Shift dinonaktifkan (resolver mengabaikannya).');
    }

    private function patchAbsensiShiftTables(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_shift')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'nama' => ['type' => 'VARCHAR', 'constraint' => 100],
                'jam_masuk' => ['type' => 'TIME', 'default' => '07:30:00'],
                'jam_pulang' => ['type' => 'TIME', 'default' => '15:00:00'],
                'grace_menit' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_shift', true);
        } else {
            // Tabel warisan bisa ada dengan struktur lama (tanpa kolom nama, dst.)
            // → lengkapi kolom yang hilang agar query tidak 500.
            $shiftCols = [
                'nama' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
                'jam_masuk' => ['type' => 'TIME', 'null' => true],
                'jam_pulang' => ['type' => 'TIME', 'null' => true],
                'grace_menit' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ];
            foreach ($shiftCols as $col => $def) {
                if (! Schema::hasColumn('absensi_shift', $col)) {
                    try {
                        $forge->addColumn('absensi_shift', [$col => $def]);
                    } catch (\Throwable $e) {
                        Log::error("patch absensi_shift.$col gagal: ".$e->getMessage());
                    }
                }
            }
        }
        if (! Schema::hasTable('absensi_shift_anggota')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'shift_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'hari' => ['type' => 'TINYINT', 'constraint' => 2, 'default' => 0],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->addUniqueKey(['user_id', 'hari', 'shift_id']);
            $forge->addKey('shift_id');
            $forge->createTable('absensi_shift_anggota', true);
        } else {
            // Pastikan unique key pencegah double-assign ada di tabel lama
            try {
                $hasUq = count($db->select("SHOW INDEX FROM `absensi_shift_anggota` WHERE Key_name = 'user_id'")) > 0
                    || count($db->select("SHOW INDEX FROM `absensi_shift_anggota` WHERE Non_unique = 0 AND Column_name = 'user_id'")) > 0;
                if (! $hasUq) {
                    // Bersihkan duplikat dulu agar ADD UNIQUE tidak gagal
                    $db->statement('DELETE a FROM `absensi_shift_anggota` a INNER JOIN `absensi_shift_anggota` b ON a.user_id = b.user_id AND a.hari = b.hari AND a.shift_id = b.shift_id AND a.id > b.id');
                    $db->statement('ALTER TABLE `absensi_shift_anggota` ADD UNIQUE KEY `user_id` (user_id, hari, shift_id)');
                }
            } catch (\Throwable $e) {
                Log::error('patch unique absensi_shift_anggota gagal: '.$e->getMessage());
            }
        }
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Libraries\QrToken;
use App\Models\AttendanceModel;
use App\Models\DashboardModel;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk QR presensi acara guru.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class QrPresensiController extends BaseController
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
     * QR Code Event List
     */
    public function qrList(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $this->patchAbsensiQrTable();
        $this->patchAbsensiQrLogTable();

        $events = $db->table('absensi_qr')
            ->orderBy('tanggal', 'desc')
            ->orderBy('jam_mulai', 'desc')
            ->get();

        // Hitung peserta (scan masuk) per event dalam 1 query (hindari N+1)
        $pesertaCounts = [];
        if (Schema::hasTable('absensi_qr_log') && $events->isNotEmpty()) {
            try {
                $countBuilder = $db->table('absensi_qr_log')
                    ->select('qr_id')->selectRaw('COUNT(*) AS total');
                if (Schema::hasColumn('absensi_qr_log', 'jenis')) {
                    $countBuilder->where('jenis', 'masuk');
                }
                $rows = $countBuilder
                    ->groupBy('qr_id')
                    ->get();
                foreach ($rows as $r) {
                    $pesertaCounts[static::intVal($r->qr_id)] = static::intVal($r->total);
                }
            } catch (\Throwable $e) {
                Log::error('[qrList] count peserta: '.$e->getMessage());
            }
        }

        $appSetting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        return view('admin.presensi.qr_list', [
            'title' => 'QR Code Presensi',
            'judul' => 'QR Code Presensi',
            'setting' => $appSetting ?: (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'],
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'events' => $events,
            'pesertaCounts' => $pesertaCounts,
            'today' => date('Y-m-d'),
        ]);
    }

    /**
     * Hapus event QR. Ditolak bila sudah ada riwayat scan (lindungi audit).
     */
    public function qrDelete(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($this->request->input('id') ?? 0);
        if ($id <= 0) {
            return $this->respond(false, 'ID event tidak valid');
        }

        $db = DB::connection();
        $this->patchAbsensiQrTable();

        $event = $db->table('absensi_qr')->where('id', $id)->first();
        if (! $event) {
            return $this->respond(false, 'Event tidak ditemukan');
        }

        if (Schema::hasTable('absensi_qr_log')) {
            $used = $db->table('absensi_qr_log')->where('qr_id', $id)->count();
            if ($used > 0) {
                return $this->respond(false, "Event tidak dapat dihapus karena sudah memiliki {$used} riwayat scan. Nonaktifkan saja agar tak dipakai lagi.");
            }
        }

        $db->table('absensi_qr')->where('id', $id)->delete();

        return $this->respond(true, 'Event "'.($event->nama_acara ?? '').'" dihapus');
    }

    /**
     * Generate QR Code Event
     */
    public function qrGenerate(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $db = DB::connection();
        $this->patchAbsensiQrTable();

        $namaAcara = trim(static::strVal($this->request->input('nama_acara') ?? ''));
        $tanggal = trim(static::strVal($this->request->input('tanggal')) ?: date('Y-m-d'));
        $jamMulai = trim(static::strVal($this->request->input('jam_mulai')) ?: '07:00');
        $jamSelesai = trim(static::strVal($this->request->input('jam_selesai')) ?: '16:00');
        $lokasi = mb_substr(trim(static::strVal($this->request->input('lokasi') ?? '')), 0, 255);

        if (mb_strlen(static::strVal($namaAcara)) < 3 || mb_strlen(static::strVal($namaAcara)) > 255) {
            return $this->respond(false, 'Nama acara 3–255 karakter');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return $this->respond(false, 'Format tanggal tidak valid');
        }
        $timeRe = '/^([01]\d|2[0-3]):[0-5]\d$/';
        if (! preg_match($timeRe, $jamMulai) || ! preg_match($timeRe, $jamSelesai)) {
            return $this->respond(false, 'Format jam tidak valid (HH:MM)');
        }
        if ($jamSelesai <= $jamMulai) {
            return $this->respond(false, 'Jam selesai harus setelah jam mulai');
        }

        // Mode rotating (default): token 6 digit berganti tiap interval — QR wajib
        // tampil di layar & di-refresh. Mode static: token tetap untuk QR cetak/poster.
        $mode = $this->request->input('mode') === 'static' ? 'static' : 'rotating';
        $interval = static::intVal($this->request->input('interval_detik') ?: 60);
        $interval = QrToken::normalizeInterval($interval);

        if ($mode === 'rotating') {
            $secret = QrToken::generateSecret();
            // Identifier internal; TIDAK PERNAH diterima sebagai token check-in.
            $token = 'EVT-'.bin2hex(random_bytes(8));
            $displayToken = QrToken::current($secret, $interval);
        } else {
            $secret = null;
            $token = bin2hex(random_bytes(24));
            $displayToken = $token;
        }

        $db->table('absensi_qr')->insert([
            'nama_acara' => $namaAcara,
            'token' => $token,
            'tanggal' => $tanggal,
            'jam_mulai' => $jamMulai.':00',
            'jam_selesai' => $jamSelesai.':00',
            'lokasi' => $lokasi,
            'secret' => $secret,
            'interval_detik' => $interval,
            'mode' => $mode,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $id = DB::getPdo()->lastInsertId();
        $url = url("qr/{$displayToken}");

        return $this->respond(true, 'QR Code berhasil dibuat', [
            'id' => $id,
            'token' => $displayToken,
            'url' => $url,
            'mode' => $mode,
            'refresh_ms' => $mode === 'rotating' ? $interval * 1000 : 0,
            'nama_acara' => $namaAcara,
            'tanggal' => $tanggal,
        ]);
    }

    /**
     * Toggle QR Event Active Status
     */
    public function qrToggle(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($this->request->input('id') ?? 0);
        $active = $this->request->input('active') ? 1 : 0;

        if ($id <= 0) {
            return $this->respond(false, 'ID event tidak valid');
        }

        $db = DB::connection();
        $this->patchAbsensiQrTable();

        if (! $db->table('absensi_qr')->where('id', $id)->count()) {
            return $this->respond(false, 'Event tidak ditemukan');
        }

        $db->table('absensi_qr')->where('id', $id)->update([
            'active' => $active,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->respond(true, $active ? 'Event diaktifkan' : 'Event dinonaktifkan');
    }

    /**
     * Token QR kini untuk ditampilkan di layar (polling oleh halaman admin).
     * Secret tidak pernah dikembalikan.
     */
    public function qrCurrentToken(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $db = DB::connection();
        $this->patchAbsensiQrTable();

        $event = $db->table('absensi_qr')->where('id', $id)->first();
        if (! $event) {
            return $this->respond(false, 'Event tidak ditemukan', null, null, 404);
        }

        $token = QrToken::displayToken($event);
        $mode = $event->mode ?? (! empty($event->secret) ? 'rotating' : 'static');
        $interval = QrToken::normalizeInterval((int) ($event->interval_detik ?? 60));

        return $this->respond(true, 'Token kini', [
            'id' => static::intVal($event->id),
            'token' => $token,
            'url' => url('qr/'.$token),
            'mode' => $mode,
            'refresh_ms' => $mode === 'rotating' ? $interval * 1000 : 0,
            'expires_in' => $mode === 'rotating' ? QrToken::secondsRemaining($interval) : null,
            'active' => static::intVal($event->active),
        ]);
    }

    /**
     * QR Event Recap (who scanned)
     */
    public function qrRekap(int $qrId): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $this->patchAbsensiQrLogTable();

        $event = $db->table('absensi_qr')->where('id', $qrId)->first();
        if (! $event) {
            return redirect()->back()->with('error', 'Event tidak ditemukan');
        }

        $logs = $db->table('absensi_qr_log as l')
            ->select('l.*', 'mg.nama_guru', 'mg.nip')
            ->leftJoin('master_guru as mg', 'mg.id_guru', '=', 'l.id_guru')
            ->where('l.qr_id', $qrId)
            ->orderBy('l.scanned_at', 'asc')
            ->get();

        $pesertaIds = [];
        $scanPulang = 0;
        foreach ($logs as $log) {
            $jenis = static::strVal($log->jenis ?? 'masuk');
            if ($jenis === 'pulang') {
                $scanPulang++;
            } else {
                $pesertaIds[static::intVal($log->user_id)] = true;
            }
        }

        $appSetting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        return view('admin.presensi.qr_rekap', [
            'title' => 'Rekap QR',
            'judul' => 'Rekap QR: '.$event->nama_acara,
            'setting' => $appSetting ?: (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'],
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'event' => $event,
            'logs' => $logs,
            'peserta_count' => count($pesertaIds),
            'scan_pulang_count' => $scanPulang,
        ]);
    }

    private function patchAbsensiQrTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);
        if (! Schema::hasTable('absensi_qr')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'nama_acara' => ['type' => 'VARCHAR', 'constraint' => 255],
                'token' => ['type' => 'VARCHAR', 'constraint' => 64, 'unique' => true],
                'tanggal' => ['type' => 'DATE'],
                'jam_mulai' => ['type' => 'TIME'],
                'jam_selesai' => ['type' => 'TIME'],
                'lokasi' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'secret' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
                'interval_detik' => ['type' => 'INT', 'constraint' => 11, 'default' => 60],
                'mode' => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'rotating'],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->addKey('token');
            $forge->createTable('absensi_qr', true);

            return;
        }
        // Migrasi skema lama: nama_event → nama_acara, is_active → active
        if (! Schema::hasColumn('absensi_qr', 'nama_acara') && Schema::hasColumn('absensi_qr', 'nama_event')) {
            try {
                $forge->modifyColumn('absensi_qr', [
                    'nama_event' => ['name' => 'nama_acara', 'type' => 'VARCHAR', 'constraint' => 255],
                ]);
            } catch (\Throwable $e) {
                Log::error('[patchAbsensiQrTable] rename nama_event: '.$e->getMessage());
            }
        }
        if (! Schema::hasColumn('absensi_qr', 'active') && Schema::hasColumn('absensi_qr', 'is_active')) {
            try {
                $forge->modifyColumn('absensi_qr', [
                    'is_active' => ['name' => 'active', 'type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                ]);
            } catch (\Throwable $e) {
                Log::error('[patchAbsensiQrTable] rename is_active: '.$e->getMessage());
            }
        }
        if (! Schema::hasColumn('absensi_qr', 'lokasi')) {
            try {
                $forge->addColumn('absensi_qr', ['lokasi' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true]]);
            } catch (\Throwable $e) {
                Log::error('[patchAbsensiQrTable] add lokasi: '.$e->getMessage());
            }
        }
        // Kolom TOTP untuk tabel lama
        if (! Schema::hasColumn('absensi_qr', 'secret')) {
            $forge->addColumn('absensi_qr', ['secret' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true]]);
        }
        if (! Schema::hasColumn('absensi_qr', 'interval_detik')) {
            $forge->addColumn('absensi_qr', ['interval_detik' => ['type' => 'INT', 'constraint' => 11, 'default' => 60]]);
        }
        if (! Schema::hasColumn('absensi_qr', 'mode')) {
            $forge->addColumn('absensi_qr', ['mode' => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'rotating']]);
            try {
                $db->select("UPDATE absensi_qr SET mode = 'static' WHERE secret IS NULL");
            } catch (\Throwable $e) {
            }
        }
    }

    private function patchAbsensiQrLogTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);
        if (! Schema::hasTable('absensi_qr_log')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'qr_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11],
                'id_guru' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'jenis' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'masuk', 'null' => false],
                'scanned_at' => ['type' => 'DATETIME'],
                'lat' => ['type' => 'DOUBLE', 'null' => true],
                'lng' => ['type' => 'DOUBLE', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->addKey('qr_id');
            $forge->addKey('user_id');
            $forge->addUniqueKey(['qr_id', 'user_id', 'jenis'], 'uq_qr_user_jenis');
            $forge->createTable('absensi_qr_log', true);

            return;
        }

        if (! Schema::hasColumn('absensi_qr_log', 'jenis')) {
            try {
                $forge->addColumn('absensi_qr_log', [
                    'jenis' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'masuk', 'null' => false],
                ]);
            } catch (\Throwable $e) {
                Log::error('[patchAbsensiQrLogTable] add jenis: '.$e->getMessage());
            }
        }

        // UNIQUE(qr_id,user_id) lama harus diganti agar scan pulang bisa tercatat.
        try {
            $target = ['jenis', 'qr_id', 'user_id'];
            sort($target);
            $hasTarget = false;
            $indexes = [];
            foreach ($db->select('SHOW INDEX FROM `absensi_qr_log`') as $row) {
                if ((int) ($row->Non_unique ?? 1) !== 0) {
                    continue;
                }
                $indexes[$row->Key_name][static::intVal($row->Seq_in_index)] = $row->Column_name;
            }
            foreach ($indexes as $name => $cols) {
                ksort($cols);
                $cols = array_values($cols);
                $sorted = $cols;
                sort($sorted);
                if ($sorted === $target) {
                    $hasTarget = true;
                } elseif ($sorted === ['qr_id', 'user_id']) {
                    $db->select('ALTER TABLE `absensi_qr_log` DROP INDEX `'.str_replace('`', '``', $name).'`');
                }
            }
            if (! $hasTarget) {
                $db->select('ALTER TABLE `absensi_qr_log` ADD UNIQUE KEY `uq_qr_user_jenis` (`qr_id`, `user_id`, `jenis`)');
            }
        } catch (\Throwable $e) {
            Log::error('[patchAbsensiQrLogTable] unique jenis: '.$e->getMessage());
        }
    }
}

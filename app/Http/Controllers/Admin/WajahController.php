<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk verifikasi registrasi wajah guru.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class WajahController extends BaseController
{
    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    public function pendingWajah(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();

        $pending = [];
        $history = [];
        $stats = [
            'pending' => 0,
            'approved_today' => 0,
            'total_guru' => 0,
            'belum_wajah' => 0,
        ];

        // Total guru aktif (untuk statistik)
        $stats['total_guru'] = $db->table('users as u')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->count();

        // Guru yang belum punya data wajah (bertanda)
        if (Schema::hasColumn('users', 'face_descriptor')) {
            $stats['belum_wajah'] = $db->table('users as u')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)
                ->where('u.active', 1)
                ->where(function ($q) {
                    $q->whereNull('u.face_descriptor')->orWhere('u.face_descriptor', '');
                })
                ->count();
        }

        if (Schema::hasTable('face_registration_requests')) {
            $pending = $db->table('face_registration_requests as f')
                ->select('f.*', 'u.username', 'u.first_name', 'u.last_name', 'mg.nama_guru', 'mg.nip', 'mg.foto')
                ->leftJoin('users as u', 'u.id', '=', 'f.user_id')
                ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'f.user_id')
                ->where('f.status', 'pending')
                ->orderBy('f.created_at', 'desc')
                ->get();

            $stats['pending'] = count($pending);
            $stats['approved_today'] = $db->table('face_registration_requests')
                ->where('status', 'approved')
                ->where('updated_at', 'like', date('Y-m-d').'%')
                ->count();

            // Riwayat 15 pengajuan terakhir yang telah diproses (audit)
            $history = $db->table('face_registration_requests as f')
                ->select('f.*', 'u.username', 'u.first_name', 'u.last_name', 'mg.nama_guru', 'mg.nip',
                    'adm.first_name as admin_first', 'adm.last_name as admin_last')
                ->leftJoin('users as u', 'u.id', '=', 'f.user_id')
                ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'f.user_id')
                ->leftJoin('users as adm', 'adm.id', '=', 'f.admin_id')
                ->where('f.status', '!=', 'pending')
                ->orderBy('f.updated_at', 'desc')
                ->limit(15)
                ->get();
        }

        return view('admin.presensi.pending_wajah', [
            'title' => 'Verifikasi Wajah Guru',
            'judul' => 'Pengajuan Registrasi Ulang Wajah',
            'pending' => $pending,
            'history' => $history,
            'stats' => $stats,
            'setting' => $this->getSettingRow(),
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
        ]);
    }

    public function approveWajah(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();

        if (! Schema::hasColumn('users', 'face_descriptor')) {
            return $this->respond(false, 'Kolom face_descriptor belum tersedia di tabel users', null, null, 500);
        }

        $request = $db->table('face_registration_requests')
            ->where('id', $id)
            ->where('status', 'pending')
            ->first();

        if (! $request) {
            return $this->respond(false, 'Pengajuan tidak ditemukan atau sudah diproses');
        }

        // Jangan timpa wajah aktif dengan descriptor kosong (guru kehilangan verifikasi)
        if (trim(static::strVal($request->face_descriptor ?? '')) === '') {
            return $this->respond(false, 'Data wajah pengajuan kosong — minta guru mengulang registrasi');
        }

        // Pastikan akun user masih ada & aktif
        $targetUser = $db->table('users')->where('id', $request->user_id)->first();
        if (! $targetUser) {
            return $this->respond(false, 'Akun guru tidak ditemukan');
        }

        DB::beginTransaction();

        try {
            $affected = $db->table('face_registration_requests')
                ->where('id', $id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'approved',
                    'admin_id' => auth()->id(),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            // Proteksi race: hanya 1 admin yang berhasil mengubah pending → approved
            if ($affected !== 1) {
                throw new \RuntimeException('Pengajuan sudah diproses admin lain. Muat ulang halaman.');
            }

            $db->table('users')
                ->where('id', $request->user_id)
                ->update(['face_descriptor' => $request->face_descriptor]);

            DB::commit();

            try {
                (new AuditLogModel)->log(
                    'users',
                    static::intVal($request->user_id),
                    'UPDATE',
                    static::intVal($request->user_id),
                    $this->getUserId(),
                    ['face_descriptor' => '***'],
                    ['face_descriptor' => '***'],
                    'Wajah disetujui admin (request #'.$id.')'
                );
            } catch (\Throwable $ex) {
                Log::error('Audit approve wajah gagal: '.$ex->getMessage());
            }

            return $this->respond(true, 'Wajah berhasil disetujui. Guru dapat langsung memakai wajah baru untuk absensi.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve Face Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyetujui pengajuan — periksa log aplikasi.', null, null, 500);
        }
    }

    public function rejectWajah(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();

        $request = $db->table('face_registration_requests')
            ->where('id', $id)
            ->where('status', 'pending')
            ->first();

        if (! $request) {
            return $this->respond(false, 'Pengajuan tidak ditemukan atau sudah diproses');
        }

        $keterangan = trim(static::strVal($this->request->input('keterangan'))) ?: 'Ditolak oleh admin';
        if (mb_strlen(static::strVal($keterangan)) > 255) {
            $keterangan = mb_substr($keterangan, 0, 255);
        }

        DB::beginTransaction();

        try {
            $affected = $db->table('face_registration_requests')
                ->where('id', $id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'rejected',
                    'admin_id' => auth()->id(),
                    'keterangan' => $keterangan,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if ($affected !== 1) {
                throw new \RuntimeException('Pengajuan sudah diproses admin lain. Muat ulang halaman.');
            }

            DB::commit();

            try {
                (new AuditLogModel)->log(
                    'face_registration_requests',
                    $id,
                    'UPDATE',
                    static::intVal($request->user_id),
                    $this->getUserId(),
                    ['status' => 'pending'],
                    ['status' => 'rejected'],
                    'Wajah ditolak admin: '.mb_substr($keterangan, 0, 200)
                );
            } catch (\Throwable $ex) {
                Log::error('Audit reject wajah gagal: '.$ex->getMessage());
            }

            return $this->respond(true, 'Pengajuan ditolak. Wajah lama guru tetap berlaku dan tidak diubah.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject Face Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak pengajuan — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Hapus satu baris riwayat pengajuan wajah yang SUDAH diproses.
     * Pengajuan pending tidak boleh dihapus lewat sini (gunakan Setujui/Tolak).
     */
    public function deleteWajah(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();

        $request = $db->table('face_registration_requests')
            ->where('id', $id)
            ->first();

        if (! $request) {
            return $this->respond(false, 'Data riwayat tidak ditemukan');
        }

        if (strtolower(static::strVal($request->status ?? '')) === 'pending') {
            return $this->respond(false, 'Pengajuan yang masih menunggu tidak dapat dihapus. Selesaikan dulu via Setujui/Tolak.', null, null, 422);
        }

        try {
            $terhapus = $db->table('face_registration_requests')->where('id', $id)->delete();

            if ($terhapus < 1) {
                return $this->respond(false, 'Data gagal dihapus');
            }

            try {
                (new AuditLogModel)->log(
                    'face_registration_requests',
                    $id,
                    'DELETE',
                    static::intVal($request->user_id ?? 0),
                    $this->getUserId(),
                    ['status' => $request->status ?? ''],
                    null,
                    'Riwayat pengajuan wajah dihapus admin (request #'.$id.')'
                );
            } catch (\Throwable $ex) {
                Log::error('Audit delete wajah gagal: '.$ex->getMessage());
            }

            return $this->respond(true, 'Riwayat pengajuan berhasil dihapus.');
        } catch (\Throwable $e) {
            Log::error('Delete Face History Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal menghapus riwayat — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Hapus SELURUH riwayat pengajuan wajah yang sudah diproses.
     * Pengajuan pending tidak ikut terhapus.
     */
    public function clearWajahHistory(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $db = DB::connection();

        try {
            $count = $db->table('face_registration_requests')
                ->where('status', '!=', 'pending')
                ->count();

            if ($count < 1) {
                return $this->respond(true, 'Tidak ada riwayat yang perlu dihapus.');
            }

            $db->table('face_registration_requests')
                ->where('status', '!=', 'pending')
                ->delete();

            try {
                (new AuditLogModel)->log(
                    'face_registration_requests',
                    0,
                    'DELETE',
                    0,
                    $this->getUserId(),
                    null,
                    null,
                    'Seluruh riwayat pengajuan wajah dihapus admin ('.$count.' data)'
                );
            } catch (\Throwable $ex) {
                Log::error('Audit clear wajah gagal: '.$ex->getMessage());
            }

            return $this->respond(true, $count.' data riwayat berhasil dihapus.');
        } catch (\Throwable $e) {
            Log::error('Clear Face History Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal menghapus riwayat — periksa log aplikasi.', null, null, 500);
        }
    }

    // ── Konfigurasi Channel Notifikasi ─────────────────────────────────
}

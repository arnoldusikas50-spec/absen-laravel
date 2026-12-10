<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AuditLogModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Kredensial kiosk per-perangkat: token asli hanya ditampilkan sekali
 * saat dibuat; yang tersimpan adalah SHA-256 hash-nya. Satu perangkat
 * yang hilang dapat dicabut tanpa mematikan semua kiosk (token bersama
 * lama di absensi_setting tetap didukung sebagai warisan).
 */
class KioskDeviceController extends BaseController
{
    public function index(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $devices = Schema::hasTable('kiosk_devices')
            ? DB::table('kiosk_devices')->orderByDesc('id')->get()
            : collect();

        return view('admin.presensi.kiosk_devices', [
            'devices' => $devices,
            'judul' => 'Perangkat Kiosk',
            'subjudul' => 'Token per perangkat untuk scanner publik',
            'user' => $this->getUser(),
            'setting' => $this->getSettingRow(),
        ]);
    }

    public function store(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $nama = mb_substr(trim(static::strVal($this->request->input('nama'))), 0, 100);
        if ($nama === '') {
            return redirect()->to('admin/presensi/kiosk-perangkat')->with('error', 'Nama perangkat wajib diisi.');
        }
        if (! Schema::hasTable('kiosk_devices')) {
            return redirect()->to('admin/presensi/kiosk-perangkat')->with('error', 'Tabel perangkat kiosk belum tersedia — jalankan php artisan migrate.');
        }

        // 48 karakter heksadesimal dari 24 byte acak. Token asli HANYA
        // tampil di respons ini sekali; DB menyimpan hash-nya.
        $tokenAsli = bin2hex(random_bytes(24));

        DB::table('kiosk_devices')->insert([
            'nama' => $nama,
            'token_hash' => hash('sha256', $tokenAsli),
            'aktif' => 1,
            'last_used_at' => null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            (new AuditLogModel)->log('kiosk_devices', null, 'CREATE', null, $this->getUserId(), null,
                ['nama' => $nama], 'Membuat token perangkat kiosk');
        } catch (\Throwable $e) {
            Log::error('[KioskDevice] audit gagal: '.$e->getMessage());
        }

        return redirect()->to('admin/presensi/kiosk-perangkat')
            ->with('success', 'Perangkat kiosk dibuat. Salin token berikut sekarang — token tidak akan ditampilkan lagi.')
            ->with('token_baru', $tokenAsli);
    }

    public function toggle(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $row = Schema::hasTable('kiosk_devices')
            ? DB::table('kiosk_devices')->where('id', $id)->first()
            : null;
        if ($row === null) {
            return redirect()->to('admin/presensi/kiosk-perangkat')->with('error', 'Perangkat tidak ditemukan.');
        }

        $aktifBaru = empty($row->aktif) ? 1 : 0;
        DB::table('kiosk_devices')->where('id', $id)->update([
            'aktif' => $aktifBaru,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            (new AuditLogModel)->log('kiosk_devices', $id, $aktifBaru ? 'ENABLE' : 'DISABLE', null, $this->getUserId(),
                ['nama' => static::strVal($row->nama ?? '')], 'Mengubah status perangkat kiosk');
        } catch (\Throwable $e) {
            Log::error('[KioskDevice] audit gagal: '.$e->getMessage());
        }

        return redirect()->to('admin/presensi/kiosk-perangkat')
            ->with('success', 'Perangkat "'.static::strVal($row->nama ?? '').'" '.($aktifBaru ? 'diaktifkan kembali.' : 'dinonaktifkan — tokennya langsung tidak berlaku.'));
    }

    public function destroy(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $row = Schema::hasTable('kiosk_devices')
            ? DB::table('kiosk_devices')->where('id', $id)->first()
            : null;
        if ($row === null) {
            return redirect()->to('admin/presensi/kiosk-perangkat')->with('error', 'Perangkat tidak ditemukan.');
        }

        DB::table('kiosk_devices')->where('id', $id)->delete();

        try {
            (new AuditLogModel)->log('kiosk_devices', $id, 'DELETE', null, $this->getUserId(),
                ['nama' => static::strVal($row->nama ?? '')], 'Menghapus perangkat kiosk');
        } catch (\Throwable $e) {
            Log::error('[KioskDevice] audit gagal: '.$e->getMessage());
        }

        return redirect()->to('admin/presensi/kiosk-perangkat')
            ->with('success', 'Perangkat "'.static::strVal($row->nama ?? '').'" telah dihapus beserta tokennya.');
    }
}

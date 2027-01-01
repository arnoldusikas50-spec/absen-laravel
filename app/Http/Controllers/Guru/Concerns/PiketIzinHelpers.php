<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Services\IzinPulangService;
use App\Services\IzinSiswaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper piket untuk PiketController (PiketIzinHelpers).
 */
trait PiketIzinHelpers
{
    public function izinPulang(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $izinData = (new IzinPulangService)->listData();
        $data = $this->getCommonData('Izin Pulang Awal');
        $data['pending'] = $izinData['pending'];
        $data['history'] = $izinData['history'];
        $data['current_user_id'] = static::intVal($this->user->id ?? 0);
        $data['is_admin_piket'] = $this->inGroup('admin');

        return view('members.guru.piket_izin_pulang_mobile', $data);
    }

    public function approveIzinPulang(int $id): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login ulang.']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $result = (new IzinPulangService)->approve(
            static::intVal($id),
            static::intVal($this->user->id ?? 0),
            $this->inGroup('admin')
        );
        if (! empty($result['status'])) {
            $this->catatAksiPiket(date('Y-m-d'), 'Setujui izin pulang guru');
        }

        return $this->response->statusCode($result['code'])->json([
            'status' => $result['status'],
            'message' => $result['message'],
        ]);
    }

    public function rejectIzinPulang(int $id): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login ulang.']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $alasan = static::strVal($this->request->input('alasan') ?? '');
        $result = (new IzinPulangService)->reject(
            static::intVal($id),
            static::intVal($this->user->id ?? 0),
            $alasan,
            $this->inGroup('admin')
        );
        if (! empty($result['status'])) {
            $this->catatAksiPiket(date('Y-m-d'), 'Tolak izin pulang guru');
        }

        return $this->response->statusCode($result['code'])->json([
            'status' => $result['status'],
            'message' => $result['message'],
        ]);
    }

    // --- IZIN/SAKIT SISWA DARI PORTAL ORANG TUA (PETUGAS PIKET) ---

    public function izinSiswa(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $pengajuan = [];
        try {
            if (Schema::hasTable('izin_siswa_pengajuan')) {
                $pengajuan = DB::table('izin_siswa_pengajuan as p')
                    ->join('master_siswa as s', 's.id_siswa', '=', 'p.id_siswa')
                    ->leftJoin('users as u', 'u.id', '=', 'p.user_ortu_id')
                    ->select('p.*', 's.nama as nama_siswa', 's.nis', 'u.username as username_ortu')
                    ->orderByDesc('p.created_at')
                    ->limit(50)
                    ->get()
                    ->all();
            }
        } catch (\Throwable $e) {
            Log::error('[Piket] muat pengajuan izin siswa gagal: '.$e->getMessage());
        }

        $data = $this->getCommonData('Izin Siswa Orang Tua');
        $data['pengajuan'] = $pengajuan;
        $data['current_user_id'] = static::intVal($this->user->id ?? 0);

        return view('members.guru.piket_izin_siswa_mobile', $data);
    }

    public function approveIzinSiswa(int $id): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        try {
            $hasil = (new IzinSiswaService)->approve(static::intVal($id), static::intVal($this->user->id ?? 0));
        } catch (\Throwable $e) {
            return redirect()->to('guru/piket/izin-siswa')->with('error', $e->getMessage());
        }
        $this->catatAksiPiket(date('Y-m-d'), 'Setujui izin siswa');

        $pesan = 'Pengajuan disetujui. Presensi diperbarui untuk '.$hasil['ditulis'].' hari';
        if ($hasil['dilewati'] > 0) {
            $pesan .= ' ('.$hasil['dilewati'].' hari dilewati karena sudah tercatat hadir / kelas aktif tidak ditemukan)';
        }

        return redirect()->to('guru/piket/izin-siswa')->with('success', $pesan.'.');
    }

    public function rejectIzinSiswa(int $id): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        try {
            (new IzinSiswaService)->reject(
                static::intVal($id),
                static::intVal($this->user->id ?? 0),
                static::strVal($this->request->input('admin_note') ?? $this->request->input('alasan'))
            );
        } catch (\Throwable $e) {
            return redirect()->to('guru/piket/izin-siswa')->with('error', $e->getMessage());
        }
        $this->catatAksiPiket(date('Y-m-d'), 'Tolak izin siswa');

        return redirect()->to('guru/piket/izin-siswa')->with('success', 'Pengajuan ditolak.');
    }

    /**
     * Catat satu aksi operasional piket manual untuk guru yang sedang login.
     */
}

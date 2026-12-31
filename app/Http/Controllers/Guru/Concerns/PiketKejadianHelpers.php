<?php

namespace App\Http\Controllers\Guru\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper untuk manajemen kejadian (kehadiran khusus) di PiketController.
 * Dipisahkan agar controller tetap ringkas dan mudah diuji.
 */
trait PiketKejadianHelpers
{
    use PiketTanggalHelpers;

    public function kejadian(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Catatan Kejadian');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));

        $data['data_kejadian'] = $this->piketModel->getKejadian($tanggal, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $data['tanggal'] = $tanggal;

        // Need List of Students for Dropdown
        // Simplification: Load All Students or search via Ajax (Better)
        // For now pass empty, assume using Select2 AJAX or simple text for simplicity
        // Let's grab all students for current active TP
        $db = DB::connection();
        $rows = $db->table('master_siswa as m')
            ->select('m.id_siswa', 'm.nama', 'k.nama_kelas')
            ->join('kelas_siswa as ks', 'ks.id_siswa', '=', 'm.id_siswa')
            ->join('master_kelas as k', 'k.id_kelas', '=', 'ks.id_kelas')
            ->where('ks.id_tp', ($this->tp->id_tp ?? 0))
            ->where('ks.id_smt', ($this->smt->id_smt ?? 0))
            ->orderBy('k.nama_kelas', 'asc')
            ->orderBy('m.nama', 'asc')
            ->get();
        // Satu siswa satu baris (data ganda riwayat tahun lalu terbuang)
        $seen = [];
        $data['siswa_list'] = [];
        foreach ($rows as $r) {
            $id = static::intVal($r->id_siswa ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $data['siswa_list'][] = $r;
        }

        return view('members.guru.piket_kejadian_mobile', $data);
    }

    public function saveKejadian(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $jam = trim(static::strVal($this->request->input('jam')));
        $jenis = trim(static::strVal($this->request->input('jenis')));
        $tingkat = strtolower(trim(static::strVal($this->request->input('tingkat')) ?: 'ringan'));
        $terlapor = static::intVal($this->request->input('terlapor_siswa_id') ?? 0);
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 2000);

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($jenis === '') {
            return $this->response->json(['status' => false, 'message' => 'Jenis kejadian wajib diisi']);
        }
        if ($jam !== '' && ! $this->validJamTamu($jam)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam tidak valid (HH:MM)']);
        }
        if (! in_array($tingkat, ['ringan', 'sedang', 'berat'], true)) {
            $tingkat = 'ringan';
        }
        if ($keterangan === '') {
            return $this->response->json(['status' => false, 'message' => 'Keterangan kejadian wajib diisi']);
        }
        if ($terlapor > 0) {
            try {
                $ada = DB::connection()->table('master_siswa')
                    ->where('id_siswa', $terlapor)->count() > 0;
            } catch (\Throwable $e) {
                $ada = false;
            }
            if (! $ada) {
                return $this->response->json(['status' => false, 'message' => 'Siswa terlapor tidak ditemukan']);
            }
        }

        $data = [
            'tanggal' => $tanggal,
            'jam' => $jam !== '' ? substr(static::strVal($jam), 0, 5).':00' : date('H:i:s'),
            'jenis' => mb_substr($jenis, 0, 50),
            'tingkat' => $tingkat,
            'pelapor' => mb_substr(trim(static::strVal($this->request->input('pelapor'))), 0, 255) ?: null,
            'terlapor_siswa_id' => $terlapor > 0 ? $terlapor : null,
            'keterangan' => $keterangan,
            'penanganan' => mb_substr(trim(static::strVal($this->request->input('penanganan'))), 0, 2000) ?: null,
            'tindak_lanjut' => mb_substr(trim(static::strVal($this->request->input('tindak_lanjut'))), 0, 2000) ?: null,
            'status' => 'belum',
        ];
        $userId = static::intVal($this->user->id ?? 0);
        if ($userId > 0) {
            try {
                if (Schema::hasColumn('piket_kejadian', 'created_by')) {
                    $data['created_by'] = $userId;
                }
                if (Schema::hasColumn('piket_kejadian', 'updated_by')) {
                    $data['updated_by'] = $userId;
                }
            } catch (\Throwable $e) {
            }
        }

        if ($this->piketModel->saveKejadian($data)) {
            $this->catatAksiPiket($tanggal, 'Input catatan kejadian');

            return $this->response->json(['status' => true, 'message' => 'Kejadian berhasil dicatat']);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan kejadian']);
    }

    public function updateKejadianStatus(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $status = trim(static::strVal($this->request->input('status')));
        $allowed = ['belum', 'proses', 'selesai'];
        if (! in_array($status, $allowed, true)) {
            return $this->response->json(['status' => false, 'message' => 'Status tidak valid']);
        }
        if ($id <= 0 || ! ($row = $this->piketModel->getKejadianById($id))) {
            return $this->response->json(['status' => false, 'message' => 'Data kejadian tidak ditemukan']);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->updateKejadianStatus($id, $status)) {
            return $this->response->json(['status' => true, 'message' => 'Status kejadian diperbarui']);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal memperbarui status']);
    }

    public function deleteKejadian(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $row = $id > 0 ? $this->piketModel->getKejadianById($id) : null;
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data kejadian tidak ditemukan']);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->deleteKejadian($id) === false) {
            Log::error('[piket] deleteKejadian gagal untuk id '.$id);

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus data kejadian']);
        }

        return $this->response->json(['status' => true, 'message' => 'Data kejadian dihapus']);
    }
}

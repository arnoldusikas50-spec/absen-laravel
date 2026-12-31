<?php

namespace App\Http\Controllers\Guru\Concerns;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper untuk manajemen buku tamu (tamu) di PiketController.
 * Dipisahkan agar controller tetap ringkas dan mudah diuji.
 */
trait PiketTamuHelpers
{
    public function tamu(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $data = $this->getCommonData('Buku Tamu');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));

        $data['data_tamu'] = $this->piketModel->getTamu($tanggal);
        $data['tanggal'] = $tanggal;

        return view('members.guru.piket_tamu_mobile', $data);
    }

    private function validJamTamu(?string $jam): bool
    {
        return is_string($jam) && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim(static::strVal($jam))) === 1;
    }

    public function saveTamu(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $jamMasuk = trim(static::strVal($this->request->input('jam_masuk')));
        $nama = mb_substr(trim(static::strVal($this->request->input('nama'))), 0, 255);
        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($nama === '') {
            return $this->response->json(['status' => false, 'message' => 'Nama tamu wajib diisi']);
        }
        if ($jamMasuk !== '' && ! $this->validJamTamu($jamMasuk)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam masuk tidak valid (HH:MM)']);
        }

        $data = [
            'tanggal' => $tanggal,
            'jam_masuk' => $jamMasuk !== '' ? substr(static::strVal($jamMasuk), 0, 5).':00' : date('H:i:s'),
            'nama' => $nama,
            'instansi' => mb_substr(trim(static::strVal($this->request->input('instansi'))), 0, 255) ?: null,
            'bertemu' => mb_substr(trim(static::strVal($this->request->input('bertemu'))), 0, 255) ?: null,
            'keperluan' => mb_substr(trim(static::strVal($this->request->input('keperluan'))), 0, 1000) ?: null,
        ];
        $userId = static::intVal($this->user->id ?? 0);
        if ($userId > 0) {
            try {
                if (Schema::hasColumn('piket_tamu', 'created_by')) {
                    $data['created_by'] = $userId;
                }
                if (Schema::hasColumn('piket_tamu', 'updated_by')) {
                    $data['updated_by'] = $userId;
                }
            } catch (\Throwable $e) {
            }
        }

        if ($this->piketModel->saveTamu($data)) {
            $this->catatAksiPiket($tanggal, 'Input buku tamu');

            return $this->response->json(['status' => true, 'message' => 'Data tamu disimpan']);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan']);
    }

    public function deleteTamu(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $row = $id > 0 ? $this->piketModel->getTamuById($id) : null;
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data tamu tidak ditemukan']);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->deleteTamu($id) === false) {
            Log::error('[piket] deleteTamu gagal untuk id '.$id);

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus data tamu']);
        }

        return $this->response->json(['status' => true, 'message' => 'Data tamu dihapus']);
    }

    public function updateTamuKeluar(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        $id = static::intVal($this->request->input('id'));
        $row = $id > 0 ? $this->piketModel->getTamuById($id) : null;
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data tamu tidak ditemukan']);
        }
        // Idempoten: sudah keluar → kembalikan jam tercatat, jangan timpa
        if (! empty($row->jam_keluar)) {
            return $this->response->json(['status' => true, 'message' => 'Tamu sudah tercatat keluar', 'jam_keluar' => substr(static::strVal($row->jam_keluar), 0, 5)]);
        }
        if ($this->terlaluLama($row)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if ($this->piketModel->updateTamuKeluar($id)) {
            $fresh = $this->piketModel->getTamuById($id);
            $jam = substr(static::strVal($fresh->jam_keluar ?? ''), 0, 5);

            return $this->response->json(['status' => true, 'message' => 'Jam keluar berhasil dicatat', 'jam_keluar' => $jam]);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal mencatat jam keluar']);
    }

    /**
     * Baris buku tamu/kejadian yang lebih tua dari batas edit historis.
     * Tanggal yang tidak terbaca dianggap baru — penolakan sepihak akan
     * membuat catatan hari ini tidak bisa diperbaiki sama sekali.
     */
    private function terlaluLama(object $row): bool
    {
        $tanggal = trim(static::strVal($row->tanggal ?? ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return false;
        }

        return ! $this->bolehEditTanggal($tanggal);
    }
}

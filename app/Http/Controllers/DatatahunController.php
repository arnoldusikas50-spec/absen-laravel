<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class DatatahunController extends BaseController
{
    /** Nama tabel periode dan kunci utamanya. */
    private const TABEL = [
        'master_tp' => ['pk' => 'id_tp', 'nama' => 'Tahun Pelajaran'],
        'master_smt' => ['pk' => 'id_smt', 'nama' => 'Semester'],
    ];

    /** Semester yang selalu tersedia. */
    private const SEMESTER = ['Ganjil', 'Genap'];

    public function index(): mixed
    {
        $this->pastikanSemester();

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        return view('master.tahun.data', [
            'user' => $this->authModel->user(),
            'setting' => $this->getSettingRow(),
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->orderBy('id_smt', 'asc')->get(),
            'tp_active' => $tp,
            'smt_active' => $smt,
        ]);
    }

    /** Buat semester Ganjil/Genap bila belum ada; aktifkan Ganjil bila belum ada yang aktif. */
    private function pastikanSemester(): void
    {
        try {
            $db = DB::connection();
            foreach (self::SEMESTER as $nama) {
                if (! $db->table('master_smt')->where('smt', $nama)->exists()) {
                    $db->table('master_smt')->insert(['smt' => $nama, 'nama_smt' => $nama, 'active' => 0]);
                }
            }
            if (! $db->table('master_smt')->where('active', 1)->exists()) {
                $db->table('master_smt')->where('smt', 'Ganjil')->update(['active' => 1]);
            }
        } catch (\Throwable $e) {
            Log::error('[Datatahun] pastikan semester gagal: '.$e->getMessage());
        }
    }

    public function gantiTahun(): mixed
    {
        return $this->aktifkan('master_tp');
    }

    public function gantiSemester(): mixed
    {
        return $this->aktifkan('master_smt');
    }

    /** Jadikan satu periode aktif dan nonaktifkan yang lain. */
    private function aktifkan(string $tabel): mixed
    {
        $cfg = self::TABEL[$tabel];
        $id = static::intVal($this->request->input('active') ?? 0);
        $db = DB::connection();

        if ($id <= 0 || ! $db->table($tabel)->where($cfg['pk'], $id)->exists()) {
            return $this->balas(false, $cfg['nama'].' yang ingin diaktifkan tidak ditemukan.');
        }

        try {
            $db->transaction(function () use ($db, $tabel, $cfg, $id) {
                $db->table($tabel)->where('active', 1)->update(['active' => 0]);
                $db->table($tabel)->where($cfg['pk'], $id)->update(['active' => 1]);
            });
        } catch (\Throwable $e) {
            Log::error('[Datatahun] aktifkan '.$tabel.'#'.$id.': '.$e->getMessage());

            return $this->balas(false, $cfg['nama'].' gagal diaktifkan. Data belum berubah.');
        }

        $this->saveAuditLog(4, 'mengganti '.strtolower($cfg['nama']).' aktif');

        return $this->balas(true, $cfg['nama'].' berhasil diaktifkan');
    }

    /** Tambah atau ubah tahun pelajaran (method=add|edit). */
    public function add(): mixed
    {
        $label = trim(static::strVal($this->request->input('label') ?? ''));
        if ($label === '' || mb_strlen($label) > 20) {
            return $this->balas(false, 'Label Tahun Pelajaran wajib diisi (maks 20 karakter).');
        }

        $db = DB::connection();
        $edit = static::strVal($this->request->input('method') ?? 'add') === 'edit';
        $id = 0;
        if ($edit) {
            $id = static::intVal($this->request->input('id_tahun') ?? 0);
            if ($id <= 0 || ! $db->table('master_tp')->where('id_tp', $id)->exists()) {
                return $this->balas(false, 'Tahun Pelajaran tidak ditemukan — mungkin sudah dihapus.');
            }
        }

        $duplikat = $db->table('master_tp')->where('tahun', $label);
        if ($edit) {
            $duplikat->where('id_tp', '<>', $id);
        }
        if ($duplikat->exists()) {
            return $this->balas(false, 'Tahun Pelajaran "'.$label.'" sudah ada.');
        }

        // Tahun pelajaran pertama langsung aktif agar setup bisa dilanjutkan.
        $aktifkan = ! $edit && ! $db->table('master_tp')->where('active', 1)->exists();

        try {
            if ($edit) {
                $db->table('master_tp')->where('id_tp', $id)->update(['tahun' => $label]);
            } else {
                $db->table('master_tp')->insert(['tahun' => $label, 'active' => $aktifkan ? 1 : 0]);
            }
        } catch (\Throwable $e) {
            Log::error('[Datatahun] simpan master_tp ditolak DB: '.$e->getMessage());

            return $this->balas(false, 'Tahun Pelajaran gagal disimpan. Data belum berubah.');
        }

        if (! $edit) {
            $this->pastikanSemester();
        }

        $this->saveAuditLog($edit ? 4 : 3, ($edit ? 'mengedit ' : 'menambah ').'Tahun Pelajaran');

        return $this->balas(true, 'Tahun Pelajaran'.($edit ? ' berhasil diubah' : ' berhasil ditambahkan'));
    }

    public function hapusTahun(): mixed
    {
        return $this->hapusPeriode('master_tp');
    }

    /** Hapus periode yang nonaktif dan belum dipakai data lain. */
    private function hapusPeriode(string $tabel): mixed
    {
        $cfg = self::TABEL[$tabel];
        $id = static::intVal($this->request->input('hapus') ?? 0);
        $db = DB::connection();

        $row = $id > 0 ? $db->table($tabel)->where($cfg['pk'], $id)->first() : null;
        if (! $row) {
            return $this->balas(false, $cfg['nama'].' tidak ditemukan — mungkin sudah dihapus.');
        }
        if (static::intVal($row->active) === 1) {
            return $this->balas(false, $cfg['nama'].' ini sedang aktif. Aktifkan '.$cfg['nama'].' lain dulu, baru hapus.');
        }

        $dipakai = $this->tabelPemakai($tabel, $cfg['pk'], $id);
        if ($dipakai !== null) {
            Log::warning('[Datatahun] hapus '.$tabel.'#'.$id.' ditolak: '.$dipakai);

            return $this->balas(false, $cfg['nama'].' ini masih dipakai data lain ('.$dipakai.'). '
                .'Biarkan '.$cfg['nama'].' ini tersimpan dalam keadaan nonaktif.');
        }

        try {
            $db->table($tabel)->where($cfg['pk'], $id)->delete();
        } catch (\Throwable $e) {
            Log::error('[Datatahun] hapus '.$tabel.'#'.$id.': '.$e->getMessage());

            return $this->balas(false, 'Gagal menghapus '.$cfg['nama'].'. Data belum berubah.');
        }

        $this->saveAuditLog(5, 'menghapus '.$cfg['nama']);

        return $this->balas(true, $cfg['nama'].' berhasil dihapus');
    }

    /**
     * Cari tabel lain yang masih memakai id periode ini.
     * Null bila tidak dipakai; keterangan bila masih dipakai.
     */
    private function tabelPemakai(string $tabel, string $pk, int $id): ?string
    {
        $db = DB::connection();
        try {
            foreach (Schema::getTableListing(null, false) as $namaTabel) {
                if ($namaTabel === $tabel || ! in_array($pk, Schema::getColumnListing($namaTabel), true)) {
                    continue;
                }
                $jumlah = $db->table($namaTabel)->where($pk, $id)->count();
                if ($jumlah > 0) {
                    return $namaTabel.': '.$jumlah.' baris';
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Datatahun] cek pemakai '.$tabel.'#'.$id.': '.$e->getMessage());

            return 'pemakaian tidak dapat diperiksa';
        }

        return null;
    }

    /** Bentuk respons JSON yang dibaca view master/tahun/data.blade.php (kunci 'msg'). */
    private function balas(bool $status, string $pesan): mixed
    {
        return $this->response->json(['status' => $status, 'msg' => $pesan]);
    }
}

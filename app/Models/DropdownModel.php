<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Tabel: master_guru
 * $table diisi tabel utama yang dipakai model tersebut (master_guru).
 */
class DropdownModel extends Model
{
    protected $table = 'master_guru';

    protected $fillable = [
    ];

    public $timestamps = false;

    /** @return array<array-key, mixed> */
    public function getBulan(): array
    {
        $result = DB::table('bulan')->get()->all();
        $ret = [];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_bln] = $row->nama_bln;
            }
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getAllSesi(): array
    {
        return [];
    }

    /** @return array<array-key, mixed> */
    public function getAllRuang(): array
    {
        return [];
    }

    /** @return array<array-key, mixed> */
    public function getDataKelompokMapel(): array
    {
        $result = DB::table('master_kelompok_mapel')->orderBy('kode_kel_mapel')->get()->all();
        $ret = [];
        foreach ($result as $row) {
            $ret[$row->kode_kel_mapel] = $row->nama_kel_mapel;
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getAllMapel(): array
    {
        $result = DB::table('master_mapel')
            ->select('id_mapel', 'nama_mapel')
            ->where('status', '1')
            ->orderBy('urutan_tampil')
            ->get()->all();
        $ret = [];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_mapel] = $row->nama_mapel;
            }
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getAllKelas(int $tp, int $smt, ?int $level = null): array
    {
        $builder = DB::table('master_kelas')
            ->select('id_kelas', 'nama_kelas')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt);

        if ($level != null) {
            $builder->where('level_id', $level);
        }

        $result = $builder->orderBy('level_id', 'asc')
            ->orderBy('nama_kelas', 'asc')
            ->get()->all();

        $ret = [];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_kelas] = $row->nama_kelas;
            }
        }

        return $ret;
    }

    /**
     * @param  array<array-key, mixed>  $arrId
     * @return array<array-key, mixed>
     */
    public function getAllKelasByArrayId(int $tp, int $smt, array $arrId): array
    {
        if (empty($arrId)) {
            return [];
        }

        $result = DB::table('master_kelas')
            ->select('id_kelas', 'nama_kelas')
            ->where('id_tp', $tp)
            ->whereIn('id_kelas', $arrId)
            ->get()->all();

        $ret = [];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_kelas] = $row->nama_kelas;
            }
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getAllGuru(): array
    {
        $result = DB::table('master_guru as a')
            ->select('a.id_guru', 'a.nama_guru')
            ->join('users as e', 'a.username', '=', 'e.username')
            ->get()->all();

        $ret = ['0' => 'Pilih Guru :'];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_guru] = $row->nama_guru;
            }
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getAllLevelGuru(): array
    {
        $result = DB::table('level_guru')->get()->all();
        $ret = ['' => 'Pilih Jabatan :'];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_level] = $row->level;
            }
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getAllEkskul(): array
    {
        $result = DB::table('master_ekstra')->orderBy('nama_ekstra')->get()->all();
        $ret = [];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_ekstra] = $row->nama_ekstra;
            }
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getAllKodeEkskul(): array
    {
        $result = DB::table('master_ekstra')->orderBy('nama_ekstra')->get()->all();
        $ret = [];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_ekstra] = $row->kode_ekstra;
            }
        }

        return $ret;
    }

    /** @return array<array-key, mixed> */
    public function getDataJurusan(): array
    {
        $result = DB::table('master_jurusan')->get()->all();
        $ret = ['' => 'Pilih Jurusan :'];
        if ($result) {
            foreach ($result as $row) {
                $ret[$row->id_jurusan] = $row->nama_jurusan;
            }
        }

        return $ret;
    }

    /** @return array<int|string, string> */
    public function getAllLevelKelas(int|string|null $jenjang = null): array
    {
        // Jenjang kosong (mis. setting belum diisi) memakai bawaan SMA (10-12).
        if ($jenjang == '1') {
            $levels = ['' => 'Pilih Level :', '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6'];
        } elseif ($jenjang == '2') {
            $levels = ['' => 'Pilih Level :', '7' => '7', '8' => '8', '9' => '9'];
        } else {
            $levels = ['' => 'Pilih Level :', '10' => '10', '11' => '11', '12' => '12'];
        }

        return $levels;
    }

    public function getNamaKelasById(int $tp, int $smt, int $id_kelas): string
    {
        $result = DB::table('master_kelas')
            ->select('nama_kelas')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_kelas', $id_kelas)
            ->first();

        return $result ? (string) ($result->nama_kelas ?? '') : '';
    }
}

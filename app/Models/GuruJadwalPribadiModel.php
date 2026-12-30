<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Tabel: guru_jadwal_pribadi
 */
class GuruJadwalPribadiModel extends Model
{
    protected $table = 'guru_jadwal_pribadi';

    protected $fillable = [
        'id_tp',
        'id_smt',
        'id_guru',
        'hari',
        'jam_mulai',
        'jam_selesai',
        'id_mapel',
        'id_kelas',
        'ruangan',
    ];

    public $timestamps = false;

    /** @return array<int, \stdClass> */
    public function getByGuru(int $idGuru, int $idTp, int $idSmt): array
    {
        return DB::table($this->getTable().' as j')
            ->select('j.*')
            ->addSelect('m.nama_mapel')
            ->addSelect('k.nama_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas')
            ->where('j.id_guru', $idGuru)
            ->where('j.id_tp', $idTp)
            ->where('j.id_smt', $idSmt)
            ->orderBy('j.hari', 'asc')
            ->orderBy('j.jam_mulai', 'asc')
            ->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getByGuruAndHari(int $idGuru, int $idTp, int $idSmt, int $hari): array
    {
        return DB::table($this->getTable().' as j')
            ->select('j.*')
            ->addSelect('m.nama_mapel')
            ->addSelect('k.nama_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas')
            ->where('j.id_guru', $idGuru)
            ->where('j.id_tp', $idTp)
            ->where('j.id_smt', $idSmt)
            ->where('j.hari', $hari)
            ->orderBy('j.jam_mulai', 'asc')
            ->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function findConflictsForGuru(int $idGuru, int $idTp, int $idSmt, int $hari, string $mulai, string $selesai, ?int $excludeId = null): array
    {
        $builder = DB::table($this->getTable())
            ->where('id_guru', $idGuru)
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('hari', $hari)
            ->where('jam_mulai', '<', $selesai)
            ->where('jam_selesai', '>', $mulai);

        if ($excludeId) {
            $builder->where('id', '!=', $excludeId);
        }

        return $builder->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function findConflictsForKelas(int $idKelas, int $idTp, int $idSmt, int $hari, string $mulai, string $selesai, ?int $excludeId = null): array
    {
        $builder = DB::table($this->getTable())
            ->where('id_kelas', $idKelas)
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('hari', $hari)
            ->where('jam_mulai', '<', $selesai)
            ->where('jam_selesai', '>', $mulai);

        if ($excludeId) {
            $builder->where('id', '!=', $excludeId);
        }

        return $builder->get()->all();
    }
}

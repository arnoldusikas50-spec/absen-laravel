<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel: users
 * $table diisi tabel utama yang dipakai model tersebut (users).
 */
class UsersModel extends Model
{
    protected $table = 'users';

    protected $fillable = [
    ];

    public $timestamps = false;

    /** @return array<int, \stdClass> */
    public function getDuplicateUsernames(string $table): array
    {
        $builder = DB::table($table);
        $builder->selectRaw('username, COUNT(*) as total');
        $builder->groupBy('username');
        $builder->havingRaw('total > 1');

        return $builder->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function usernameCheck(string $username, string $table): array
    {
        switch ($table) {
            case 'master_siswa':
                $select_name = 'nama';
                break;
            default:
                $select_name = 'nama_guru';
        }

        return DB::table($table)
            ->select('username', $select_name)
            ->where('username', $username)
            ->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getDatausers(?int $id = null): array
    {
        $builder = DB::table('users_groups');
        $builder->selectRaw('users.id, username, first_name, last_name, email, FROM_UNIXTIME(created_on) as created_on, last_login, active, groups.name as level');
        $builder->join('users', 'users_groups.user_id', '=', 'users.id');
        $builder->join('groups', 'users_groups.group_id', '=', 'groups.id');
        if ($id !== null) {
            $builder->where('users.id', '!=', $id);
        }

        return $builder->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getLevelGuru(): array
    {
        return DB::table('level_guru')->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getAllAdmin(): array
    {
        $builder = DB::table('users_groups');
        $builder->selectRaw('users.id, username, first_name, last_name, email, FROM_UNIXTIME(created_on) as created_on, last_login, active, groups.name as level');
        $builder->join('users', 'users_groups.user_id', '=', 'users.id');
        $builder->join('groups', 'users_groups.group_id', '=', 'groups.id');
        $builder->where('group_id', 1);

        return $builder->get()->all();
    }

    // Alias for compatibility
    /** @return array<int, \stdClass> */
    public function getDataadmin(): array
    {
        return $this->getAllAdmin();
    }

    /** @return array<int, \stdClass> */
    public function getUserGuru(int $tp, int $smt): array
    {
        $builder = DB::table('master_guru as a');
        $builder->select('a.id_guru', 'a.nama_guru', 'a.username', 'a.foto', 'c.level', 'e.id', 'e.active');
        $builder->selectRaw('(SELECT COUNT(login) FROM login_attempts WHERE login_attempts.login = a.username) AS reset');

        $school_uuid = auth()->user()?->company;
        if ($school_uuid && Schema::hasColumn('master_guru', 'sync_school_uuid')) {
            $builder->where('a.sync_school_uuid', $school_uuid);
        }

        $builder->leftJoin('jabatan_guru as b', function ($join) use ($tp, $smt) {
            $join->on('a.id_guru', '=', 'b.id_guru')
                ->where('b.id_tp', '=', $tp)
                ->where('b.id_smt', '=', $smt);
        });
        $builder->leftJoin('level_guru as c', 'b.id_jabatan', '=', 'c.id_level');
        $builder->leftJoin('users as e', 'a.id_user', '=', 'e.id');

        return $builder->get()->all();
    }

    public function getDataGuru(int $id): ?\stdClass
    {
        return DB::table('master_guru')->where('id_guru', $id)->first();
    }

    public function getDetailGuru(int $id): ?\stdClass
    {
        $builder = DB::table('master_guru as a');
        $builder->select('a.id_guru', 'a.nama_guru', 'a.username', 'a.email', 'c.level', 'e.id', 'e.active');
        $builder->leftJoin('jabatan_guru as b', 'a.id_guru', '=', 'b.id_guru');
        $builder->leftJoin('level_guru as c', 'b.id_jabatan', '=', 'c.id_level');
        $builder->leftJoin('users as e', 'a.username', '=', 'e.username');
        $builder->where('a.id_guru', $id);

        return $builder->first();
    }

    public function getUsers(string $username): ?\stdClass
    {
        return DB::table('users')->where('username', $username)->first();
    }

    public function getGuruByUsername(string $username): ?\stdClass
    {
        return DB::table('master_guru')->where('username', $username)->first();
    }

    /** @return array<int, \stdClass> */
    public function getKelas(int $tp, int $smt): array
    {
        $builder = DB::table('master_kelas');
        $builder->where('id_tp', $tp)->where('id_smt', $smt);

        $school_uuid = auth()->user()?->company;
        if ($school_uuid && Schema::hasColumn('master_kelas', 'sync_school_uuid')) {
            $builder->where('sync_school_uuid', $school_uuid);
        }

        return $builder->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getMapel(): array
    {
        $builder = DB::table('master_mapel');
        $school_uuid = auth()->user()?->company;
        if ($school_uuid && Schema::hasColumn('master_mapel', 'sync_school_uuid')) {
            $builder->where('sync_school_uuid', $school_uuid);
        }

        return $builder->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getUserSiswaPage(int $id_tp, int $id_smt, int $offset, int $limit, ?string $search = null, ?string $sort = null, ?string $order = null, bool $reset = false): array
    {
        $builder = DB::table('master_siswa as a');
        $builder->select('a.id_siswa', 'a.nis', 'a.foto', 'a.nama', 'a.username', 'd.id_kelas', 'f.nama_kelas', 'us.active');
        $builder->selectRaw('(SELECT COUNT(login) FROM login_attempts WHERE login_attempts.login = a.username) AS reset');

        $school_uuid = auth()->user()?->company;
        if ($school_uuid && Schema::hasColumn('master_siswa', 'sync_school_uuid')) {
            $builder->where('a.sync_school_uuid', $school_uuid);
        }

        $builder->join('buku_induk as bu', function ($join) {
            $join->on('bu.id_siswa', '=', 'a.id_siswa')
                ->where('bu.status', '=', '1');
        });
        $builder->leftJoin('kelas_siswa as d', function ($join) use ($id_tp, $id_smt) {
            $join->on('d.id_siswa', '=', 'a.id_siswa')
                ->where('d.id_tp', '=', $id_tp)
                ->where('d.id_smt', '=', $id_smt);
        });
        $builder->leftJoin('master_kelas as f', 'f.id_kelas', '=', 'd.id_kelas');
        $builder->leftJoin('users as us', 'us.username', '=', 'a.username');

        $builder->orderByRaw('IF(ISNULL(f.level_id), 1, 0)');
        $builder->orderBy('f.level_id', 'asc');
        $builder->orderBy('f.nama_kelas', 'asc');
        $builder->orderBy('a.nama', 'asc');

        if ($search) {
            $builder->where(function ($q) use ($search) {
                $q->where('a.nama', 'like', '%'.$search.'%')
                    ->orWhere('a.nis', 'like', '%'.$search.'%')
                    ->orWhere('a.nisn', 'like', '%'.$search.'%');
            });
        }

        if ($reset) {
            $builder->whereRaw('EXISTS (SELECT 1 FROM login_attempts WHERE login_attempts.login = a.username)');
        }

        return $builder->limit($limit)->offset($offset)->get()->all();
    }

    public function getUserSiswaTotalPage(?string $search = null, bool $reset = false): int
    {
        $builder = DB::table('master_siswa as a');

        $school_uuid = auth()->user()?->company;
        if ($school_uuid && Schema::hasColumn('master_siswa', 'sync_school_uuid')) {
            $builder->where('a.sync_school_uuid', $school_uuid);
        }

        $builder->join('buku_induk as bu', function ($join) {
            $join->on('bu.id_siswa', '=', 'a.id_siswa')
                ->where('bu.status', '=', '1');
        });

        if ($search) {
            $builder->where(function ($q) use ($search) {
                $q->where('a.nama', 'like', '%'.$search.'%')
                    ->orWhere('a.nis', 'like', '%'.$search.'%')
                    ->orWhere('a.nisn', 'like', '%'.$search.'%');
            });
        }

        if ($reset) {
            $builder->whereRaw('EXISTS (SELECT 1 FROM login_attempts WHERE login_attempts.login = a.username)');
        }

        return $builder->count();
    }

    /** @return array<int, \stdClass> */
    public function getUserSiswa(int $tp, int $smt): array
    {
        $builder = DB::table('master_siswa as a');
        $builder->select('a.id_siswa', 'a.nis', 'a.nama', 'a.username', 'c.nama_kelas', 'd.id', 'd.active');

        $school_uuid = auth()->user()?->company;
        if ($school_uuid && Schema::hasColumn('master_siswa', 'sync_school_uuid')) {
            $builder->where('a.sync_school_uuid', $school_uuid);
        }

        $builder->leftJoin('kelas_siswa as b', function ($join) use ($tp, $smt) {
            $join->on('b.id_siswa', '=', 'a.id_siswa')
                ->where('b.id_tp', '=', $tp)
                ->where('b.id_smt', '=', $smt);
        });
        $builder->leftJoin('master_kelas as c', 'c.id_kelas', '=', 'b.id_kelas');
        $builder->leftJoin('users as d', 'd.username', '=', 'a.username');

        return $builder->get()->all();
    }
}

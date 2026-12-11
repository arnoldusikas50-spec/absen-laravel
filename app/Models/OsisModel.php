<?php

namespace App\Models;

use App\Http\Controllers\Admin\KartuSiswaController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Model untuk modul OSIS — menangani anggota, jabatan, dan periode bakti.
 *
 * Mengikuti pola MasterModel/KelasModel di proyek ini: timestamp false,
 * fillable kosong, dan akses data via DB::table().
 */
class OsisModel extends Model
{
    protected $table = 'osis_anggota';

    public $timestamps = true;

    protected $fillable = [
        'id_siswa',
        'id_jabatan',
        'id_periode',
        'id_tp',
        'id_smt',
        'no_anggota',
        'tanggal_bergabung',
        'tanggal_selesai',
        'status',
        'catatan',
        'nama_tampilan',
        'foto_profil',
    ];

    // ── ANGGOTA ────────────────────────────────────────────────────

    /**
     * Ambil semua anggota OSIS dengan join ke master_siswa, osis_jabatan,
     * osis_periode, dan master_kelas (via kelas_siswa).
     *
     * @return array<int, \stdClass>
     */
    public static function getAnggotaList(?int $idPeriode = null, ?int $idJabatan = null): array
    {
        $q = DB::table('osis_anggota as a')
            ->leftJoin('master_siswa as s', 's.id_siswa', '=', 'a.id_siswa')
            ->leftJoin('osis_jabatan as j', 'j.id_jabatan', '=', 'a.id_jabatan')
            ->leftJoin('osis_periode as p', 'p.id_periode', '=', 'a.id_periode')
            ->select(
                'a.*',
                's.nama',
                's.nis',
                's.nisn',
                's.jenis_kelamin',
                's.tempat_lahir',
                's.tanggal_lahir',
                's.alamat',
                's.foto',
                'j.nama_jabatan',
                'j.singkatan',
                'j.urutan as jabatan_urutan',
                'p.nama_periode',
                'p.tahun_mulai',
                'p.tahun_selesai',
            )
            ->orderByRaw('COALESCE(j.urutan, 999)')
            ->orderBy('s.nama');

        // Nomor RFID ikut dibaca (bila kolomnya ada) karena QR absen pada
        // kartu OSIS memakai nomor yang sama dengan kartu siswa.
        if (Schema::hasColumn('master_siswa', 'nomor_rfid')) {
            $q->addSelect('s.nomor_rfid');
        }

        if ($idPeriode > 0) {
            $q->where('a.id_periode', $idPeriode);
        }
        if ($idJabatan > 0) {
            $q->where('a.id_jabatan', $idJabatan);
        }

        return $q->get()->all();
    }

    public static function getAnggotaById(int $id): ?\stdClass
    {
        $q = DB::table('osis_anggota as a')
            ->leftJoin('master_siswa as s', 's.id_siswa', '=', 'a.id_siswa')
            ->leftJoin('osis_jabatan as j', 'j.id_jabatan', '=', 'a.id_jabatan')
            ->leftJoin('osis_periode as p', 'p.id_periode', '=', 'a.id_periode')
            ->select('a.*', 's.nama', 's.nis', 's.nisn', 's.jenis_kelamin', 's.tempat_lahir', 's.tanggal_lahir', 's.alamat', 's.foto', 'j.nama_jabatan', 'j.singkatan', 'p.nama_periode', 'p.tahun_mulai', 'p.tahun_selesai')
            ->where('a.id_anggota', $id);

        // Sama seperti getAnggotaList(): nomor RFID untuk QR absen kartu.
        if (Schema::hasColumn('master_siswa', 'nomor_rfid')) {
            $q->addSelect('s.nomor_rfid');
        }

        return $q->first();
    }

    /** @param array<string, mixed> $data */
    public static function saveAnggota(array $data): int
    {
        $now = now();
        $data['created_at'] = $data['updated_at'] = $now;

        return DB::table('osis_anggota')->insertGetId($data);
    }

    /** @param array<string, mixed> $data */
    public static function updateAnggota(int $id, array $data): bool
    {
        $data['updated_at'] = now();

        return DB::table('osis_anggota')->where('id_anggota', $id)->update($data) >= 0;
    }

    public static function deleteAnggota(int $id): bool
    {
        return DB::table('osis_anggota')->where('id_anggota', $id)->delete() > 0;
    }

    /**
     * Nama yang ditampilkan pada kartu: nama_tampilan khusus OSIS bila
     * diisi, selain itu nama asli siswa.
     */
    public static function namaKartu(?object $anggota): string
    {
        $tampilan = trim((string) ($anggota->nama_tampilan ?? ''));

        return $tampilan !== '' ? $tampilan : (string) ($anggota->nama ?? '');
    }

    /**
     * URL foto profil kartu: foto khusus OSIS (uploads/osis_profil/) bila
     * ada dan berkasnya nyata, selain itu foto siswa dari master_siswa.
     */
    public static function resolveFotoProfilUrl(?object $anggota): string
    {
        $rel = trim((string) ($anggota->foto_profil ?? ''));

        if ($rel !== '' && str_starts_with($rel, 'uploads/osis_profil/') && file_exists(public_path($rel))) {
            return url($rel);
        }

        return KartuSiswaController::resolveFotoUrl(
            $anggota->foto ?? null,
            $anggota->nis ?? null
        );
    }

    /**
     * Cek apakah siswa sudah terdaftar sebagai anggota OSIS pada periode tertentu.
     */
    public static function isSiswaAnggota(int $idSiswa, ?int $idPeriode = null): bool
    {
        $q = DB::table('osis_anggota')
            ->where('id_siswa', $idSiswa)
            ->where('status', 'aktif');

        if ($idPeriode > 0) {
            $q->where('id_periode', $idPeriode);
        }

        return $q->exists();
    }

    // ── JABATAN ────────────────────────────────────────────────────

    /** @return array<int, \stdClass> */
    public static function getJabatanList(): array
    {
        return DB::table('osis_jabatan')
            ->orderBy('urutan')
            ->orderBy('nama_jabatan')
            ->get()
            ->all();
    }

    /** @param array<string, mixed> $data */
    public static function saveJabatan(array $data): int
    {
        $data['created_at'] = $data['updated_at'] = now();

        return DB::table('osis_jabatan')->insertGetId($data);
    }

    /** @param array<string, mixed> $data */
    public static function updateJabatan(int $id, array $data): bool
    {
        $data['updated_at'] = now();

        return DB::table('osis_jabatan')->where('id_jabatan', $id)->update($data) >= 0;
    }

    public static function deleteJabatan(int $id): bool
    {
        // Cegah hapus jika masih dipakai anggota
        $count = DB::table('osis_anggota')->where('id_jabatan', $id)->count();
        if ($count > 0) {
            return false;
        }

        return DB::table('osis_jabatan')->where('id_jabatan', $id)->delete() > 0;
    }

    // ── PERIODE ────────────────────────────────────────────────────

    /** @return array<int, \stdClass> */
    public static function getPeriodeList(): array
    {
        return DB::table('osis_periode')
            ->orderByDesc('tahun_mulai')
            ->get()
            ->all();
    }

    public static function getPeriodeAktif(): ?\stdClass
    {
        return DB::table('osis_periode')->where('status', 'aktif')->first();
    }

    /** @param array<string, mixed> $data */
    public static function savePeriode(array $data): int
    {
        $data['created_at'] = $data['updated_at'] = now();

        return DB::table('osis_periode')->insertGetId($data);
    }

    /** @param array<string, mixed> $data */
    public static function updatePeriode(int $id, array $data): bool
    {
        $data['updated_at'] = now();

        return DB::table('osis_periode')->where('id_periode', $id)->update($data) >= 0;
    }

    public static function deletePeriode(int $id): bool
    {
        $count = DB::table('osis_anggota')->where('id_periode', $id)->count();
        if ($count > 0) {
            return false;
        }

        return DB::table('osis_periode')->where('id_periode', $id)->delete() > 0;
    }

    /**
     * Nonaktifkan semua periode lain ketika satu periode diaktifkan.
     */
    public static function setPeriodeAktif(int $id): bool
    {
        DB::table('osis_periode')->where('id_periode', '!=', $id)->update(['status' => 'nonaktif', 'updated_at' => now()]);
        DB::table('osis_periode')->where('id_periode', $id)->update(['status' => 'aktif', 'updated_at' => now()]);

        return true;
    }

    /**
     * Generate nomor anggota otomatis: OSIS-{tahun}-{urut}
     */
    public static function generateNoAnggota(int $idPeriode): string
    {
        $periode = DB::table('osis_periode')->where('id_periode', $idPeriode)->first();
        $tahun = $periode->tahun_mulai ?? date('Y');
        $count = DB::table('osis_anggota')->where('id_periode', $idPeriode)->count();

        return 'OSIS-'.$tahun.'-'.str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT);
    }
}

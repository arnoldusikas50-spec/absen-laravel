<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel: piket_pengganti
 * Mengelola pengganti / tukar tugas piket per tanggal.
 */
class PiketPenggantiModel extends Model
{
    protected $table = 'piket_pengganti';

    public const STATUS_PENDING = 'pending';

    public const STATUS_DISETUJUI = 'disetujui';

    public const STATUS_DITOLAK = 'ditolak';

    protected $fillable = [
        'tanggal',
        'id_guru_asli',
        'id_guru_pengganti',
        'alasan',
        'status',
        'diminta_oleh',
        'approved_by',
        'approved_at',
        'catatan_admin',
    ];

    public $timestamps = false;

    public static function tableReady(): bool
    {
        try {
            return Schema::hasTable('piket_pengganti');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Cek apakah guru menjadi pengganti piket yang sudah disetujui pada tanggal tertentu.
     */
    public static function isPenggantiAktif(string $tanggal, int $idGuru): bool
    {
        if (! self::tableReady() || $idGuru <= 0) {
            return false;
        }

        return DB::table('piket_pengganti')
            ->where('tanggal', $tanggal)
            ->where('id_guru_pengganti', $idGuru)
            ->where('status', self::STATUS_DISETUJUI)
            ->exists();
    }

    /**
     * Cek apakah tugas piket guru asli sudah resmi digantikan pada tanggal tertentu.
     */
    public static function sudahDigantikan(string $tanggal, int $idGuruAsli): bool
    {
        if (! self::tableReady() || $idGuruAsli <= 0) {
            return false;
        }

        return DB::table('piket_pengganti')
            ->where('tanggal', $tanggal)
            ->where('id_guru_asli', $idGuruAsli)
            ->where('status', self::STATUS_DISETUJUI)
            ->exists();
    }

    /**
     * Daftar guru pengganti aktif (disetujui) pada tanggal tertentu.
     *
     * @return array<int, \stdClass>
     */
    public function getPenggantiDisetujui(string $tanggal): array
    {
        if (! self::tableReady()) {
            return [];
        }

        return DB::table('piket_pengganti as pp')
            ->join('master_guru as gp', 'gp.id_guru', '=', 'pp.id_guru_pengganti')
            ->leftJoin('master_guru as ga', 'ga.id_guru', '=', 'pp.id_guru_asli')
            ->select(
                'pp.*',
                'gp.nama_guru as nama_pengganti',
                'gp.nip as nip_pengganti',
                'gp.id_user as id_user_pengganti',
                'ga.nama_guru as nama_asli'
            )
            ->where('pp.tanggal', $tanggal)
            ->where('pp.status', self::STATUS_DISETUJUI)
            ->get()
            ->all();
    }

    /**
     * Daftar pengajuan pengganti untuk monitoring admin (berdasarkan tanggal atau semua pending).
     *
     * @return array<int, \stdClass>
     */
    public function getList(?string $tanggal = null): array
    {
        if (! self::tableReady()) {
            return [];
        }

        $qb = DB::table('piket_pengganti as pp')
            ->leftJoin('master_guru as ga', 'ga.id_guru', '=', 'pp.id_guru_asli')
            ->leftJoin('master_guru as gp', 'gp.id_guru', '=', 'pp.id_guru_pengganti')
            ->select('pp.*', 'ga.nama_guru as nama_asli', 'gp.nama_guru as nama_pengganti');

        if ($tanggal !== null && $tanggal !== '') {
            $qb->where('pp.tanggal', $tanggal);
        }

        return $qb->orderByDesc('pp.tanggal')->orderByDesc('pp.id')->get()->all();
    }
}

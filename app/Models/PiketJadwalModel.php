<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel: piket_jadwal
 */
class PiketJadwalModel extends Model
{
    protected $table = 'piket_jadwal';

    protected $fillable = [
        'id_tp',
        'id_smt',
        'hari',
        'id_guru',
        'urutan',
        'keterangan',
    ];

    public $timestamps = false;

    public function initialize(): void
    {
        if (! Schema::hasTable('piket_jadwal')) {
            Schema::create('piket_jadwal', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('id_tp');
                $table->integer('id_smt');
                $table->string('hari', 20);
                $table->integer('id_guru');
                $table->unsignedInteger('urutan')->default(0);
                $table->text('keterangan')->nullable();
                // CURRENT_TIMESTAMP untuk updated_at); useCurrent() hanya
                // mereproduksi DEFAULT-nya.
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent();
                $table->index(['id_tp', 'id_smt', 'hari']);
            });
        } elseif (! Schema::hasColumn('piket_jadwal', 'urutan')) {
            Schema::table('piket_jadwal', function (Blueprint $table) {
                $table->unsignedInteger('urutan')->default(0);
            });
        }
    }

    /** @return array<int, \stdClass> */
    public function getJadwalByTpSmt(int $id_tp, int $id_smt): array
    {
        return DB::table('piket_jadwal as pj')
            ->select('pj.*', 'g.nama_guru', 'g.nip')
            ->join('master_guru as g', 'g.id_guru', '=', 'pj.id_guru')
            ->where('pj.id_tp', $id_tp)
            ->where('pj.id_smt', $id_smt)
            ->orderByRaw("CASE pj.hari WHEN 'Senin' THEN 1 WHEN 'Selasa' THEN 2 WHEN 'Rabu' THEN 3 WHEN 'Kamis' THEN 4 WHEN 'Jumat' THEN 5 WHEN 'Sabtu' THEN 6 WHEN 'Minggu' THEN 7 ELSE 8 END")
            ->orderBy('pj.urutan')
            ->orderBy('pj.id')
            ->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getPiketHariIni(string $hari, int $id_tp, int $id_smt): array
    {
        return DB::table('piket_jadwal as pj')
            ->select('pj.*', 'g.nama_guru', 'g.nip', 'g.id_user')
            ->join('master_guru as g', 'g.id_guru', '=', 'pj.id_guru')
            ->where('pj.id_tp', $id_tp)
            ->where('pj.id_smt', $id_smt)
            ->where('pj.hari', $hari)
            ->orderBy('pj.urutan')
            ->orderBy('pj.id')
            ->get()->all();
    }

    /**
     * Jadwal piket per guru (hari-hari tugas guru yang login).
     * Dipakai frontend presensi /guru/piket untuk "Jadwal Saya".
     *
     * @return array<int, \stdClass>
     */
    public function getJadwalByGuru(int $id_guru, int $id_tp, int $id_smt): array
    {
        return DB::table('piket_jadwal as pj')
            ->select('pj.hari', 'pj.keterangan')
            ->where('pj.id_guru', $id_guru)
            ->where('pj.id_tp', $id_tp)
            ->where('pj.id_smt', $id_smt)
            ->orderByRaw("CASE pj.hari WHEN 'Senin' THEN 1 WHEN 'Selasa' THEN 2 WHEN 'Rabu' THEN 3 WHEN 'Kamis' THEN 4 WHEN 'Jumat' THEN 5 WHEN 'Sabtu' THEN 6 WHEN 'Minggu' THEN 7 ELSE 8 END")
            ->orderBy('pj.urutan')
            ->orderBy('pj.id')
            ->get()->all();
    }

    /**
     * Jadwal piket seminggu dikelompokkan per hari: ['Senin' => [...], ...].
     * Dipakai frontend presensi /guru/piket untuk "Jadwal Mingguan".
     *
     * @return array<string, array<int, \stdClass>>
     */
    public function getJadwalMingguan(int $id_tp, int $id_smt): array
    {
        $rows = $this->getJadwalByTpSmt($id_tp, $id_smt);
        $order = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
        $grouped = array_fill_keys($order, []);
        foreach ($rows as $r) {
            $hari = $r->hari ?? '';
            if (! isset($grouped[$hari])) {
                $grouped[$hari] = [];
            }
            $grouped[$hari][] = $r;
        }

        return $grouped;
    }
}

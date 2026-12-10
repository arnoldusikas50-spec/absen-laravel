<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Tabel: kalender_akademik
 *
 * @property int $id
 * @property string $tgl_mulai
 * @property string|null $tgl_selesai
 * @property string $judul
 * @property string|null $deskripsi
 * @property string $tipe
 * @property string|null $warna
 */
class KalenderModel extends Model
{
    protected $table = 'kalender_akademik';

    protected $fillable = [
        'tgl_mulai',
        'tgl_selesai',
        'judul',
        'deskripsi',
        'tipe',
        'warna',
        'created_by',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'id' => 'integer',
        'tgl_mulai' => 'date',
        'tgl_selesai' => 'date',
        'created_by' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** @return array<int, \stdClass> */
    public function getEvents(int|string $bulan, int|string $tahun): array
    {
        $tglAwal = sprintf('%04d-%02d-01', (int) $tahun, (int) $bulan);
        $tglAkhir = date('Y-m-t', (strtotime($tglAwal) ?: time()));

        return $this->getEventsByRange($tglAwal, $tglAkhir);
    }

    /**
     * Event yang menyentuh rentang tanggal (termasuk event multi-hari yang
     * dimulai sebelum $tglAwal dan berakhir setelahnya).
     *
     * @return array<int, \stdClass>
     */
    public function getEventsByRange(string $tglAwal, string $tglAkhir): array
    {
        return DB::table('kalender_akademik')
            ->where('tgl_mulai', '<=', $tglAkhir)
            ->where(function ($q) use ($tglAwal) {
                $q->where(function ($q2) use ($tglAwal) {
                    $q2->whereNotNull('tgl_selesai')
                        ->where('tgl_selesai', '>=', $tglAwal);
                })->orWhere(function ($q2) use ($tglAwal) {
                    $q2->whereNull('tgl_selesai')
                        ->where('tgl_mulai', '>=', $tglAwal);
                });
            })
            ->orderBy('tgl_mulai', 'asc')
            ->orderBy('tgl_selesai', 'asc')
            ->get()->all();
    }

    /**
     * Hari libur absensi (tanggal merah/libur sekolah) dalam rentang tanggal.
     *
     * @return array<int, \stdClass>
     */
    public function getHolidaysByRange(string $tglAwal, string $tglAkhir): array
    {
        return DB::table('absensi_hari_libur')
            ->where('tanggal', '>=', $tglAwal)
            ->where('tanggal', '<=', $tglAkhir)
            ->orderBy('tanggal', 'asc')
            ->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getUpcoming(int $limit = 5): array
    {
        return DB::table('kalender_akademik')
            ->where('tgl_mulai', '>=', date('Y-m-d'))
            ->orderBy('tgl_mulai', 'asc')
            ->limit($limit)
            ->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getHolidays(int|string $bulan, int|string $tahun): array
    {
        $tglAwal = "{$tahun}-{$bulan}-01";
        $tglAkhir = date('Y-m-t', (strtotime($tglAwal) ?: time()));

        // From kalender_akademik
        $events = DB::table('kalender_akademik')
            ->selectRaw("tgl_mulai as tgl, judul, 'KALENDER' as sumber")
            ->where('tipe', 'LIBUR')
            ->where('tgl_mulai', '>=', $tglAwal)
            ->where('tgl_mulai', '<=', $tglAkhir)
            ->get()->all();

        // From absensi_hari_libur
        $libur = DB::table('absensi_hari_libur')
            ->selectRaw("tanggal as tgl, keterangan as judul, 'ABSENSI' as sumber")
            ->where('tanggal', '>=', $tglAwal)
            ->where('tanggal', '<=', $tglAkhir)
            ->get()->all();

        return array_merge($events, $libur);
    }

    public function getEvent(int $id): ?self
    {
        return static::find($id);
    }
}

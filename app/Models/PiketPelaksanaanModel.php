<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel: piket_pelaksanaan
 * Melacak kepatuhan pelaksanaan tugas piket per guru per tanggal.
 */
class PiketPelaksanaanModel extends Model
{
    protected $table = 'piket_pelaksanaan';

    public const STATUS_BELUM = 'BELUM';

    public const STATUS_BERJALAN = 'BERJALAN';

    public const STATUS_SELESAI = 'SELESAI';

    public const STATUS_SELESAI_TERLAMBAT = 'SELESAI_TERLAMBAT';

    public const STATUS_DIGANTIKAN = 'DIGANTIKAN';

    public const STATUS_DIKECUALIKAN = 'DIKECUALIKAN';

    public const STATUS_MANGKIR = 'MANGKIR';

    /** Status yang dianggap sudah tuntas / tidak menahan absen pulang. */
    public const STATUS_TUNTAS = [
        self::STATUS_SELESAI,
        self::STATUS_SELESAI_TERLAMBAT,
        self::STATUS_DIGANTIKAN,
        self::STATUS_DIKECUALIKAN,
    ];

    protected $fillable = [
        'tanggal',
        'id_guru',
        'id_tp',
        'id_smt',
        'status',
        'waktu_mulai',
        'waktu_selesai',
        'jumlah_aksi',
        'konfirmasi_nihil',
        'catatan',
        'catatan_akhir',
        'created_by',
        'updated_by',
    ];

    public $timestamps = false;

    public function initialize(): void
    {
        if (! Schema::hasTable('piket_pelaksanaan')) {
            Schema::create('piket_pelaksanaan', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('tanggal');
                $table->integer('id_guru');
                $table->integer('id_tp')->default(0);
                $table->integer('id_smt')->default(0);
                $table->string('status', 25)->default(self::STATUS_BELUM);
                $table->dateTime('waktu_mulai')->nullable();
                $table->dateTime('waktu_selesai')->nullable();
                $table->unsignedInteger('jumlah_aksi')->default(0);
                $table->boolean('konfirmasi_nihil')->default(false);
                $table->text('catatan')->nullable();
                $table->text('catatan_akhir')->nullable();
                $table->integer('created_by')->nullable();
                $table->integer('updated_by')->nullable();
                $table->dateTime('created_at')->nullable()->useCurrent();
                $table->dateTime('updated_at')->nullable()->useCurrent();

                $table->unique(['tanggal', 'id_guru'], 'piket_pelaksanaan_tanggal_guru_unique');
                $table->index('tanggal', 'piket_pelaksanaan_tanggal_index');
                $table->index(['id_guru', 'status'], 'piket_pelaksanaan_guru_status_index');
            });
        }
    }

    public static function tableReady(): bool
    {
        try {
            return Schema::hasTable('piket_pelaksanaan');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function labelStatus(string $status): string
    {
        return match (strtoupper(trim($status))) {
            self::STATUS_SELESAI => 'Selesai',
            self::STATUS_SELESAI_TERLAMBAT => 'Selesai (Terlambat)',
            self::STATUS_BERJALAN => 'Sedang Berjalan',
            self::STATUS_DIGANTIKAN => 'Digantikan',
            self::STATUS_DIKECUALIKAN => 'Dikecualikan',
            self::STATUS_MANGKIR => 'Mangkir',
            default => 'Belum Mulai',
        };
    }

    public function getByTanggalGuru(string $tanggal, int $idGuru): ?\stdClass
    {
        if (! self::tableReady() || $idGuru <= 0) {
            return null;
        }

        return DB::table('piket_pelaksanaan')
            ->where('tanggal', $tanggal)
            ->where('id_guru', $idGuru)
            ->first();
    }

    /**
     * Pastikan baris pelaksanaan ada dan tandai mulai (BERJALAN).
     * Idempoten: tidak menimpa status SELESAI / DIGANTIKAN / DIKECUALIKAN.
     */
    public function mulai(string $tanggal, int $idGuru, int $idTp = 0, int $idSmt = 0, ?int $userId = null): ?\stdClass
    {
        if (! self::tableReady() || $idGuru <= 0) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $existing = $this->getByTanggalGuru($tanggal, $idGuru);

        if (! $existing) {
            try {
                DB::table('piket_pelaksanaan')->insert([
                    'tanggal' => $tanggal,
                    'id_guru' => $idGuru,
                    'id_tp' => $idTp,
                    'id_smt' => $idSmt,
                    'status' => self::STATUS_BERJALAN,
                    'waktu_mulai' => $now,
                    'jumlah_aksi' => 0,
                    'konfirmasi_nihil' => 0,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $e) {
                Log::warning('[PiketPelaksanaan::mulai] '.$e->getMessage());
            }

            return $this->getByTanggalGuru($tanggal, $idGuru);
        }

        $statusLama = strtoupper(trim((string) ($existing->status ?? '')));
        if (in_array($statusLama, [self::STATUS_BELUM, self::STATUS_MANGKIR, ''], true)) {
            DB::table('piket_pelaksanaan')
                ->where('id', $existing->id)
                ->update([
                    'status' => self::STATUS_BERJALAN,
                    'waktu_mulai' => $existing->waktu_mulai ?: $now,
                    'updated_by' => $userId,
                    'updated_at' => $now,
                ]);
        }

        return $this->getByTanggalGuru($tanggal, $idGuru);
    }

    /**
     * Catat satu aksi operasional piket manual (tamu, kejadian, absensi,
     * cek guru, validasi jurnal, kirim rekap). Best-effort agar tidak
     * menggagalkan aksi utama jika ada kendala DB.
     */
    public static function catatAksi(
        string $tanggal,
        int $idGuru,
        int $idTp = 0,
        int $idSmt = 0,
        ?int $userId = null,
        ?string $catatan = null
    ): void {
        if ($idGuru <= 0 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return;
        }
        try {
            if (! self::tableReady()) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $existing = DB::table('piket_pelaksanaan')
                ->where('tanggal', $tanggal)
                ->where('id_guru', $idGuru)
                ->first();

            if (! $existing) {
                DB::table('piket_pelaksanaan')->insert([
                    'tanggal' => $tanggal,
                    'id_guru' => $idGuru,
                    'id_tp' => $idTp,
                    'id_smt' => $idSmt,
                    'status' => self::STATUS_BERJALAN,
                    'waktu_mulai' => $now,
                    'jumlah_aksi' => 1,
                    'konfirmasi_nihil' => 0,
                    'catatan' => $catatan !== null ? mb_substr(trim($catatan), 0, 500) : null,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return;
            }

            $statusLama = strtoupper(trim((string) ($existing->status ?? '')));
            $upd = [
                'jumlah_aksi' => ((int) ($existing->jumlah_aksi ?? 0)) + 1,
                'updated_by' => $userId,
                'updated_at' => $now,
            ];
            if (empty($existing->waktu_mulai)) {
                $upd['waktu_mulai'] = $now;
            }
            if (in_array($statusLama, [self::STATUS_BELUM, self::STATUS_MANGKIR, ''], true)) {
                $upd['status'] = self::STATUS_BERJALAN;
            }
            DB::table('piket_pelaksanaan')->where('id', $existing->id)->update($upd);
        } catch (\Throwable $e) {
            Log::warning('[PiketPelaksanaan::catatAksi] '.$e->getMessage());
        }
    }

    /**
     * Tutup pelaksanaan tugas piket hari tersebut.
     */
    public function selesai(
        string $tanggal,
        int $idGuru,
        int $idTp = 0,
        int $idSmt = 0,
        ?int $userId = null,
        bool $konfirmasiNihil = false,
        ?string $catatan = null,
        bool $terlambat = false
    ): ?\stdClass {
        if (! self::tableReady() || $idGuru <= 0) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $statusBaru = $terlambat ? self::STATUS_SELESAI_TERLAMBAT : self::STATUS_SELESAI;
        $catatanBersih = $catatan !== null && trim($catatan) !== ''
            ? mb_substr(trim($catatan), 0, 1000)
            : null;

        $existing = $this->getByTanggalGuru($tanggal, $idGuru);
        if (! $existing) {
            DB::table('piket_pelaksanaan')->insert([
                'tanggal' => $tanggal,
                'id_guru' => $idGuru,
                'id_tp' => $idTp,
                'id_smt' => $idSmt,
                'status' => $statusBaru,
                'waktu_mulai' => $now,
                'waktu_selesai' => $now,
                'jumlah_aksi' => 0,
                'konfirmasi_nihil' => $konfirmasiNihil ? 1 : 0,
                'catatan' => $catatanBersih,
                'created_by' => $userId,
                'updated_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('piket_pelaksanaan')
                ->where('id', $existing->id)
                ->update([
                    'status' => $statusBaru,
                    'waktu_mulai' => $existing->waktu_mulai ?: $now,
                    'waktu_selesai' => $now,
                    'konfirmasi_nihil' => $konfirmasiNihil ? 1 : (int) ($existing->konfirmasi_nihil ?? 0),
                    'catatan' => $catatanBersih !== null ? $catatanBersih : ($existing->catatan ?? null),
                    'updated_by' => $userId,
                    'updated_at' => $now,
                ]);
        }

        return $this->getByTanggalGuru($tanggal, $idGuru);
    }

    /**
     * Tandai guru piket asli sebagai DIGANTIKAN.
     */
    public function tandaiDigantikan(string $tanggal, int $idGuru, int $idTp = 0, int $idSmt = 0, ?int $userId = null, ?string $catatan = null): void
    {
        if (! self::tableReady() || $idGuru <= 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $existing = $this->getByTanggalGuru($tanggal, $idGuru);
        $data = [
            'status' => self::STATUS_DIGANTIKAN,
            'catatan_akhir' => $catatan !== null ? mb_substr(trim($catatan), 0, 500) : 'Digantikan petugas lain',
            'updated_by' => $userId,
            'updated_at' => $now,
        ];
        if ($existing) {
            DB::table('piket_pelaksanaan')->where('id', $existing->id)->update($data);
        } else {
            DB::table('piket_pelaksanaan')->insert(array_merge([
                'tanggal' => $tanggal,
                'id_guru' => $idGuru,
                'id_tp' => $idTp,
                'id_smt' => $idSmt,
                'jumlah_aksi' => 0,
                'konfirmasi_nihil' => 0,
                'created_by' => $userId,
                'created_at' => $now,
            ], $data));
        }
    }

    /**
     * Hitung aktivitas manual guru piket pada tanggal tertentu berdasarkan
     * kolom created_by / updated_by / validasi_oleh (mengabaikan data cron NULL).
     *
     * @return array{tamu:int, kejadian:int, absensi:int, cek_guru:int, validasi_jurnal:int, total:int}
     */
    public static function hitungAktivitasManual(string $tanggal, int $idUser): array
    {
        $hasil = [
            'tamu' => 0,
            'kejadian' => 0,
            'absensi' => 0,
            'cek_guru' => 0,
            'validasi_jurnal' => 0,
            'total' => 0,
        ];
        if ($idUser <= 0) {
            return $hasil;
        }

        try {
            if (Schema::hasTable('piket_tamu') && Schema::hasColumn('piket_tamu', 'created_by')) {
                $hasil['tamu'] = (int) DB::table('piket_tamu')
                    ->where('tanggal', $tanggal)
                    ->where('created_by', $idUser)
                    ->count();
            }
            if (Schema::hasTable('piket_kejadian') && Schema::hasColumn('piket_kejadian', 'created_by')) {
                $hasil['kejadian'] = (int) DB::table('piket_kejadian')
                    ->where('tanggal', $tanggal)
                    ->where('created_by', $idUser)
                    ->count();
            }
            if (Schema::hasTable('piket_absensi') && Schema::hasColumn('piket_absensi', 'updated_by')) {
                $hasil['absensi'] = (int) DB::table('piket_absensi')
                    ->where('tanggal', $tanggal)
                    ->where('updated_by', $idUser)
                    ->count();
            }
            if (Schema::hasTable('piket_presensi_guru') && Schema::hasColumn('piket_presensi_guru', 'updated_by')) {
                $hasil['cek_guru'] = (int) DB::table('piket_presensi_guru')
                    ->where('tanggal', $tanggal)
                    ->where('updated_by', $idUser)
                    ->where(function ($q) {
                        $q->where('is_auto', 0)->orWhereNull('is_auto');
                    })
                    ->count();
            }
            if (Schema::hasTable('guru_jurnal') && Schema::hasColumn('guru_jurnal', 'validasi_oleh')) {
                $hasil['validasi_jurnal'] = (int) DB::table('guru_jurnal')
                    ->where('tanggal', $tanggal)
                    ->where('validasi_oleh', $idUser)
                    ->count();
            }
        } catch (\Throwable $e) {
            Log::warning('[PiketPelaksanaan::hitungAktivitasManual] '.$e->getMessage());
        }

        $hasil['total'] = $hasil['tamu'] + $hasil['kejadian'] + $hasil['absensi'] + $hasil['cek_guru'] + $hasil['validasi_jurnal'];

        return $hasil;
    }

    /**
     * Cek daftar status absensi guru yang membebaskan dari tugas piket.
     */
    public static function isStatusDikecualikan(?string $statusMasuk): bool
    {
        $st = strtoupper(trim((string) ($statusMasuk ?? '')));
        if ($st === '') {
            return false;
        }
        foreach (['DINAS', 'IZIN', 'SAKIT', 'CUTI'] as $prefix) {
            if (str_starts_with($st, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Daftar kepatuhan semua petugas piket (terjadwal + pengganti disetujui)
     * pada tanggal tertentu.
     *
     * @return list<object>
     */
    public function getMonitoringHarian(string $tanggal, int $idTp, int $idSmt, string $namaHari): array
    {
        if (! Schema::hasTable('piket_jadwal') || $idTp <= 0 || $idSmt <= 0) {
            return [];
        }

        $roster = (new PiketJadwalModel)->getPiketHariIni($namaHari, $idTp, $idSmt);
        $byGuru = [];

        foreach ($roster as $r) {
            $gid = (int) ($r->id_guru ?? 0);
            if ($gid <= 0) {
                continue;
            }
            $byGuru[$gid] = (object) [
                'id_guru' => $gid,
                'id_user' => (int) ($r->id_user ?? 0),
                'nama_guru' => (string) ($r->nama_guru ?? '-'),
                'nip' => (string) ($r->nip ?? ''),
                'peran' => 'terjadwal',
                'keterangan_jadwal' => (string) ($r->keterangan ?? ''),
                'guru_pengganti' => null,
                'menggantikan' => null,
                'kehadiran_status' => null,
                'jam_masuk' => null,
                'jam_pulang' => null,
                'status' => self::STATUS_BELUM,
                'status_label' => self::labelStatus(self::STATUS_BELUM),
                'waktu_mulai' => null,
                'waktu_selesai' => null,
                'jumlah_aksi' => 0,
                'konfirmasi_nihil' => false,
                'catatan' => null,
                'aktivitas' => ['tamu' => 0, 'kejadian' => 0, 'absensi' => 0, 'cek_guru' => 0, 'validasi_jurnal' => 0, 'total' => 0],
            ];
        }

        // Gabungkan pengganti yang disetujui (Tahap 2) bila tabel sudah tersedia.
        if (Schema::hasTable('piket_pengganti')) {
            try {
                $penggantiRows = DB::table('piket_pengganti as pp')
                    ->leftJoin('master_guru as ga', 'ga.id_guru', '=', 'pp.id_guru_asli')
                    ->leftJoin('master_guru as gp', 'gp.id_guru', '=', 'pp.id_guru_pengganti')
                    ->select(
                        'pp.*',
                        'ga.nama_guru as nama_asli',
                        'gp.nama_guru as nama_pengganti',
                        'gp.nip as nip_pengganti',
                        'gp.id_user as user_pengganti'
                    )
                    ->where('pp.tanggal', $tanggal)
                    ->where('pp.status', 'disetujui')
                    ->get();

                foreach ($penggantiRows as $pr) {
                    $gAsli = (int) ($pr->id_guru_asli ?? 0);
                    $gPeng = (int) ($pr->id_guru_pengganti ?? 0);
                    if (isset($byGuru[$gAsli])) {
                        $byGuru[$gAsli]->guru_pengganti = (string) ($pr->nama_pengganti ?? '-');
                        $byGuru[$gAsli]->status = self::STATUS_DIGANTIKAN;
                        $byGuru[$gAsli]->status_label = self::labelStatus(self::STATUS_DIGANTIKAN);
                    }
                    if ($gPeng > 0) {
                        if (! isset($byGuru[$gPeng])) {
                            $byGuru[$gPeng] = (object) [
                                'id_guru' => $gPeng,
                                'id_user' => (int) ($pr->user_pengganti ?? 0),
                                'nama_guru' => (string) ($pr->nama_pengganti ?? '-'),
                                'nip' => (string) ($pr->nip_pengganti ?? ''),
                                'peran' => 'pengganti',
                                'keterangan_jadwal' => (string) ($pr->alasan ?? ''),
                                'guru_pengganti' => null,
                                'menggantikan' => (string) ($pr->nama_asli ?? '-'),
                                'kehadiran_status' => null,
                                'jam_masuk' => null,
                                'jam_pulang' => null,
                                'status' => self::STATUS_BELUM,
                                'status_label' => self::labelStatus(self::STATUS_BELUM),
                                'waktu_mulai' => null,
                                'waktu_selesai' => null,
                                'jumlah_aksi' => 0,
                                'konfirmasi_nihil' => false,
                                'catatan' => null,
                                'aktivitas' => ['tamu' => 0, 'kejadian' => 0, 'absensi' => 0, 'cek_guru' => 0, 'validasi_jurnal' => 0, 'total' => 0],
                            ];
                        } else {
                            $byGuru[$gPeng]->menggantikan = (string) ($pr->nama_asli ?? '-');
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[PiketPelaksanaan::getMonitoringHarian] pengganti: '.$e->getMessage());
            }
        }

        if (empty($byGuru)) {
            return [];
        }

        $pelaksanaanMap = [];
        if (self::tableReady()) {
            foreach (DB::table('piket_pelaksanaan')
                ->where('tanggal', $tanggal)
                ->whereIn('id_guru', array_keys($byGuru))
                ->get() as $p) {
                $pelaksanaanMap[(int) $p->id_guru] = $p;
            }
        }

        $userIds = array_values(array_filter(array_map(static fn ($x) => (int) $x->id_user, $byGuru)));
        $absenMap = [];
        if (! empty($userIds) && Schema::hasTable('absensi_harian')) {
            foreach (DB::table('absensi_harian')
                ->where('tanggal', $tanggal)
                ->whereIn('user_id', $userIds)
                ->get() as $ab) {
                $absenMap[(int) $ab->user_id] = $ab;
            }
        }

        foreach ($byGuru as $gid => $item) {
            $ab = $absenMap[$item->id_user] ?? null;
            if ($ab) {
                $item->kehadiran_status = (string) ($ab->status_masuk ?? '');
                $item->jam_masuk = $ab->jam_masuk ?? null;
                $item->jam_pulang = $ab->jam_pulang ?? null;
            }

            $pel = $pelaksanaanMap[$gid] ?? null;
            if ($pel) {
                $item->status = strtoupper(trim((string) ($pel->status ?? self::STATUS_BELUM)));
                $item->status_label = self::labelStatus($item->status);
                $item->waktu_mulai = $pel->waktu_mulai ?? null;
                $item->waktu_selesai = $pel->waktu_selesai ?? null;
                $item->jumlah_aksi = (int) ($pel->jumlah_aksi ?? 0);
                $item->konfirmasi_nihil = (bool) ($pel->konfirmasi_nihil ?? false);
                $item->catatan = $pel->catatan ?? $pel->catatan_akhir ?? null;
            } elseif ($item->status !== self::STATUS_DIGANTIKAN && self::isStatusDikecualikan($item->kehadiran_status)) {
                $item->status = self::STATUS_DIKECUALIKAN;
                $item->status_label = self::labelStatus(self::STATUS_DIKECUALIKAN);
            }

            if ($item->id_user > 0) {
                $item->aktivitas = self::hitungAktivitasManual($tanggal, $item->id_user);
                if ($item->jumlah_aksi < $item->aktivitas['total']) {
                    $item->jumlah_aksi = $item->aktivitas['total'];
                }
            }
        }

        return array_values($byGuru);
    }
}

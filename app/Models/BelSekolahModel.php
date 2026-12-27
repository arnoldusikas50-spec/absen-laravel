<?php

namespace App\Models;

use App\Services\AttendancePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel: bel_sekolah
 * Jadwal bel sekolah otomatis yang mendukung sintesis audio (Web Audio API)
 * dan pengumuman suara (Web Speech API / TTS) serta sinkronisasi dari jadwal KBM.
 */
class BelSekolahModel extends Model
{
    protected $table = 'bel_sekolah';

    public const JENIS_LIST = [
        'masuk' => 'Bel Masuk',
        'upacara' => 'Upacara',
        'ganti_jam' => 'Ganti Jam',
        'istirahat' => 'Istirahat',
        'pulang' => 'Bel Pulang',
        'lainnya' => 'Lainnya',
    ];

    public const NADA_LIST = [
        'chime' => 'Chime Sekolah',
        'classic' => 'Bel Klasik',
        'soft' => 'Nada Lembut',
        'urgent' => 'Nada Tegas',
    ];

    public const HARI_LIST = [
        0 => 'Semua Hari Kerja',
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    protected $fillable = [
        'nama',
        'hari',
        'jam',
        'jenis',
        'pesan_tts',
        'nada',
        'audio_path',
        'volume',
        'keterangan',
        'durasi_detik',
        'aktif',
        'last_rung_date',
        'last_rung_at',
    ];

    public $timestamps = false;

    public function initialize(): void
    {
        if (! Schema::hasTable('bel_sekolah')) {
            Schema::create('bel_sekolah', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('nama', 100);
                $table->unsignedTinyInteger('hari')->default(0);
                $table->string('jam', 5);
                $table->string('jenis', 30)->default('ganti_jam');
                $table->string('pesan_tts', 255)->nullable();
                $table->string('nada', 30)->default('chime');
                $table->string('audio_path', 255)->nullable();
                $table->unsignedTinyInteger('volume')->default(85);
                $table->string('keterangan', 255)->nullable();
                $table->unsignedTinyInteger('durasi_detik')->default(5);
                $table->boolean('aktif')->default(true);
                $table->date('last_rung_date')->nullable();
                $table->dateTime('last_rung_at')->nullable();
                $table->dateTime('created_at')->nullable()->useCurrent();
                $table->dateTime('updated_at')->nullable()->useCurrent();

                $table->index(['aktif', 'hari', 'jam'], 'bel_sekolah_aktif_hari_jam_index');
            });
            return;
        }

        // Self-healing: tambahkan kolom upgrade bila migrasi 000006 belum jalan
        // (mis. instalasi lama), supaya audio kustom & volume tidak hilang diam-diam.
        if (! Schema::hasColumn('bel_sekolah', 'audio_path')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->string('audio_path', 255)->nullable();
            });
        }
        if (! Schema::hasColumn('bel_sekolah', 'volume')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->unsignedTinyInteger('volume')->default(85);
            });
        }
        if (! Schema::hasColumn('bel_sekolah', 'keterangan')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->string('keterangan', 255)->nullable();
            });
        }
        if (! Schema::hasColumn('bel_sekolah', 'last_rung_at')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->dateTime('last_rung_at')->nullable();
            });
        }
    }

    public static function tableReady(): bool
    {
        try {
            return Schema::hasTable('bel_sekolah');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Daftar seluruh jadwal bel (diurutkan hari lalu jam).
     *
     * @return array<int, \stdClass>
     */
    public function getAll(): array
    {
        if (! self::tableReady()) {
            return [];
        }

        return DB::table('bel_sekolah')
            ->orderBy('hari')
            ->orderBy('jam')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Daftar bel aktif yang berlaku pada hari ISO tertentu (1=Senin .. 7=Minggu).
     *
     * @return array<int, \stdClass>
     */
    public function getAktifHariIni(int $hariIso): array
    {
        if (! self::tableReady()) {
            return [];
        }

        return DB::table('bel_sekolah')
            ->where('aktif', 1)
            ->where(function ($q) use ($hariIso) {
                $q->where('hari', 0)->orWhere('hari', $hariIso);
            })
            ->orderBy('jam')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Jadwal aktif yang bentrok pada jam tertentu: jam sama dan hari yang tumpang tindih
     * (hari 0 = semua hari, sehingga bentrok dengan hari apa pun pada jam yang sama).
     * Dipakai validasi form agar tidak ada bel ganda yang berbunyi bersamaan.
     */
    public function bentrokPada(string $jam, int $hari, bool $aktifBaru = true, int $excludeId = 0): ?\stdClass
    {
        if (! self::tableReady() || ! $aktifBaru || ! preg_match('/^\d{2}:\d{2}$/', $jam)) {
            return null;
        }

        $row = DB::table('bel_sekolah')
            ->where('aktif', 1)
            ->where('jam', $jam)
            ->where('id', '!=', $excludeId)
            ->where(function ($q) use ($hari) {
                $q->where('hari', 0)->orWhere('hari', $hari);
                if ($hari === 0) {
                    $q->orWhere('hari', '>', 0);
                }
            })
            ->orderBy('id')
            ->first();

        return $row ?: null;
    }

    /**
     * Daftar bel yang waktunya tepat sekarang ($jamHHMM) dan belum dibunyikan hari ini.
     * Melewati hari libur sekolah berdasarkan AttendancePolicy.
     *
     * $graceMenit: bel yang terlewat maks. sekian menit (mis. display baru dibuka /
     * PC baru bangun dari sleep) tetap dibunyikan menyusul, tidak hilang begitu saja.
     * Nilai 0 = hanya menit ini saja.
     *
     * @return array<int, \stdClass>
     */
    public function getDueNow(string $tanggal, string $jamHHMM, int $graceMenit = 5): array
    {
        if (! self::tableReady() || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return [];
        }
        if (AttendancePolicy::isLibur($tanggal)) {
            return [];
        }

        $hariIso = AttendancePolicy::isoHari($tanggal);
        $jamNorm = substr(trim($jamHHMM), 0, 5);
        if (! preg_match('/^\d{2}:\d{2}$/', $jamNorm)) {
            return [];
        }

        $jamMulai = $jamNorm;
        if ($graceMenit > 0) {
            $menit = ((int) substr($jamNorm, 0, 2)) * 60 + (int) substr($jamNorm, 3, 2) - $graceMenit;
            $menit = max(0, $menit);
            $jamMulai = sprintf('%02d:%02d', intdiv($menit, 60), $menit % 60);
        }

        return DB::table('bel_sekolah')
            ->where('aktif', 1)
            ->whereBetween('jam', [$jamMulai, $jamNorm])
            ->where(function ($q) use ($hariIso) {
                $q->where('hari', 0)->orWhere('hari', $hariIso);
            })
            ->where(function ($q) use ($tanggal) {
                $q->whereNull('last_rung_date')->orWhere('last_rung_date', '!=', $tanggal);
            })
            ->orderBy('jam')
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function markRung(int $id, string $tanggal): bool
    {
        if (! self::tableReady() || $id <= 0) {
            return false;
        }

        $upd = [
            'last_rung_date' => $tanggal,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        try {
            if (Schema::hasColumn('bel_sekolah', 'last_rung_at')) {
                $upd['last_rung_at'] = date('Y-m-d H:i:s');
            }
        } catch (\Throwable $e) {
        }

        DB::table('bel_sekolah')
            ->where('id', $id)
            ->update($upd);

        return true;
    }

    /**
     * Ringkasan statistik bel sekolah untuk dashboard admin.
     *
     * @return array{total:int,aktif_hari_ini:int,sudah_berbunyi:int,menunggu:int,audio_kustom:int}
     */
    public function getStatsHariIni(int $hariIso, string $tanggal): array
    {
        $stats = [
            'total' => 0,
            'aktif_hari_ini' => 0,
            'sudah_berbunyi' => 0,
            'menunggu' => 0,
            'audio_kustom' => 0,
        ];
        if (! self::tableReady()) {
            return $stats;
        }

        $all = $this->getAll();
        $stats['total'] = count($all);
        foreach ($all as $b) {
            if (! empty($b->audio_path)) {
                $stats['audio_kustom']++;
            }
            if ((int) ($b->aktif ?? 0) === 1 && ((int) ($b->hari ?? 0) === 0 || (int) ($b->hari ?? 0) === $hariIso)) {
                $stats['aktif_hari_ini']++;
                if (($b->last_rung_date ?? null) === $tanggal) {
                    $stats['sudah_berbunyi']++;
                } else {
                    $stats['menunggu']++;
                }
            }
        }

        return $stats;
    }

    /**
     * Buat jadwal bel otomatis dari `kelas_jadwal_mapel` pada TP/SMT aktif.
     * Mengelompokkan jam mulai/selesai unik per hari (upacara, masuk, ganti jam,
     * istirahat, dan pulang).
     *
     * @return array{inserted:int, skipped:int}
     */
    public function generateDariJadwalKbm(int $tpId, int $smtId, bool $replace = false): array
    {
        $hasil = ['inserted' => 0, 'skipped' => 0];
        if (! self::tableReady() || ! Schema::hasTable('kelas_jadwal_mapel')) {
            return $hasil;
        }

        $rows = DB::table('kelas_jadwal_mapel')
            ->select('id_hari', 'jam_ke', 'id_mapel', 'dari', 'sampai')
            ->where('id_tp', $tpId)
            ->where('id_smt', $smtId)
            ->whereNotNull('dari')
            ->whereNotNull('sampai')
            ->orderBy('id_hari')
            ->orderBy('dari')
            ->get();

        if ($rows->isEmpty()) {
            return $hasil;
        }

        // Kumpulkan slot unik per hari => jam
        $candidates = [];
        $maxSampaiPerHari = [];
        $minDariPerHari = [];

        foreach ($rows as $r) {
            $hari = (int) $r->id_hari;
            if ($hari < 1 || $hari > 7) {
                continue;
            }
            $dari = substr(trim((string) $r->dari), 0, 5);
            $sampai = substr(trim((string) $r->sampai), 0, 5);
            if (! preg_match('/^\d{2}:\d{2}$/', $dari) || ! preg_match('/^\d{2}:\d{2}$/', $sampai)) {
                continue;
            }

            $idMapel = (int) ($r->id_mapel ?? 0);
            if (! isset($minDariPerHari[$hari]) || $dari < $minDariPerHari[$hari]) {
                $minDariPerHari[$hari] = $dari;
            }
            if (! isset($maxSampaiPerHari[$hari]) || $sampai > $maxSampaiPerHari[$hari]) {
                $maxSampaiPerHari[$hari] = $sampai;
            }

            if ($idMapel === -2) {
                $candidates[$hari][$dari] = [
                    'nama' => 'Upacara Bendera',
                    'jenis' => 'upacara',
                    'nada' => 'classic',
                    'pesan_tts' => 'Perhatian, upacara bendera akan segera dimulai. Seluruh siswa harap berbaris di lapangan.',
                ];
            } elseif ($idMapel === -1) {
                $candidates[$hari][$dari] = [
                    'nama' => 'Waktu Istirahat',
                    'jenis' => 'istirahat',
                    'nada' => 'soft',
                    'pesan_tts' => 'Waktunya istirahat. Selamat beristirahat kepada seluruh siswa dan guru.',
                ];
            } elseif ($idMapel > 0 && ! isset($candidates[$hari][$dari])) {
                $jamKe = (int) ($r->jam_ke ?? 0);
                $labelJam = $jamKe > 0 ? 'Jam Ke-'.$jamKe : 'Pergantian Jam';
                $candidates[$hari][$dari] = [
                    'nama' => $labelJam,
                    'jenis' => 'ganti_jam',
                    'nada' => 'chime',
                    'pesan_tts' => "Waktunya pelajaran {$labelJam}.",
                ];
            }
        }

        // Tandai jam pertama sebagai Bel Masuk dan jam terakhir sebagai Bel Pulang
        foreach ($minDariPerHari as $hari => $jamMin) {
            if (! isset($candidates[$hari][$jamMin]) || $candidates[$hari][$jamMin]['jenis'] === 'ganti_jam') {
                $candidates[$hari][$jamMin] = [
                    'nama' => 'Bel Masuk',
                    'jenis' => 'masuk',
                    'nada' => 'classic',
                    'pesan_tts' => 'Bel masuk berbunyi. Selamat memulai kegiatan belajar mengajar.',
                ];
            }
        }

        foreach ($maxSampaiPerHari as $hari => $jamMax) {
            $candidates[$hari][$jamMax] = [
                'nama' => 'Bel Pulang',
                'jenis' => 'pulang',
                'nada' => 'urgent',
                'pesan_tts' => 'Seluruh kegiatan belajar mengajar hari ini telah selesai. Hati-hati di jalan dan sampai jumpa besok.',
            ];
        }

        if ($replace) {
            // Bersihkan file audio kustom jadwal lama agar tidak menumpuk yatim di uploads/bel.
            if (Schema::hasColumn('bel_sekolah', 'audio_path')) {
                foreach (DB::table('bel_sekolah')->whereNotNull('audio_path')->pluck('audio_path') as $lama) {
                    $clean = ltrim(str_replace(['..', '\\'], ['', '/'], (string) $lama), '/');
                    if (str_starts_with($clean, 'uploads/bel/') && is_file(public_path($clean))) {
                        @unlink(public_path($clean));
                    }
                }
            }
            DB::table('bel_sekolah')->delete();
        }

        $now = date('Y-m-d H:i:s');
        foreach ($candidates as $hari => $jamMap) {
            ksort($jamMap);
            foreach ($jamMap as $jam => $item) {
                $exists = DB::table('bel_sekolah')
                    ->where('hari', $hari)
                    ->where('jam', $jam)
                    ->exists();
                if ($exists) {
                    $hasil['skipped']++;

                    continue;
                }
                DB::table('bel_sekolah')->insert([
                    'nama' => $item['nama'],
                    'hari' => $hari,
                    'jam' => $jam,
                    'jenis' => $item['jenis'],
                    'pesan_tts' => $item['pesan_tts'],
                    'nada' => $item['nada'],
                    'durasi_detik' => $item['jenis'] === 'pulang' ? 8 : 5,
                    'aktif' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $hasil['inserted']++;
            }
        }

        return $hasil;
    }
}

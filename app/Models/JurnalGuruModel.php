<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel: guru_jurnal
 *
 * @property int $id_jurnal
 * @property int $id_guru
 * @property int|null $id_jadwal
 * @property int $id_kelas
 * @property int $id_mapel
 * @property int $id_tp
 * @property int $id_smt
 * @property string $tanggal
 * @property string|null $jam_ke
 * @property string|null $materi_pokok
 * @property string|null $validasi_status
 */
class JurnalGuruModel extends Model
{
    protected $table = 'guru_jurnal';

    protected $primaryKey = 'id_jurnal';

    protected $fillable = [
        'id_guru',
        'id_jadwal',
        'id_kelas',
        'id_mapel',
        'id_tp',
        'id_smt',
        'tanggal',
        'jam_ke',
        'materi_pokok',
        'tujuan_pembelajaran',
        'model_belajar',
        'kegiatan_belajar',
        'profil_pancasila',
        'jenis_asesmen',
        'refleksi',
        'media_alat',
        'siswa_absent',
        'tindak_lanjut',
        'catatan_khusus',
        'is_pengganti',
        'id_guru_asli',
        'validasi_status',
        'validasi_oleh',
        'validasi_pada',
        'validasi_catatan',
        'created_at',
        'updated_at',
    ];

    /**
     * Pastikan tabel dan kolom-kolom tambahan yang muncul setelah rilis awal
     * sudah ada. Migrasi resmi (create_guru_jurnal_table) sudah mencakup
     * seluruh kolom, sehingga method ini hanya relevan untuk instalasi lama
     * yang di-upgrade tanpa menjalankan ulang migrasi.
     *
     * Pemeriksaan kolom-per-kolom di-skip bila semua kolom kunci sudah ada,
     * sehingga overhead di produksi hanya satu query INFORMATION_SCHEMA.
     */
    public function initialize(): void
    {
        if (! Schema::hasTable($this->getTable())) {
            Schema::create($this->getTable(), function (Blueprint $table) {
                $table->bigIncrements('id_jurnal');
                $table->integer('id_guru');
                $table->integer('id_jadwal')->nullable();
                $table->integer('id_kelas');
                $table->integer('id_mapel');
                $table->integer('id_tp');
                $table->integer('id_smt');
                $table->date('tanggal');
                $table->string('jam_ke', 20)->nullable();
                $table->text('materi_pokok')->nullable();
                $table->text('tujuan_pembelajaran')->nullable();
                $table->string('model_belajar', 100)->nullable();
                $table->text('kegiatan_belajar')->nullable();
                $table->text('profil_pancasila')->nullable();
                $table->string('jenis_asesmen', 50)->nullable();
                $table->text('refleksi')->nullable();
                $table->text('media_alat')->nullable();
                $table->text('siswa_absent')->nullable();
                $table->text('tindak_lanjut')->nullable();
                $table->text('catatan_khusus')->nullable();
                $table->string('validasi_status', 20)->default('PENDING');
                $table->integer('validasi_oleh')->nullable();
                $table->dateTime('validasi_pada')->nullable();
                $table->string('validasi_catatan', 500)->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
                $table->index('id_guru');
                $table->index('id_kelas');
                $table->index('tanggal');
            });

            return;
        }

        // Kolom-kolom yang ditambahkan setelah skema awal. Dicek hanya bila
        // kolom kunci terakhir ('validasi_catatan') belum ada — artinya ini
        // instalasi lama yang belum di-upgrade penuh.
        if (Schema::hasColumn($this->getTable(), 'validasi_catatan')) {
            return;
        }

        $fieldsToAdd = [
            // Tautan jurnal ke slot jadwal; wajib ada agar insert via kartu
            // jadwal tidak error kolom tidak ditemukan.
            'id_jadwal' => fn (Blueprint $t) => $t->integer('id_jadwal')->nullable(),
            'model_belajar' => fn (Blueprint $t) => $t->string('model_belajar', 100)->nullable(),
            'profil_pancasila' => fn (Blueprint $t) => $t->text('profil_pancasila')->nullable(),
            'jenis_asesmen' => fn (Blueprint $t) => $t->string('jenis_asesmen', 50)->nullable(),
            'tindak_lanjut' => fn (Blueprint $t) => $t->text('tindak_lanjut')->nullable(),
            'validasi_status' => fn (Blueprint $t) => $t->string('validasi_status', 20)->default('PENDING'),
            'validasi_oleh' => fn (Blueprint $t) => $t->integer('validasi_oleh')->nullable(),
            'validasi_pada' => fn (Blueprint $t) => $t->dateTime('validasi_pada')->nullable(),
            'validasi_catatan' => fn (Blueprint $t) => $t->string('validasi_catatan', 500)->nullable(),
        ];

        $missing = array_filter(
            $fieldsToAdd,
            fn (string $field): bool => ! Schema::hasColumn($this->getTable(), $field),
            ARRAY_FILTER_USE_KEY
        );

        if (! empty($missing)) {
            try {
                Schema::table($this->getTable(), function (Blueprint $table) use ($missing): void {
                    foreach ($missing as $definition) {
                        $definition($table);
                    }
                });
            } catch (\Throwable) {
                // Kolom sudah ada (race condition) — abaikan.
            }
        }
    }

    /** Status validasi jurnal mengajar oleh guru piket / kepala sekolah. */
    public const VALIDASI_PENDING = 'PENDING';

    public const VALIDASI_APPROVED = 'APPROVED';

    public const VALIDASI_REJECTED = 'REJECTED';

    /** @return list<string> */
    public static function validasiStatusList(): array
    {
        return [self::VALIDASI_PENDING, self::VALIDASI_APPROVED, self::VALIDASI_REJECTED];
    }

    /**
     * Lepas tautan jurnal ke slot yang sudah tidak cocok lagi: slotnya
     * dihapus, atau kelas/mapel/hari/periodenya diganti admin lewat menu
     * jadwal.
     *
     * Tautan id_jadwal menang mutlak atas pencocokan kelas:mapel:jam, jadi
     * tautan yang basi membuat jurnal satu mapel dianggap memenuhi slot
     * mapel lain, dan jurnal sungguhan untuk slot baru tidak pernah
     * ditemukan. Angka kehadiran guru di halaman piket ikut salah karena
     * itu.
     *
     * Hari ikut diperiksa karena satu slot jadwal hidup di satu hari tertentu:
     * jurnal Selasa yang masih menaut slot hari Senin (mis. sesi dipindah)
     * tidak boleh dihitung sebagai pemenuhan slot Selasa. WEEKDAY() bernilai
     * 0 untuk Senin, sehingga +1 sama dengan id_hari ISO (1=Senin).
     */
    public function detachStaleJadwalLinks(int $tp, int $smt): int
    {
        if ($tp <= 0 || $smt <= 0) {
            return 0;
        }

        return DB::update(
            'UPDATE guru_jurnal j
                LEFT JOIN kelas_jadwal_mapel s ON s.id_jadwal = j.id_jadwal
               SET j.id_jadwal = NULL
             WHERE j.id_tp = ? AND j.id_smt = ?
               AND j.id_jadwal IS NOT NULL
               AND (s.id_jadwal IS NULL
                    OR s.id_kelas <> j.id_kelas
                    OR s.id_mapel <> j.id_mapel
                    OR s.id_tp <> j.id_tp
                    OR s.id_smt <> j.id_smt
                    OR (s.id_hari > 0 AND s.id_hari <> WEEKDAY(j.tanggal) + 1))',
            [$tp, $smt]
        );
    }

    /**
     * Catat hasil validasi satu jurnal.
     *
     * Update kondisional dari $dariStatus: dua validator yang menekan tombol
     * hampir bersamaan tidak saling menimpa tanpa kabar — yang kedua
     * menerima kode 'berubah' dan UI diminta memuat ulang.
     *
     * @param  list<string>  $dariStatus
     * @return array{kode:string,status:string} kode: ok|berubah|hilang
     */
    public function setValidasi(int $idJurnal, string $status, int $olehUserId, ?string $catatan = null, array $dariStatus = []): array
    {
        if (! in_array($status, self::validasiStatusList(), true)) {
            throw new \InvalidArgumentException('Status validasi tidak dikenal: '.$status);
        }

        $data = [
            'validasi_status' => $status,
            'validasi_oleh' => $olehUserId ?: null,
            'validasi_pada' => date('Y-m-d H:i:s'),
            'validasi_catatan' => $catatan,
        ];

        $builder = DB::table($this->getTable())->where('id_jurnal', $idJurnal);
        if (! empty($dariStatus)) {
            $builder->whereIn('validasi_status', $dariStatus);
        }
        $affected = $builder->update($data);

        if ($affected === 1) {
            return ['kode' => 'ok', 'status' => $status];
        }

        $row = $this->find($idJurnal);
        if (! $row) {
            return ['kode' => 'hilang', 'status' => ''];
        }

        return ['kode' => 'berubah', 'status' => (string) ($row->validasi_status ?? self::VALIDASI_PENDING)];
    }

    /**
     * Jurnal kembali ke antrean validasi. Keputusan lama (siapa & kapan)
     * dilepas, tetapi catatannya sengaja dipertahankan: guru yang memperbaiki
     * jurnal yang ditolak butuh alasan penolakannya tetap terbaca, dan catatan
     * ini akan tertimpa sendiri begitu validator menilai lagi.
     */
    public function resetValidasi(int $idJurnal): void
    {
        DB::table($this->getTable())
            ->where('id_jurnal', $idJurnal)
            ->update([
                'validasi_status' => self::VALIDASI_PENDING,
                'validasi_oleh' => null,
                'validasi_pada' => null,
            ]);
    }

    /** @return array<int, \stdClass> */
    public function getJurnalGuru(int $id_guru, int $tp, int $smt, ?int $bulan = null): array
    {
        $builder = DB::table($this->getTable().' as j');
        $builder->select('j.*', 'k.nama_kelas', 'm.nama_mapel', 'm.kode as kode_mapel');
        $builder->join('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas');
        $builder->join('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel');
        $builder->where(['j.id_guru' => $id_guru, 'j.id_tp' => $tp, 'j.id_smt' => $smt]);

        if ($bulan) {
            $builder->whereRaw('MONTH(j.tanggal) = ?', [$bulan]);
        }

        $builder->orderBy('j.tanggal', 'desc');
        $builder->orderBy('j.created_at', 'desc');

        return $builder->get()->all();
    }

    public function getJurnalById(int $id_jurnal): ?\stdClass
    {
        return DB::table($this->getTable().' as j')
            ->select('j.*', 'k.nama_kelas', 'm.nama_mapel')
            ->join('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas')
            ->join('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel')
            ->where('j.id_jurnal', $id_jurnal)
            ->first();
    }

    /* ==================================================================
     |  Query terpusat untuk Guru\Jurnal (riwayat, statistik, simpan)
     |================================================================= */

    /**
     * Riwayat jurnal guru selama satu bulan dengan filter opsional kelas,
     * mapel, dan kata kunci pencarian.
     *
     * $kronologis = true memakai urutan ASC untuk rekap cetak.
     *
     * @param  array{id_kelas?:int,id_mapel?:int,q?:string}  $filter
     * @return array<int, \stdClass>
     */
    public function getRiwayatBulan(int $idGuru, int $idTp, int $idSmt, string $mulai, string $selesai, array $filter = [], bool $kronologis = false): array
    {
        $builder = DB::table($this->getTable().' as j')
            ->select('j.*', 'k.nama_kelas', 'm.nama_mapel', 'm.kode as kode_mapel')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel')
            ->where('j.id_guru', $idGuru)
            ->where('j.id_tp', $idTp)
            ->where('j.id_smt', $idSmt)
            ->where('j.tanggal', '>=', $mulai)
            ->where('j.tanggal', '<=', $selesai);

        $idKelas = (int) ($filter['id_kelas'] ?? 0);
        if ($idKelas > 0) {
            $builder->where('j.id_kelas', $idKelas);
        }
        $idMapel = (int) ($filter['id_mapel'] ?? 0);
        if ($idMapel > 0) {
            $builder->where('j.id_mapel', $idMapel);
        }
        $search = trim((string) ($filter['q'] ?? ''));
        if ($search !== '') {
            $builder->where(function ($query) use ($search) {
                $query->where('j.materi_pokok', 'like', '%'.$search.'%')
                    ->orWhere('k.nama_kelas', 'like', '%'.$search.'%')
                    ->orWhere('m.nama_mapel', 'like', '%'.$search.'%')
                    ->orWhere('j.tujuan_pembelajaran', 'like', '%'.$search.'%');
            });
        }

        return $builder->orderBy('j.tanggal', $kronologis ? 'asc' : 'desc')
            ->orderBy('j.jam_ke', 'asc')
            ->get()->all();
    }

    /**
     * Statistik ringkas guru dalam satu query: total jurnal bulan terpilih,
     * jurnal hari ini, dan aktivitas 7 hari terakhir.
     */
    public function getStatistik(int $idGuru, int $idTp, int $idSmt, string $mulai, string $selesai): \stdClass
    {
        $today = date('Y-m-d');
        $mingguMulai = date('Y-m-d', strtotime('-6 days'));

        $row = DB::selectOne(
            'SELECT SUM(tanggal >= ? AND tanggal <= ?) AS total_bulan,'
            .' SUM(tanggal = ?) AS jurnal_hari_ini,'
            .' SUM(tanggal >= ? AND tanggal <= ?) AS minggu_ini'
            .' FROM '.$this->getTable().' WHERE id_guru = ? AND id_tp = ? AND id_smt = ?',
            [$mulai, $selesai, $today, $mingguMulai, $today, $idGuru, $idTp, $idSmt]
        );

        if (! $row instanceof \stdClass) {
            $row = null;
        }

        return $row ?? (object) ['total_bulan' => null, 'jurnal_hari_ini' => null, 'minggu_ini' => null];
    }

    /**
     * Baris jurnal per ID, dipetakan [id_jurnal] => row agar lookup O(1).
     *
     * @param  array<array-key, mixed>  $ids
     * @return array<int, \stdClass>
     */
    public function getByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn ($v): int => is_numeric($v) ? (int) $v : 0, $ids))));
        if (empty($ids)) {
            return [];
        }

        $map = [];
        foreach (DB::table($this->getTable())->whereIn('id_jurnal', $ids)->get()->all() as $row) {
            $map[(int) $row->id_jurnal] = $row;
        }

        return $map;
    }

    /**
     * Lampirkan ringkasan siswa tidak hadir (absen_jumlah & absen_label) pada
     * tiap baris jurnal. Memakai parser yang sama dengan monitoring piket agar
     * nilai "[]", JSON ID, dan "Nihil" tidak tampil mentah di daftar.
     *
     * @param  array<array-key, \stdClass>  $jurnals
     */
    public function lampirkanRingkasanAbsen(array $jurnals): void
    {
        if (empty($jurnals)) {
            return;
        }

        $idDicari = [];
        foreach ($jurnals as $row) {
            $idDicari = array_merge($idDicari, PiketModel::parseSiswaAbsent($row->siswa_absent ?? null)['ids']);
        }

        $namaSiswa = [];
        if (! empty($idDicari)) {
            foreach (
                DB::table('master_siswa')
                    ->select('id_siswa', 'nama')
                    ->whereIn('id_siswa', array_values(array_unique(array_map('intval', $idDicari))))
                    ->get()->all() as $s
            ) {
                $namaSiswa[(int) $s->id_siswa] = (string) $s->nama;
            }
        }

        foreach ($jurnals as $row) {
            $parsed = PiketModel::parseSiswaAbsent($row->siswa_absent ?? null);
            if ($parsed['nihil']) {
                $row->absen_jumlah = 0;
                $row->absen_label = '';

                continue;
            }
            if (! empty($parsed['ids'])) {
                $nama = [];
                foreach ($parsed['ids'] as $idSiswa) {
                    if (isset($namaSiswa[$idSiswa])) {
                        $nama[] = $namaSiswa[$idSiswa];
                    }
                }
                // ID tak dikenal semua (data usang) tetap dihitung.
                $row->absen_jumlah = max(count($nama), count($parsed['ids']));
                $row->absen_label = implode(', ', $nama);

                continue;
            }
            $row->absen_jumlah = count($parsed['nama']);
            $row->absen_label = implode(', ', $parsed['nama']);
        }
    }

    /**
     * Detail satu jurnal lengkap dengan nama guru, kelas, dan mapel
     * (dipakai modal rincian, halaman detail, dan cetak tunggal).
     */
    public function getJurnalDetail(int $id): ?\stdClass
    {
        return DB::table($this->getTable().' as j')
            ->select('j.*', 'g.nama_guru', 'g.nip', 'k.nama_kelas', 'm.nama_mapel', 'm.kode as kode_mapel')
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'j.id_guru')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel')
            ->where('j.id_jurnal', (int) $id)
            ->first();
    }

    /** Jurnal milik guru tertentu — penjaga kepemilikan pada form edit. */
    public function findMilikGuru(int $id, int $idGuru): ?\stdClass
    {
        return DB::table($this->getTable())
            ->where('id_jurnal', (int) $id)
            ->where('id_guru', (int) $idGuru)
            ->first();
    }

    /** Sumber salin: jurnal milik guru pada periode aktif. */
    public function findSumberSalin(int $id, int $idGuru, int $idTp, int $idSmt): ?\stdClass
    {
        return DB::table($this->getTable())
            ->where('id_jurnal', (int) $id)
            ->where('id_guru', (int) $idGuru)
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->first();
    }

    /** Jurnal terakhir guru pada periode aktif (tombol salin cepat di form). */
    public function jurnalTerakhir(int $idGuru, int $idTp, int $idSmt): ?\stdClass
    {
        return DB::table($this->getTable())
            ->where('id_guru', $idGuru)
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->orderBy('tanggal', 'desc')
            ->orderBy('id_jurnal', 'desc')
            ->limit(1)
            ->first();
    }

    /**
     * Kandidat jurnal ganda: kombinasi guru+periode+tanggal+jam+kelas+mapel
     * sudah terpakai (diabaikan satu id saat edit).
     *
     * Jam dibandingkan setelah dinormalisasi, sama seperti pencocokan slot di
     * cocokkanJurnalKeSlot(). Dengan perbandingan string mentah, "1" dan "1-2"
     * dianggap berbeda sehingga guru boleh membuat dua jurnal untuk satu sesi
     * yang sama — dan karena keduanya dinormalisasi ke jam yang sama, hanya
     * satu yang pernah terhubung ke slot; sisanya menggantung dan sesinya
     * terlihat belum dijurnal.
     */
    public function adaJurnalGanda(int $idGuru, int $idTp, int $idSmt, string $tanggal, string $jamKe, int $idKelas, int $idMapel, int $abaikanId = 0, int $idGuruAsli = 0): bool
    {
        $jamBaru = self::normalizeJamKe($jamKe);

        $builder = DB::table($this->getTable())
            ->select('id_jurnal', 'jam_ke')
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('tanggal', $tanggal)
            ->where('id_kelas', $idKelas)
            ->where('id_mapel', $idMapel);

        $hasPenggantiCol = false;
        try {
            $hasPenggantiCol = Schema::hasColumn($this->getTable(), 'id_guru_asli');
        } catch (\Throwable $e) {
        }

        if ($idGuruAsli > 0 && $hasPenggantiCol) {
            $builder->where(function ($q) use ($idGuru, $idGuruAsli) {
                $q->where('id_guru', $idGuru)
                    ->orWhere('id_guru', $idGuruAsli)
                    ->orWhere('id_guru_asli', $idGuruAsli);
            });
        } elseif ($hasPenggantiCol) {
            $builder->where(function ($q) use ($idGuru) {
                $q->where('id_guru', $idGuru)
                    ->orWhere('id_guru_asli', $idGuru);
            });
        } else {
            $builder->where('id_guru', $idGuru);
        }

        if ($abaikanId > 0) {
            $builder->where('id_jurnal', '!=', $abaikanId);
        }

        foreach ($builder->get()->all() as $row) {
            if (self::normalizeJamKe($row->jam_ke ?? '') === $jamBaru) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seluruh sesi jadwal guru pada satu hari beserta status jurnalnya.
     *
     * Jurnal ber-id_jadwal dihitung per slot; jurnal lama tanpa id_jadwal
     * dicocokkan per kelas+mapel+jam dan dikonsumsi satu per satu agar dua
     * slot kelas-mapel yang sama tidak saling menutupi.
     *
     * $hanyaTervalidasi: jurnal yang belum berstatus APPROVED (PENDING,
     * REJECTED, atau kolomnya masih kosong) dianggap belum memenuhi slot.
     * Slot yang sebenarnya sudah ada jurnalnya ditandai 'menunggu_validasi'
     * supaya layar bisa membedakan "belum diisi" dan "menunggu validasi".
     *
     * @return array<int,array{slot:\stdClass,sudah_dijurnal:bool,id_jurnal:int,menunggu_validasi?:bool,validasi_status?:string}>
     */
    public function getStatusJurnalHarian(int $idGuru, int $idTp, int $idSmt, int $hari, string $tanggal, bool $hanyaTervalidasi = false): array
    {
        if ($idGuru <= 0 || $tanggal === '') {
            return [];
        }

        $slots = (new ElearningModel)->getJadwalKbmGuruHariIni($idGuru, $hari, $idTp, $idSmt);
        if (empty($slots)) {
            return [];
        }

        $jurnalQuery = DB::table($this->getTable())
            ->select($hanyaTervalidasi
                ? ['id_jurnal', 'id_jadwal', 'id_kelas', 'id_mapel', 'jam_ke', 'validasi_status']
                : ['id_jurnal', 'id_jadwal', 'id_kelas', 'id_mapel', 'jam_ke'])
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('tanggal', $tanggal);

        // Sertakan jurnal yang diisi oleh guru pengganti (inval) untuk guru ini.
        $hasPenggantiCol = false;
        try {
            $hasPenggantiCol = Schema::hasColumn($this->getTable(), 'id_guru_asli');
        } catch (\Throwable $e) {
        }

        if ($hasPenggantiCol) {
            $jurnalQuery->where(function ($q) use ($idGuru) {
                $q->where('id_guru', $idGuru)
                    ->orWhere('id_guru_asli', $idGuru);
            });
        } else {
            $jurnalQuery->where('id_guru', $idGuru);
        }

        $jurnal = $jurnalQuery->orderBy('id_jurnal', 'asc')->get()->all();

        $hasil = self::cocokkanJurnalKeSlot($slots, $jurnal);

        if ($hanyaTervalidasi) {
            $status = [];
            foreach ($jurnal as $j) {
                $status[(int) $j->id_jurnal] = strtoupper(trim((string) ($j->validasi_status ?? '')));
            }

            foreach ($hasil as &$row) {
                $st = $status[$row['id_jurnal']] ?? '';
                if ($row['sudah_dijurnal'] && $st !== self::VALIDASI_APPROVED) {
                    $row['sudah_dijurnal'] = false;
                    $row['menunggu_validasi'] = true;
                    $row['validasi_status'] = $st;
                }
            }
            unset($row);
        }

        return $hasil;
    }

    /**
     * Cocokkan baris jurnal satu guru pada satu tanggal ke daftar slot jadwalnya.
     *
     * Dipakai bersama oleh halaman guru (gerbang wajib jurnal) dan halaman admin
     * (monitoring), supaya status "sudah/belum dijurnal" tidak pernah berbeda
     * antara kedua halaman.
     *
     * Jurnal terhubung jadwal dipetakan lewat id_jadwal. Jurnal legacy tanpa
     * id_jadwal dicocokkan per kelas:mapel:jam bila jamnya terisi. Jurnal tanpa
     * jam hanya dipakai sebagai cadangan untuk data lama, sedangkan jurnal berjam
     * yang tidak cocok tidak boleh menutupi slot lain.
     *
     * @param  array<int,\stdClass>  $slots  baris jadwal (id_jadwal, id_kelas, id_mapel, jam_ke)
     * @param  array<int,\stdClass>  $jurnal  baris jurnal guru (id_jurnal, id_jadwal, id_kelas, id_mapel, jam_ke)
     * @return array<int,array{slot:\stdClass,sudah_dijurnal:bool,id_jurnal:int}>
     */
    public static function cocokkanJurnalKeSlot(array $slots, array $jurnal): array
    {
        if (empty($slots)) {
            return [];
        }

        $byJadwal = [];
        $byPairJam = [];
        $legacyAnyByPair = [];
        $legacyEmptyByPair = [];
        foreach ($jurnal as $j) {
            $idJurnal = (int) $j->id_jurnal;
            $idJadwal = (int) ($j->id_jadwal ?? 0);
            if ($idJadwal > 0) {
                $byJadwal[$idJadwal] = $idJurnal;

                continue;
            }

            $pair = (int) $j->id_kelas.':'.(int) $j->id_mapel;
            $jam = self::normalizeJamKe($j->jam_ke ?? '');
            if ($jam === '') {
                $legacyEmptyByPair[$pair][] = $idJurnal;

                continue;
            }

            $byPairJam[$pair.':'.$jam][] = $idJurnal;
            $legacyAnyByPair[$pair][] = $idJurnal;
        }

        $pairSlotCount = [];
        foreach ($slots as $slot) {
            $pair = (int) ($slot->id_kelas ?? 0).':'.(int) ($slot->id_mapel ?? 0);
            $pairSlotCount[$pair] = ($pairSlotCount[$pair] ?? 0) + 1;
        }

        $used = [];
        $out = [];
        foreach ($slots as $slot) {
            $idJurnal = (int) ($byJadwal[(int) ($slot->id_jadwal ?? 0)] ?? 0);
            if ($idJurnal > 0 && isset($used[$idJurnal])) {
                $idJurnal = 0;
            }

            if ($idJurnal <= 0) {
                $pair = (int) $slot->id_kelas.':'.(int) $slot->id_mapel;
                $jam = self::normalizeJamKe($slot->jam_ke ?? '');
                $pairJamKey = $pair.':'.$jam;

                if ($jam !== '' && ! empty($byPairJam[$pairJamKey])) {
                    while (! empty($byPairJam[$pairJamKey])) {
                        $candidate = (int) array_shift($byPairJam[$pairJamKey]);
                        if (! isset($used[$candidate])) {
                            $idJurnal = $candidate;
                            break;
                        }
                    }
                }

                // Jam legacy bisa berbeda penulisan ("1-2" vs "1"). Bila
                // pasangan ini hanya punya satu slot, jurnal tersebut tetap
                // dianggap milik slot itu.
                if ($idJurnal <= 0 && $jam !== '' && ($pairSlotCount[$pair] ?? 0) === 1
                    && ! empty($legacyAnyByPair[$pair])) {
                    while (! empty($legacyAnyByPair[$pair])) {
                        $candidate = (int) array_shift($legacyAnyByPair[$pair]);
                        if (! isset($used[$candidate])) {
                            $idJurnal = $candidate;
                            break;
                        }
                    }
                }

                if ($idJurnal <= 0 && ! empty($legacyEmptyByPair[$pair])) {
                    while (! empty($legacyEmptyByPair[$pair])) {
                        $candidate = (int) array_shift($legacyEmptyByPair[$pair]);
                        if (! isset($used[$candidate])) {
                            $idJurnal = $candidate;
                            break;
                        }
                    }
                }
            }

            if ($idJurnal > 0) {
                $used[$idJurnal] = true;
            }

            $out[] = [
                'slot' => $slot,
                'sudah_dijurnal' => $idJurnal > 0,
                'id_jurnal' => $idJurnal,
            ];
        }

        return $out;
    }

    /**
     * Samakan penulisan jam ke ("1", "01", "Jam 1", "1-2") sebelum dicocokkan.
     * Rentang multi-jam diwakili nomor jam pertamanya, sesuai satu baris jadwal
     * untuk sesi gabungan.
     */
    public static function normalizeJamKe(mixed $value): string
    {
        $jam = trim(is_scalar($value) ? (string) $value : '');
        if ($jam === '' || $jam === '-') {
            return '';
        }

        if (preg_match('/\d+/', $jam, $match)) {
            return (string) (int) $match[0];
        }

        return mb_strtolower(preg_replace('/\s+/', '', $jam) ?? '');
    }

    /**
     * Sesi jadwal guru pada satu hari yang menahan absen pulang.
     *
     * "Belum diisi" dihitung sejak sesi dimulai: jam mulai lewat, atau — untuk
     * data lama tanpa jam mulai — jam selesai lewat.
     *
     * "Diisi tapi belum disetujui" baru dihitung setelah sesi selesai, sebab
     * persetujuan piket tidak mungkin sudah ada ketika kelasnya masih
     * berlangsung.
     *
     * Slot tanpa jam mulai dan jam selesai tidak pernah menahan: tanpa keduanya
     * tidak ada bukti sesinya sudah lewat, dan data jadwal yang tidak lengkap
     * tidak boleh mengunci guru di gerbang.
     *
     * @return array<int,\stdClass> baris jadwal yang belum memenuhi gerbang
     */
    public function getSesiBelumDijurnal(int $idGuru, int $idTp, int $idSmt, int $hari, string $tanggal, string $batasWaktu = '', bool $hanyaTervalidasi = false): array
    {
        $batas = substr(trim($batasWaktu), 0, 5);
        $missing = [];
        foreach ($this->getStatusJurnalHarian($idGuru, $idTp, $idSmt, $hari, $tanggal, $hanyaTervalidasi) as $row) {
            if ($row['sudah_dijurnal']) {
                continue;
            }

            $slot = $row['slot'];
            $menungguValidasi = ! empty($row['menunggu_validasi']);
            if ($menungguValidasi) {
                $slot->menunggu_validasi = true;
                $slot->validasi_status = (string) ($row['validasi_status'] ?? '');
                $slot->id_jurnal = (int) $row['id_jurnal'];
            }
            $dari = substr((string) ($slot->dari ?? ''), 0, 5);
            $sampai = substr((string) ($slot->sampai ?? ''), 0, 5);

            if ($batas !== '') {
                if ($dari === '' && $sampai === '') {
                    continue;
                }

                if (! $this->slotSudahSelesai($dari, $sampai, $batas)) {
                    continue;
                }
            }

            $missing[] = $slot;
        }

        return $missing;
    }

    /**
     * Sesi dianggap selesai bila jam selesainya sudah lewat. Data tanpa jam
     * selesai dinilai dari jam mulainya: lewat jam mulai dianggap sesi sudah
     * berjalan penuh.
     */
    private function slotSudahSelesai(string $dari, string $sampai, string $batas): bool
    {
        if ($sampai !== '') {
            return strcmp($sampai, $batas) <= 0;
        }

        return $dari === '' || strcmp($dari, $batas) < 0;
    }
}

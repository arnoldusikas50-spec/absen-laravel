<?php

namespace App\Services;

use App\Libraries\DapodikClient;
use App\Models\JabatanGuruModel;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

/**
 * DapodikSyncService — Layanan pemutakhiran & penyelarasan data Dapodik dengan database Presensi & KBM.
 * Disesuaikan untuk skema master_siswa, master_guru, master_kelas, master_mapel.
 */
class DapodikSyncService
{
    private bool $stempelDitangguhkan = false;

    public function __construct()
    {
        $this->ensureDapodikSchema();
    }

    /** Nilai payload API menjadi string: skalar saja yang lolos, sisanya ''. */
    private static function strVal(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /** Nilai payload API menjadi int: numerik saja, sisanya 0. */
    private static function intVal(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }

    /**
     * Memastikan tabel dan kolom integrasi Dapodik tersedia di database
     */
    public function ensureDapodikSchema(): void
    {
        try {
            // 1. Tabel dapodik_settings
            if (! Schema::hasTable('dapodik_settings')) {
                Schema::create('dapodik_settings', function (Blueprint $table) {
                    $table->increments('id');
                    $table->string('server_url', 255)->default('http://localhost:5774');
                    $table->string('npsn', 20)->nullable();
                    $table->string('secret_token', 255)->nullable();
                    $table->string('semester_id', 10)->default('20251');
                    $table->tinyInteger('auto_sync')->default(0);
                    $table->tinyInteger('is_active')->default(1);
                    $table->dateTime('last_sync_at')->nullable();
                    $table->dateTime('created_at')->nullable();
                    $table->dateTime('updated_at')->nullable();
                });
            }

            // 2. Tabel dapodik_log
            if (! Schema::hasTable('dapodik_log')) {
                Schema::create('dapodik_log', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->string('entitas', 50);
                    $table->string('metode', 20)->default('api');
                    $table->enum('status', ['sukses', 'gagal', 'parsial'])->default('sukses');
                    // Nama kolom harus sama persis dengan migration
                    // CreateDapodikTables dan array yang dipakai writeLog().
                    $table->integer('total_diperoses')->default(0);
                    $table->integer('total_ditambah')->default(0);
                    $table->integer('total_diperbarui')->default(0);
                    $table->text('keterangan')->nullable();
                    $table->integer('created_by')->nullable();
                    $table->dateTime('created_at')->nullable();
                });
            }

            // 3. Kolom dapo_id & ptk_id pada tabel master
            if (Schema::hasTable('master_siswa') && ! Schema::hasColumn('master_siswa', 'dapo_id')) {
                Schema::table('master_siswa', function (Blueprint $table) {
                    $table->string('dapo_id', 50)->nullable()->after('id_siswa');
                });
            }

            if (Schema::hasTable('master_guru')) {
                if (! Schema::hasColumn('master_guru', 'dapo_id')) {
                    Schema::table('master_guru', function (Blueprint $table) {
                        $table->string('dapo_id', 50)->nullable()->after('id_guru');
                    });
                }
                if (! Schema::hasColumn('master_guru', 'ptk_id')) {
                    Schema::table('master_guru', function (Blueprint $table) {
                        $table->string('ptk_id', 50)->nullable();
                    });
                }
            }

            if (Schema::hasTable('master_kelas') && ! Schema::hasColumn('master_kelas', 'dapo_id')) {
                Schema::table('master_kelas', function (Blueprint $table) {
                    $table->string('dapo_id', 50)->nullable()->after('id_kelas');
                });
            }

            if (Schema::hasTable('master_mapel') && ! Schema::hasColumn('master_mapel', 'dapo_id')) {
                Schema::table('master_mapel', function (Blueprint $table) {
                    $table->string('dapo_id', 50)->nullable()->after('id_mapel');
                });
            }
        } catch (\Throwable $e) {
            Log::error('ensureDapodikSchema error: '.$e->getMessage());
        }
    }

    // ── SYNC ALL ─────────────────────────────────────────────────────────────

    /**
     * Sinkronisasi Seluruh Data dari API Dapodik
     *
     * @return array{status: bool, message: string, summary: array{total_processed: int, total_added: int, total_updated: int}, ...}
     */
    public function syncAllFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $resSekolah = ['status' => false, 'message' => 'Belum dijalankan'];
        $resGtk = ['status' => false, 'message' => 'Belum dijalankan'];
        $resSiswa = ['status' => false, 'message' => 'Belum dijalankan'];
        $resRombel = ['status' => false, 'message' => 'Belum dijalankan'];
        $resMapel = ['status' => false, 'message' => 'Belum dijalankan'];
        $resPembelajaran = ['status' => false, 'message' => 'Belum dijalankan'];
        $resRuang = ['status' => false, 'message' => 'Belum dijalankan'];

        $peta = [
            'sekolah' => 'syncSekolahFromApi',
            'gtk' => 'syncGtkFromApi',
            'siswa' => 'syncSiswaFromApi',
            'rombel' => 'syncRombelFromApi',
            'mapel' => 'syncMapelFromApi',
            'pembelajaran' => 'syncPembelajaranFromApi',
            'ruang' => 'syncRuangFromApi',
        ];

        // Stempel per-entitas ditahan: sync-all yang sebagian gagal tidak boleh
        // membuat dashboard melaporkan "sync terakhir" baru (lihat markLastSync()).
        $this->stempelDitangguhkan = true;
        $res = [];
        try {
            foreach ($peta as $nama => $method) {
                try {
                    $res[$nama] = $this->{$method}($client, $userId);
                } catch (\Throwable $e) {
                    Log::error('syncAll '.$nama.': '.$e->getMessage());
                    $res[$nama] = [
                        'status' => false,
                        'message' => 'Bagian '.$nama.' berhenti karena galat sistem; detail ada di log aplikasi.',
                        'processed' => 0,
                        'added' => 0,
                        'updated' => 0,
                    ];
                }
            }
        } finally {
            $this->stempelDitangguhkan = false;
        }

        $totalProcessed = 0;
        $totalAdded = 0;
        $totalUpdated = 0;
        $failed = [];
        foreach ($res as $nama => $r) {
            $totalProcessed += (int) $r['processed'];
            $totalAdded += (int) $r['added'];
            $totalUpdated += (int) $r['updated'];
            if (empty($r['status'])) {
                $failed[] = $nama;
            }
        }

        $allSuccess = $failed === [];

        if ($allSuccess && Schema::hasTable('dapodik_settings')) {
            DB::table('dapodik_settings')->where('id', '>', 0)->update([
                'last_sync_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $msg = ($allSuccess ? 'Sinkronisasi lengkap berhasil.' : 'Sinkronisasi lengkap TIDAK tuntas.')
            ." {$totalProcessed} total data diproses ({$totalAdded} baru, {$totalUpdated} diperbarui).";
        if (! empty($failed)) {
            $msg .= ' Gagal pada: '.implode(', ', array_map('ucfirst', $failed)).'.';
        }

        $this->writeLog('all', 'api', $allSuccess ? 'sukses' : 'parsial', $totalProcessed, $totalAdded, $totalUpdated, $msg, $userId);

        return array_merge(
            [
                'status' => $allSuccess,
                'message' => $msg,
            ],
            $res,
            [
                'summary' => [
                    'total_processed' => $totalProcessed,
                    'total_added' => $totalAdded,
                    'total_updated' => $totalUpdated,
                ],
            ]
        );
    }

    // ── SYNC SEKOLAH ────────────────────────────────────────────────────────

    /** @return array{status: bool, message: string, processed: int, added: int, updated: int} */
    public function syncSekolahFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $response = $client->getSekolah();
        if (! $response['status'] || empty($response['data'])) {
            $msg = $response['message'];
            $this->writeLog('sekolah', 'api', 'gagal', 0, 0, 0, $msg, $userId);

            return ['status' => false, 'message' => $msg, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        $data = $response['data'];
        if (is_array($data) && isset($data['rows']) && is_array($data['rows'])) {
            $data = $data['rows'];
        }

        // Web Service mengembalikan DAFTAR baris ({"rows":[{...}]}), termasuk
        // getSekolah yang cuma satu baris. Dulu $data['nama'] dibaca langsung:
        // mapping selalu kosong, tabel setting tidak pernah berubah, tapi sync
        // tetap melaporkan "berhasil".
        $sekolah = is_array($data) && array_is_list($data) ? ($data[0] ?? null) : $data;
        if (! is_array($sekolah) || $sekolah === []) {
            $pesan = 'Data sekolah dari Dapodik tidak dikenali bentuknya, jadi tidak ada yang diperbarui.';
            $this->writeLog('sekolah', 'api', 'gagal', 0, 0, 0, $pesan, $userId);

            return ['status' => false, 'message' => $pesan, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        $mapping = [
            'sekolah' => self::strVal($sekolah['nama'] ?? ''),
            'npsn' => self::strVal($sekolah['npsn'] ?? ''),
            'alamat' => self::strVal($sekolah['alamat_jalan'] ?? ''),
            'desa' => self::strVal($sekolah['desa_kelurahan'] ?? ''),
            'kecamatan' => str_replace('Kec. ', '', self::strVal($sekolah['kecamatan'] ?? '')),
            'kota' => str_replace('Kab. ', '', self::strVal($sekolah['kabupaten_kota'] ?? '')),
            'provinsi' => str_replace('Prov. ', '', self::strVal($sekolah['provinsi'] ?? '')),
            'kode_pos' => self::strVal($sekolah['kode_pos'] ?? ''),
            'telp' => self::strVal($sekolah['nomor_telepon'] ?? ''),
            'email' => self::strVal($sekolah['email'] ?? ''),
            'web' => self::strVal($sekolah['website'] ?? ''),
        ];

        // Tabel `setting` memakai kolom biasa (sekolah, npsn, dst.), bukan store key/value.
        $updated = 0;
        if (Schema::hasTable('setting')) {
            $clean = [];
            foreach ($mapping as $column => $value) {
                if (empty($value) || ! Schema::hasColumn('setting', $column)) {
                    continue;
                }
                $clean[$column] = $value;
            }

            if ($clean === []) {
                $pesan = 'Data sekolah diterima dari Dapodik tetapi tidak ada kolom yang cocok untuk diperbarui (payload kosong atau nama kolom tidak dikenali).';
                $this->writeLog('sekolah', 'api', 'gagal', count($mapping), 0, 0, $pesan, $userId);

                return ['status' => false, 'message' => $pesan, 'processed' => count($mapping), 'added' => 0, 'updated' => 0];
            }

            $row = (array) DB::table('setting')->orderBy('id_setting', 'asc')->first();
            try {
                if ($row) {
                    DB::table('setting')->where('id_setting', $row['id_setting'])->update($clean);
                } else {
                    DB::table('setting')->insert($clean);
                }
            } catch (\Throwable $e) {
                $pesan = 'Data sekolah diterima dari Dapodik tetapi gagal disimpan ke tabel pengaturan.';
                Log::error('[DapodikSync] simpan setting gagal: '.$e->getMessage());
                $this->writeLog('sekolah', 'api', 'gagal', count($mapping), 0, 0, $pesan, $userId);

                return ['status' => false, 'message' => $pesan, 'processed' => count($mapping), 'added' => 0, 'updated' => 0];
            }
            $updated = count($clean);
        }

        $msg = 'Data sekolah berhasil disinkronkan dari Dapodik. NPSN: '.($mapping['npsn'] !== '' ? $mapping['npsn'] : 'tidak terisi');
        $this->writeLog('sekolah', 'api', 'sukses', count($mapping), 0, $updated, $msg, $userId);
        $this->markLastSync();

        return ['status' => true, 'message' => $msg, 'processed' => count($mapping), 'added' => 0, 'updated' => $updated];
    }

    // ── SYNC GTK (GURU) ─────────────────────────────────────────────────────

    /** @return array{status: bool, message: string, processed: int, added: int, updated: int, gagal?: int} */
    public function syncGtkFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $response = $client->getGtk();
        if (! $response['status'] || empty($response['data'])) {
            $msg = $response['message'];
            $this->writeLog('gtk', 'api', 'gagal', 0, 0, 0, $msg, $userId);

            return ['status' => false, 'message' => $msg, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }
        $result = $this->processGtkItems(is_array($response['data']) ? $response['data'] : [], 'api', $userId);
        if (! empty($result['status'])) {
            $this->markLastSync();
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array{status: bool, message: string, processed: int, added: int, updated: int, gagal: int}
     */
    public function processGtkItems(array $items, string $metode = 'api', ?int $userId = null): array
    {
        $processed = 0;
        $added = 0;
        $updated = 0;
        $gagal = 0;
        $pesanGagal = [];

        $indeksNama = $this->indeksNamaUnlinked('master_guru', 'id_guru', 'nama_guru', ['dapo_id', 'ptk_id', 'nuptk', 'nip'], ['username']);

        foreach ($items as $item) {
            $processed++;
            if (! is_array($item)) {
                continue;
            }
            try {
                $dapoId = trim(self::strVal($item['ptk_terdaftar_id'] ?? $item['ptk_id'] ?? ''));
                $ptkId = trim(self::strVal($item['ptk_id'] ?? ''));
                $nama = strtoupper(trim(self::strVal($item['nama'] ?? $item['nama_lengkap'] ?? '')));
                $nuptk = trim(self::strVal($item['nuptk'] ?? ''));
                $nik = trim(self::strVal($item['nik'] ?? ''));
                $nip = trim(self::strVal($item['nip'] ?? ''));

                if (empty($nama)) {
                    continue;
                }

                $existing = null;
                if (! empty($dapoId)) {
                    $existing = (array) DB::table('master_guru')->where('dapo_id', $dapoId)->first();
                }
                if (! $existing && ! empty($ptkId)) {
                    $existing = (array) DB::table('master_guru')->where('ptk_id', $ptkId)->first();
                }
                if (! $existing && ! empty($nuptk)) {
                    $existing = (array) DB::table('master_guru')
                        ->where(function ($q) use ($nuptk) {
                            $q->where('nuptk', $nuptk)
                                ->orWhere('nip', $nuptk)
                                ->orWhere('username', $nuptk);
                        })
                        ->first();
                }
                if (! $existing && ! empty($nip)) {
                    $existing = (array) DB::table('master_guru')
                        ->where(function ($q) use ($nip) {
                            $q->where('nip', $nip)
                                ->orWhere('nuptk', $nip)
                                ->orWhere('username', $nip);
                        })
                        ->first();
                }
                if (! $existing && ! empty($nik)) {
                    $existing = (array) DB::table('master_guru')
                        ->where(function ($q) use ($nik) {
                            $q->where('no_ktp', $nik)
                                ->orWhere('nip', $nik)
                                ->orWhere('nuptk', $nik);
                        })
                        ->first();
                }
                if (! $existing) {
                    $ketemu = $this->cariLewatNama($indeksNama, $nama, 'GTK '.$nama, $gagal, $pesanGagal);
                    if ($ketemu === false) {
                        continue; // nama ambigu, sudah dicatat sebagai gagal
                    }
                    $existing = $ketemu;
                }

                $gender = strtoupper(trim(self::strVal($item['jenis_kelamin'] ?? 'L')));
                if (! in_array($gender, ['L', 'P'])) {
                    $gender = 'L';
                }

                // Map all available GTK fields from Dapodik payload
                $tempatLahir = trim(self::strVal($item['tempat_lahir'] ?? ''));
                $tanggalLahir = trim(self::strVal($item['tanggal_lahir'] ?? $item['tgl_lahir'] ?? ''));
                $agama = $this->parseAgama($item);
                $email = trim(self::strVal($item['email'] ?? ''));
                $noHp = trim(self::strVal($item['nomor_telepon_seluler'] ?? $item['no_hp'] ?? $item['telepon'] ?? $item['hp'] ?? ''));
                $alamatJalan = trim(self::strVal($item['alamat_jalan'] ?? $item['alamat'] ?? ''));
                $rt = trim(self::strVal($item['rt'] ?? ''));
                $rw = trim(self::strVal($item['rw'] ?? ''));
                $rtRw = (! empty($rt) || ! empty($rw)) ? trim($rt.'/'.$rw, '/') : trim(self::strVal($item['rt_rw'] ?? ''));
                $dusun = trim(self::strVal($item['dusun'] ?? ''));
                $kelurahan = trim(self::strVal($item['desa_kelurahan'] ?? $item['kelurahan'] ?? ''));
                $kecamatan = trim(self::strVal($item['kecamatan'] ?? ''));
                $kabupaten = trim(self::strVal($item['kabupaten_kota'] ?? $item['kabupaten'] ?? ''));
                $provinsi = trim(self::strVal($item['provinsi'] ?? ''));
                $kodePos = trim(self::strVal($item['kode_pos'] ?? ''));
                $kewarganegaraan = trim(self::strVal($item['kewarganegaraan'] ?? $item['warga_negara'] ?? ''));

                $jenisPtk = trim(self::strVal($item['jenis_ptk_id_str'] ?? $item['jenis_ptk'] ?? ''));
                $tgsTambahan = trim(self::strVal($item['tugas_tambahan_id_str'] ?? $item['tgs_tambahan'] ?? ''));
                $statusPegawai = trim(self::strVal($item['status_kepegawaian_id_str'] ?? $item['status_pegawai'] ?? ''));
                $statusAktif = trim(self::strVal($item['status_aktif'] ?? $item['status_keaktifan_id_str'] ?? ''));
                $statusNikah = trim(self::strVal($item['status_perkawinan'] ?? $item['status_nikah'] ?? ''));
                $tmt = trim(self::strVal($item['tmt_pengangkatan'] ?? $item['tmt'] ?? ''));
                $npwp = trim(self::strVal($item['npwp'] ?? ''));
                $pendidikan = trim(self::strVal($item['pendidikan'] ?? $item['pendidikan_terakhir'] ?? $item['pendidikan_terakhir_id_str'] ?? ''));

                $baseUsername = ! empty($nip) ? $nip : (! empty($nuptk) ? $nuptk : strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $nama) ?? ''));
                if (empty($baseUsername)) {
                    $baseUsername = 'guru'.rand(100, 999);
                }

                $existingId = $existing['id_guru'] ?? 0;
                $username = $baseUsername;
                $counter = 1;
                while (DB::table('master_guru')->where('username', $username)->where('id_guru', '!=', $existingId)->count() > 0) {
                    $username = $baseUsername.$counter;
                    $counter++;
                }

                $gelarDepan = trim(self::strVal($item['gelar_depan'] ?? ''));
                $gelarBelakang = trim(self::strVal($item['gelar_belakang'] ?? ''));

                $namaWithGelar = $nama;
                if (! empty($gelarDepan) && ! str_starts_with($namaWithGelar, $gelarDepan)) {
                    $namaWithGelar = $gelarDepan.' '.$namaWithGelar;
                }
                if (! empty($gelarBelakang) && ! str_contains($namaWithGelar, $gelarBelakang)) {
                    $namaWithGelar = $namaWithGelar.', '.$gelarBelakang;
                }

                // Preserve existing academic degrees if incoming name from Dapodik payload lacks titles
                if ($existing && ! empty($existing['nama_guru'])) {
                    if (strpos($existing['nama_guru'], ',') !== false && strpos($namaWithGelar, ',') === false) {
                        $degreePart = trim(substr($existing['nama_guru'], strpos($existing['nama_guru'], ',')));
                        $namaWithGelar = $namaWithGelar.', '.ltrim($degreePart, ', ');
                    }
                }

                $data = [
                    'dapo_id' => ! empty($dapoId) ? $dapoId : ($existing['dapo_id'] ?? null),
                    'ptk_id' => ! empty($ptkId) ? $ptkId : ($existing['ptk_id'] ?? null),
                    'nama_guru' => $namaWithGelar,
                    'nuptk' => ! empty($nuptk) ? $nuptk : ($existing['nuptk'] ?? ''),
                    'nip' => ! empty($nip) ? $nip : ($existing['nip'] ?? ''),
                    'jenis_kelamin' => $gender,
                ];

                if (! empty($nik)) {
                    $data['no_ktp'] = $nik;
                }
                if (! empty($tempatLahir)) {
                    $data['tempat_lahir'] = $tempatLahir;
                }
                if (! empty($tanggalLahir)) {
                    $data['tgl_lahir'] = $tanggalLahir;
                }
                if (! empty($agama)) {
                    $data['agama'] = $agama;
                }
                if (! empty($email)) {
                    $data['email'] = $email;
                }
                if (! empty($noHp)) {
                    $data['no_hp'] = $noHp;
                }
                if (! empty($alamatJalan)) {
                    $data['alamat_jalan'] = $alamatJalan;
                }
                if (! empty($rtRw)) {
                    $data['rt_rw'] = $rtRw;
                }
                if (! empty($dusun)) {
                    $data['dusun'] = $dusun;
                }
                if (! empty($kelurahan)) {
                    $data['kelurahan'] = $kelurahan;
                }
                if (! empty($kecamatan)) {
                    $data['kecamatan'] = $kecamatan;
                }
                if (! empty($kabupaten)) {
                    $data['kabupaten'] = $kabupaten;
                }
                if (! empty($provinsi)) {
                    $data['provinsi'] = $provinsi;
                }
                if (! empty($kodePos)) {
                    $data['kode_pos'] = $kodePos;
                }
                if (! empty($kewarganegaraan)) {
                    $data['kewarganegaraan'] = $kewarganegaraan;
                }

                if (! empty($jenisPtk)) {
                    $data['jenis_ptk'] = $jenisPtk;
                }
                if (! empty($tgsTambahan)) {
                    $data['tgs_tambahan'] = $tgsTambahan;
                }
                if (! empty($statusPegawai)) {
                    $data['status_pegawai'] = $statusPegawai;
                }
                if (! empty($statusAktif)) {
                    $data['status_aktif'] = $statusAktif;
                }
                if (! empty($statusNikah)) {
                    $data['status_nikah'] = $statusNikah;
                }
                if (! empty($tmt)) {
                    $data['tmt'] = $tmt;
                }
                if (! empty($npwp)) {
                    $data['npwp'] = $npwp;
                }
                if (! empty($pendidikan)) {
                    $data['pendidikan'] = $pendidikan;
                }

                if ($existing) {
                    // Sync tidak boleh menyentuh sandi baris lama; lihat
                    // penjelasan yang sama di processSiswaItems().
                    // update() mengembalikan jumlah baris dan melempar
                    // QueryException saat gagal; kegagalannya ditangkap catch
                    // di akhir perulangan ini.
                    DB::table('master_guru')->where('id_guru', $existing['id_guru'])->update($data);
                    $updated++;
                } else {
                    $data['username'] = $username;
                    // Kolom legacy password tidak diisi: akun login dibuat
                    // terpisah dan di-hash; sandi plaintext tidak disimpan.
                    $tersimpan = DB::table('master_guru')->insert($data);
                    if ($tersimpan === false) {
                        $gagal++;
                        $pesanGagal[] = 'GTK '.$nama.': penyimpanan gagal';

                        continue;
                    }
                    $added++;
                }
            } catch (\Throwable $e) {
                $gagal++;
                $pesanGagal[] = 'GTK: '.substr(trim(self::strVal($item['nama'] ?? '?')), 0, 40);
                Log::error('DapodikSync GTK Error: '.$e->getMessage());
            }
        }

        $status = $gagal === 0;
        $msg = "Memproses {$processed} data GTK ({$added} ditambah, {$updated} diperbarui"
            .($gagal > 0 ? ", {$gagal} gagal/tidak ditautkan" : '').').';
        if ($gagal > 0) {
            $msg .= ' Rincian: '.implode('; ', array_slice($pesanGagal, 0, 5))
                .(count($pesanGagal) > 5 ? ' +'.(count($pesanGagal) - 5).' lainnya' : '');
        }
        $this->writeLog('gtk', $metode, $status ? 'sukses' : 'parsial', $processed, $added, $updated, $msg, $userId);

        return ['status' => $status, 'message' => $msg, 'processed' => $processed, 'added' => $added, 'updated' => $updated, 'gagal' => $gagal];
    }

    // ── SYNC SISWA ──────────────────────────────────────────────────────────

    /** @return array{status: bool, message: string, processed: int, added: int, updated: int, gagal?: int} */
    public function syncSiswaFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $response = $client->getPesertaDidik();
        if (! $response['status'] || empty($response['data'])) {
            $msg = $response['message'];
            $this->writeLog('siswa', 'api', 'gagal', 0, 0, 0, $msg, $userId);

            return ['status' => false, 'message' => $msg, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }
        $result = $this->processSiswaItems(is_array($response['data']) ? $response['data'] : [], 'api', $userId);
        if (! empty($result['status'])) {
            $this->markLastSync();
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array{status: bool, message: string, processed: int, added: int, updated: int, gagal: int}
     */
    public function processSiswaItems(array $items, string $metode = 'api', ?int $userId = null): array
    {
        $processed = 0;
        $added = 0;
        $updated = 0;
        $gagal = 0;
        $pesanGagal = [];

        // Nama saja bukan identitas: satu sekolah bisa punya beberapa siswa
        // bernama sama. Tautkan lewat nama hanya bila baris lama itu belum
        // punya dapo_id/NISN/NIS DAN namanya tidak ambigu.
        $indeksNama = $this->indeksNamaUnlinked('master_siswa', 'id_siswa', 'nama', ['dapo_id', 'nisn', 'nis'], ['username']);

        foreach ($items as $item) {
            $processed++;
            if (! is_array($item)) {
                continue;
            }
            try {
                $dapoId = trim(self::strVal($item['peserta_didik_id'] ?? ''));
                $nama = strtoupper(trim(self::strVal($item['nama'] ?? $item['nama_lengkap'] ?? '')));
                $nisn = trim(self::strVal($item['nisn'] ?? ''));
                $nis = trim(self::strVal($item['nipd'] ?? $item['nis'] ?? ''));

                if (empty($nama)) {
                    continue;
                }

                $existing = null;
                if (! empty($dapoId)) {
                    $existing = (array) DB::table('master_siswa')->where('dapo_id', $dapoId)->first();
                }
                if (! $existing && ! empty($nisn)) {
                    $existing = (array) DB::table('master_siswa')->where('nisn', $nisn)->first();
                }
                if (! $existing && ! empty($nis)) {
                    $existing = (array) DB::table('master_siswa')->where('nis', $nis)->first();
                }
                if (! $existing) {
                    $ketemu = $this->cariLewatNama($indeksNama, $nama, 'Siswa '.$nama, $gagal, $pesanGagal);
                    if ($ketemu === false) {
                        continue; // nama ambigu, sudah dicatat sebagai gagal
                    }
                    $existing = $ketemu;
                }

                $gender = strtoupper(trim(self::strVal($item['jenis_kelamin'] ?? 'L')));
                if (! in_array($gender, ['L', 'P'])) {
                    $gender = 'L';
                }

                // Map all available student fields from Dapodik payload
                $tempatLahir = trim(self::strVal($item['tempat_lahir'] ?? ''));
                $tanggalLahir = trim(self::strVal($item['tanggal_lahir'] ?? $item['tgl_lahir'] ?? ''));
                $nik = trim(self::strVal($item['nik'] ?? ''));
                $agama = $this->parseAgama($item);
                $alamat = trim(self::strVal($item['alamat_jalan'] ?? $item['alamat'] ?? ''));
                $rt = trim(self::strVal($item['rt'] ?? ''));
                $rw = trim(self::strVal($item['rw'] ?? ''));
                $dusun = trim(self::strVal($item['dusun'] ?? ''));
                $kelurahan = trim(self::strVal($item['desa_kelurahan'] ?? $item['kelurahan'] ?? ''));
                $kecamatan = trim(self::strVal($item['kecamatan'] ?? ''));
                $kabupaten = trim(self::strVal($item['kabupaten_kota'] ?? $item['kabupaten'] ?? ''));
                $provinsi = trim(self::strVal($item['provinsi'] ?? ''));
                $kodePos = trim(self::strVal($item['kode_pos'] ?? ''));

                // Parents & Guardian Data
                $namaAyah = trim(self::strVal($item['nama_ayah'] ?? ''));
                $tglLahirAyah = trim(self::strVal($item['tgl_lahir_ayah'] ?? ''));
                $pendidikanAyah = trim(self::strVal($item['pendidikan_ayah_id_str'] ?? $item['pendidikan_ayah'] ?? ''));
                $pekerjaanAyah = trim(self::strVal($item['pekerjaan_ayah_id_str'] ?? $item['pekerjaan_ayah'] ?? ''));
                $nohpAyah = trim(self::strVal($item['nohp_ayah'] ?? $item['no_telepon_ayah'] ?? ''));

                $namaIbu = trim(self::strVal($item['nama_ibu_kandung'] ?? $item['nama_ibu'] ?? ''));
                $tglLahirIbu = trim(self::strVal($item['tgl_lahir_ibu'] ?? ''));
                $pendidikanIbu = trim(self::strVal($item['pendidikan_ibu_id_str'] ?? $item['pendidikan_ibu'] ?? ''));
                $pekerjaanIbu = trim(self::strVal($item['pekerjaan_ibu_id_str'] ?? $item['pekerjaan_ibu'] ?? ''));
                $nohpIbu = trim(self::strVal($item['nohp_ibu'] ?? $item['no_telepon_ibu'] ?? ''));

                $namaWali = trim(self::strVal($item['nama_wali'] ?? ''));
                $tglLahirWali = trim(self::strVal($item['tgl_lahir_wali'] ?? ''));
                $pendidikanWali = trim(self::strVal($item['pendidikan_wali_id_str'] ?? $item['pendidikan_wali'] ?? ''));
                $pekerjaanWali = trim(self::strVal($item['pekerjaan_wali_id_str'] ?? $item['pekerjaan_wali'] ?? ''));
                $nohpWali = trim(self::strVal($item['nohp_wali'] ?? $item['no_telepon_wali'] ?? ''));

                $hp = trim(self::strVal($item['nomor_telepon_seluler'] ?? $item['hp'] ?? $item['no_hp'] ?? ''));
                $email = trim(self::strVal($item['email'] ?? ''));

                $baseUsername = ! empty($nisn) ? $nisn : (! empty($nis) ? $nis : strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $nama) ?? ''));
                if (empty($baseUsername)) {
                    $baseUsername = 'siswa'.rand(100, 999);
                }

                $existingId = $existing['id_siswa'] ?? 0;
                $username = $baseUsername;
                $counter = 1;
                while (DB::table('master_siswa')->where('username', $username)->where('id_siswa', '!=', $existingId)->count() > 0) {
                    $username = $baseUsername.$counter;
                    $counter++;
                }

                $data = [
                    'dapo_id' => ! empty($dapoId) ? $dapoId : ($existing['dapo_id'] ?? null),
                    'nama' => $nama,
                    'nisn' => ! empty($nisn) ? $nisn : ($existing['nisn'] ?? ''),
                    'nis' => ! empty($nis) ? $nis : ($existing['nis'] ?? ''),
                    'jenis_kelamin' => $gender,
                ];

                if (! empty($tempatLahir)) {
                    $data['tempat_lahir'] = $tempatLahir;
                }
                if (! empty($tanggalLahir)) {
                    $data['tanggal_lahir'] = $tanggalLahir;
                }
                if (! empty($nik)) {
                    $data['nik'] = $nik;
                }
                if (! empty($agama)) {
                    $data['agama'] = $agama;
                }
                if (! empty($alamat)) {
                    $data['alamat'] = $alamat;
                }
                if (! empty($rt)) {
                    $data['rt'] = $rt;
                }
                if (! empty($rw)) {
                    $data['rw'] = $rw;
                }
                if (! empty($dusun)) {
                    $data['dusun'] = $dusun;
                }
                if (! empty($kelurahan)) {
                    $data['kelurahan'] = $kelurahan;
                }
                if (! empty($kecamatan)) {
                    $data['kecamatan'] = $kecamatan;
                }
                if (! empty($kabupaten)) {
                    $data['kabupaten'] = $kabupaten;
                }
                if (! empty($provinsi)) {
                    $data['provinsi'] = $provinsi;
                }
                if (! empty($kodePos)) {
                    $data['kode_pos'] = $kodePos;
                }

                if (! empty($namaAyah)) {
                    $data['nama_ayah'] = $namaAyah;
                }
                if (! empty($tglLahirAyah)) {
                    $data['tgl_lahir_ayah'] = $tglLahirAyah;
                }
                if (! empty($pendidikanAyah)) {
                    $data['pendidikan_ayah'] = $pendidikanAyah;
                }
                if (! empty($pekerjaanAyah)) {
                    $data['pekerjaan_ayah'] = $pekerjaanAyah;
                }
                if (! empty($nohpAyah)) {
                    $data['nohp_ayah'] = $nohpAyah;
                }

                if (! empty($namaIbu)) {
                    $data['nama_ibu'] = $namaIbu;
                }
                if (! empty($tglLahirIbu)) {
                    $data['tgl_lahir_ibu'] = $tglLahirIbu;
                }
                if (! empty($pendidikanIbu)) {
                    $data['pendidikan_ibu'] = $pendidikanIbu;
                }
                if (! empty($pekerjaanIbu)) {
                    $data['pekerjaan_ibu'] = $pekerjaanIbu;
                }
                if (! empty($nohpIbu)) {
                    $data['nohp_ibu'] = $nohpIbu;
                }

                if (! empty($namaWali)) {
                    $data['nama_wali'] = $namaWali;
                }
                if (! empty($tglLahirWali)) {
                    $data['tgl_lahir_wali'] = $tglLahirWali;
                }
                if (! empty($pendidikanWali)) {
                    $data['pendidikan_wali'] = $pendidikanWali;
                }
                if (! empty($pekerjaanWali)) {
                    $data['pekerjaan_wali'] = $pekerjaanWali;
                }
                if (! empty($nohpWali)) {
                    $data['nohp_wali'] = $nohpWali;
                }

                if (! empty($hp)) {
                    $data['hp'] = $hp;
                }
                if (! empty($email)) {
                    $data['email'] = $email;
                }

                if ($existing) {
                    // Password baris lama TIDAK boleh disentuh sync. Dulu kode ini
                    // menimpa kolom password dengan nama pengguna begitu melihat
                    // hash bcrypt ($2y$...) — hasil akhirnya justru sandi plaintext
                    // yang mudah ditebak dan menghapus nilai aman yang sudah ada.
                    DB::table('master_siswa')->where('id_siswa', $existing['id_siswa'])->update($data);
                    $siswaId = $existing['id_siswa'];
                    $updated++;
                } else {
                    // Kolom NOT NULL tanpa default (nik, warga_negara, uid, kelas_awal) wajib diisi pada insert
                    $data['username'] = $username;
                    $data['nik'] = ! empty($nik) ? $nik : '0';
                    $data['warga_negara'] = 'Indonesia';
                    $data['uid'] = $this->generateUid();
                    if (Schema::hasColumn('master_siswa', 'kelas_awal')) {
                        $data['kelas_awal'] = 1;
                    }
                    // Akun login dibuat terpisah (Usersiswa) dan men-hash
                    // sandi awalnya; kolom legacy password tidak diisi.
                    try {
                        DB::table('master_siswa')->insert($data);
                    } catch (QueryException $e) {
                        // Laravel: QueryException errorInfo[1] berisi kode MySQL.
                        $gagal++;
                        $code = (int) ($e->errorInfo[1] ?? 0);
                        $pesanGagal[] = 'Siswa '.$nama.': '
                            .($nisn === '' && $code === 1062
                                ? 'kolom nisn unik dan siswa ini tidak punya NISN — lengkapi NISN-nya lebih dulu'
                                : 'penyimpanan gagal');
                        Log::error('[DapodikSync] insert siswa '.$nama.' gagal: '.$e->getMessage());

                        continue;
                    }
                    $siswaId = (int) DB::getPdo()->lastInsertId();
                    $added++;
                }

                // Daftarkan ke buku_induk jika belum
                if ($siswaId && Schema::hasTable('buku_induk')) {
                    $checkBuku = (array) DB::table('buku_induk')->where('id_siswa', $siswaId)->first();
                    if (! $checkBuku) {
                        DB::table('buku_induk')->insert([
                            'id_siswa' => $siswaId,
                            'status' => '1',
                        ]);
                    }
                }

                // Map kelas ke kelas_siswa jika ada nama_rombel / rombel
                $rombelNama = $item['nama_rombel'] ?? $item['rombel'] ?? '';
                if (! empty($rombelNama) && $siswaId && Schema::hasTable('master_kelas')) {
                    [$tpAktif, $smtAktif] = $this->getActiveTpSmt();

                    if ($tpAktif <= 0 || $smtAktif <= 0) {
                        // Tanpa periode aktif, lookup kelas tidak punya jangkar:
                        // catat sebagai gagal daripada diam-diam tidak memapping.
                        $gagal++;
                        $pesanGagal[] = 'Siswa '.$nama.': tahun/semester aktif belum ditetapkan';

                        continue;
                    }

                    $kelas = (array) DB::table('master_kelas')
                        ->whereRaw('LOWER(nama_kelas) = ?', [strtolower($this->normalizeKelasName(self::strVal($rombelNama)))])
                        ->where('id_tp', $tpAktif)
                        ->where('id_smt', $smtAktif)
                        ->first();

                    if ($kelas && Schema::hasTable('kelas_siswa')) {
                        $this->upsertKelasSiswa($siswaId, (int) $kelas['id_kelas'], (int) $tpAktif, (int) $smtAktif);
                    }
                }
            } catch (\Throwable $e) {
                $gagal++;
                $pesanGagal[] = 'Siswa: '.substr(trim(self::strVal($item['nama'] ?? '?')), 0, 40);
                Log::error('DapodikSync Siswa Error: '.$e->getMessage());
            }
        }

        $status = $gagal === 0;
        $ringkas = "Memproses {$processed} data Peserta Didik ({$added} ditambah, {$updated} diperbarui"
            .($gagal > 0 ? ", {$gagal} gagal/tidak ditautkan" : '').').';
        if ($gagal > 0) {
            $ringkas .= ' Rincian: '.implode('; ', array_slice($pesanGagal, 0, 5))
                .(count($pesanGagal) > 5 ? ' +'.(count($pesanGagal) - 5).' lainnya' : '');
        }
        $this->writeLog('siswa', $metode, $status ? 'sukses' : 'parsial', $processed, $added, $updated, $ringkas, $userId);

        return ['status' => $status, 'message' => $ringkas, 'processed' => $processed, 'added' => $added, 'updated' => $updated, 'gagal' => $gagal];
    }

    // ── SYNC ROMBEL (KELAS) ──────────────────────────────────────────────────

    /** @return array{status: bool, message: string, processed: int, added: int, updated: int, skipped?: int, mapped_siswa?: int, removed?: int, gagal?: int} */
    public function syncRombelFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $response = $client->getRombonganBelajar();
        if (! $response['status'] || empty($response['data'])) {
            $msg = $response['message'];
            $this->writeLog('rombel', 'api', 'gagal', 0, 0, 0, $msg, $userId);

            return ['status' => false, 'message' => $msg, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }
        $this->syncJurusanFromRombel(is_array($response['data']) ? $response['data'] : [], $userId);
        $result = $this->processRombelItems(is_array($response['data']) ? $response['data'] : [], 'api', $userId);
        if (! empty($result['status'])) {
            $this->markLastSync();
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array{status: bool, message: string, processed: int, added: int, updated: int, skipped?: int, mapped_siswa?: int, removed?: int, gagal?: int}
     */
    public function processRombelItems(array $items, string $metode = 'api', ?int $userId = null): array
    {
        $processed = 0;
        $added = 0;
        $updated = 0;
        $skipped = 0;
        $mappedSiswa = 0;
        $gagal = 0;
        $pesanGagal = [];

        [$idTp, $idSmt] = $this->getActiveTpSmt();

        if ($idTp <= 0 || $idSmt <= 0) {
            $pesan = 'Sinkronisasi Rombongan Belajar ditolak: tahun pelajaran atau semester aktif belum ditetapkan. '
                .'Aktifkan lebih dulu di menu Tahun & Semester, lalu jalankan sync lagi.';
            $this->writeLog('rombel', $metode, 'gagal', 0, 0, 0, $pesan, $userId);

            return ['status' => false, 'message' => $pesan, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        // Cache jurusan & level agar tidak berulang query per rombel
        $jurusanCache = [];
        $levelCache = [];

        // Set pemetaan valid (siswa,kelas,tp,smt) hasil sync, dipakai untuk rekon
        $validMappings = [];

        foreach ($items as $item) {
            $processed++;
            if (! is_array($item)) {
                continue;
            }
            try {
                // Hanya rombel kelas reguler (jenis_rombel=1 "Kelas") yang dijadikan master_kelas.
                // Rombel mapel pilihan (jenis=16, dst.) dilewati agar tidak membuat kelas fiktif.
                if (! empty($item['jenis_rombel']) && self::intVal($item['jenis_rombel']) !== 1) {
                    $skipped++;

                    continue;
                }

                $dapoId = trim(self::strVal($item['rombongan_belajar_id'] ?? ''));
                $nama = trim(self::strVal($item['nama'] ?? $item['nama_rombel'] ?? ''));

                if (empty($nama)) {
                    continue;
                }

                $namaNormal = $this->normalizeKelasName($nama);

                $existing = null;
                if (! empty($dapoId)) {
                    $existing = (array) DB::table('master_kelas')->where('dapo_id', $dapoId)->first();
                }
                if (! $existing) {
                    $existing = (array) DB::table('master_kelas')
                        ->whereRaw('LOWER(nama_kelas) = ?', [strtolower($namaNormal)])
                        ->where('id_tp', $idTp)
                        ->where('id_smt', $idSmt)
                        ->first();
                }

                // Level kelas dari tingkat_pendidikan_id (10/11/12 → id level 10/11/12)
                $levelId = $this->resolveLevelId(trim(self::strVal($item['tingkat_pendidikan_id'] ?? '')), $levelCache);

                // Jurusan dari rombel (jurusan_id/jurusan_id_str), resolusi + cache
                $jurusanDapoId = trim(self::strVal($item['jurusan_id'] ?? ''));
                $jurusanNama = trim(self::strVal($item['jurusan_id_str'] ?? ''));
                $jurusanKey = $jurusanNama !== '' ? $jurusanNama : $jurusanDapoId;
                if ($jurusanKey === '' || ! isset($jurusanCache[$jurusanKey])) {
                    $jurusanCache[$jurusanKey] = (int) $this->resolveJurusanId($jurusanDapoId, $jurusanNama)['id'];
                }
                $jurusanId = $jurusanCache[$jurusanKey];

                // Wali kelas dari ptk_id rombel → master_guru
                $guruId = 0;
                $waliPtkId = trim(self::strVal($item['ptk_id'] ?? ''));
                if ($waliPtkId !== '') {
                    $wali = (array) DB::table('master_guru')
                        ->where('ptk_id', $waliPtkId)
                        ->first();
                    if (! $wali) {
                        $wali = (array) DB::table('master_guru')
                            ->where('dapo_id', $waliPtkId)
                            ->first();
                    }
                    if ($wali && ! empty($wali['id_guru'])) {
                        $guruId = (int) $wali['id_guru'];
                    }
                }

                $anggotaRombel = $item['anggota_rombel'] ?? [];
                if (is_string($anggotaRombel)) {
                    $anggotaRombel = json_decode($anggotaRombel, true);
                }
                if (! is_array($anggotaRombel)) {
                    $anggotaRombel = [];
                }

                $jmlSiswa = count($anggotaRombel);

                $data = [
                    'dapo_id' => ! empty($dapoId) ? $dapoId : ($existing['dapo_id'] ?? null),
                    'nama_kelas' => $namaNormal,
                    'kode_kelas' => strtoupper(str_replace(' ', '', $namaNormal)),
                    'id_tp' => $idTp,
                    'id_smt' => $idSmt,
                    'level_id' => $levelId,
                    'jurusan_id' => $jurusanId,
                    'guru_id' => $guruId,
                ];

                if ($existing) {
                    DB::table('master_kelas')->where('id_kelas', $existing['id_kelas'])->update($data);
                    $updated++;
                    $kelasId = (int) $existing['id_kelas'];
                } else {
                    $tersimpan = DB::table('master_kelas')->insert($data);
                    if ($tersimpan === false) {
                        $gagal++;
                        $pesanGagal[] = 'Rombel '.$namaNormal.': penyimpanan gagal';

                        continue;
                    }
                    $kelasId = (int) (int) DB::getPdo()->lastInsertId();
                    $added++;
                }

                // Wali kelas → jabatan_guru (id_jabatan=4 "Walikelas")
                if ($guruId > 0) {
                    $this->upsertWaliKelas($guruId, $kelasId, $idTp, $idSmt);
                }

                // Mapping anggota rombel (peserta_didik_id) → kelas_siswa pada TP/SMT aktif
                $anggotaIds = [];
                if (! empty($kelasId) && ! empty($anggotaRombel)) {
                    foreach ($anggotaRombel as $anggota) {
                        if (! is_array($anggota)) {
                            continue;
                        }
                        $pdId = trim(self::strVal($anggota['peserta_didik_id'] ?? ''));
                        $nisn = trim(self::strVal($anggota['nisn'] ?? ''));
                        if (empty($pdId) && empty($nisn)) {
                            continue;
                        }

                        $siswa = null;
                        if (! empty($pdId)) {
                            $siswa = (array) DB::table('master_siswa')->where('dapo_id', $pdId)->first();
                        }
                        if (! $siswa && ! empty($nisn)) {
                            $siswa = (array) DB::table('master_siswa')->where('nisn', $nisn)->first();
                        }

                        if ($siswa) {
                            $this->upsertKelasSiswa((int) $siswa['id_siswa'], $kelasId, $idTp, $idSmt);
                            $anggotaIds[] = (int) $siswa['id_siswa'];
                            $validMappings[(int) $siswa['id_siswa'].'-'.$kelasId] = true;
                            $mappedSiswa++;
                        }
                    }
                }

                // jumlah_siswa disimpan sebagai JSON daftar id siswa, format sama seperti Datakelas::save
                if (! empty($anggotaIds)) {
                    $jsonSiswa = json_encode(array_map(fn ($id) => ['id' => (string) $id], $anggotaIds));
                    DB::table('master_kelas')->where('id_kelas', $kelasId)->update(['jumlah_siswa' => $jsonSiswa]);
                }
            } catch (\Throwable $e) {
                $gagal++;
                $pesanGagal[] = 'Rombel: '.substr(trim(self::strVal($item['nama'] ?? '?')), 0, 40);
                Log::error('DapodikSync Rombel Error: '.$e->getMessage());
            }
        }

        // Rekon kelas_siswa untuk TP/SMT aktif: hapus anggota yang tidak ada di rombel aktif,
        // agar tidak ada anggota "hantu" dari sync sebelumnya yang sudah keluar/pindah kelas.
        $removed = 0;
        if (! empty($validMappings) && Schema::hasTable('kelas_siswa')) {
            try {
                $validKelasIds = [];
                foreach ($validMappings as $key => $v) {
                    $parts = explode('-', $key);
                    $validKelasIds[(int) ($parts[1] ?? 0)] = true;
                }
                $kelasIds = array_keys($validKelasIds);
                $rows = DB::table('kelas_siswa')
                    ->where('id_tp', $idTp)
                    ->where('id_smt', $idSmt)
                    ->whereIn('id_kelas', $kelasIds)
                    ->get()->map(fn ($r) => (array) $r)->all();

                foreach ($rows as $r) {
                    $k = (int) $r['id_siswa'].'-'.(int) $r['id_kelas'];
                    if (! isset($validMappings[$k])) {
                        DB::table('kelas_siswa')
                            ->where('id_kelas_siswa', $r['id_kelas_siswa'])->delete();
                        $removed++;
                    }
                }
            } catch (\Throwable $e) {
                $gagal++;
                $pesanGagal[] = 'Rekon anggota kelas gagal — periksa log aplikasi';
                Log::error('DapodikSync Rombel Reconcile Error: '.$e->getMessage());
            }
        }

        $status = $gagal === 0;
        $msg = "Memproses {$processed} data Rombongan Belajar ({$added} ditambah, {$updated} diperbarui, {$skipped} dilewati, "
            ."{$mappedSiswa} siswa dimapping ke kelas"
            .($removed > 0 ? ", {$removed} anggota usang dilepas dari kelas" : '')
            .($gagal > 0 ? ", {$gagal} gagal" : '').').';
        if ($gagal > 0) {
            $msg .= ' Rincian: '.implode('; ', array_slice($pesanGagal, 0, 5))
                .(count($pesanGagal) > 5 ? ' +'.(count($pesanGagal) - 5).' lainnya' : '');
        }
        $this->writeLog('rombel', $metode, $status ? 'sukses' : 'parsial', $processed, $added, $updated, $msg, $userId);

        return ['status' => $status, 'message' => $msg, 'processed' => $processed, 'added' => $added, 'updated' => $updated, 'skipped' => $skipped, 'mapped_siswa' => $mappedSiswa, 'removed' => $removed, 'gagal' => $gagal];
    }

    // ── SYNC MAPEL ──────────────────────────────────────────────────────────

    /** @return array{status: bool, message: string, processed: int, added: int, updated: int} */
    public function syncMapelFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $mapelItems = [];
        $mapelIndex = [];

        $addMapel = function (array $pembelajaran) use (&$mapelItems, &$mapelIndex) {
            $mapelNama = trim($pembelajaran['nama_mata_pelajaran'] ?? $pembelajaran['mata_pelajaran_nama'] ?? '');
            $mapelId = trim($pembelajaran['mata_pelajaran_id'] ?? '');
            if (empty($mapelNama)) {
                return;
            }

            $key = $mapelId ?: $mapelNama;
            if (isset($mapelIndex[$key])) {
                return;
            }
            $mapelIndex[$key] = true;

            // Kelompok mapel: "Matpel Pilihan" → C (Peminatan), selainnya default A
            $statusKur = trim($pembelajaran['status_di_kurikulum_str'] ?? '');
            $kelompok = 'A';
            if (mb_stripos($statusKur, 'Pilih') !== false) {
                $kelompok = 'C';
            } elseif (mb_stripos($statusKur, 'Lintas Minat') !== false) {
                $kelompok = 'LM';
            } elseif (mb_stripos($statusKur, 'Muatan Lokal') !== false) {
                $kelompok = 'MULOK';
            }

            $mapelItems[] = [
                'dapo_id' => $mapelId,
                'nama' => $mapelNama,
                'kelompok' => $kelompok,
            ];
        };

        // 1) Coba endpoint getPembelajaran (jika tersedia di server web service)
        $resPem = $client->getPembelajaran();
        if ($resPem['status'] && ! empty($resPem['data'])) {
            $pemData = $resPem['data'];
            $pemRows = is_array($pemData) ? ($pemData['rows'] ?? $pemData) : [];
            if (is_array($pemRows)) {
                foreach ($pemRows as $pembelajaran) {
                    $addMapel((array) $pembelajaran);
                }
            }
        }

        // 2) Fallback: data mapel tersarang di field "pembelajaran" pada respons getRombonganBelajar
        if (empty($mapelItems)) {
            $resRombel = $client->getRombonganBelajar();
            if ($resRombel['status'] && ! empty($resRombel['data'])) {
                $rombelData = $resRombel['data'];
                $rombelRows = is_array($rombelData) ? ($rombelData['rows'] ?? $rombelData) : [];
                if (is_array($rombelRows)) {
                    foreach ($rombelRows as $rombel) {
                        if (! is_array($rombel)) {
                            continue;
                        }
                        if (isset($rombel['pembelajaran']) && is_array($rombel['pembelajaran'])) {
                            foreach ($rombel['pembelajaran'] as $pembelajaran) {
                                $addMapel((array) $pembelajaran);
                            }
                        }
                    }
                }
            }
        }

        if (empty($mapelItems)) {
            $msg = 'Tidak ada data Mata Pelajaran dari API Dapodik.';
            $this->writeLog('mapel', 'api', 'gagal', 0, 0, 0, $msg, $userId);

            return ['status' => false, 'message' => $msg, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        $result = $this->processMapelItems($mapelItems, 'api', $userId);
        if (! empty($result['status'])) {
            $this->markLastSync();
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array{status: bool, message: string, processed: int, added: int, updated: int}
     */
    public function processMapelItems(array $items, string $metode = 'api', ?int $userId = null): array
    {
        $processed = 0;
        $added = 0;
        $updated = 0;

        foreach ($items as $item) {
            $processed++;
            if (! is_array($item)) {
                continue;
            }
            try {
                $dapoId = trim(self::strVal($item['dapo_id'] ?? $item['mata_pelajaran_id'] ?? ''));
                $nama = trim(self::strVal($item['nama'] ?? $item['nama_mata_pelajaran'] ?? ''));
                $kelompok = trim(self::strVal($item['kelompok'] ?? ''));

                if (empty($nama)) {
                    continue;
                }

                $existing = null;
                if (! empty($dapoId)) {
                    $existing = (array) DB::table('master_mapel')->where('dapo_id', $dapoId)->first();
                }
                if (! $existing) {
                    $existing = (array) DB::table('master_mapel')->whereRaw('LOWER(nama_mapel) = ?', [strtolower($nama)])->first();
                }
                if (! $existing) {
                    $targetNorm = $this->normalizeMapelKey($nama);
                    $allMapel = DB::table('master_mapel')->get()->map(fn ($r) => (array) $r)->all();
                    foreach ($allMapel as $m) {
                        if (! empty($m['nama_mapel']) && $this->normalizeMapelKey($m['nama_mapel']) === $targetNorm) {
                            $existing = $m;
                            break;
                        }
                    }
                }

                $data = [
                    'dapo_id' => ! empty($dapoId) ? $dapoId : ($existing['dapo_id'] ?? null),
                    'nama_mapel' => $nama,
                    'kode' => ! empty($existing['kode']) ? $existing['kode'] : strtoupper(substr(str_replace(' ', '', $nama), 0, 10)),
                ];

                // Kelompok mapel hanya diisi jika belum pernah diset (hindari menimpa setting manual)
                if ($kelompok !== '' && $kelompok !== '-' && (! $existing || empty($existing['kelompok']) || $existing['kelompok'] === '-')) {
                    $data['kelompok'] = $kelompok;
                }

                if ($existing) {
                    DB::table('master_mapel')->where('id_mapel', $existing['id_mapel'])->update($data);
                    $updated++;
                } else {
                    if ($kelompok !== '' && $kelompok !== '-') {
                        $data['kelompok'] = $kelompok;
                    }
                    if (Schema::hasColumn('master_mapel', 'urutan')) {
                        $data['urutan'] = DB::table('master_mapel')->count() + 1;
                    }
                    if (Schema::hasColumn('master_mapel', 'status')) {
                        $data['status'] = 1;
                    }
                    if (Schema::hasColumn('master_mapel', 'deletable')) {
                        $data['deletable'] = 1;
                    }
                    DB::table('master_mapel')->insert($data);
                    $added++;
                }
            } catch (\Throwable $e) {
                Log::error('DapodikSync Mapel Error: '.$e->getMessage());
            }
        }

        $msg = "Berhasil memproses {$processed} data Mata Pelajaran ({$added} ditambah, {$updated} diperbarui).";
        $this->writeLog('mapel', $metode, 'sukses', $processed, $added, $updated, $msg, $userId);

        return ['status' => true, 'message' => $msg, 'processed' => $processed, 'added' => $added, 'updated' => $updated];
    }

    // ── SYNC JURUSAN ────────────────────────────────────────────────────────

    /**
     * Sinkronisasi data jurusan dari respons getRombonganBelajar (jurusan_id/jurusan_id_str).
     * Jurusan baru dibuat, jurusan yang sudah ada hanya diperbarui nama/kode-nya.
     *
     * @param  array<array-key, mixed>  $rombelItems
     * @return array{status: bool, message: string, processed: int, added: int, updated: int}
     */
    public function syncJurusanFromRombel(array $rombelItems, ?int $userId = null): array
    {
        $processed = 0;
        $added = 0;
        $updated = 0;

        try {
            $seen = [];
            foreach ($rombelItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (! empty($item['jenis_rombel']) && self::intVal($item['jenis_rombel']) !== 1) {
                    continue;
                }

                $dapoId = trim(self::strVal($item['jurusan_id'] ?? ''));
                $nama = trim(self::strVal($item['jurusan_id_str'] ?? ''));
                if ($nama === '' && $dapoId === '') {
                    continue;
                }

                $key = $nama !== '' ? $nama : $dapoId;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $processed++;
                $res = $this->resolveJurusanId($dapoId, $nama);
                if (! empty($res['created'])) {
                    $added++;
                } elseif (! empty($res['id'])) {
                    $updated++;
                }
            }

            $msg = "Berhasil memproses {$processed} data Jurusan ({$added} ditambah, {$updated} diperbarui).";
            $this->writeLog('rombel', 'api', 'sukses', $processed, $added, $updated, $msg, $userId);

            return ['status' => true, 'message' => $msg, 'processed' => $processed, 'added' => $added, 'updated' => $updated];
        } catch (\Throwable $e) {
            Log::error('syncJurusanFromRombel error: '.$e->getMessage());

            return ['status' => false, 'message' => 'Gagal memproses jurusan — periksa log aplikasi.', 'processed' => $processed, 'added' => $added, 'updated' => $updated];
        }
    }

    // ── OFFLINE DUMP IMPORT ─────────────────────────────────────────────────
    /** @return array{status: bool, message: string, processed?: int, added?: int, updated?: int, gagal?: int, skipped?: int, mapped_siswa?: int, removed?: int, results?: array<string, mixed>} */
    public function processOfflineDump(string $filePath, string $entitas, ?int $userId = null): array
    {
        if (! file_exists($filePath)) {
            return ['status' => false, 'message' => "File tidak ditemukan: {$filePath}"];
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        if ($ext === 'zip') {
            return $this->processZipDump($filePath, $userId);
        }

        if ($ext === 'json') {
            $content = file_get_contents($filePath);
            $json = json_decode($content ?: '', true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return ['status' => false, 'message' => 'Format file JSON tidak valid.'];
            }

            $items = is_array($json) ? ($json['rows'] ?? $json['data'] ?? $json) : null;
            if (! is_array($items)) {
                return ['status' => false, 'message' => 'Struktur data JSON tidak valid.'];
            }

            switch ($entitas) {
                case 'gtk':
                    return $this->processGtkItems($items, 'offline_json', $userId);
                case 'siswa':
                    return $this->processSiswaItems($items, 'offline_json', $userId);
                case 'rombel':
                    foreach ($items as &$rombelItem) {
                        if (! is_array($rombelItem)) {
                            continue;
                        }
                        if (isset($rombelItem['anggota_rombel']) && is_string($rombelItem['anggota_rombel'])) {
                            $decoded = json_decode($rombelItem['anggota_rombel'], true);
                            if (is_array($decoded)) {
                                $rombelItem['anggota_rombel'] = $decoded;
                            }
                        }
                    }
                    unset($rombelItem);

                    return $this->processRombelItems($items, 'offline_json', $userId);
                case 'mapel':
                    return $this->processMapelItems($items, 'offline_json', $userId);
                default:
                    return ['status' => false, 'message' => "Entitas '{$entitas}' tidak didukung untuk import JSON."];
            }
        }

        return ['status' => false, 'message' => 'Format file tidak didukung. Harap upload file .json atau .zip.'];
    }

    /** @return array{status: bool, message: string, results?: array<string, mixed>} */
    protected function processZipDump(string $zipPath, ?int $userId = null): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return ['status' => false, 'message' => 'Gagal membuka file ZIP.'];
        }

        $tmpDir = sys_get_temp_dir().'/dapo_zip_'.uniqid();
        mkdir($tmpDir, 0777, true);
        $zip->extractTo($tmpDir);
        $zip->close();

        $results = [];
        $files = scandir($tmpDir);
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $full = $tmpDir.'/'.$file;
            $lower = strtolower($file);

            if (str_contains($lower, 'gtk') || str_contains($lower, 'guru')) {
                $results['gtk'] = $this->processOfflineDump($full, 'gtk', $userId);
            } elseif (str_contains($lower, 'siswa') || str_contains($lower, 'pesertadidik')) {
                $results['siswa'] = $this->processOfflineDump($full, 'siswa', $userId);
            } elseif (str_contains($lower, 'rombel') || str_contains($lower, 'kelas')) {
                $results['rombel'] = $this->processOfflineDump($full, 'rombel', $userId);
            } elseif (str_contains($lower, 'mapel') || str_contains($lower, 'pembelajaran')) {
                $results['mapel'] = $this->processOfflineDump($full, 'mapel', $userId);
            }
        }

        // Cleanup
        array_map('unlink', glob("{$tmpDir}/*.*") ?: []);
        rmdir($tmpDir);

        return [
            'status' => true,
            'message' => 'Import paket ZIP Dapodik selesai.',
            'results' => $results,
        ];
    }

    // ── HELPER UMUM ─────────────────────────────────────────────────────────

    /**
     * Resolusi id level_kelas dari tingkat_pendidikan_id Dapodik (10/11/12).
     * Jika tabel level_kelas ada dan id level cocok, gunakan; jika tidak, fallback ke id 10-12.
     *
     * @param  array<int, int>  $cache
     */
    protected function resolveLevelId(string $tingkat, array &$cache = []): int
    {
        $tingkat = (int) $tingkat;
        if ($tingkat > 0 && isset($cache[$tingkat])) {
            return $cache[$tingkat];
        }

        $levelId = 10;
        if (Schema::hasTable('level_kelas')) {
            if ($tingkat > 0) {
                $row = (array) DB::table('level_kelas')->where('level', $tingkat)->first();
                if ($row && ! empty($row['id_level'])) {
                    $levelId = (int) $row['id_level'];
                }
            }
        } elseif ($tingkat >= 10 && $tingkat <= 12) {
            $levelId = $tingkat;
        }

        if ($tingkat > 0) {
            $cache[$tingkat] = $levelId;
        }

        return $levelId;
    }

    /**
     * Cari (atau buat) id_jurusan dari data rombel Dapodik (jurusan_id/jurusan_id_str).
     * Mengembalikan ['id' => int, 'created' => bool].
     *
     * @return array{id: int, created: bool}
     */
    protected function resolveJurusanId(string $dapoJurusanId, string $namaJurusan): array
    {
        $nama = trim($namaJurusan);
        $kode = trim($dapoJurusanId);

        if ($nama === '' && $kode === '') {
            return ['id' => 0, 'created' => false];
        }

        if (! Schema::hasTable('master_jurusan')) {
            return ['id' => 0, 'created' => false];
        }

        $existing = null;
        if ($nama !== '') {
            $existing = (array) DB::table('master_jurusan')
                ->whereRaw('LOWER(nama_jurusan) = ?', [strtolower($nama)])
                ->first();
        }
        if (! $existing && $kode !== '') {
            $existing = (array) DB::table('master_jurusan')
                ->where('kode_jurusan', strtoupper($kode))
                ->first();
        }
        // Fallback: "Umum" / "M0000000" → "NON JURUSAN" jika sudah ada
        if (! $existing && in_array(strtoupper($kode), ['M0000000', 'M000000'], true)) {
            $existing = (array) DB::table('master_jurusan')
                ->whereRaw('LOWER(nama_jurusan) = ?', ['non jurusan'])
                ->first();
        }

        if ($existing) {
            $update = [];
            if ($nama !== '' && strcasecmp($existing['nama_jurusan'] ?? '', $nama) !== 0) {
                $update['nama_jurusan'] = $nama;
            }
            if ($kode !== '' && strtoupper($existing['kode_jurusan'] ?? '') !== strtoupper($kode)) {
                $update['kode_jurusan'] = strtoupper(substr($kode, 0, 10));
            }
            if (! empty($update)) {
                DB::table('master_jurusan')->where('id_jurusan', $existing['id_jurusan'])->update($update);
            }

            return ['id' => (int) $existing['id_jurusan'], 'created' => false];
        }

        $kodeFinal = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $kode !== '' ? $kode : $nama) ?? '', 0, 10));
        if ($kodeFinal === '') {
            $kodeFinal = 'JRS';
        }

        DB::table('master_jurusan')->insert([
            'nama_jurusan' => $nama !== '' ? $nama : ('Jurusan '.$kode),
            'kode_jurusan' => $kodeFinal,
            'status' => 1,
            'deletable' => 1,
        ]);

        return ['id' => (int) (int) DB::getPdo()->lastInsertId(), 'created' => true];
    }

    /**
     * Simpan/update wali kelas pada tabel jabatan_guru (id_jabatan=4 "Walikelas").
     * Mempertahankan mapel_kelas & ekstra_kelas yang sudah ada.
     */
    protected function upsertWaliKelas(int $idGuru, int $idKelas, int $idTp, int $idSmt): void
    {
        if (! $idGuru || ! $idKelas || ! Schema::hasTable('jabatan_guru')) {
            return;
        }

        try {
            $model = new JabatanGuruModel;

            // Satu kelas satu wali: lepas wali lama pada kelas ini lebih dulu.
            $model->releaseWaliKelas($idTp, $idSmt, $idKelas, $idGuru);

            $model->upsert($idGuru, $idTp, $idSmt, [
                'id_kelas' => $idKelas,
                'id_jabatan' => 4,
            ]);

            // Samakan sumber kedua (master_kelas.guru_id) agar wali tidak
            // berbeda antara jabatan_guru dan data kelas.
            $model->syncWaliToMasterKelas($idGuru, $idTp, $idSmt, $idKelas);
        } catch (\Throwable $e) {
            Log::error('upsertWaliKelas Error: '.$e->getMessage());
        }
    }

    /**
     * Normalisasi nama kelas agar Dapodik ("X-1") cocok dengan master_kelas lokal ("X 1").
     */
    protected function normalizeKelasName(string $name): string
    {
        $name = strtoupper(trim($name));
        $name = str_replace(['-', '_', '.', '/'], ' ', $name);
        $name = preg_replace('/\s+/', ' ', $name);

        return trim((string) $name);
    }

    /**
     * Ambil id_tp & id_smt yang sedang aktif (kolom active, bukan status).
     * 0 berarti tidak ada yang aktif: pemanggil wajib menolak, bukan menulis
     * ke tahun/semester pertama diam-diam.
     *
     * @return array{0: int, 1: int}
     */
    protected function getActiveTpSmt(): array
    {
        $tp = 0;
        $smt = 0;

        if (Schema::hasTable('master_tp') && Schema::hasColumn('master_tp', 'active')) {
            $row = (array) DB::table('master_tp')->where('active', '1')->first();
            if ($row && ! empty($row['id_tp'])) {
                $tp = (int) $row['id_tp'];
            }
        }

        if (Schema::hasTable('master_smt') && Schema::hasColumn('master_smt', 'active')) {
            $row = (array) DB::table('master_smt')->where('active', '1')->first();
            if ($row && ! empty($row['id_smt'])) {
                $smt = (int) $row['id_smt'];
            }
        }

        return [$tp, $smt];
    }

    /**
     * Perbarui kolom last_sync_at pada tabel dapodik_settings.
     */
    protected function markLastSync(): void
    {
        if ($this->stempelDitangguhkan) {
            return;
        }

        if (Schema::hasTable('dapodik_settings')) {
            try {
                DB::table('dapodik_settings')->where('id', '>', 0)->update([
                    'last_sync_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                Log::error('markLastSync Dapodik Error: '.$e->getMessage());
            }
        }
    }

    /**
     * Generate UUID v4 sederhana untuk kolom uid.
     */
    protected function generateUid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0x0FFF) | 0x4000,
            mt_rand(0, 0x3FFF) | 0x8000,
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF)
        );
    }

    /**
     * Generate id_kelas_siswa (tabel tidak memakai auto_increment).
     */
    protected function generateKelasSiswaId(): int
    {
        return DB::transaction(function () {
            // Lock baris dengan id_kelas_siswa tertinggi agar dua proses sync
            // yang berjalan bersamaan tidak menghasilkan ID duplikat (race condition).
            $row = (array) DB::table('kelas_siswa')
                ->orderBy('id_kelas_siswa', 'desc')
                ->limit(1)
                ->lockForUpdate()
                ->first();

            return (int) ($row['id_kelas_siswa'] ?? 0) + 1;
        });
    }

    /**
     * Upsert pemetaan siswa → kelas pada TP/SMT tertentu di tabel kelas_siswa.
     */
    protected function upsertKelasSiswa(int $idSiswa, int $idKelas, int $idTp, int $idSmt): void
    {
        if (! $idSiswa || ! $idKelas || ! Schema::hasTable('kelas_siswa')) {
            return;
        }

        try {
            $existing = (array) DB::table('kelas_siswa')
                ->where('id_siswa', $idSiswa)
                ->where('id_tp', $idTp)
                ->where('id_smt', $idSmt)
                ->first();

            if ($existing) {
                if ((int) $existing['id_kelas'] !== $idKelas) {
                    DB::table('kelas_siswa')->where('id_kelas_siswa', $existing['id_kelas_siswa'])->update(['id_kelas' => $idKelas]);
                }

                return;
            }

            DB::table('kelas_siswa')->insert([
                'id_kelas_siswa' => $this->generateKelasSiswaId(),
                'id_tp' => $idTp,
                'id_smt' => $idSmt,
                'id_siswa' => $idSiswa,
                'id_kelas' => $idKelas,
            ]);
        } catch (\Throwable $e) {
            Log::error('upsertKelasSiswa Error: '.$e->getMessage());
        }
    }

    // ── HELPER LOG ──────────────────────────────────────────────────────────

    protected function writeLog(string $entitas, string $metode, string $status, int $processed, int $added, int $updated, string $keterangan, ?int $userId = null): void
    {
        if (! Schema::hasTable('dapodik_log')) {
            return;
        }

        try {
            $tersimpan = DB::table('dapodik_log')->insert([
                'entitas' => $entitas,
                'metode' => $metode,
                'status' => $status,
                'total_diperoses' => $processed,
                'total_ditambah' => $added,
                'total_diperbarui' => $updated,
                'keterangan' => $keterangan,
                'created_by' => $userId,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if ($tersimpan === false) {
                // Kolom yang tidak cocok (mis. tabel lama) membuat ENUM menolak
                // nilai; tanpa catatan ini riwayat hilang tanpa jejak.
                Log::error('[DapodikSync] writeLog '.$entitas.'/'.$status.' gagal.');
            }
        } catch (\Throwable $e) {
            Log::error('writeLog Dapodik Error: '.$e->getMessage());
        }
    }

    /**
     * Parsing & standaridasi data Agama dari Dapodik (sesuai referensi resmi Kemendikbud Dapodik)
     *
     * @param  array<string, mixed>  $item
     */
    private function parseAgama(array $item): string
    {
        $val = trim(self::strVal($item['agama_id_str'] ?? $item['agama'] ?? $item['nama_agama'] ?? $item['agama_id'] ?? ''));

        // Standar ID Referensi Web Service Dapodik Kemendikbud
        $map = [
            '1' => 'Islam',
            '2' => 'Kristen',
            '3' => 'Katolik',
            '4' => 'Hindu',
            '5' => 'Buddha',
            '6' => 'Khonghucu',
            '7' => 'Kepercayaan thd Tuhan YME',
            '99' => 'Lainnya',
        ];

        if (isset($map[$val])) {
            return $map[$val];
        }

        if (empty($val)) {
            return '';
        }

        $lower = strtolower($val);
        if (str_contains($lower, 'islam')) {
            return 'Islam';
        }
        if (str_contains($lower, 'kristen') || str_contains($lower, 'protestan')) {
            return 'Kristen';
        }
        if (str_contains($lower, 'katolik') || str_contains($lower, 'katholik')) {
            return 'Katolik';
        }
        if (str_contains($lower, 'hindu')) {
            return 'Hindu';
        }
        if (str_contains($lower, 'buddha') || str_contains($lower, 'budha')) {
            return 'Buddha';
        }
        if (str_contains($lower, 'khonghucu') || str_contains($lower, 'konghucu')) {
            return 'Khonghucu';
        }
        if (str_contains($lower, 'kepercayaan')) {
            return 'Kepercayaan thd Tuhan YME';
        }

        return mb_substr($val, 0, 50);
    }

    /**
     * Normalisasi nama mata pelajaran untuk deteksi duplikasi fuzzy
     */
    private function normalizeMapelKey(string $name): string
    {
        $clean = strtolower(trim($name));
        $clean = preg_replace('/\([^)]*\)/', '', $clean) ?? '';
        $clean = preg_replace('/[^a-z0-9]/', '', $clean) ?? '';

        $synonyms = [
            'pendidikanagama' => 'agama',
            'danbudipekerti' => '',
            'danbudi' => '',
            'danolahraga' => '',
            'dankesehatan' => '',
            'olahraga' => 'jasmani',
            'olah' => '',
            'raga' => '',
            'kewarganegaraan' => '',
        ];

        foreach ($synonyms as $find => $rep) {
            $clean = str_replace($find, $rep, $clean);
        }

        return $clean;
    }

    // ── SYNC PEMBELAJARAN ───────────────────────────────────────────────────

    /** @return array{status: bool, message: string, processed: int, added: int, updated: int} */
    public function syncPembelajaranFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $response = $client->getPembelajaran();
        if (! $response['status'] || empty($response['data'])) {
            $msg = 'Versi Web Service Dapodik lokal di sekolah Anda belum menyediakan rincian jam mengajar. Penugasan mata pelajaran per kelas dapat dikelola secara mandiri pada menu Penugasan Guru.';
            $this->writeLog('pembelajaran', 'api', 'sukses', 0, 0, 0, $msg, $userId);

            return ['status' => true, 'message' => $msg, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        $items = is_array($response['data']) ? $response['data'] : [];
        if (isset($items['rows']) && is_array($items['rows'])) {
            $items = $items['rows'];
        }

        return $this->processPembelajaranItems($items, 'api', $userId);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array{status: bool, message: string, processed: int, added: int, updated: int}
     */
    public function processPembelajaranItems(array $items, string $source = 'api', ?int $userId = null): array
    {
        $processed = count($items);
        $updated = 0;
        $gagal = 0;

        // Penugasan guru selalu per tahun pelajaran & semester aktif.
        [$idTp, $idSmt] = $this->getActiveTpSmt();
        if ($idTp <= 0 || $idSmt <= 0) {
            $pesan = 'Sinkronisasi pembelajaran ditolak: tahun pelajaran atau semester aktif belum ditetapkan.';
            $this->writeLog('pembelajaran', $source, 'gagal', $processed, 0, 0, $pesan, $userId);

            return ['status' => false, 'message' => $pesan, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        $assignments = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $ptkId = self::strVal($item['ptk_id'] ?? $item['ptk_terdaftar_id'] ?? null);
            if (! $ptkId) {
                continue;
            }

            $mapelId = $item['mata_pelajaran_id'] ?? null;
            $rombelId = $item['rombongan_belajar_id'] ?? null;

            if (! $mapelId || ! $rombelId) {
                continue;
            }

            $mapelRow = DB::table('master_mapel')->where('dapo_id', $mapelId)->first();
            $kelasRow = DB::table('master_kelas')->where('dapo_id', $rombelId)->first();

            if ($mapelRow && $kelasRow) {
                if (! isset($assignments[$ptkId])) {
                    $assignments[$ptkId] = [];
                }
                $assignments[$ptkId][] = [
                    'id_mapel' => $mapelRow->id_mapel,
                    'id_kelas' => $kelasRow->id_kelas,
                ];
            }
        }

        foreach ($assignments as $ptkId => $list) {
            $guru = DB::table('master_guru')->where('dapo_id', $ptkId)->orWhere('ptk_id', $ptkId)->first();
            if ($guru) {
                $groupedMapel = [];
                foreach ($list as $assign) {
                    $mId = $assign['id_mapel'];
                    $kId = $assign['id_kelas'];
                    if (! isset($groupedMapel[$mId])) {
                        $groupedMapel[$mId] = [
                            'id_mapel' => $mId,
                            'kelas_mapel' => [],
                        ];
                    }
                    $groupedMapel[$mId]['kelas_mapel'][] = ['kelas' => $kId];
                }

                $jsonMapelKelas = json_encode(array_values($groupedMapel));

                // Simpan mapel_kelas ke jabatan_guru (sesuai struktur sistem)
                if (Schema::hasTable('jabatan_guru')) {
                    (new JabatanGuruModel)->upsert(
                        (int) $guru->id_guru,
                        (int) $idTp,
                        (int) $idSmt,
                        ['mapel_kelas' => $jsonMapelKelas]
                    );
                }
                if (Schema::hasColumn('master_guru', 'mapel_kelas')) {
                    DB::table('master_guru')->where('id_guru', $guru->id_guru)->update([
                        'mapel_kelas' => $jsonMapelKelas,
                    ]);
                }
                $updated++;
            }
        }

        $this->writeLog('pembelajaran', $source, 'sukses', $processed, 0, $updated, "Data pembelajaran diselaraskan ke {$updated} guru.", $userId);

        return ['status' => true, 'message' => "{$updated} guru berhasil diselaraskan penugasan pengampunya.", 'processed' => $processed, 'added' => 0, 'updated' => $updated];
    }

    // ── SYNC RUANG / SARPRAS ────────────────────────────────────────────────

    /** @return array{status: bool, message: string, processed: int, added: int, updated: int} */
    public function syncRuangFromApi(DapodikClient $client, ?int $userId = null): array
    {
        $response = $client->getRuang();
        if (! $response['status'] || empty($response['data'])) {
            $response = $client->getSarpras();
        }

        if (! $response['status'] || empty($response['data'])) {
            $msg = 'Versi Web Service Dapodik lokal di sekolah Anda belum menyediakan rincian sarpras ruang (dilewati).';
            $this->writeLog('ruang', 'api', 'sukses', 0, 0, 0, $msg, $userId);

            return ['status' => true, 'message' => $msg, 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        $items = is_array($response['data']) ? $response['data'] : [];
        if (isset($items['rows']) && is_array($items['rows'])) {
            $items = $items['rows'];
        }

        return $this->processRuangItems($items, 'api', $userId);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array{status: bool, message: string, processed: int, added: int, updated: int}
     */
    public function processRuangItems(array $items, string $source = 'api', ?int $userId = null): array
    {
        $processed = count($items);
        $added = 0;
        $updated = 0;

        if (! Schema::hasTable('cbt_ruang')) {
            return ['status' => true, 'message' => 'Ruang tidak digunakan (dilewati).', 'processed' => 0, 'added' => 0, 'updated' => 0];
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $ruangId = $item['ruang_id'] ?? $item['id_ruang'] ?? $item['prasarana_id'] ?? null;
            $namaRuang = self::strVal($item['nama_ruang'] ?? $item['nama'] ?? null);
            $kodeRuang = $item['kode_ruang'] ?? substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $namaRuang) ?? ''), 0, 10);

            if (empty($namaRuang)) {
                continue;
            }

            $existing = null;
            if (! empty($ruangId)) {
                $existing = DB::table('cbt_ruang')->where('sync_uuid', $ruangId)->first();
            }
            if (! $existing) {
                $existing = DB::table('cbt_ruang')->whereRaw('LOWER(nama_ruang) = ?', [strtolower($namaRuang)])->first();
            }

            $payload = [
                'nama_ruang' => $namaRuang,
                'kode_ruang' => $kodeRuang ?: 'RUANG',
                'sync_uuid' => $ruangId ?: null,
                'sync_status' => 'synced',
                'sync_at' => date('Y-m-d H:i:s'),
                'sync_origin' => 'pusat',
            ];

            if ($existing) {
                DB::table('cbt_ruang')->where('id_ruang', $existing->id_ruang)->update($payload);
                $updated++;
            } else {
                DB::table('cbt_ruang')->insert($payload);
                $added++;
            }
        }

        $this->writeLog('ruang', $source, 'sukses', $processed, $added, $updated, "Data ruang diselaraskan ({$added} baru, {$updated} diperbarui).", $userId);

        return ['status' => true, 'message' => "{$processed} ruang diproses ({$added} baru, {$updated} diperbarui).", 'processed' => $processed, 'added' => $added, 'updated' => $updated];
    }

    protected function cleanTeacherName(string $name): string
    {
        // Remove leading titles like Drs. / Dra. / H. / Hj.
        $name = preg_replace('/^(drs|dra|h|hj)\.?\s+/i', '', $name) ?? '';
        // Remove trailing degrees after comma, e.g. ", S.Pd.,Gr" or ", S.IP" or ", SE"
        $name = preg_replace('/,\s*(s\.?\w+|m\.?\w+|a\.?md|se|st|gr)\.?.*/i', '', $name) ?? '';
        // Remove standalone degree tokens
        $name = preg_replace('/\b(s\.?pd|s\.?ip|s\.?e|s\.?t|s\.?kom|s\.?ag|s\.?si|m\.?pd|m\.?si|m\.?m|a\.?md|gr)\b/i', '', $name) ?? '';
        // Remove non-alphanumeric except spaces
        $name = preg_replace('/[^a-zA-Z0-9\s]/', '', $name) ?? '';

        return strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? ''));
    }

    /**
     * Kunci pembanding nama: sama untuk baris di database dan payload Dapodik,
     * sehingga "Hj. Siti, S.Pd." dan "SITI" dianggap pola yang sama.
     */
    protected function kunciNama(string $nama): string
    {
        return $this->cleanTeacherName($nama);
    }

    /**
     * Indeks nama -> baris master yang BELUM bertaut (tanpa dapo_id/ptk_id/NISN
     * dan identitas resmi lain). Nama yang muncul dua kali ditandai null agar
     * tidak pernah ditautkan otomatis.
     *
     * @param  list<string>  $kolomIdentitas
     * @param  list<string>  $kolomLain
     * @return array<string, array<string, mixed>|null>
     */
    protected function indeksNamaUnlinked(string $tabel, string $kolomPk, string $kolomNama, array $kolomIdentitas, array $kolomLain = []): array
    {
        $indeks = [];
        if (! Schema::hasTable($tabel)) {
            return $indeks;
        }

        $kolom = array_merge([$kolomPk, $kolomNama], $kolomIdentitas, $kolomLain);
        $kolom = array_values(array_unique(array_filter(
            $kolom,
            fn ($k) => Schema::hasColumn($tabel, $k)
        )));
        if ($kolom === []) {
            return $indeks;
        }

        $rows = DB::table($tabel)->select($kolom)->get()->map(fn ($r) => (array) $r)->all();
        foreach ($rows as $baris) {
            foreach ($kolomIdentitas as $k) {
                if ($k === $kolomNama || ! Schema::hasColumn($tabel, $k)) {
                    continue;
                }
                if (trim(self::strVal($baris[$k] ?? '')) !== '') {
                    continue 2; // baris sudah punya identitas resmi
                }
            }

            $kunci = $this->kunciNama(self::strVal($baris[$kolomNama] ?? ''));
            if ($kunci === '') {
                continue;
            }
            $indeks[$kunci] = array_key_exists($kunci, $indeks) ? null : $baris;
        }

        return $indeks;
    }

    /**
     * Kandidat baris lama dari indeks nama.
     * Mengembalikan array baris, null bila tidak ada kandidat (boleh insert
     * baru), atau false bila nama dipakai lebih dari satu baris — pemanggil
     * WAJIB melewati item itu, bukan menimpa orang lain.
     *
     * @param  array<string, array<string, mixed>|null>  $indeks
     * @param  array<int, string>  $pesanGagal
     * @return array<string, mixed>|false|null
     */
    protected function cariLewatNama(array $indeks, string $nama, string $label, int &$gagal, array &$pesanGagal)
    {
        $kunci = $this->kunciNama($nama);
        if ($kunci === '' || ! array_key_exists($kunci, $indeks)) {
            return null;
        }
        if ($indeks[$kunci] === null) {
            $gagal++;
            $pesanGagal[] = $label.': nama dipakai lebih dari satu baris, tidak ditautkan otomatis';

            return false;
        }

        return $indeks[$kunci];
    }
}

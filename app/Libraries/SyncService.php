<?php

namespace App\Libraries;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * SyncService - Library untuk sinkronisasi data absensi by ikasmedia
 *
 * Mode 1 Sekolah:
 * - PULL: Mengambil data dari server pusat ke lokal
 * - PUSH: Mengirim hasil ujian dari lokal ke pusat
 *
 *   - Akses database memakai DB/Schema facade
 *   - Konfigurasi ada di config/sync.php (env SYNC_*), prioritas tetap:
 *     tabel sync_settings dulu, lalu config file
 *   - HTTP request memakai Illuminate\Support\Facades\Http
 *     (verifikasi TLS sengaja dimatikan karena server pusat memakai
 *     sertifikat self-signed di jaringan sekolah)
 *   - Path publik memakai public_path()
 *   - Tabel sync_jobs dibuat lewat Schema::create()
 * Tidak ada endpoint/kredensial yang dikarang; URL & API key dari
 * pengaturan sekolah.
 */
class SyncService
{
    /** @var array<string, mixed> */
    protected array $dbSettings = [];

    protected string $jobTable = 'sync_jobs';

    public function __construct()
    {
        // Load settings from database
        $this->loadDbSettings();
    }

    private static function strVal(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private static function intVal(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }

    /** @return array<string, mixed> */
    private static function strKeyArray(mixed $v): array
    {
        if (! is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $k => $val) {
            $out[self::strVal($k)] = $val;
        }

        return $out;
    }

    /**
     * Load settings from database
     */
    protected function loadDbSettings(): void
    {
        try {
            if (Schema::hasTable('sync_settings')) {
                $rows = DB::table('sync_settings')->get();
                foreach ($rows as $row) {
                    $this->dbSettings[$row->setting_key] = $row->setting_value;
                }
            }
        } catch (\Exception $e) {
            // Table doesn't exist, use file config
        }
    }

    /**
     * Get setting value (database first, then config file)
     */
    protected function getSetting(string $key, mixed $default = null): mixed
    {
        // Check database settings first
        if (isset($this->dbSettings[$key])) {
            return $this->dbSettings[$key];
        }

        // Fallback to config file (config/sync.php)
        return config('sync.'.$key, $default);
    }

    public function isPusat(): bool
    {
        return $this->getSetting('server_mode', 'lokal') === 'pusat';
    }

    public function isLokal(): bool
    {
        return $this->getSetting('server_mode', 'lokal') === 'lokal';
    }

    protected function getBaseUrl(): string
    {
        return rtrim(self::strVal($this->getSetting('pusat_url', '')), '/');
    }

    /** @return array<string, string> */
    protected function getHeaders(): array
    {
        return [
            'Authorization' => 'Bearer '.self::strVal($this->getSetting('api_key', '')),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    /**
     * HTTP client dengan header + timeout dari setting.
     */
    protected function http(): PendingRequest
    {
        return Http::withHeaders($this->getHeaders())
            ->withOptions(['verify' => false])
            ->timeout(self::intVal($this->getSetting('timeout', 60)));
    }

    // =========================================
    // PULL: Pusat → Lokal
    // =========================================

    /**
     * Pull semua jadwal dari pusat
     *
     * @return array<string, mixed>
     */
    public function pullJadwal(int $tpId, int $smtId): array
    {
        if (! $this->isLokal()) {
            return ['success' => false, 'message' => 'Hanya server lokal yang bisa pull data'];
        }

        try {
            $response = $this->requestWithRetry(
                fn () => $this->http()->get($this->getBaseUrl().'/api/sync/jadwal', ['tp_id' => $tpId, 'smt_id' => $smtId]),
                'pull_jadwal'
            );

            $data = $response->json();
            if (! is_array($data)) {
                $data = [];
            }
            if (! ($data['success'] ?? false)) {
                throw new \Exception(self::strVal($data['message'] ?? null) ?: 'Unknown error');
            }

            $inserted = 0;
            $updated = 0;

            foreach ((is_array($data['jadwal'] ?? null) ? $data['jadwal'] : []) as $jadwal) {
                $result = $this->upsert('cbt_jadwal', self::strKeyArray($jadwal), 'id_jadwal');
                if ($result === 'insert') {
                    $inserted++;
                }
                if ($result === 'update') {
                    $updated++;
                }
            }

            $this->logSync('pull_jadwal', ['inserted' => $inserted, 'updated' => $updated]);

            return [
                'success' => true,
                'message' => "Sync jadwal: {$inserted} baru, {$updated} diperbarui",
                'inserted' => $inserted,
                'updated' => $updated,
            ];
        } catch (\Exception $e) {
            $this->logSync('pull_jadwal_error', ['error' => $e->getMessage()]);

            return ['success' => false, 'message' => 'Sinkronisasi gagal — periksa log aplikasi.'];
        }
    }

    /**
     * Pull bank soal beserta soal-soalnya
     *
     * @return array<string, mixed>
     */
    public function pullBankSoal(int $bankId): array
    {
        if (! $this->isLokal()) {
            return ['success' => false, 'message' => 'Hanya server lokal yang bisa pull data'];
        }

        try {
            $response = $this->requestWithRetry(
                fn () => $this->http()->get($this->getBaseUrl()."/api/sync/bank-soal/{$bankId}"),
                'pull_bank_soal'
            );

            $data = $response->json();
            if (! is_array($data)) {
                $data = [];
            }
            if (! ($data['success'] ?? false)) {
                throw new \Exception(self::strVal($data['message'] ?? null) ?: 'Unknown error');
            }

            // Insert bank soal
            if ($data['bank_soal'] ?? null) {
                $this->upsert('cbt_bank_soal', self::strKeyArray($data['bank_soal']), 'id_bank');
            }

            // Insert soal
            $soalCount = 0;
            foreach ((is_array($data['soal'] ?? null) ? $data['soal'] : []) as $soal) {
                $this->upsert('cbt_soal', self::strKeyArray($soal), 'id_soal');
                $soalCount++;
            }

            // Download files
            $filesCount = 0;
            foreach ((is_array($data['files'] ?? null) ? $data['files'] : []) as $file) {
                if ($this->downloadFile(self::strKeyArray($file))) {
                    $filesCount++;
                }
            }

            $this->logSync('pull_bank_soal', ['bank_id' => $bankId, 'soal' => $soalCount, 'files' => $filesCount]);

            return [
                'success' => true,
                'message' => "Sync bank soal: {$soalCount} soal, {$filesCount} file",
            ];
        } catch (\Exception $e) {
            $this->logSync('pull_bank_soal_error', ['error' => $e->getMessage()]);

            return ['success' => false, 'message' => 'Sinkronisasi gagal — periksa log aplikasi.'];
        }
    }

    /**
     * Pull data siswa
     *
     * @param  array<array-key, mixed>  $kelasIds
     * @return array<string, mixed>
     */
    public function pullSiswa(array $kelasIds, int $tpId, int $smtId): array
    {
        if (! $this->isLokal()) {
            return ['success' => false, 'message' => 'Hanya server lokal yang bisa pull data'];
        }

        try {
            $kelasIds = array_values(array_filter(array_map(static fn ($v): int => self::intVal($v), $kelasIds)));
            $batchSize = max(1, self::intVal($this->getSetting('batch_size', 100)));
            $chunks = array_chunk($kelasIds, $batchSize);

            $totalCount = 0;
            foreach ($chunks as $chunk) {
                $response = $this->requestWithRetry(
                    fn () => $this->http()->post($this->getBaseUrl().'/api/sync/siswa', ['kelas_ids' => $chunk, 'tp_id' => $tpId, 'smt_id' => $smtId]),
                    'pull_siswa'
                );

                $data = $response->json();
                if (! is_array($data)) {
                    $data = [];
                }
                if (! ($data['success'] ?? false)) {
                    throw new \Exception(self::strVal($data['message'] ?? null) ?: 'Unknown error');
                }

                $totalCount += $this->storeSiswaPayload($data);
            }

            $this->logSync('pull_siswa', ['count' => $totalCount, 'chunks' => count($chunks)]);

            return [
                'success' => true,
                'message' => "Sync {$totalCount} siswa",
                'count' => $totalCount,
            ];
        } catch (\Exception $e) {
            $this->logSync('pull_siswa_error', ['error' => $e->getMessage()]);

            return ['success' => false, 'message' => 'Sinkronisasi gagal — periksa log aplikasi.'];
        }
    }

    /**
     * Pull sesi siswa (alokasi ruang/sesi)
     *
     * @return array<string, mixed>
     */
    public function pullSesiSiswa(int $tpId, int $smtId): array
    {
        if (! $this->isLokal()) {
            return ['success' => false, 'message' => 'Hanya server lokal yang bisa pull data'];
        }

        try {
            $response = $this->requestWithRetry(
                fn () => $this->http()->get($this->getBaseUrl().'/api/sync/sesi-siswa', ['tp_id' => $tpId, 'smt_id' => $smtId]),
                'pull_sesi_siswa'
            );

            $data = $response->json();
            if (! is_array($data)) {
                $data = [];
            }
            if (! ($data['success'] ?? false)) {
                throw new \Exception(self::strVal($data['message'] ?? null) ?: 'Unknown error');
            }

            // Sync ruang
            foreach ((is_array($data['ruang'] ?? null) ? $data['ruang'] : []) as $r) {
                $this->upsert('cbt_ruang', self::strKeyArray($r), 'id_ruang');
            }

            // Sync sesi
            foreach ((is_array($data['sesi'] ?? null) ? $data['sesi'] : []) as $s) {
                $this->upsert('cbt_sesi', self::strKeyArray($s), 'id_sesi');
            }

            // Sync sesi_siswa
            $count = 0;
            foreach ((is_array($data['sesi_siswa'] ?? null) ? $data['sesi_siswa'] : []) as $ss) {
                $this->upsert('cbt_sesi_siswa', self::strKeyArray($ss), 'id');
                $count++;
            }

            $this->logSync('pull_sesi_siswa', ['count' => $count]);

            return ['success' => true, 'message' => "Sync {$count} alokasi sesi siswa"];
        } catch (\Exception $e) {
            $this->logSync('pull_sesi_siswa_error', ['error' => $e->getMessage()]);

            return ['success' => false, 'message' => 'Sinkronisasi gagal — periksa log aplikasi.'];
        }
    }

    // =========================================
    // PUSH: Lokal → Pusat
    // =========================================

    /**
     * Push hasil ujian ke pusat
     *
     * @return array<string, mixed>
     */
    public function pushHasilUjian(int $jadwalId): array
    {
        if (! $this->isLokal()) {
            return ['success' => false, 'message' => 'Hanya server lokal yang bisa push data'];
        }

        try {
            // Collect data
            $cbtSiswa = DB::table('cbt_siswa')
                ->where('id_jadwal', $jadwalId)
                ->get()->all();

            if (empty($cbtSiswa)) {
                return ['success' => false, 'message' => 'Tidak ada data siswa untuk jadwal ini'];
            }

            $siswaIds = array_column($cbtSiswa, 'id_siswa');

            $cbtJawaban = DB::table('cbt_jawaban')
                ->where('id_jadwal', $jadwalId)
                ->whereIn('id_siswa', $siswaIds)
                ->get()->all();

            $cbtNilai = DB::table('cbt_nilai')
                ->where('id_jadwal', $jadwalId)
                ->whereIn('id_siswa', $siswaIds)
                ->get()->all();

            // Send to pusat
            $response = $this->requestWithRetry(
                fn () => $this->http()->post($this->getBaseUrl().'/api/sync/hasil', [
                    'jadwal_id' => $jadwalId,
                    'cbt_siswa' => $cbtSiswa,
                    'cbt_jawaban' => $cbtJawaban,
                    'cbt_nilai' => $cbtNilai,
                    'synced_at' => date('Y-m-d H:i:s'),
                ]),
                'push_hasil'
            );

            $data = $response->json();
            if (! is_array($data)) {
                $data = [];
            }
            if (! ($data['success'] ?? false)) {
                throw new \Exception(self::strVal($data['message'] ?? null) ?: 'Unknown error');
            }

            // Mark as synced
            DB::table('cbt_jadwal')
                ->where('id_jadwal', $jadwalId)
                ->update(['synced' => 1, 'synced_at' => date('Y-m-d H:i:s')]);

            $this->logSync('push_hasil', [
                'jadwal_id' => $jadwalId,
                'siswa' => count($cbtSiswa),
                'jawaban' => count($cbtJawaban),
            ]);

            return [
                'success' => true,
                'message' => 'Berhasil mengirim hasil '.count($cbtSiswa).' siswa ke pusat',
            ];
        } catch (\Exception $e) {
            $this->logSync('push_hasil_error', ['error' => $e->getMessage()]);

            return ['success' => false, 'message' => 'Sinkronisasi gagal — periksa log aplikasi.'];
        }
    }

    // =========================================
    // Helper Methods
    // =========================================

    /**
     * Generic upsert
     *
     * @param  array<string, mixed>  $data
     */
    protected function upsert(string $table, array $data, string $primaryKey): string
    {
        $existing = DB::table($table)
            ->where($primaryKey, $data[$primaryKey] ?? null)
            ->first();

        if ($existing) {
            DB::table($table)
                ->where($primaryKey, $data[$primaryKey])
                ->update($data);

            return 'update';
        } else {
            DB::table($table)->insert($data);

            return 'insert';
        }
    }

    /**
     * Download file from pusat
     *
     * @param  array<string, mixed>  $fileInfo
     */
    protected function downloadFile(array $fileInfo): bool
    {
        try {
            $localPath = public_path(self::strVal($fileInfo['path'] ?? null));
            $dir = dirname($localPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            $response = $this->requestWithRetry(
                fn () => Http::withHeaders($this->getHeaders())->get(self::strVal($fileInfo['url'] ?? null)),
                'download_file'
            );
            file_put_contents($localPath, $response->body());

            if ((bool) $this->getSetting('enable_checksum', true) && ! empty($fileInfo['checksum'])) {
                $calculated = hash_file('sha256', $localPath) ?: '';
                if (! hash_equals(self::strVal($fileInfo['checksum']), $calculated)) {
                    @unlink($localPath);
                    throw new \RuntimeException('Checksum mismatch for file '.self::strVal($fileInfo['path'] ?? null));
                }
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Download file failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Log sync activity
     *
     * @param  array<string, mixed>  $data
     */
    protected function logSync(string $action, array $data): void
    {
        if (! (bool) $this->getSetting('enable_logging', true)) {
            return;
        }

        try {
            DB::table('sync_log')->insert([
                'action' => $action,
                'data' => json_encode($data),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Exception $e) {
            Log::info("[SYNC] {$action}: ".json_encode($data));
        }
    }

    /**
     * Request helper with retry + exponential backoff.
     * Callback mengembalikan Illuminate\Http\Client\Response; HTTP error
     * (4xx/5xx) dilempar sebagai exception oleh ->throw() di dalam callback
     * pemanggil bila diperlukan — di sini koneksi gagal saja sudah cukup
     * memicu retry karena Http facade melempar ConnectionException.
     */
    protected function requestWithRetry(callable $callback, string $action): Response
    {
        $maxAttempts = max(1, self::intVal($this->getSetting('retry_attempts', 3)));
        $attempt = 0;
        $delay = 1;

        while (true) {
            try {
                return $callback();
            } catch (Throwable $e) {
                $attempt++;
                if ($attempt >= $maxAttempts) {
                    throw $e;
                }

                $this->logSync($action.'_retry', [
                    'attempt' => $attempt,
                    'max' => $maxAttempts,
                    'error' => $e->getMessage(),
                ]);

                sleep($delay);
                $delay = min($delay * 2, 30);
            }
        }
    }

    /**
     * Store siswa payload into database
     *
     * @param  array<string, mixed>  $data
     */
    protected function storeSiswaPayload(array $data): int
    {
        $siswaCount = 0;
        $siswaList = [];
        foreach ((is_array($data['siswa'] ?? null) ? $data['siswa'] : []) as $siswa) {
            if (! is_array($siswa)) {
                continue;
            }
            $siswaRow = [];
            foreach ($siswa as $sk => $sv) {
                $siswaRow[self::strVal($sk)] = $sv;
            }
            $siswaList[] = $siswaRow;
        }
        foreach ($siswaList as $siswa) {
            $this->upsert('master_siswa', $siswa, 'id_siswa');
            $siswaCount++;
        }

        $ksList = [];
        foreach ((is_array($data['kelas_siswa'] ?? null) ? $data['kelas_siswa'] : []) as $ks) {
            if (! is_array($ks)) {
                continue;
            }
            $ksRow = [];
            foreach ($ks as $kk => $kv) {
                $ksRow[self::strVal($kk)] = $kv;
            }
            $ksList[] = $ksRow;
        }
        foreach ($ksList as $ks) {
            $existing = DB::table('kelas_siswa')
                ->where('id_siswa', self::intVal($ks['id_siswa'] ?? 0))
                ->where('id_kelas', self::intVal($ks['id_kelas'] ?? 0))
                ->where('id_tp', self::intVal($ks['id_tp'] ?? 0))
                ->where('id_smt', self::intVal($ks['id_smt'] ?? 0))
                ->first();
            if (! $existing) {
                DB::table('kelas_siswa')->insert($ks);
            }
        }

        return $siswaCount;
    }

    // =========================================
    // Queue Management
    // =========================================

    protected function ensureJobTable(): void
    {
        try {
            if (Schema::hasTable($this->jobTable)) {
                return;
            }

            Schema::create($this->jobTable, function ($table) {
                $table->increments('id');
                $table->string('type', 50);
                $table->json('payload');
                $table->string('status', 20)->default('pending');
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedInteger('max_attempts')->default(3);
                $table->text('last_error')->nullable();
                $table->text('result')->nullable();
                $table->dateTime('available_at')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'available_at'], 'status_available');
            });
        } catch (\Exception $e) {
            Log::error('Failed creating sync_jobs table: '.$e->getMessage());
        }
    }

    /** @param  array<string, mixed>  $payload */
    public function enqueueJob(string $type, array $payload, ?int $maxAttempts = null): int
    {
        $this->ensureJobTable();

        $maxAttempts = $maxAttempts ?? self::intVal($this->getSetting('retry_attempts', 3));
        $jobId = DB::table($this->jobTable)->insertGetId([
            'type' => $type,
            'payload' => json_encode($payload),
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => max(1, $maxAttempts),
            'available_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->logSync('enqueue_job', ['job_id' => $jobId, 'type' => $type]);

        return (int) $jobId;
    }

    public function getJob(int $jobId): ?\stdClass
    {
        $this->ensureJobTable();

        return DB::table($this->jobTable)->where('id', $jobId)->first();
    }

    /** @return array<int, \stdClass> */
    public function getRecentJobs(int $limit = 50): array
    {
        $this->ensureJobTable();

        return DB::table($this->jobTable)
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get()->all();
    }

    protected function fetchNextJob(): ?\stdClass
    {
        $this->ensureJobTable();
        $job = DB::table($this->jobTable)
            ->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('available_at')
                    ->orWhere('available_at', '<=', date('Y-m-d H:i:s'));
            })
            ->orderBy('id', 'asc')
            ->first();

        if ($job) {
            DB::table($this->jobTable)
                ->where('id', $job->id)
                ->update([
                    'status' => 'processing',
                    'attempts' => self::intVal($job->attempts ?? 0) + 1,
                    'started_at' => date('Y-m-d H:i:s'),
                ]);
            $job->attempts = self::intVal($job->attempts ?? 0) + 1;
        }

        return $job;
    }

    /** @param  array<string, mixed>  $result */
    protected function finalizeJob(\stdClass $job, bool $success, array $result): void
    {
        $data = [
            'status' => $success ? 'completed' : 'failed',
            'result' => $success ? json_encode($result) : null,
            'last_error' => $success ? null : ($result['message'] ?? 'Unknown error'),
            'finished_at' => date('Y-m-d H:i:s'),
        ];

        if (! $success && $job->attempts < ($job->max_attempts ?? 1)) {
            $delay = min(pow(2, self::intVal($job->attempts ?? 0)), 60);
            $data['status'] = 'pending';
            $data['available_at'] = date('Y-m-d H:i:s', time() + $delay);
            $data['last_error'] = $result['message'] ?? 'Unknown error';
            unset($data['result']);
        }

        DB::table($this->jobTable)
            ->where('id', $job->id)
            ->update($data);
    }

    public function runWorker(bool $once = false, int $sleepSeconds = 5): void
    {
        do {
            $job = $this->fetchNextJob();

            if (! $job) {
                if ($once) {
                    return;
                }
                sleep($sleepSeconds);

                continue;
            }

            $result = $this->executeJob($job);
            $this->finalizeJob($job, (bool) ($result['success'] ?? false), $result);

            if ($once) {
                return;
            }
        } while (true);
    }

    /** @return array<string, mixed> */
    protected function executeJob(\stdClass $job): array
    {
        $payloadRaw = json_decode(self::strVal($job->payload ?? null), true);
        $payload = is_array($payloadRaw) ? $payloadRaw : [];

        switch ($job->type) {
            case 'pull_jadwal':
                return $this->pullJadwal(self::intVal($payload['tp_id'] ?? 0), self::intVal($payload['smt_id'] ?? 0));
            case 'pull_bank_soal':
                return $this->pullBankSoal(self::intVal($payload['bank_id'] ?? 0));
            case 'pull_siswa':
                return $this->pullSiswa(is_array($payload['kelas_ids'] ?? null) ? $payload['kelas_ids'] : [], self::intVal($payload['tp_id'] ?? 0), self::intVal($payload['smt_id'] ?? 0));
            case 'pull_sesi_siswa':
                return $this->pullSesiSiswa(self::intVal($payload['tp_id'] ?? 0), self::intVal($payload['smt_id'] ?? 0));
            case 'push_hasil':
                return $this->pushHasilUjian(self::intVal($payload['jadwal_id'] ?? 0));
            default:
                return ['success' => false, 'message' => 'Unknown job type: '.$job->type];
        }
    }

    /**
     * Get sync history
     *
     * @return array<int, \stdClass>
     */
    public function getSyncHistory(int $limit = 50): array
    {
        try {
            return DB::table('sync_log')
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get()->all();
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Test connection to pusat
     *
     * @return array<string, mixed>
     */
    public function testConnection(): array
    {
        $pusatUrl = $this->getSetting('pusat_url', '');
        if (empty($pusatUrl)) {
            return ['success' => false, 'message' => 'URL server pusat belum dikonfigurasi'];
        }

        try {
            $response = $this->requestWithRetry(
                fn () => $this->http()->get($this->getBaseUrl().'/api/sync/ping'),
                'test_connection'
            );

            $data = $response->json();
            if (! is_array($data)) {
                $data = [];
            }

            return [
                'success' => $data['success'] ?? false,
                'message' => $data['message'] ?? 'Connected',
                'server_time' => $data['server_time'] ?? null,
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Gagal terhubung — periksa log aplikasi.'];
        }
    }

    /**
     * Get pending jadwal to sync
     *
     * @return array<int, \stdClass>
     */
    public function getPendingJadwal(int $tpId, int $smtId): array
    {
        return DB::table('cbt_jadwal as a')
            ->select('a.*', 'b.bank_kode', 'm.nama_mapel')
            ->leftJoin('cbt_bank_soal as b', 'a.id_bank', '=', 'b.id_bank')
            ->leftJoin('master_mapel as m', 'b.bank_mapel_id', '=', 'm.id_mapel')
            ->where('a.id_tp', $tpId)
            ->where('a.id_smt', $smtId)
            ->where('a.status', '0')
            ->where(function ($q) {
                $q->whereNull('a.synced')->orWhere('a.synced', 0);
            })
            ->get()->all();
    }
}

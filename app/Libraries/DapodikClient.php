<?php

namespace App\Libraries;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * DapodikClient — HTTP REST API Client untuk Webservice Dapodik Local.
 *
 * Webservice Dapodik berjalan secara lokal pada aplikasi Dapodik sekolah (port default 5774/5773)
 * atau dimuka publik melalui reverse proxy server sekolah.
 *
 *   - Akses database memakai DB/Schema facade (tabel dapodik_settings)
 *   - HTTP request memakai Illuminate\Support\Facades\Http
 *   - Bila tabel dapodik_settings kosong/tidak ada, dipakai config/dapodik.php
 *     (env DAPODIK_SERVER_URL, DAPODIK_NPSN, DAPODIK_SECRET_TOKEN).
 * Tidak ada endpoint/kredensial yang dikarang; URL & token tetap dari
 * pengaturan sekolah.
 *
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
 */
class DapodikClient
{
    protected string $serverUrl;

    protected string $npsn;

    protected string $secretToken;

    protected int $timeout = 15;

    public function __construct(?string $serverUrl = null, ?string $npsn = null, ?string $secretToken = null)
    {
        $settings = [];
        try {
            if (Schema::hasTable('dapodik_settings')) {
                $row = DB::table('dapodik_settings')->first();
                $settings = $row ? (array) $row : [];
            }
        } catch (\Throwable $e) {
            Log::error('[DapodikClient] gagal membaca dapodik_settings: '.$e->getMessage());
        }

        $this->serverUrl = rtrim($serverUrl ?? ($settings['server_url'] ?? config('dapodik.server_url', 'http://localhost:5774')), '/');
        $this->npsn = $npsn ?? ($settings['npsn'] ?? config('dapodik.npsn', ''));
        $this->secretToken = $secretToken ?? ($settings['secret_token'] ?? config('dapodik.secret_token', ''));
    }

    /**
     * Test koneksi HTTP ke server Dapodik Web Service.
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function testConnection(): array
    {
        if (empty($this->serverUrl)) {
            return [
                'status' => false,
                'message' => 'URL Server Dapodik belum dikonfigurasi.',
            ];
        }

        $result = $this->request('/WebService/getSekolah');

        if ($result['status']) {
            return [
                'status' => true,
                'message' => 'Koneksi ke Web Service Dapodik berhasil!',
                'code' => 200,
            ];
        }

        return [
            'status' => false,
            'message' => $result['message'],
            'code' => $result['code'] ?? 500,
        ];
    }

    /**
     * Fetch Data Sekolah
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getSekolah(): array
    {
        return $this->request('/WebService/getSekolah');
    }

    /**
     * Fetch Data GTK (Guru & Tenaga Kependidikan)
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getGtk(): array
    {
        return $this->request('/WebService/getGtk');
    }

    /**
     * Fetch Data Peserta Didik (Siswa)
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getPesertaDidik(): array
    {
        return $this->request('/WebService/getPesertaDidik');
    }

    /**
     * Fetch Data Rombongan Belajar (Kelas)
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getRombonganBelajar(): array
    {
        return $this->request('/WebService/getRombonganBelajar');
    }

    /**
     * Fetch Data Anggota Rombel (Mapping Siswa ke Kelas)
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getAnggotaRombel(): array
    {
        return $this->request('/WebService/getAnggotaRombel');
    }

    /**
     * Fetch Data Pembelajaran (Mata Pelajaran Guru)
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getPembelajaran(): array
    {
        $res = $this->request('/WebService/getPembelajaran');
        if (! $res['status'] || empty($res['data'])) {
            $res = $this->request('/WebService/getJamPembelajaran');
        }
        if (! $res['status'] || empty($res['data'])) {
            $res = $this->request('/WebService/getPembelajaranRombel');
        }

        return $res;
    }

    /**
     * Fetch Data Nilai Siswa
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getNilai(string $pembelajaranId, string $table = 'rapor'): array
    {
        $endpoint = '/WebService/getNilai?table='.urlencode($table).'&id_evaluasi='.urlencode($pembelajaranId);

        return $this->request($endpoint);
    }

    /**
     * Fetch Data Akun Pengguna / User Portal Dapodik
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getPengguna(): array
    {
        return $this->request('/WebService/getPengguna');
    }

    /**
     * Fetch Data Ruang Kelas / Laboratorium Dapodik
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getRuang(): array
    {
        return $this->request('/WebService/getRuang');
    }

    /**
     * Fetch Data Sarana Prasarana Sekolah
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    public function getSarpras(): array
    {
        return $this->request('/WebService/getSarpras');
    }

    /**
     * Generic HTTP Request ke Dapodik Web Service API
     *
     * @return array{status: bool, message: string, data?: mixed, total?: int, code?: int}
     */
    protected function request(string $endpoint): array
    {
        if (empty($this->serverUrl)) {
            return ['status' => false, 'message' => 'URL Server Dapodik belum diatur.', 'data' => []];
        }

        // URL berasal dari kolom konfigurasi yang bisa diedit, jadi batasinya
        // di sini: hanya http/https. Tanpa ini alamat seperti file:// atau
        // gopher:// ikut dieksekusi curl dan server yang diajak bicara
        // bukan lagi web service Dapodik.
        if (! $this->skemaDiizinkan()) {
            Log::error('[DapodikClient] skema URL ditolak: '.$this->serverUrl);

            return ['status' => false, 'message' => 'URL Server Dapodik tidak sah. Hanya http:// atau https:// yang didukung.', 'data' => []];
        }

        try {
            $sep = str_contains($endpoint, '?') ? '&' : '?';
            $npsnParam = ! empty($this->npsn) ? ($sep.'npsn='.urlencode($this->npsn)) : '';
            $fullUrl = rtrim($this->serverUrl, '/').$endpoint.$npsnParam;

            $headers = [
                'Authorization' => 'Bearer '.$this->secretToken,
                'Accept' => 'application/json',
            ];

            $response = Http::withHeaders($headers)
                ->withOptions(['verify' => $this->verifikasiTls()])
                ->timeout($this->timeout)
                ->get($fullUrl);

            $statusCode = $response->status();
            $body = $response->body();

            if ($statusCode === 200) {
                $json = json_decode($body, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $rows = is_array($json) ? ($json['rows'] ?? $json['data'] ?? $json) : $json;

                    return [
                        'status' => true,
                        'message' => 'Data berhasil diambil dari Dapodik.',
                        'total' => is_array($rows) ? count($rows) : 0,
                        'data' => $rows,
                    ];
                }

                return [
                    'status' => false,
                    'message' => 'Jawaban server Dapodik bukan JSON yang valid; periksa URL dan port web service.',
                    'code' => $statusCode,
                    'data' => [],
                ];
            }

            return [
                'status' => false,
                'message' => "Gagal mengambil data dari Dapodik (HTTP {$statusCode}).",
                'code' => $statusCode,
                'data' => [],
            ];
        } catch (\Throwable $e) {
            // Pesan curl memuat host/port internal; simpan di log, tampilkan
            // pesan manusianya saja ke pemanggil.
            Log::error('[DapodikClient] request '.$endpoint.' gagal: '.$e->getMessage());

            return [
                'status' => false,
                'message' => 'Tidak dapat menghubungi web service Dapodik. Pastikan aplikasi Dapodik berjalan dan URL/port sudah benar.',
                'code' => 500,
                'data' => [],
            ];
        }
    }

    /**
     * Hanya http/https yang boleh dipanggil.
     */
    private function skemaDiizinkan(): bool
    {
        $scheme = strtolower((string) parse_url($this->serverUrl, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    /**
     * Token Bearer ikut terkirim pada setiap request, jadi koneksi TLS harus
     * terverifikasi. Layanan Dapodik berjalan di localhost/jaringan sekolah
     * dengan sertifikat self-signed, sehingga alamat privat tetap dilonggarkan.
     */
    private function verifikasiTls(): bool
    {
        if (strtolower((string) parse_url($this->serverUrl, PHP_URL_SCHEME)) !== 'https') {
            return true;
        }

        $host = strtolower((string) parse_url($this->serverUrl, PHP_URL_HOST));
        $host = trim($host, '[]');
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.localdomain')) {
            return false;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            // nama host tidak terpecah -> anggap layanan lokal, jangan kunci admin
            return false;
        }

        // IP publik: sertifikat harus valid (token Bearer ikut terkirim di
        // koneksi ini). IP privat/loopback/link-local: sekolah lazim memakai
        // sertifikat self-signed di dalam jaringan sendiri.
        $publik = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

        return $publik !== false;
    }
}

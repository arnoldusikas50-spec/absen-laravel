<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\BelSekolahModel;
use App\Services\AttendancePolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Manajemen & Display Bel Sekolah Otomatis (Versi Profesional).
 *
 * Pemutaran audio 100% menggunakan elemen HTML5 <audio> standar:
 * - Mendukung file MP3 / WAV / OGG rekaman kustom (pengumuman suara asli).
 * - Fallback otomatis ke nada bel WAV harmonik yang digenerate di browser.
 * - Tanpa AudioContext dan tanpa speechSynthesis agar stabil di semua browser Windows.
 */
class BelSekolahController extends BaseController
{
    protected BelSekolahModel $belModel;

    public function __construct()
    {
        parent::__construct();
        $this->belModel = new BelSekolahModel;
        $this->belModel->initialize();
    }

    public function index(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $setting = $this->getSettingRow();
        $today = date('Y-m-d');
        $hariIso = AttendancePolicy::isoHari($today);
        $bells = $this->belModel->getAll();
        $bellsToday = $this->belModel->getAktifHariIni($hariIso);
        $this->lampirkanAudioUrl($bells);
        $this->lampirkanAudioUrl($bellsToday);

        return view('admin.bel.index', [
            'judul' => 'Bel Sekolah Otomatis',
            'user' => $this->getUser(),
            'setting' => $setting,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'bells' => $bells,
            'bells_today' => $bellsToday,
            'stats' => $this->belModel->getStatsHariIni($hariIso, $today),
            'manual_audio' => $this->getManualAudioConfig(),
            'is_libur' => AttendancePolicy::isLibur($today),
            'alasan_libur' => AttendancePolicy::alasanLibur($today),
            'hari_ini_iso' => $hariIso,
            'hari_ini_nama' => AttendancePolicy::namaHariId($today),
            'jenis_list' => BelSekolahModel::JENIS_LIST,
            'nada_list' => BelSekolahModel::NADA_LIST,
            'hari_list' => BelSekolahModel::HARI_LIST,
        ]);
    }

    public function player(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $setting = $this->getSettingRow();
        $today = date('Y-m-d');
        $hariIso = AttendancePolicy::isoHari($today);
        $bellsToday = $this->belModel->getAktifHariIni($hariIso);
        $this->lampirkanAudioUrl($bellsToday);

        return view('admin.bel.player', [
            'judul' => 'Display Bel Sekolah Otomatis',
            'setting' => $setting,
            'bells_today' => $bellsToday,
            'manual_audio' => $this->getManualAudioConfig(),
            'is_libur' => AttendancePolicy::isLibur($today),
            'alasan_libur' => AttendancePolicy::alasanLibur($today),
            'hari_ini_nama' => AttendancePolicy::namaHariId($today),
            'jenis_list' => BelSekolahModel::JENIS_LIST,
            'nada_list' => BelSekolahModel::NADA_LIST,
        ]);
    }

    public function store(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id = static::intVal($this->request->input('id'));
        $nama = mb_substr(trim(static::strVal($this->request->input('nama'))), 0, 100);
        $hari = static::intVal($this->request->input('hari'));
        $jam = trim(static::strVal($this->request->input('jam')));
        $jenis = trim(static::strVal($this->request->input('jenis')));
        $nada = trim(static::strVal($this->request->input('nada')));
        $volume = max(10, min(100, static::intVal($this->request->input('volume') ?: 85)));
        $durasi = max(2, min(60, static::intVal($this->request->input('durasi_detik') ?: 5)));
        $pesanTts = mb_substr(trim(static::strVal($this->request->input('pesan_tts'))), 0, 255);
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 255);
        $aktif = (int) ($this->request->input('aktif') ?? 1) === 1 ? 1 : 0;

        if ($nama === '') {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Nama bel wajib diisi']);
        }
        if ($hari < 0 || $hari > 7) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Hari tidak valid']);
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jam)) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Format jam harus HH:MM']);
        }
        if (! array_key_exists($jenis, BelSekolahModel::JENIS_LIST)) {
            $jenis = 'lainnya';
        }
        if (! array_key_exists($nada, BelSekolahModel::NADA_LIST)) {
            $nada = 'chime';
        }

        // Cegah dua bel aktif pada jam & hari yang tumpang tindih (berbunyi dobel).
        $bentrok = $this->belModel->bentrokPada($jam, $hari, $aktif === 1, $id);
        if ($bentrok) {
            $hariBentrok = BelSekolahModel::HARI_LIST[(int) $bentrok->hari] ?? 'Hari #'.$bentrok->hari;

            return $this->response->statusCode(422)->json([
                'status' => false,
                'message' => "Sudah ada bel aktif \"{$bentrok->nama}\" pada {$hariBentrok} pukul {$jam}. Ubah jam/hari, atau nonaktifkan bel tersebut dulu.",
            ]);
        }

        $existing = $id > 0 ? DB::table('bel_sekolah')->where('id', $id)->first() : null;
        $now = date('Y-m-d H:i:s');
        $payload = [
            'nama' => $nama,
            'hari' => $hari,
            'jam' => $jam,
            'jenis' => $jenis,
            'nada' => $nada,
            'durasi_detik' => $durasi,
            'pesan_tts' => $pesanTts !== '' ? $pesanTts : null,
            'aktif' => $aktif,
            'updated_at' => $now,
        ];

        if (Schema::hasColumn('bel_sekolah', 'volume')) {
            $payload['volume'] = $volume;
        }
        if (Schema::hasColumn('bel_sekolah', 'keterangan')) {
            $payload['keterangan'] = $keterangan !== '' ? $keterangan : null;
        }

        // Upload file audio kustom MP3 / WAV / OGG (opsional, maks 10 MB)
        $file = $this->request->file('audio_file');
        if ($file && $file->isValid()) {
            $ext = strtolower((string) $file->getClientOriginalExtension());
            if (! in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'], true)) {
                return $this->response->statusCode(422)->json([
                    'status' => false,
                    'message' => 'Format audio tidak didukung. Gunakan MP3, WAV, OGG, atau M4A.',
                ]);
            }
            if ($file->getSize() > 10 * 1024 * 1024) {
                return $this->response->statusCode(422)->json([
                    'status' => false,
                    'message' => 'Ukuran file audio maksimal 10 MB.',
                ]);
            }

            $dir = public_path('uploads/bel');
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $filename = 'bel_'.date('Ymd_His').'_'.Str::random(6).'.'.$ext;
            $file->move($dir, $filename);

            if ($existing && ! empty($existing->audio_path)) {
                $this->unlinkAudioFile((string) $existing->audio_path);
            }
            if (Schema::hasColumn('bel_sekolah', 'audio_path')) {
                $payload['audio_path'] = 'uploads/bel/'.$filename;
            }
        }

        if ($id > 0 && $existing) {
            DB::table('bel_sekolah')->where('id', $id)->update($payload);
            $msg = 'Jadwal bel berhasil diperbarui';
        } else {
            $payload['created_at'] = $now;
            $id = (int) DB::table('bel_sekolah')->insertGetId($payload);
            $msg = 'Jadwal bel berhasil ditambahkan';
        }

        return $this->response->json(['status' => true, 'message' => $msg, 'id' => $id]);
    }

    public function hapusAudio(int $id): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $row = DB::table('bel_sekolah')->where('id', $id)->first();
        if (! $row) {
            return $this->response->statusCode(404)->json(['status' => false, 'message' => 'Jadwal bel tidak ditemukan']);
        }
        if (! empty($row->audio_path)) {
            $this->unlinkAudioFile((string) $row->audio_path);
        }
        if (Schema::hasColumn('bel_sekolah', 'audio_path')) {
            DB::table('bel_sekolah')->where('id', $id)->update([
                'audio_path' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return $this->response->json(['status' => true, 'message' => 'Audio kustom dihapus, kembali ke nada sistem.']);
    }

    public function toggle(int $id): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $row = DB::table('bel_sekolah')->where('id', $id)->first();
        if (! $row) {
            return $this->response->statusCode(404)->json(['status' => false, 'message' => 'Jadwal bel tidak ditemukan']);
        }

        $newState = (int) ($row->aktif ?? 0) === 1 ? 0 : 1;
        DB::table('bel_sekolah')->where('id', $id)->update([
            'aktif' => $newState,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->response->json([
            'status' => true,
            'aktif' => (bool) $newState,
            'message' => $newState ? 'Bel diaktifkan' : 'Bel dinonaktifkan',
        ]);
    }

    public function destroy(int $id): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $row = DB::table('bel_sekolah')->where('id', $id)->first();
        if ($row && ! empty($row->audio_path)) {
            $this->unlinkAudioFile((string) $row->audio_path);
        }
        DB::table('bel_sekolah')->where('id', $id)->delete();

        return $this->response->json(['status' => true, 'message' => 'Jadwal bel dihapus']);
    }

    public function generate(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }

        $replace = (int) ($this->request->input('replace') ?? 0) === 1;
        $hasil = $this->belModel->generateDariJadwalKbm(
            static::intVal($tp->id_tp),
            static::intVal($smt->id_smt),
            $replace
        );

        return $this->response->json([
            'status' => true,
            'message' => "Sinkronisasi selesai: {$hasil['inserted']} jadwal bel ditambahkan, {$hasil['skipped']} dilewati (sudah ada).",
            'data' => $hasil,
        ]);
    }

    public function liveData(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tanggal = date('Y-m-d');
        $jam = date('H:i');
        $detik = date('H:i:s');
        $hariIso = AttendancePolicy::isoHari($tanggal);
        $isLibur = AttendancePolicy::isLibur($tanggal);
        $bellsToday = $this->belModel->getAktifHariIni($hariIso);
        $dueNow = $isLibur ? [] : $this->belModel->getDueNow($tanggal, $jam);

        $this->lampirkanAudioUrl($bellsToday);
        $this->lampirkanAudioUrl($dueNow);

        $nextBell = null;
        foreach ($bellsToday as $b) {
            if (($b->jam ?? '') > $jam) {
                $nextBell = $b;
                break;
            }
        }

        return $this->response->json([
            'status' => true,
            'server_date' => $tanggal,
            'server_time' => $detik,
            'server_hm' => $jam,
            'server_ts' => time(),
            'hari_nama' => AttendancePolicy::namaHariId($tanggal),
            'is_libur' => $isLibur,
            'alasan_libur' => $isLibur ? AttendancePolicy::alasanLibur($tanggal) : null,
            'due_now' => $dueNow,
            'next_bell' => $nextBell,
            'bells_today' => $bellsToday,
            'stats' => $this->belModel->getStatsHariIni($hariIso, $tanggal),
        ]);
    }

    public function markRung(int $id): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->belModel->markRung($id, date('Y-m-d'));

        return $this->response->json(['status' => true]);
    }

    /**
     * Simpan pengaturan audio manual (label, volume, dan file audio MP3/WAV/OGG/M4A per preset).
     * POST /admin/bel/manual-audio/save
     */
    public function saveManualAudio(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $key = trim(static::strVal($this->request->input('key')));
        if (! array_key_exists($key, BelSekolahModel::NADA_LIST)) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Preset nada tidak valid']);
        }

        $config = $this->readManualAudioRaw();
        $current = is_array($config[$key] ?? null) ? $config[$key] : [];

        $label = mb_substr(trim(static::strVal($this->request->input('label'))), 0, 60);
        $volume = max(10, min(100, static::intVal($this->request->input('volume') ?: 85)));

        $current['label'] = $label !== '' ? $label : BelSekolahModel::NADA_LIST[$key];
        $current['volume'] = $volume;

        $file = $this->request->file('audio_file');
        if ($file && $file->isValid()) {
            $ext = strtolower((string) $file->getClientOriginalExtension());
            if (! in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'], true)) {
                return $this->response->statusCode(422)->json([
                    'status' => false,
                    'message' => 'Format audio tidak didukung. Gunakan MP3, WAV, OGG, atau M4A.',
                ]);
            }
            if ($file->getSize() > 10 * 1024 * 1024) {
                return $this->response->statusCode(422)->json([
                    'status' => false,
                    'message' => 'Ukuran file audio maksimal 10 MB.',
                ]);
            }

            $dir = public_path('uploads/bel/manual');
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $filename = 'manual_'.$key.'_'.date('Ymd_His').'_'.Str::random(4).'.'.$ext;
            $file->move($dir, $filename);

            if (! empty($current['audio_path'])) {
                $this->unlinkAudioFile((string) $current['audio_path']);
            }
            $current['audio_path'] = 'uploads/bel/manual/'.$filename;
        }

        $config[$key] = $current;
        $this->writeManualAudioRaw($config);

        return $this->response->json([
            'status' => true,
            'message' => 'Pengaturan audio manual berhasil disimpan.',
            'data' => $this->getManualAudioConfig(),
        ]);
    }

    /**
     * Hapus file audio kustom pada satu preset manual (kembali ke nada sistem).
     * POST /admin/bel/manual-audio/reset
     */
    public function resetManualAudio(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $key = trim(static::strVal($this->request->input('key')));
        if (! array_key_exists($key, BelSekolahModel::NADA_LIST)) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Preset nada tidak valid']);
        }

        $config = $this->readManualAudioRaw();
        if (! empty($config[$key]['audio_path'])) {
            $this->unlinkAudioFile((string) $config[$key]['audio_path']);
        }
        unset($config[$key]['audio_path']);
        $this->writeManualAudioRaw($config);

        return $this->response->json([
            'status' => true,
            'message' => 'Audio kustom dihapus, kembali ke nada bawaan sistem.',
            'data' => $this->getManualAudioConfig(),
        ]);
    }

    /** @return array<string, array{key:string,label:string,volume:int,audio_path:?string,audio_url:?string}> */
    private function getManualAudioConfig(): array
    {
        $raw = $this->readManualAudioRaw();
        $out = [];
        foreach (BelSekolahModel::NADA_LIST as $key => $defaultLabel) {
            $item = is_array($raw[$key] ?? null) ? $raw[$key] : [];
            $path = trim((string) ($item['audio_path'] ?? ''));
            $validFile = $path !== '' && is_file(public_path($path));
            $out[$key] = [
                'key' => $key,
                'label' => trim((string) ($item['label'] ?? '')) ?: $defaultLabel,
                'volume' => max(10, min(100, (int) ($item['volume'] ?? 85))),
                'audio_path' => $validFile ? $path : null,
                'audio_url' => $validFile ? asset($path) : null,
            ];
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function readManualAudioRaw(): array
    {
        $path = storage_path('app/bel_manual_audio.json');
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, array<string, mixed>> $data */
    private function writeManualAudioRaw(array $data): void
    {
        $dir = storage_path('app');
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents($dir.'/bel_manual_audio.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<int, \stdClass> $rows */
    private function lampirkanAudioUrl(array $rows): void
    {
        $manual = $this->getManualAudioConfig();
        foreach ($rows as $row) {
            $path = trim((string) ($row->audio_path ?? ''));
            $nadaKey = (string) ($row->nada ?? 'chime');
            $row->audio_url = ($path !== '' && is_file(public_path($path)))
                ? asset($path)
                : ($manual[$nadaKey]['audio_url'] ?? null);
            $row->volume = max(10, min(100, (int) ($row->volume ?? 85)));
        }
    }

    private function unlinkAudioFile(string $relativePath): void
    {
        $clean = ltrim(str_replace(['..', '\\'], ['', '/'], $relativePath), '/');
        if (! str_starts_with($clean, 'uploads/bel/')) {
            return;
        }
        $full = public_path($clean);
        if (is_file($full)) {
            @unlink($full);
        }
    }
}

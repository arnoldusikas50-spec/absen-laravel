<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\BelSekolahModel;
use App\Services\AttendancePolicy;
use Illuminate\Support\Facades\DB;

/**
 * Manajemen & Player Bel Sekolah Otomatis.
 *
 * Audio dihasilkan langsung di browser lewat Web Audio API (tanpa ketergantungan
 * file MP3 eksternal), ditambah dukungan pengumuman suara TTS (Web Speech API).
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

        return view('admin.bel.index', [
            'judul' => 'Bel Sekolah Otomatis',
            'user' => $this->getUser(),
            'setting' => $setting,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'bells' => $this->belModel->getAll(),
            'bells_today' => $this->belModel->getAktifHariIni($hariIso),
            'is_libur' => AttendancePolicy::isLibur($today),
            'alasan_libur' => AttendancePolicy::alasanLibur($today),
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

        return view('admin.bel.player', [
            'judul' => 'Display Bel Sekolah Otomatis',
            'setting' => $setting,
            'bells_today' => $this->belModel->getAktifHariIni($hariIso),
            'is_libur' => AttendancePolicy::isLibur($today),
            'alasan_libur' => AttendancePolicy::alasanLibur($today),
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
        $durasi = max(2, min(30, static::intVal($this->request->input('durasi_detik') ?: 5)));
        $pesanTts = mb_substr(trim(static::strVal($this->request->input('pesan_tts'))), 0, 255);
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

        if ($id > 0) {
            DB::table('bel_sekolah')->where('id', $id)->update($payload);
            $msg = 'Jadwal bel diperbarui';
        } else {
            $payload['created_at'] = $now;
            $id = (int) DB::table('bel_sekolah')->insertGetId($payload);
            $msg = 'Jadwal bel ditambahkan';
        }

        return $this->response->json(['status' => true, 'message' => $msg, 'id' => $id]);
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

    /**
     * Endpoint ringan untuk live player bel sekolah (polling tiap 10-15 detik).
     * Mengembalikan waktu server, status libur, daftar bel hari ini, dan bel yang jatuh tempo.
     */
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
            'hari_nama' => AttendancePolicy::namaHariId($tanggal),
            'is_libur' => $isLibur,
            'alasan_libur' => $isLibur ? AttendancePolicy::alasanLibur($tanggal) : null,
            'due_now' => $dueNow,
            'next_bell' => $nextBell,
            'bells_today' => $bellsToday,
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
}

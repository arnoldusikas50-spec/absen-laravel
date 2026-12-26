<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JurnalGuruModel;
use App\Models\PiketModel;
use App\Models\SiswaPresensiModel;
use App\Models\User;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use App\Services\WajibJurnalPulangService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Jurnal Mengajar Guru
 *
 * Controller hanya menata alur: mengambil data guru/periode aktif, memanggil
 * query terpusat pada JurnalGuruModel, dan menyiapkan data untuk view.
 * Validasi simpan dilakukan bertahap agar pesan kesalahan mudah diikuti guru.
 */
class JurnalController extends BaseController
{
    protected DashboardModel $dashboardModel;

    protected ElearningModel $elearningModel;

    protected JurnalGuruModel $jurnalModel;

    public function __construct()
    {
        parent::__construct();
        $this->dashboardModel = new DashboardModel;
        $this->elearningModel = new ElearningModel;
        $this->jurnalModel = new JurnalGuruModel;

        // Pastikan tabel dan kolom guru_jurnal tersedia
        $this->jurnalModel->initialize();
    }

    /* ==================================================================
     |  Data dasar & opsi
     |================================================================= */

    /**
     * Data guru yang sedang login beserta periode aktif, atau null bila sesi berakhir.
     *
     * @return array{user: User, tp: ?\stdClass, smt: ?\stdClass, guru: ?\stdClass}|null
     */
    private function getTeacherData(): ?array
    {
        $user = $this->getUser();
        if (! $user) {
            return null;
        }

        $tpSmt = $this->getTpSmt();
        $tp = $tpSmt->tp instanceof \stdClass ? $tpSmt->tp : null;
        $smt = $tpSmt->smt instanceof \stdClass ? $tpSmt->smt : null;

        $db = DB::connection();
        $guru = $db->table('master_guru')->where('id_user', $user->id)->first();

        // Fallback untuk admin
        if (! $guru && auth()->user()?->role == '1') {
            $guru = $db->table('master_guru')->first();
        }

        return [
            'user' => $user,
            'tp' => $tp,
            'smt' => $smt,
            'guru' => $guru,
        ];
    }

    /**
     * Opsi dropdown kelas pada periode aktif.
     *
     * $jurnal (opsional): saat mengedit jurnal periode lama, kelasnya tetap
     * disertakan sebagai arsip agar form tidak mengirim ID kosong saat disimpan.
     *
     * @return array<array-key, mixed>
     */
    private function kelasOptions(int $idTp, int $idSmt, JurnalGuruModel|\stdClass|null $jurnal = null): array
    {
        $db = DB::connection();
        $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
        if (Schema::hasColumn('master_kelas', 'id_tp')) {
            $builder->where('id_tp', $idTp);
        }
        if (Schema::hasColumn('master_kelas', 'id_smt')) {
            $builder->where('id_smt', $idSmt);
        }
        $kelases = $builder->orderBy('nama_kelas', 'asc')->get()->all();

        if (empty($kelases)) {
            $kelases = $db->table('master_kelas')->select('id_kelas', 'nama_kelas')
                ->orderBy('nama_kelas', 'asc')->get()->all();
        }

        if ($jurnal) {
            $kelasId = static::intVal($jurnal->id_kelas);
            $ada = in_array($kelasId, array_map(
                static fn ($k): int => static::intVal($k->id_kelas),
                $kelases
            ), true);
            if (! $ada) {
                $row = $db->table('master_kelas')->select('id_kelas', 'nama_kelas')
                    ->where('id_kelas', $kelasId)->first();
                // Kelas bisa saja sudah dihapus; tetap tampilkan sebagai arsip
                // agar jurnal lama masih bisa diubah tanpa kehilangan relasi.
                $kelases[] = $row ?: (object) [
                    'id_kelas' => $kelasId,
                    'nama_kelas' => 'Kelas #'.$kelasId.' (arsip)',
                ];
            }
        }

        return $kelases;
    }

    /**
     * Dimensi Profil Pelajar Pancasila yang boleh dipilih.
     *
     * @return list<string>
     */
    private static function profilPancasilaOptions(): array
    {
        return [
            'Beriman, Bertakwa kepada Tuhan YME, & Berakhlak Mulia',
            'Berkebhinekaan Global',
            'Gotong Royong',
            'Mandiri',
            'Bernalar Kritis',
            'Kreatif',
        ];
    }

    /**
     * Model/metode pembelajaran yang boleh dipilih.
     *
     * @return list<string>
     */
    private static function modelBelajarOptions(): array
    {
        return [
            'Problem Based Learning (PBL)',
            'Project Based Learning (PjBL)',
            'Discovery Learning',
            'Inquiry Learning',
            'Contextual Teaching & Learning',
            'Cooperative Learning',
            'Ceramah Interaktif & Diskusi',
            'Demonstrasi & Praktik Langsung',
            'Diferensiasi Konten / Proses',
        ];
    }

    /**
     * Parse filter ?bulan&tahun&id_kelas&id_mapel&q yang dipakai halaman
     * riwayat dan cetak rekap bulanan.
     *
     * @return array{bulan: string, tahun: int, mulai: string, selesai: string, id_kelas: int, id_mapel: int, q: string}
     */
    private function filterPeriode(): array
    {
        $bulan = (int) ($this->request->query('bulan') ?: date('m'));
        if ($bulan < 1 || $bulan > 12) {
            $bulan = (int) date('m');
        }
        $bulan = sprintf('%02d', $bulan);

        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));
        if ($tahun < 2000 || $tahun > 2100) {
            $tahun = (int) date('Y');
        }

        $mulai = $tahun.'-'.$bulan.'-01';
        $selesai = date('Y-m-t', (strtotime(static::strVal($mulai)) ?: time()));

        return [
            'bulan' => $bulan,
            'tahun' => $tahun,
            'mulai' => $mulai,
            'selesai' => $selesai,
            'id_kelas' => (int) ($this->request->query('id_kelas') ?: 0),
            'id_mapel' => (int) ($this->request->query('id_mapel') ?: 0),
            'q' => mb_substr(trim((string) $this->request->query('q')), 0, 100),
        ];
    }

    /**
     * Status jurnal tiap sesi jadwal guru hari ini (di luar filter bulan),
     * agar guru melihat sesi mana yang belum dijurnal tanpa membuka form.
     *
     * Ikut aturan gerbang absen pulang: bila sekolah menyetujui hanya jurnal
     * yang sudah divalidasi, sesi berstatus PENDING/REJECTED dihitung belum
     * selesai agar angka di halaman ini tidak bertentangan dengan penolakan
     * absen pulang.
     *
     * @return list<array{slot: object, sudah: bool, menunggu: bool, ditolak: bool, id_jurnal: int, materi: string, absen_jumlah: int}>
     */
    private function statusJadwalHariIni(int $idGuru, int $idTp, int $idSmt): array
    {
        $hanyaTervalidasi = WajibJurnalPulangService::butuhValidasi(
            AttendancePolicy::setting()
        );

        $status = $this->jurnalModel->getStatusJurnalHarian(
            $idGuru,
            $idTp,
            $idSmt,
            (int) date('N'),
            date('Y-m-d'),
            $hanyaTervalidasi
        );
        if (empty($status)) {
            return [];
        }

        $idTerpakai = array_values(array_filter(array_map(
            static fn (array $row): int => static::intVal($row['id_jurnal']),
            $status
        )));
        $jurnalRows = $this->jurnalModel->getByIds($idTerpakai);

        $out = [];
        foreach ($status as $row) {
            $jurnalRow = $jurnalRows[static::intVal($row['id_jurnal'])] ?? null;
            $absen = $jurnalRow
                ? PiketModel::parseSiswaAbsent($jurnalRow->siswa_absent ?? null)
                : ['ids' => [], 'nama' => [], 'nihil' => true];
            $out[] = [
                'slot' => $row['slot'],
                'sudah' => (bool) $row['sudah_dijurnal'],
                'menunggu' => (bool) ($row['menunggu_validasi'] ?? false),
                'ditolak' => strtoupper(static::strVal($row['validasi_status'] ?? '')) === JurnalGuruModel::VALIDASI_REJECTED,
                'id_jurnal' => static::intVal($row['id_jurnal']),
                'materi' => $jurnalRow ? trim(static::strVal($jurnalRow->materi_pokok ?? '')) : '',
                'absen_jumlah' => $absen['nihil']
                    ? 0
                    : max(count($absen['ids']), count($absen['nama'])),
            ];
        }

        return $out;
    }

    /* ==================================================================
     |  Halaman riwayat
     |================================================================= */

    /**
     * Halaman Utama Jurnal Mengajar Guru
     */
    public function index(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan. Harap hubungi admin.');
        }

        $idGuru = static::intVal($guru->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        // Filter periode + kelas/mapel/kata kunci.
        $f = $this->filterPeriode();

        // Riwayat bulan terpilih, sudah dilengkapi ringkasan absen siswa.
        $jurnals = $this->jurnalModel->getRiwayatBulan(
            $idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai'],
            ['id_kelas' => $f['id_kelas'], 'id_mapel' => $f['id_mapel'], 'q' => $f['q']]
        );
        $this->jurnalModel->lampirkanRingkasanAbsen($jurnals);

        // Statistik bulan ini, jurnal hari ini, dan aktivitas 7 hari terakhir
        // digabung dalam satu query agar tidak tiga kali memindai tabel.
        $stat = $this->jurnalModel->getStatistik($idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai']);

        $jadwalHariIni = $this->statusJadwalHariIni($idGuru, $idTp, $idSmt);
        $jadwalHariIniTerisi = count(array_filter($jadwalHariIni, static fn (array $row): bool => $row['sudah']));

        $mapelOptions = array_map(static fn ($v): string => static::strVal($v), $this->elearningModel->getMapelArray() ?: []);
        asort($mapelOptions, SORT_NATURAL | SORT_FLAG_CASE);

        // Opsi kelas mengikuti TP/SMT aktif agar kelas tahun lalu tidak muncul.
        $kelases = $this->kelasOptions($idTp, $idSmt);

        $data = [
            'title' => 'Jurnal Mengajar',
            'judul' => 'Jurnal Mengajar Guru',
            'subjudul' => 'Catatan Pelaksanaan Pembelajaran Mandiri',
            'user' => $tData['user'],
            'guru' => $guru,
            'setting' => $this->getSettingRow(),
            'tp_active' => $tData['tp'],
            'smt_active' => $tData['smt'],
            'jurnals' => $jurnals,
            'total_jurnal' => static::intVal($stat->total_bulan ?? 0),
            'jurnal_hari_ini' => static::intVal($stat->jurnal_hari_ini ?? 0),
            'total_minggu_ini' => static::intVal($stat->minggu_ini ?? 0),
            'jadwal_hari_ini' => $jadwalHariIni,
            'jadwal_hari_ini_terisi' => $jadwalHariIniTerisi,
            'bulan_pilih' => $f['bulan'],
            'tahun_pilih' => $f['tahun'],
            'id_kelas_pilih' => $f['id_kelas'],
            'id_mapel_pilih' => $f['id_mapel'],
            'search_pilih' => $f['q'],
            'kelases' => $kelases,
            'mapels' => $mapelOptions,
        ];

        return view('guru.jurnal.index', $data);
    }

    /* ==================================================================
     |  Form tulis / edit / salin
     |================================================================= */

    /**
     * Data prefill saat menyalin jurnal lain sebagai rancangan baru.
     *
     * @return array<string, mixed>
     */
    private function prefillDariSalin(object $sumber): array
    {
        $prefill = [];
        foreach ([
            'id_kelas', 'id_mapel', 'jam_ke', 'materi_pokok', 'tujuan_pembelajaran',
            'model_belajar', 'kegiatan_belajar', 'jenis_asesmen', 'media_alat',
            'refleksi', 'tindak_lanjut', 'catatan_khusus',
        ] as $field) {
            $prefill[$field] = $sumber->{$field} ?? '';
        }

        // Tanggal, tautan jadwal, dan kehadiran siswa selalu dikosongkan.
        $prefill['tanggal'] = date('Y-m-d');
        $prefill['id_jadwal'] = '';
        $prefill['siswa_absent'] = '';

        return $prefill;
    }

    /**
     * Form Buat / Edit Jurnal Mengajar
     */
    public function form(?int $id = null): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan.');
        }

        $idGuru = static::intVal($guru->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        // Mode "Edit": jurnal harus milik guru yang login.
        $jurnal = null;
        if (static::intVal($id) > 0) {
            $jurnal = $this->jurnalModel->findMilikGuru(static::intVal($id), $idGuru);
            if (! $jurnal) {
                return redirect()->to('guru/jurnal')->with('error', 'Jurnal tidak ditemukan atau Anda tidak memiliki akses.');
            }
        }

        // Salin jurnal periode aktif sebagai titik awal (tanggal & kehadiran siswa dikosongkan).
        $copySource = null;
        $prefillData = [];
        $copyId = (int) ($this->request->query('copy') ?? 0);
        if (! $jurnal && $copyId > 0) {
            $copySource = $this->jurnalModel->findSumberSalin($copyId, $idGuru, $idTp, $idSmt);
            if (! $copySource) {
                return redirect()->to('guru/jurnal/create')
                    ->with('error', 'Jurnal sumber tidak ditemukan pada periode aktif.');
            }
            $prefillData = $this->prefillDariSalin($copySource);
        }

        // Penugasan guru pada periode aktif: sumber quick-pick & batas kelas:mapel jurnal.
        $assignedPairs = $this->elearningModel->getGuruAssignedPairs($idGuru, $idTp, $idSmt);

        // Jadwal KBM hari ini untuk pilihan cepat (Minggu memakai jadwal Senin).
        $hariIni = (int) date('N');
        if ($hariIni === 7) {
            $hariIni = 1;
        }
        $jadwalHariIni = $this->elearningModel->getJadwalKbmGuruHariIni($idGuru, $hariIni, $idTp, $idSmt) ?: [];

        // Opsi kelas & mapel; jurnal periode lama tetap mendapat relasinya sebagai arsip.
        $kelases = $this->kelasOptions($idTp, $idSmt, $jurnal);
        $mapels = $this->elearningModel->getMapelArray() ?: [];
        if ($jurnal && ! isset($mapels[static::intVal($jurnal->id_mapel)])) {
            $mapels[static::intVal($jurnal->id_mapel)] = 'Mapel #'.static::intVal($jurnal->id_mapel).' (arsip)';
        }

        // Prefill dari tautan, mis. kartu jadwal: ?id_jadwal=..&kelas=..&mapel=..
        $prefillKelas = (int) ($this->request->query('kelas') ?? $this->request->query('id_kelas') ?? 0);
        $prefillMapel = (int) ($this->request->query('mapel') ?? $this->request->query('id_mapel') ?? 0);
        $prefillJadwal = 0;
        $prefillJam = '';

        if ($copySource) {
            if ($prefillKelas === 0) {
                $prefillKelas = static::intVal($copySource->id_kelas);
            }
            if ($prefillMapel === 0) {
                $prefillMapel = static::intVal($copySource->id_mapel);
            }
        }

        // Prefill slot jadwal: hanya bila slot ada di periode aktif dan diampu guru ini.
        $prefillJadwalId = (int) ($this->request->query('id_jadwal') ?? 0);
        if (! $jurnal && ! $copySource && $prefillJadwalId > 0) {
            $db = DB::connection();
            $slot = $db->table('kelas_jadwal_mapel')
                ->where('id_jadwal', $prefillJadwalId)
                ->where('id_tp', $idTp)
                ->where('id_smt', $idSmt)
                ->first();
            if ($slot && isset($assignedPairs[static::intVal($slot->id_kelas).':'.static::intVal($slot->id_mapel)])) {
                $prefillJadwal = static::intVal($slot->id_jadwal);
                $prefillJam = static::strVal($slot->jam_ke ?? '');
                if ($prefillKelas === 0) {
                    $prefillKelas = static::intVal($slot->id_kelas);
                }
                if ($prefillMapel === 0) {
                    $prefillMapel = static::intVal($slot->id_mapel);
                }
            }
        }

        // Dimensi Profil Pancasila terpilih (centang awal saat edit/salin).
        $profilSource = $jurnal ?: $copySource;
        $selectedProfil = [];
        if ($profilSource && ! empty($profilSource->profil_pancasila)) {
            $selectedProfil = json_decode(static::strVal($profilSource->profil_pancasila), true) ?: [];
        }

        // Tombol "salin jurnal terakhir" hanya ditawarkan pada mode tulis baru.
        $lastJurnal = (! $jurnal && ! $copySource)
            ? $this->jurnalModel->jurnalTerakhir($idGuru, $idTp, $idSmt)
            : null;

        $mode = $jurnal ? 'Edit' : ($copySource ? 'Salin' : 'Tulis');

        // Daftar guru lain untuk opsi mengajar sebagai pengganti (inval).
        $guruList = [];
        try {
            $gb = DB::table('master_guru')
                ->select('id_guru', 'nama_guru')
                ->where('id_guru', '!=', $idGuru);
            if (Schema::hasColumn('master_guru', 'deleted_at')) {
                $gb->whereRaw('deleted_at IS NULL');
            }
            $guruList = $gb->orderBy('nama_guru')->get()->all();
        } catch (\Throwable $e) {
            $guruList = [];
        }

        $data = [
            'title' => $mode.' Jurnal Mengajar',
            'judul' => $mode.' Jurnal Mengajar',
            'subjudul' => $copySource ? 'Salin dari jurnal sebelumnya' : 'Agenda Harian Pembelajaran',
            'user' => $tData['user'],
            'guru' => $guru,
            'setting' => $this->getSettingRow(),
            'tp_active' => $tData['tp'],
            'smt_active' => $tData['smt'],
            'jurnal' => $jurnal,
            'copy_source' => $copySource,
            'prefill_data' => $prefillData,
            'last_jurnal' => $lastJurnal,
            'jadwal_hari_ini' => $jadwalHariIni,
            'tanpa_penugasan' => empty($assignedPairs),
            'kelases' => $kelases,
            'mapels' => $mapels,
            'guru_list' => $guruList,
            'profil_options' => self::profilPancasilaOptions(),
            'model_options' => self::modelBelajarOptions(),
            'selected_profil' => $selectedProfil,
            'prefill_kelas' => $prefillKelas,
            'prefill_mapel' => $prefillMapel,
            'prefill_jadwal' => $prefillJadwal,
            'prefill_jam' => $prefillJam,
            // Konteks kembali: tautan dari gerbang absen pulang mengirim
            // kembali=absen agar setelah simpan guru langsung ke halaman absen.
            'kembali' => $this->request->query('kembali') === 'absen' ? 'absen' : '',
            'hideBottomNav' => true,
        ];

        return view('guru.jurnal.form', $data);
    }

    /* ==================================================================
     |  Siswa Tidak Hadir (picker)
     |================================================================= */

    /**
     * Daftar siswa aktif pada kelas terpilih untuk pemilihan "Siswa Tidak
     * Hadir". Gate-nya sama seperti dropdown kelas di form: kelas harus ada
     * pada periode aktif — bukan sekadar kelas diampu, karena dropdown itu
     * sendiri memuat semua kelas periode ini.
     */
    public function siswa(int $idKelas): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }

        $idKelas = static::intVal($idKelas);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        $db = DB::connection();
        $kelas = $db->table('master_kelas')
            ->where('id_kelas', $idKelas)
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->first();
        if (! $kelas) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak ditemukan pada periode aktif.']);
        }

        $tanggal = trim((string) ($this->request->query('tanggal') ?? $this->request->query('tgl') ?? date('Y-m-d')));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            $tanggal = date('Y-m-d');
        }

        $siswaList = (new SiswaPresensiModel)->getSiswaByKelas($idKelas, $idTp, $idSmt);
        $siswaIds = array_map(static fn ($s) => static::intVal($s->id_siswa), $siswaList);

        $presensiMap = [];
        if (! empty($siswaIds)) {
            $presensiRows = $db->table('presensi_siswa')
                ->whereIn('id_siswa', $siswaIds)
                ->where('tgl', $tanggal)
                ->select('id_siswa', 'status', 'jam_masuk', 'jam')
                ->get();
            foreach ($presensiRows as $p) {
                $presensiMap[static::intVal($p->id_siswa)] = static::strVal($p->status);
            }
        }

        $rows = [];
        $totalHadir = 0;
        $totalTidakHadir = 0;

        foreach ($siswaList as $s) {
            $rawStatus = $presensiMap[static::intVal($s->id_siswa)] ?? null;
            $status = 'TIDAK_ABSEN';
            $label = 'Tidak Absen';
            $isHadir = false;

            if ($rawStatus !== null) {
                $upper = strtoupper(trim(static::strVal($rawStatus)));
                if ($upper === 'HADIR') {
                    $status = 'HADIR';
                    $label = 'Hadir';
                    $isHadir = true;
                } elseif ($upper === 'SAKIT') {
                    $status = 'SAKIT';
                    $label = 'Sakit';
                } elseif ($upper === 'IZIN') {
                    $status = 'IZIN';
                    $label = 'Izin';
                } elseif ($upper === 'ALPA') {
                    $status = 'ALPA';
                    $label = 'Alpa';
                } elseif ($upper === 'BDR') {
                    $status = 'BDR';
                    $label = 'BDR';
                } else {
                    $status = 'TANPA_KETERANGAN';
                    $label = 'Tidak Absen';
                }
            }

            if ($isHadir) {
                $totalHadir++;
            } else {
                $totalTidakHadir++;
            }

            $rows[] = [
                'id_siswa' => static::intVal($s->id_siswa),
                'nama' => static::strVal($s->nama),
                'status_presensi' => $status,
                'status_label' => $label,
                'is_hadir' => $isHadir,
            ];
        }

        return $this->response->json([
            'status' => true,
            'nama_kelas' => static::strVal($kelas->nama_kelas ?? ''),
            'tanggal' => $tanggal,
            'summary' => [
                'total' => count($rows),
                'hadir' => $totalHadir,
                'tidak_hadir' => $totalTidakHadir,
            ],
            'data' => $rows,
        ]);
    }

    /**
     * Normalisasi "siswa_absent": pilihan picker berupa JSON ID siswa —
     * saring agar hanya ID siswa aktif pada kelas terpilih yang tersimpan.
     * Teks bebas ("Nihil" atau nama manual) dipertahankan apa adanya.
     */
    private function normalisasiSiswaAbsent(string $raw, int $idKelas, int $idTp, int $idSmt): string
    {
        $trimmed = trim(static::strVal($raw));
        if ($trimmed === '' || $trimmed === '[]') {
            return '';
        }
        if (! str_starts_with($trimmed, '[')) {
            return $trimmed; // teks bebas legacy dari form lama
        }

        $ids = json_decode($trimmed, true);
        if (! is_array($ids)) {
            return ''; // JSON rusak → kosongkan
        }

        $diKelas = [];
        foreach ((new SiswaPresensiModel)->getSiswaByKelas($idKelas, $idTp, $idSmt) as $s) {
            $diKelas[static::intVal($s->id_siswa)] = true;
        }
        $ids = array_values(array_filter(array_map(static fn ($v): int => static::intVal($v), $ids),
            static fn ($id): bool => isset($diKelas[$id])
        ));

        return ! empty($ids) ? (string) json_encode(array_values(array_unique($ids))) : '';
    }

    /* ==================================================================
     |  Simpan
     |================================================================= */

    /**
     * Kumpulkan & bersihkan seluruh input POST sesuai struktur payload jurnal.
     *
     * @return array<string, mixed>
     */
    /**
     * @return array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}
     */
    private function inputJurnal(): array
    {
        $post = fn (string $name): string => trim(static::strVal($this->request->input($name) ?? ''));

        return [
            'id_jurnal' => static::intVal($this->request->input('id_jurnal')),
            'tanggal' => $post('tanggal'),
            'id_kelas' => static::intVal($this->request->input('id_kelas')),
            'id_mapel' => static::intVal($this->request->input('id_mapel')),
            'jam_ke' => $post('jam_ke'),
            'id_jadwal' => static::intVal($this->request->input('id_jadwal')),
            'materi_pokok' => $post('materi_pokok'),
            'tujuan_pembelajaran' => $post('tujuan_pembelajaran'),
            'model_belajar' => $post('model_belajar'),
            'kegiatan_belajar' => $post('kegiatan_belajar'),
            'profil_pancasila' => array_values(array_map(static fn ($v): string => static::strVal($v), (array) $this->request->input('profil_pancasila'))),
            'jenis_asesmen' => $post('jenis_asesmen'),
            'refleksi' => $post('refleksi'),
            'media_alat' => $post('media_alat'),
            'siswa_absent' => $post('siswa_absent'),
            'tindak_lanjut' => $post('tindak_lanjut'),
            'catatan_khusus' => $post('catatan_khusus'),
            'is_pengganti' => (int) ($this->request->input('is_pengganti') ?? 0) === 1 ? 1 : 0,
            'id_guru_asli' => static::intVal($this->request->input('id_guru_asli') ?? 0),
        ];
    }

    /**
     * Validasi dasar input (tanggal, wajib, panjang field).
     * Mengembalikan pesan kesalahan, atau null bila lolos. jam_ke kosong
     * diisi '-' (nilai legacy kolom).
     *
     * @param  array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}  $in
     */
    private function validasiInputJurnal(array &$in): ?string
    {
        // ── Tanggal: format Y-m-d, tanggal nyata, tidak di masa depan.
        if ($in['tanggal'] === '') {
            return 'Tanggal jurnal wajib diisi.';
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $in['tanggal']);
        if (! $d || $d->format('Y-m-d') !== $in['tanggal']) {
            return 'Format tanggal tidak valid.';
        }
        if ($in['tanggal'] > date('Y-m-d')) {
            return 'Tanggal jurnal tidak boleh melebihi hari ini.';
        }

        // ── Wajib.
        if (! $in['id_kelas'] || ! $in['id_mapel'] || $in['materi_pokok'] === '') {
            return 'Harap lengkapi Kelas, Mata Pelajaran, dan Materi Pokok.';
        }

        // ── Panjang mengikuti kolom DB (nilai legacy tetap tersimpan apa adanya).
        if ($in['jam_ke'] === '') {
            $in['jam_ke'] = '-';
        } elseif (mb_strlen(static::strVal($in['jam_ke'])) > 20) {
            return 'Jam ke terlalu panjang (maksimal 20 karakter).';
        }
        if (mb_strlen(static::strVal($in['model_belajar'])) > 100) {
            return 'Model belajar terlalu panjang (maksimal 100 karakter).';
        }
        if (mb_strlen(static::strVal($in['jenis_asesmen'])) > 50) {
            return 'Jenis asesmen terlalu panjang (maksimal 50 karakter).';
        }

        return null;
    }

    /**
     * Saring pilihan Profil Pancasila ke daftar opsi sah + nilai lama,
     * agar dimensi yang sudah tersimpan tidak hilang saat edit.
     *
     * @param  array<array-key, string>  $profil
     * @return list<string>
     */
    private function saringProfilPancasila(array $profil, ?object $existing): array
    {
        $allowedProfil = self::profilPancasilaOptions();
        if ($existing && ! empty($existing->profil_pancasila)) {
            $legacyProfil = json_decode(static::strVal($existing->profil_pancasila), true);
            if (is_array($legacyProfil)) {
                $legacyProfil = array_map(static fn ($v): string => static::strVal($v), $legacyProfil);
                $allowedProfil = array_values(array_unique(array_merge($allowedProfil, $legacyProfil)));
            }
        }

        return array_values(array_intersect($profil, $allowedProfil));
    }

    /**
     * Kelas dan mapel harus ada pada periode jurnal. Relasi lama yang sudah
     * terhapus tetap dipertahankan saat edit selama nilai kelas/mapel tidak diubah.
     */
    private function validasiRelasi(int $idKelas, int $idMapel, ?JurnalGuruModel $existing, int $ownerTp, int $ownerSmt): ?string
    {
        $db = DB::connection();

        $kelasBuilder = $db->table('master_kelas')->where('id_kelas', $idKelas);
        if (Schema::hasColumn('master_kelas', 'id_tp')) {
            $kelasBuilder->where('id_tp', $ownerTp);
        }
        if (Schema::hasColumn('master_kelas', 'id_smt')) {
            $kelasBuilder->where('id_smt', $ownerSmt);
        }
        if (! $kelasBuilder->first() && ! ($existing && static::intVal($existing->id_kelas) === $idKelas)) {
            return 'Kelas yang dipilih tidak ditemukan pada tahun pelajaran jurnal.';
        }

        $mapel = $db->table('master_mapel')->where('id_mapel', $idMapel)->first();
        if (! $mapel && ! ($existing && static::intVal($existing->id_mapel) === $idMapel)) {
            return 'Mata pelajaran yang dipilih tidak ditemukan.';
        }

        return null;
    }

    /** Nama kelas & mapel untuk pesan kesalahan penugasan. */
    private function labelKelasMapel(int $idKelas, int $idMapel): string
    {
        $db = DB::connection();
        $kelas = $db->table('master_kelas')->where('id_kelas', $idKelas)->first();
        $mapel = $db->table('master_mapel')->where('id_mapel', $idMapel)->first();
        $kelasLabel = trim((string) ($kelas->nama_kelas ?? ('Kelas #'.$idKelas)));
        $mapelLabel = trim((string) ($mapel->nama_mapel ?? ('Mapel #'.$idMapel)));

        return $kelasLabel.' - '.$mapelLabel;
    }

    /**
     * Ikat slot jadwal: slot eksplisit dipakai hanya bila cocok kelas, mapel,
     * periode, dan hari tanggal jurnal. Jurnal baru tanpa slot diikat otomatis
     * bila hanya ada satu slot yang cocok, sehingga gerbang pulang tidak
     * perlu menebak pasangan kelas:mapel saat ada beberapa sesi sehari.
     *
     * @param  array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}  $in
     */
    private function ikatSlotJadwal(array $in, int $ownerGuruId, int $ownerTp, int $ownerSmt): int
    {
        $hariTanggal = (int) date('N', (strtotime(static::strVal($in['tanggal'])) ?: time()));
        if ($hariTanggal === 7) {
            // Samakan dengan quick-pick form: Minggu memakai jadwal Senin.
            $hariTanggal = 1;
        }

        $db = DB::connection();
        $idJadwal = $in['id_jadwal'];

        if ($idJadwal > 0) {
            $jadwalRow = Schema::hasTable('kelas_jadwal_mapel')
                ? $db->table('kelas_jadwal_mapel')->where('id_jadwal', $idJadwal)->first()
                : null;
            $slotCocok = $jadwalRow
                && static::intVal($jadwalRow->id_kelas ?? 0) === $in['id_kelas']
                && static::intVal($jadwalRow->id_mapel ?? 0) === $in['id_mapel']
                && static::intVal($jadwalRow->id_tp ?? 0) === $ownerTp
                && static::intVal($jadwalRow->id_smt ?? 0) === $ownerSmt
                && static::intVal($jadwalRow->id_hari ?? 0) === $hariTanggal;
            if (! $slotCocok) {
                $idJadwal = 0;
            }
        }

        // Jurnal baru tanpa slot eksplisit: ikat otomatis bila jelas.
        // (Edit tidak pernah diikat ulang otomatis agar relasi lama aman.)
        if ($idJadwal <= 0 && $in['id_jurnal'] <= 0 && $ownerGuruId > 0) {
            $slots = $this->elearningModel->getJadwalKbmGuruHariIni($ownerGuruId, $hariTanggal, $ownerTp, $ownerSmt);

            $samePair = [];
            foreach ($slots as $slot) {
                if (static::intVal($slot->id_kelas ?? 0) === $in['id_kelas']
                    && static::intVal($slot->id_mapel ?? 0) === $in['id_mapel']) {
                    $samePair[] = $slot;
                }
            }

            if (count($samePair) === 1) {
                return static::intVal($samePair[0]->id_jadwal ?? 0);
            }

            // Beberapa slot pasangan sama: dibedakan lewat jam ke bila unik.
            $jamCari = JurnalGuruModel::normalizeJamKe($in['jam_ke']);
            if ($jamCari !== '') {
                $sameJam = [];
                foreach ($samePair as $slot) {
                    if (JurnalGuruModel::normalizeJamKe($slot->jam_ke ?? '') === $jamCari) {
                        $sameJam[] = $slot;
                    }
                }
                if (count($sameJam) === 1) {
                    return static::intVal($sameJam[0]->id_jadwal ?? 0);
                }
            }
        }

        return $idJadwal;
    }

    /**
     * Simpan Jurnal (Insert / Update)
     */
    public function save(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
            }

            return redirect()->to('auth');
        }

        if (! $tData['guru']) {
            return $this->failSave('Profil Guru tidak ditemukan. Harap hubungi admin.');
        }

        $idGuru = static::intVal($tData['guru']->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        $in = $this->inputJurnal();

        // ── 1. Validasi dasar input.
        if ($err = $this->validasiInputJurnal($in)) {
            return $this->failSave($err);
        }

        // ── 2. Kepemilikan saat edit: jurnal milik guru (atau admin).
        $existing = null;
        if ($in['id_jurnal'] > 0) {
            $existing = $this->jurnalModel->find(static::intVal($in['id_jurnal']));
            if (! $existing || (static::intVal($existing->id_guru) !== $idGuru && auth()->user()?->role != '1')) {
                return $this->failSave('Akses ditolak untuk mengedit jurnal ini.');
            }
        }

        // ── 3. Periode: jurnal lama tetap pada TP/SMT asal agar edit tidak memindahkan periode.
        $ownerGuruId = $existing ? static::intVal($existing->id_guru) : $idGuru;
        $ownerTp = $existing ? (int) ($existing->id_tp ?: $idTp) : $idTp;
        $ownerSmt = $existing ? (int) ($existing->id_smt ?: $idSmt) : $idSmt;

        // ── 4. Profil Pancasila: hanya dimensi yang sah, nilai lama dipertahankan.
        $profil = $this->saringProfilPancasila($in['profil_pancasila'], $existing);

        // ── 5. Kelas & mapel harus ada pada periode jurnal.
        if ($err = $this->validasiRelasi($in['id_kelas'], $in['id_mapel'], $existing, $ownerTp, $ownerSmt)) {
            return $this->failSave($err);
        }

        // ── 6. Penugasan: pasangan kelas:mapel adalah sumber sesi jadwal,
        //      quick-pick, dan gerbang wajib jurnal. Jurnal baru hanya untuk
        //      pasangan yang diampu guru (atau guru yang digantikan saat inval);
        //      jurnal lama yang sudah tidak ditugaskan tetap bisa diedit selama
        //      kelas/mapelnya tidak diubah.
        $flagPengganti = (int) ($in['is_pengganti'] ?? 0) === 1;
        $idGuruAsliInput = (int) ($in['id_guru_asli'] ?? 0);
        if ($flagPengganti && $idGuruAsliInput <= 0) {
            return $this->failSave('Pilih guru yang digantikan untuk mode guru pengganti (inval).');
        }
        $isPengganti = $flagPengganti && $idGuruAsliInput > 0;
        $idGuruAsli = $isPengganti ? $idGuruAsliInput : 0;
        if ($isPengganti && $idGuruAsli === $ownerGuruId) {
            $isPengganti = false;
            $idGuruAsli = 0;
        }
        $targetGuruPenugasan = $isPengganti ? $idGuruAsli : $ownerGuruId;

        $pairTetap = $existing
            && static::intVal($existing->id_kelas) === $in['id_kelas']
            && static::intVal($existing->id_mapel) === $in['id_mapel'];
        $pairs = $this->elearningModel->getGuruAssignedPairs($targetGuruPenugasan, $ownerTp, $ownerSmt);
        if (! $pairTetap && ! isset($pairs[$in['id_kelas'].':'.$in['id_mapel']])) {
            return $this->failSave(
                $isPengganti
                    ? 'Guru yang digantikan tidak ditugaskan mengajar '.$this->labelKelasMapel($in['id_kelas'], $in['id_mapel']).' pada periode ini.'
                    : 'Anda tidak ditugaskan mengajar '.$this->labelKelasMapel($in['id_kelas'], $in['id_mapel'])
                        .' pada tahun pelajaran/semester jurnal ini. Pilih kelas dan mapel yang sesuai atau minta admin memperbarui penugasan.'
            );
        }

        // ── 7. Slot jadwal rujukan (untuk inval, tautkan ke slot guru yang digantikan).
        $idJadwal = $this->ikatSlotJadwal($in, $targetGuruPenugasan, $ownerTp, $ownerSmt);

        // ── 8. Siswa tidak hadir: ID picker disaring ke siswa kelas terpilih.
        $in['siswa_absent'] = $this->normalisasiSiswaAbsent($in['siswa_absent'], $in['id_kelas'], $ownerTp, $ownerSmt);

        // ── 9. Cegah jurnal ganda guru+periode+tanggal+jam+kelas+mapel.
        if ($this->jurnalModel->adaJurnalGanda(
            $ownerGuruId, $ownerTp, $ownerSmt,
            $in['tanggal'], $in['jam_ke'], $in['id_kelas'], $in['id_mapel'],
            $in['id_jurnal'],
            $idGuruAsli
        )) {
            return $this->failSave('Jurnal untuk kelas, mapel, dan jam tersebut pada tanggal '
                .date('d/m/Y', (strtotime(static::strVal($in['tanggal'])) ?: time())).' sudah ada.');
        }

        $payload = [
            'id_guru' => $ownerGuruId,
            'id_jadwal' => $idJadwal ?: null,
            'id_kelas' => $in['id_kelas'],
            'id_mapel' => $in['id_mapel'],
            'id_tp' => $ownerTp,
            'id_smt' => $ownerSmt,
            'tanggal' => $in['tanggal'],
            'jam_ke' => $in['jam_ke'],
            'materi_pokok' => $in['materi_pokok'],
            'tujuan_pembelajaran' => $in['tujuan_pembelajaran'],
            'model_belajar' => $in['model_belajar'],
            'kegiatan_belajar' => $in['kegiatan_belajar'],
            'profil_pancasila' => ! empty($profil) ? json_encode($profil) : null,
            'jenis_asesmen' => $in['jenis_asesmen'],
            'refleksi' => $in['refleksi'],
            'media_alat' => $in['media_alat'],
            'siswa_absent' => $in['siswa_absent'],
            'tindak_lanjut' => $in['tindak_lanjut'],
            'catatan_khusus' => $in['catatan_khusus'],
        ];
        if (Schema::hasColumn('guru_jurnal', 'is_pengganti')) {
            $payload['is_pengganti'] = $isPengganti ? 1 : 0;
        }
        if (Schema::hasColumn('guru_jurnal', 'id_guru_asli')) {
            $payload['id_guru_asli'] = $isPengganti ? $idGuruAsli : null;
        }

        try {
            if ($in['id_jurnal'] > 0) {
                $this->jurnalModel->newQuery()->where('id_jurnal', $in['id_jurnal'])->update($payload);
                $idJurnal = $in['id_jurnal'];

                // Isi berubah → persetujuan/penolakan lama tidak boleh melekat
                // pada teks yang berbeda. Jurnal kembali ke antrean validasi.
                $sudahDinilai = $existing && in_array(
                    static::strVal($existing->validasi_status ?? ''),
                    [JurnalGuruModel::VALIDASI_APPROVED, JurnalGuruModel::VALIDASI_REJECTED],
                    true
                );
                if ($sudahDinilai) {
                    $this->jurnalModel->resetValidasi(static::intVal($idJurnal));
                }

                $this->kabariPiketValidasi($ownerGuruId, $in, $sudahDinilai);

                $msg = 'Jurnal mengajar berhasil diperbarui.';
                if ($sudahDinilai) {
                    $msg .= ' Isi berubah — jurnal masuk antrean validasi ulang.';
                }
            } else {
                $idJurnal = $this->jurnalModel->newQuery()->insertGetId($payload);
                if (! $idJurnal) {
                    throw new \RuntimeException('insert gagal');
                }
                $this->kabariPiketValidasi($ownerGuruId, $in, false);
                $msg = 'Jurnal mengajar berhasil disimpan.';
            }

            // ── Peringatan ringan bila guru belum absen masuk pada hari ini
            if ($in['tanggal'] === date('Y-m-d') && Schema::hasTable('absensi_harian')) {
                $userIdLogin = static::intVal(auth()->id() ?? 0);
                if ($userIdLogin > 0) {
                    $sudahMasuk = DB::table('absensi_harian')
                        ->where('user_id', $userIdLogin)
                        ->where('tgl', $in['tanggal'])
                        ->whereNotNull('jam_masuk')
                        ->exists();
                    if (! $sudahMasuk) {
                        $msg .= ' (Catatan: Anda belum tercatat absen masuk hari ini.)';
                    }
                }
            }

            // ── Tujuan akhir sesuai konteks asal guru.
            $redirect = $this->redirectSetelahSimpan(static::strVal($this->request->input('after')), $idJurnal, $in);
            if ($redirect['lanjut']) {
                // "Simpan & tulis lagi" membuka form baru untuk kelas/mapel yang sama.
                $msg .= ' Lanjutkan jurnal berikutnya.';
            } elseif ($redirect['absen']) {
                $msg .= ' Silakan lanjutkan absen pulang.';
            }

            if ($this->request->ajax()) {
                return $this->response->json([
                    'status' => true,
                    'message' => $msg,
                    'id_jurnal' => $idJurnal,
                    'redirect' => url($redirect['url']),
                ]);
            }

            return redirect()->to($redirect['url'])->with('success', $msg);
        } catch (\Throwable $e) {
            Log::error('[guru/jurnal/save] '.$e->getMessage());

            return $this->failSave('Gagal menyimpan jurnal. Silakan coba lagi.');
        }
    }

    /**
     * Beri tahu guru piket yang bertugas hari ini bahwa ada jurnal masuk
     * antrean validasi — tanpa ini jurnal menunggu tanpa ada yang tahu.
     *
     * Hanya jalan saat mode ketat aktif: di luar itu sekolah tidak menagih
     * validasi sebelum absen pulang, jadi pesannya hanya menjadi spam.
     * Sekali per guru per tanggal (sehari bisa 5–6 sesi dan piketnya bisa
     * belasan orang), dan isinya menyebut jumlah sesi yang menunggu supaya
     * petugas tetap tahu sisanya.
     *
     * Kegagalan kirim tidak boleh menggagalkan penyimpanan jurnal.
     *
     * @param  array<string, mixed>  $in
     */
    private function kabariPiketValidasi(int $ownerGuruId, array $in, bool $validasiUlang): void
    {
        try {
            if (! WajibJurnalPulangService::butuhValidasi(AttendancePolicy::setting())) {
                return;
            }

            $tanggal = static::strVal($in['tanggal']);
            if ($tanggal === '') {
                return;
            }

            $akun = WajibJurnalPulangService::akunPetugasValidasi(date('Y-m-d'));
            if (empty($akun)) {
                return;
            }

            $db = DB::connection();
            $menunggu = (int) $db->table('guru_jurnal')
                ->where('id_guru', $ownerGuruId)
                ->where('tanggal', $tanggal)
                ->where(function ($q) {
                    $q->where('validasi_status', null)->orWhere('validasi_status', '!=', JurnalGuruModel::VALIDASI_APPROVED);
                })
                ->count();
            if ($menunggu <= 0) {
                return;
            }

            // Satu kabar per guru per tanggal per hari.
            $kunci = 'jurnal-validasi-notif|'.$ownerGuruId.'|'.$tanggal.'|'.date('Y-m-d');
            if (cache($kunci) !== null) {
                return;
            }

            $guru = $db->table('master_guru')
                ->select('nama_guru')->where('id_guru', $ownerGuruId)->first();

            (new NotificationService)->notifyJurnalMenungguValidasi(
                (string) ($guru->nama_guru ?? ('Guru #'.$ownerGuruId)),
                $tanggal,
                $menunggu,
                $akun,
                $validasiUlang
            );

            Cache::put($kunci, 1, max(60, strtotime(date('Y-m-d 23:59:59')) - time()));
        } catch (\Throwable $e) {
            Log::error('[guru/jurnal] notifikasi antrean validasi gagal: '.$e->getMessage());
        }
    }

    /**
     * URL tujuan setelah simpan: tulis lagi (mode baru), balik ke absen
     * (tautan gerbang absen pulang), atau riwayat pada bulan jurnal agar
     * entri langsung terlihat.
     *
     * @param  array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}  $in
     * @return array{url:string, lanjut:bool, absen:bool}
     */
    private function redirectSetelahSimpan(string $after, int $idJurnal, array $in): array
    {
        $kembaliAbsen = $this->request->input('kembali') === 'absen';

        if ($after === 'again' && $idJurnal > 0 && $in['id_jurnal'] <= 0) {
            return [
                'url' => 'guru/jurnal/create?kelas='.$in['id_kelas'].'&mapel='.$in['id_mapel'],
                'lanjut' => true,
                'absen' => false,
            ];
        }
        if ($kembaliAbsen) {
            return ['url' => 'presensi', 'lanjut' => false, 'absen' => true];
        }

        return [
            'url' => 'guru/jurnal?bulan='.date('m', (strtotime(static::strVal($in['tanggal'])) ?: time()))
                .'&tahun='.date('Y', (strtotime(static::strVal($in['tanggal'])) ?: time())),
            'lanjut' => false,
            'absen' => false,
        ];
    }

    /** Respons gagal simpan: JSON untuk AJAX, kembali ke form dengan input terisi. */
    private function failSave(string $message): mixed
    {
        if ($this->request->ajax()) {
            return $this->response->json(['status' => false, 'message' => $message]);
        }

        $idJurnal = static::intVal($this->request->input('id_jurnal'));
        $target = $idJurnal > 0 ? 'guru/jurnal/edit/'.$idJurnal : 'guru/jurnal/create';
        if ($this->request->input('kembali') === 'absen') {
            $target .= '?kembali=absen';
        }

        return redirect()->to($target)->withInput()->with('error', $message);
    }

    /* ==================================================================
     |  Detail & hapus
     |================================================================= */

    /**
     * Tampilkan Detail Jurnal (JSON untuk modal, view penuh saat buka langsung)
     */
    public function detail(int $id): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $jurnal = $this->jurnalModel->getJurnalDetail(static::intVal($id));
        if (! $jurnal) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Jurnal tidak ditemukan']);
            }

            return redirect()->to('guru/jurnal')->with('error', 'Jurnal tidak ditemukan.');
        }

        $isOwner = $tData['guru'] && static::intVal($jurnal->id_guru) === static::intVal($tData['guru']->id_guru);
        if (! $isOwner && ! $this->isAdmin()) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke jurnal ini']);
            }

            return redirect()->to('guru/jurnal')->with('error', 'Anda tidak memiliki akses ke jurnal ini.');
        }

        // Ringkasan siswa absen memakai parser yang sama dengan halaman riwayat,
        // sehingga JSON ID dan teks mentah tidak tampil polos di detail/modal.
        $absenInfo = (new PiketModel)->infoAbsenJurnal($jurnal);
        $absenJumlah = static::intVal($absenInfo['jumlah']);
        $absenLabel = implode(', ', (array) $absenInfo['nama']);

        if ($this->request->ajax()) {
            return $this->response->json([
                'status' => true,
                'data' => $jurnal,
                'profil_list' => ! empty($jurnal->profil_pancasila) ? json_decode($jurnal->profil_pancasila, true) : [],
                'absen_jumlah' => $absenJumlah,
                'absen_label' => $absenLabel,
            ]);
        }

        $data = [
            'title' => 'Detail Jurnal Mengajar',
            'judul' => 'Detail Jurnal Mengajar',
            'subjudul' => 'Informasi Pelaksanaan KBM',
            'user' => $tData['user'],
            'guru' => $tData['guru'],
            'setting' => $this->getSettingRow(),
            'jurnal' => $jurnal,
            'profil_list' => ! empty($jurnal->profil_pancasila) ? json_decode($jurnal->profil_pancasila, true) : [],
            'absen_jumlah' => $absenJumlah,
            'absen_label' => $absenLabel,
        ];

        return view('guru.jurnal.detail', $data);
    }

    /**
     * Hapus Jurnal.
     *
     * Jurnal yang sudah disetujui validator tidak boleh hilang: persetujuan itu
     * adalah jejak bukti dan ikut menilai kepatuhan guru piket. Yang perlu
     * diperbaiki ya disunting — simpanan otomatis mengembalikan jurnal ke
     * antrean validasi, dan setelah itu jurnal bisa dihapus.
     */
    public function delete(int $id): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $jurnal = $this->jurnalModel->find(static::intVal($id));
        if (! $jurnal) {
            return redirect()->to($this->journalIndexUrl())->with('error', 'Jurnal tidak ditemukan.');
        }

        $idGuru = static::intVal($tData['guru']->id_guru ?? 0);
        if ($jurnal->id_guru != $idGuru && auth()->user()?->role != '1') {
            return redirect()->to($this->journalIndexUrl())->with('error', 'Anda tidak memiliki hak untuk menghapus jurnal ini.');
        }

        if (strtoupper(trim(static::strVal($jurnal->validasi_status ?? ''))) === JurnalGuruModel::VALIDASI_APPROVED) {
            return redirect()->to($this->journalIndexUrl())->with('error', 'Jurnal yang sudah divalidasi tidak bisa dihapus. '
                .'Sunting isinya bila ada yang perlu dikoreksi — jurnal akan masuk antrean validasi ulang dan setelah itu dapat dihapus.');
        }

        $this->jurnalModel->where('id_jurnal', static::intVal($id))->delete();

        return redirect()->to($this->journalIndexUrl())->with('success', 'Jurnal mengajar berhasil dihapus.');
    }

    /** Kembali ke riwayat pada periode/filter yang sedang dibuka (bila dikirim form). */
    private function journalIndexUrl(): string
    {
        $bulan = static::intVal($this->request->input('bulan'));
        $tahun = static::intVal($this->request->input('tahun'));

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > 2100) {
            return 'guru/jurnal';
        }

        $params = ['bulan' => sprintf('%02d', $bulan), 'tahun' => $tahun];
        $idKelas = static::intVal($this->request->input('id_kelas'));
        if ($idKelas > 0) {
            $params['id_kelas'] = $idKelas;
        }
        $q = trim(static::strVal($this->request->input('q')));
        if ($q !== '') {
            $params['q'] = $q;
        }

        return 'guru/jurnal?'.http_build_query($params);
    }

    /* ==================================================================
     |  Rekap per kelas
     |================================================================= */

    /**
     * Rekap jurnal per kelas untuk guru yang sedang login.
     * Hanya memuat jurnal milik guru ini pada kelas/mapel yang diampu.
     * GET /guru/jurnal/rekap-kelas
     */
    public function rekapKelasGuru(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan. Harap hubungi admin.');
        }

        $r = $this->rekapKelasDataGuru($tData, $guru);

        $printParams = array_filter([
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'id_kelas' => $r['id_kelas'] ?: null,
            'id_mapel' => $r['id_mapel'] ?: null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        return view('guru.jurnal.rekap_kelas', [
            'title' => 'Rekap Jurnal per Kelas',
            'user' => $tData['user'],
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'kelases' => $r['kelases'],
            'kelas' => $r['kelas'],
            'gurus' => $r['gurus'],
            'mapels' => $r['mapels'],
            'id_kelas_pilih' => $r['id_kelas'],
            'id_guru_pilih' => $r['id_guru'],
            'id_mapel_pilih' => $r['id_mapel'],
            'jurnals' => $r['jurnals'],
            'per_guru' => $r['per_guru'],
            'total_pertemuan' => $r['total_pertemuan'],
            'total_guru' => $r['total_guru'],
            'total_mapel' => $r['total_mapel'],
            'fase' => $r['fase'],
            'absen_map' => $r['absenMap'],
            'print_url' => url('guru/jurnal/rekap-kelas/cetak').'?'.http_build_query($printParams),
        ]);
    }

    /**
     * Versi cetak/simpan-PDF rekap jurnal per kelas milik guru yang login.
     * GET /guru/jurnal/rekap-kelas/cetak
     */
    public function rekapKelasGuruCetak(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan.');
        }

        $r = $this->rekapKelasDataGuru($tData, $guru);

        return view('admin.jurnal.rekap_kelas_cetak', [
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'kelas' => $r['kelas'],
            'gurus' => $r['gurus'],
            'mapels' => $r['mapels'],
            'id_guru_pilih' => $r['id_guru'],
            'id_mapel_pilih' => $r['id_mapel'],
            'jurnals' => $r['jurnals'],
            'per_guru' => $r['per_guru'],
            'total_pertemuan' => $r['total_pertemuan'],
            'total_guru' => $r['total_guru'],
            'total_mapel' => $r['total_mapel'],
            'fase' => $r['fase'],
            'absen_map' => $r['absenMap'],
        ]);
    }

    /**
     * Data rekap jurnal per kelas milik guru yang login. Bentuknya sama dengan
     * rekapKelasData() admin, tetapi id_guru dan kelas selalu dibatasi pada
     * penugasan guru tersebut sehingga tidak bisa membaca kelas guru lain.
     *
     * @param  array{user: User, tp: ?\stdClass, smt: ?\stdClass, guru: ?\stdClass}  $tData
     * @return array<string,mixed>
     */
    private function rekapKelasDataGuru(array $tData, \stdClass $guru): array
    {
        $idGuru = static::intVal($guru->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);
        $db = DB::connection();

        $f = $this->filterPeriode();
        $bulan = static::intVal($f['bulan']);
        $tahun = static::intVal($f['tahun']);

        // Kelas & mapel yang diampu guru ini pada periode aktif.
        $kelasIds = [];
        $mapelPerKelas = [];
        foreach (array_keys($this->elearningModel->getGuruAssignedPairs($idGuru, $idTp, $idSmt)) as $pair) {
            $parts = explode(':', static::strVal($pair), 2);
            $kelasId = static::intVal($parts[0]);
            $mapelId = static::intVal($parts[1] ?? 0);
            if ($kelasId <= 0) {
                continue;
            }
            $kelasIds[$kelasId] = true;
            if ($mapelId > 0) {
                $mapelPerKelas[$kelasId][$mapelId] = true;
            }
        }

        // Fallback: kelas yang pernah dijurnal guru ini pada bulan terpilih,
        // agar penugasan yang belum diisi tidak membuat halaman kosong.
        if (empty($kelasIds)) {
            foreach ($this->jurnalModel->getRiwayatBulan($idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai']) as $row) {
                $kelasId = static::intVal($row->id_kelas ?? 0);
                if ($kelasId > 0) {
                    $kelasIds[$kelasId] = true;
                }
            }
        }

        $kelases = empty($kelasIds) ? [] : $db->table('master_kelas')
            ->select('id_kelas', 'nama_kelas')
            ->whereIn('id_kelas', array_keys($kelasIds))
            ->orderBy('nama_kelas', 'asc')
            ->get()->all();

        $idKelas = $f['id_kelas'] > 0 && isset($kelasIds[$f['id_kelas']])
            ? $f['id_kelas']
            : (int) (array_key_first($kelasIds) ?? 0);

        $mapelDiampu = $idKelas > 0 ? array_keys($mapelPerKelas[$idKelas] ?? []) : [];
        $idMapel = $f['id_mapel'] > 0 && in_array($f['id_mapel'], $mapelDiampu, true)
            ? $f['id_mapel']
            : 0;

        $kelas = $idKelas > 0
            ? $db->table('master_kelas')->where('id_kelas', $idKelas)->first()
            : null;

        $jurnals = $idKelas > 0
            ? $this->jurnalModel->getRiwayatBulan(
                $idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai'],
                ['id_kelas' => $idKelas, 'id_mapel' => $idMapel],
                true
            )
            : [];

        $mapels = empty($mapelDiampu) ? [] : $db->table('master_mapel')
            ->select('id_mapel', 'nama_mapel')
            ->whereIn('id_mapel', $mapelDiampu)
            ->orderBy('nama_mapel', 'asc')
            ->get()->all();

        $namaMapelTerpakai = [];
        foreach ($jurnals as $j) {
            $j->nama_guru = static::strVal($guru->nama_guru);
            $namaMapel = trim(static::strVal($j->nama_mapel ?? ''));
            if ($namaMapel !== '') {
                $namaMapelTerpakai[$namaMapel] = true;
            }
        }

        return [
            'tp' => $tData['tp'],
            'smt' => $tData['smt'],
            'bulan' => $bulan,
            'tahun' => $tahun,
            'kelases' => $kelases,
            'kelas' => $kelas,
            'gurus' => [$guru],
            'mapels' => $mapels,
            'id_kelas' => $idKelas,
            'id_guru' => $idGuru,
            'id_mapel' => $idMapel,
            'jurnals' => $jurnals,
            'per_guru' => empty($jurnals) ? [] : [[
                'id_guru' => $idGuru,
                'nama' => static::strVal($guru->nama_guru),
                'nip' => static::strVal($guru->nip ?? ''),
                'mapel' => array_keys($namaMapelTerpakai),
                'pertemuan' => count($jurnals),
                'terakhir' => static::strVal($jurnals[count($jurnals) - 1]->tanggal ?? ''),
            ]],
            'total_pertemuan' => count($jurnals),
            'total_guru' => empty($jurnals) ? 0 : 1,
            'total_mapel' => count($namaMapelTerpakai),
            'fase' => $this->faseKelas(static::strVal($kelas->nama_kelas ?? '')),
            'absenMap' => $this->namaSiswaAbsen($jurnals),
        ];
    }

    /**
     * Fase Kurikulum Merdeka dari nama kelas: X = E, XI/XII = F, 7-9 = D.
     */
    private function faseKelas(string $namaKelas): string
    {
        $nama = strtoupper(trim(static::strVal($namaKelas)));
        if (preg_match('/^(XII|XI|X|12|11|10|9|8|7)\b/', $nama, $m) !== 1) {
            return '-';
        }

        return match ($m[1]) {
            'X', '10' => 'E',
            'XI', 'XII', '11', '12' => 'F',
            default => 'D',
        };
    }

    /**
     * Nama siswa untuk kolom "tidak hadir" dari JSON id siswa pada jurnal.
     *
     * @param  array<int, \stdClass>  $jurnals
     * @return array<int, string>
     */
    private function namaSiswaAbsen(array $jurnals): array
    {
        $ids = [];
        foreach ($jurnals as $j) {
            $decoded = json_decode(trim(static::strVal($j->siswa_absent ?? '')), true);
            if (! is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $sid) {
                if (static::intVal($sid) > 0) {
                    $ids[static::intVal($sid)] = true;
                }
            }
        }
        if (empty($ids)) {
            return [];
        }

        $map = [];
        try {
            foreach (DB::connection()->table('master_siswa')
                ->select('id_siswa', 'nama')
                ->whereIn('id_siswa', array_keys($ids))
                ->get() as $s) {
                $map[static::intVal($s->id_siswa)] = static::strVal($s->nama);
            }
        } catch (\Throwable $e) {
            Log::error('[Guru\\Jurnal] gagal membaca nama siswa tidak hadir: '.$e->getMessage());
        }

        return $map;
    }

    /* ==================================================================
     |  Cetak
     |================================================================= */

    /**
     * Cetak Jurnal Tunggal / Rekap Bulanan
     */
    public function cetak(?int $id = null): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan.');
        }

        $setting = $this->getSettingRow();

        if (static::intVal($id) > 0) {
            // ── Cetak 1 jurnal.
            $jurnal = $this->jurnalModel->getJurnalDetail(static::intVal($id));
            if (! $jurnal) {
                return redirect()->to('guru/jurnal')->with('error', 'Jurnal tidak ditemukan.');
            }

            $isOwner = static::intVal($jurnal->id_guru) === static::intVal($guru->id_guru);
            if (! $isOwner && ! $this->isAdmin() && ! $this->isKepsek()) {
                return redirect()->to('guru/jurnal')->with('error', 'Anda tidak memiliki akses ke jurnal ini.');
            }

            $data = [
                'setting' => $setting,
                'guru' => $guru,
                'jurnal' => $jurnal,
                'is_single' => true,
                'tp_active' => $tData['tp'],
                'smt_active' => $tData['smt'],
            ];
        } else {
            // ── Rekap bulanan (urutan kronologis, filter kelas/mapel dipertahankan).
            $f = $this->filterPeriode();

            $jurnals = $this->jurnalModel->getRiwayatBulan(
                static::intVal($guru->id_guru),
                static::intVal($tData['tp']->id_tp ?? 1),
                static::intVal($tData['smt']->id_smt ?? 1),
                $f['mulai'], $f['selesai'],
                ['id_kelas' => $f['id_kelas'], 'id_mapel' => $f['id_mapel']],
                true
            );

            $data = [
                'setting' => $setting,
                'guru' => $guru,
                'jurnals' => $jurnals,
                'bulan' => $f['bulan'],
                'tahun' => $f['tahun'],
                'is_single' => false,
                'tp_active' => $tData['tp'],
                'smt_active' => $tData['smt'],
            ];
        }

        return view('guru.jurnal.cetak', $data);
    }
}

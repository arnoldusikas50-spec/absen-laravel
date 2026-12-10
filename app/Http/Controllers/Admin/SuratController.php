<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Libraries\CetakGambar;
use App\Libraries\SuratNomor;
use App\Libraries\SuratTeguranLevel;
use App\Libraries\TteQr;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\DashboardModel;
use App\Services\AttendancePenaltyService;
use App\Services\NotificationService;
use App\Services\SuratPanggilanService;
use App\Services\SuratTeguranService;
use Dompdf\Dompdf;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk surat teguran dan surat panggilan guru.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class SuratController extends BaseController
{
    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * List Surat Teguran
     */
    public function suratTeguran(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $bulan = (int) ($this->request->query('bulan') ?: date('n'));
        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));

        // Normalisasi supaya parameter ngawur tidak sampai ke query —
        // ?bulan=abc akan membuat halaman kosong tanpa penjelasan.
        $bulan = ($bulan >= 1 && $bulan <= 12) ? $bulan : (int) date('n');
        $tahun = ($tahun >= 2000 && $tahun <= 2100) ? $tahun : (int) date('Y');

        // Fetch Settings & User Data FIRST (Required for Layout)
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        $user = $this->getUser();

        $db = DB::connection();

        // Lazy check table
        $adaTabel = Schema::hasTable('absensi_surat_teguran');

        $letters = collect([]);
        $kandidat = [];

        if ($adaTabel) {
            $letters = $db->table('absensi_surat_teguran as a')
                ->select('a.*', 'g.nama_guru', 'g.nip', 'g.id_user') // Join to get guru info
                ->join('master_guru as g', 'g.id_guru', '=', 'a.id_guru')
                ->where('a.bulan', $bulan)
                ->where('a.tahun', $tahun)
                ->orderBy('a.nomor_urut', 'desc')
                ->get();

            $kandidat = $this->kandidatSuratTeguran($db, $letters, $bulan, $tahun);
        }

        $data = [
            'title' => 'Surat Teguran',
            'judul' => 'Surat Teguran Guru',
            'letters' => $letters->all(),
            'kandidat' => $kandidat,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'adaTabel' => $adaTabel,
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $user,
        ];

        return view('admin.presensi.surat_teguran', $data);
    }

    /**
     * Guru yang alpha bulan ini sudah melewati ambang tapi belum punya
     * surat di periode itu.
     *
     * Daftar ini memanggil apa pun yang bisa mengubah data —
     * alpha dihitung lewat calculateTeacherMonthlyAlpha() yang hanya membaca.
     * Section ini murni untuk memutuskan apakah operator ingin menerbitkan
     * manual lewat tombol di halaman.
     *
     * @param  iterable<\stdClass>  $letters
     * @return list<array{id_guru:int,nama_guru:string,nip:string,alpha:int,level:int}>
     */
    private function kandidatSuratTeguran(Connection $db, iterable $letters, int $bulan, int $tahun): array
    {
        if (! Schema::hasTable('master_guru')) {
            return [];
        }

        try {
            $guruList = $db->table('users as u')
                ->select('u.id', 'g.id_guru', 'g.nama_guru', 'g.nip')
                ->join('master_guru as g', 'g.id_user', '=', 'u.id')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)
                ->where('u.active', 1)
                ->groupBy('u.id', 'g.id_guru', 'g.nama_guru', 'g.nip')
                ->get();

            // Guru yang sudah punya surat di periode ini tidak perlu
            // diusulkan lagi — termasuk yang suratnya dibatalkan, karena
            // slot-nya masih terisi dan surat baru tidak akan terbit.
            $sudahPunya = [];
            foreach ($letters as $l) {
                $sudahPunya[static::intVal($l->id_guru)] = true;
            }

            $absenSetting = (new AttendanceSettingModel)->first();
            $penaltySvc = new AttendancePenaltyService;
            $ambangAwal = SuratTeguranLevel::ambang()[0];
            $svcTeguran = new SuratTeguranService;

            $kandidat = [];
            foreach ($guruList as $g) {
                $idGuru = static::intVal($g->id_guru ?? 0);
                if ($idGuru <= 0 || isset($sudahPunya[$idGuru])) {
                    continue;
                }

                // Kepala sekolah tidak pernah jadi kandidat — beliau yang
                // menandatangani surat teguran guru, bukan yang ditegur.
                if ($svcTeguran->adalahKepalaSekolah($idGuru)) {
                    continue;
                }

                $alpha = $penaltySvc->calculateTeacherMonthlyAlpha(
                    static::intVal($g->id),
                    $bulan,
                    $tahun,
                    $absenSetting
                );

                $level = SuratTeguranLevel::levelUntukAlpha($alpha);
                if ($level === null || $alpha < $ambangAwal) {
                    continue;
                }

                $kandidat[] = [
                    'id_guru' => $idGuru,
                    'nama_guru' => static::strVal($g->nama_guru ?? '-'),
                    'nip' => static::strVal($g->nip ?? ''),
                    'alpha' => $alpha,
                    'level' => $level,
                ];
            }

            // Yang paling parah di atas (urutan alpha menurun).
            usort($kandidat, static fn ($a, $b) => $b['alpha'] <=> $a['alpha']);

            return $kandidat;
        } catch (\Throwable $e) {
            Log::error('[suratTeguran] gagal hitung kandidat: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Hitung alpha untuk periode (bulan/tahun) sebuah surat — metode kanonik
     * yang sama dengan saat penerbitan (CronController::generateWarningLetters).
     */
    private function alphaForLetterPeriod(int $userId, int $bulan, int $tahun, ?object $setting): int
    {
        try {
            if ($userId <= 0) {
                return 0;
            }
            $penaltyService = new AttendancePenaltyService;

            return $penaltyService->calculateTeacherMonthlyAlpha($userId, $bulan, $tahun, $setting);
        } catch (\Throwable $e) {
            Log::error('alphaForLetterPeriod gagal: '.$e->getMessage());

            return 0;
        }
    }

    /**
     * Rakit data view PDF surat teguran dari satu baris arsip.
     *
     * Satu sumber untuk unduh admin dan kirim PDF personal: snapshot
     * alpha, nomor tersimpan, tanggal terbit, dan QR TTE semuanya dari
     * arsip — isi dokumen identik di semua jalur.
     *
     * @return array<string, mixed>
     */
    private function dataPdfSuratTeguran(\stdClass $letter): array
    {
        $db = DB::connection();

        // 1. Settings
        $attSetting = new AttendanceSettingModel;
        $baseSetting = $attSetting->first();
        if (! $baseSetting) {
            $baseSetting = (object) [];
        } // Prevent crash if empty

        $globalSetting = $this->getSettingRow();
        // Merge ke stdClass: nilai absensi_setting + setting global; pemakai
        // hanya membaca properti, jadi bentuk model Eloquent tidak diperlukan.
        $setting = (object) ($baseSetting instanceof AttendanceSettingModel ? $baseSetting->getAttributes() : []);
        if ($globalSetting) {
            foreach (get_object_vars($globalSetting) as $key => $val) {
                if (! isset($setting->$key)) {
                    $setting->$key = $val;
                }
            }
        }
        // Defaults
        if (! isset($setting->logo_kiri)) {
            $setting->logo_kiri = null;
        }
        if (! isset($setting->nama_sekolah)) {
            $setting->nama_sekolah = 'Sekolah';
        }
        if (! isset($setting->kota)) {
            $setting->kota = 'Kota';
        }

        // 2. Gunakan snapshot jumlah_alpha dari database agar isi arsip tetap (immutable)
        $jumlahAlpha = static::intVal($letter->jumlah_alpha ?? 0);
        if ($jumlahAlpha <= 0) {
            $calcAlpha = $this->alphaForLetterPeriod(
                static::intVal($letter->id_user ?? 0),
                (int) ($letter->bulan ?? date('n')),
                (int) ($letter->tahun ?? date('Y')),
                $setting
            );
            $jumlahAlpha = max(static::intVal($letter->level ?? 0), $calcAlpha);
        }

        // Guru Data
        $guru = $letter; // Already joined

        // Text
        $teguranText = SuratTeguranLevel::label(static::intVal($letter->level ?? 0));

        // Rincian tanggal alpha (sumber tunggal yang sama dengan angka
        // snapshot di atas) untuk kalimat "tanggal 1, 3 dan 4 ..." di PDF.
        $alphaDates = [];
        $userIdSurat = static::intVal($letter->id_user ?? 0);
        if ($userIdSurat > 0) {
            try {
                $alphaDates = (new AttendancePenaltyService)->teacherMonthlyAlphaDates(
                    $userIdSurat,
                    (int) ($letter->bulan ?? date('n')),
                    (int) ($letter->tahun ?? date('Y')),
                    $setting
                );
            } catch (\Throwable $e) {
                Log::error('[SuratTeguran] rincian tanggal alpha gagal: '.$e->getMessage());
            }
        }

        // Images
        $logoBase64 = CetakGambar::dataUri($setting->logo_kiri ?? null);
        $kopBase64 = CetakGambar::dataUri($setting->kopsekolah ?? null);

        // Nomor Surat (format dapat dikonfigurasi di /settings)
        $nomorSurat = SuratNomor::build(
            static::intVal($letter->nomor_urut ?? 0),
            (int) ($letter->bulan ?? date('n')),
            (int) ($letter->tahun ?? date('Y')),
            $setting,
            static::intVal($letter->level ?? 0),
            $letter->created_at ? date('d-m-Y', (strtotime(static::strVal($letter->created_at)) ?: time())) : null
        );

        $viewData = [
            'setting' => $setting,
            'guru' => $guru,
            'jumlah_alpha' => $jumlahAlpha,
            'tingkat_teguran' => $teguranText,
            'kepsek_nama' => $setting->kepsek ?? '..........................',
            'kepsek_nip' => $setting->nip ?? '..........................', // Use nip from setting directly
            'nip' => $setting->nip ?? '..........................', // Alias for view if used
            'logo_base64' => $logoBase64,
            'kop_base64' => $kopBase64,
            'nomor_surat' => $nomorSurat,
            'periode_bulan' => (int) ($letter->bulan ?? date('n')),
            'periode_tahun' => (int) ($letter->tahun ?? date('Y')),
            // Tanggal surat = tanggal terbit arsip, bukan tanggal cetak.
            'tanggal_terbit' => ! empty($letter->created_at) ? static::strVal($letter->created_at) : null,
            // Daftar tanggal alpha periode surat untuk rincian di badan surat.
            'alpha_dates' => $alphaDates,
        ];

        // QR TTE pengganti tanda tangan basah Kepsek
        $tteKode = TteQr::verificationCode(
            $nomorSurat, static::intVal($letter->id_guru), static::intVal($letter->level), static::intVal($letter->bulan), static::intVal($letter->tahun)
        );
        $viewData['tte_kode'] = $tteKode;
        $viewData['tte_qr'] = TteQr::dataUri(
            TteQr::payload(
                $nomorSurat, static::strVal($guru->nama_guru ?? '-'), static::strVal($guru->nip ?? '-'),
                $teguranText, static::intVal($jumlahAlpha), $tteKode,
                static::strVal($setting->kepsek ?? ''), static::strVal($setting->nip ?? ''),
                static::strVal($setting->sekolah ?? '')
            )
        );

        return $viewData;
    }

    /**
     * Download Surat Teguran PDF (Admin)
     */
    public function downloadTeguran(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();

        $letter = $db->table('absensi_surat_teguran as a')
            ->join('master_guru as g', 'g.id_guru', '=', 'a.id_guru')
            ->where('a.id', $id)
            ->first();

        if (! $letter) {
            return redirect()->back()->with('error', 'Data surat tidak ditemukan');
        }

        if (($letter->status ?? 'aktif') === 'dibatalkan') {
            return redirect()->back()->with('error', 'Surat teguran ini telah dibatalkan karena izin/dispensasi resmi disetujui');
        }

        // Reconstruct Context for PDF Generation (satu sumber via helper)
        $viewData = $this->dataPdfSuratTeguran($letter);

        // Reuse the teacher view since it's the same letter
        $html = view('members.guru.surat_teguran_pdf', $viewData);

        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->set_option('isRemoteEnabled', true);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = "Surat_Teguran_{$letter->level}_Hari_{$letter->nama_guru}.pdf";

        $dompdf->stream($filename, ['Attachment' => false]);
        exit;
    }

    /**
     * Daftar surat panggilan siswa, plus form input manual.
     *
     * GET /admin/presensi/surat-panggilan?bulan=MM&tahun=YYYY
     */
    public function suratPanggilan(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $bulan = (int) ($this->request->query('bulan') ?: date('n'));
        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));

        // Normalisasi supaya parameter ngawur tidak sampai ke query.
        $bulan = ($bulan >= 1 && $bulan <= 12) ? $bulan : (int) date('n');
        $tahun = ($tahun >= 2000 && $tahun <= 2100) ? $tahun : (int) date('Y');

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        $db = DB::connection();

        $letters = [];
        $kandidat = [];
        $rekap = [];
        $teguranSiswa = [];
        $adaTabel = Schema::hasTable(SuratPanggilanService::TABEL);

        if ($adaTabel) {
            // Hanya surat milik siswa AKTIF (buku_induk.status = '1').
            // Surat siswa LULUS/PINDAH/KELUAR tidak ditampilkan di daftar
            // (arsip fisiknya tetap tersimpan di tabel).
            $lq = DB::table(SuratPanggilanService::TABEL.' as p')
                ->select('p.*', 's.nama', 's.nis', 's.nisn', 's.kelas_awal')
                ->join('master_siswa as s', 's.id_siswa', '=', 'p.id_siswa')
                ->where('p.bulan', $bulan)
                ->where('p.tahun', $tahun);
            try {
                if (Schema::hasTable('buku_induk')) {
                    $lq->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'p.id_siswa')
                        ->where(function ($q) {
                            $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                        });
                }
            } catch (\Throwable $e2) {
            }
            // View memproses daftar ini dengan array_filter/foreach, jadi
            // collection dari query harus diubah menjadi array biasa.
            $letters = $lq->orderBy('p.nomor_urut', 'desc')
                ->get()->all();

            // Deteksi siswa yang wali kelasnya sudah punya surat teguran aktif
            // pada bulan ini, untuk ditampilkan badge alpha di bulan berjalan.
            // Rantai: siswa → kelas_siswa → master_kelas.guru_id →
            // absensi_surat_teguran.id_guru (aktif, bulan ini).
            $teguranSiswa = [];
            if (Schema::hasTable('absensi_surat_teguran')
                && Schema::hasTable('master_kelas')
                && Schema::hasTable('kelas_siswa')) {
                try {
                    $teguran = $db->table('absensi_surat_teguran')
                        ->select('id_guru')
                        ->where('bulan', $bulan)
                        ->where('tahun', $tahun)
                        ->where('status', 'aktif')
                        ->get();
                    $idGuruTeguran = [];
                    foreach ($teguran as $t) {
                        $idGuruTeguran[] = static::intVal($t->id_guru ?? 0);
                    }
                    if (! empty($idGuruTeguran)) {
                        $idKelasTeguran = $db->table('master_kelas')
                            ->select('id_kelas')
                            ->whereIn('guru_id', $idGuruTeguran)
                            ->get()->all();
                        $idKelasList = array_values(
                            array_unique(array_map(fn ($r) => static::intVal($r->id_kelas ?? 0), $idKelasTeguran))
                        );
                        if (! empty($idKelasList)) {
                            $siswaTeguran = $db->table('kelas_siswa')
                                ->select('id_siswa')
                                ->whereIn('id_kelas', $idKelasList)
                                ->get();
                            foreach ($siswaTeguran as $s) {
                                $teguranSiswa[static::intVal($s->id_siswa ?? 0)] = true;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    Log::error('[suratPanggilan] gagal deteksi surat teguran: '.$e->getMessage());
                }
            }
        }

        // Kandidat untuk input manual: siswa yang alpha-nya sudah melewati
        // ambang tapi belum punya surat di periode ini.
        if ($adaTabel && Schema::hasTable('presensi_siswa')) {
            try {
                $absenSetting = (new AttendanceSettingModel)->first();
                $ctx = SuratPanggilanService::buildContext($bulan, $tahun);
                $rekap = SuratPanggilanService::rekapAlphaBulan($ctx);

                $sudahPunya = [];
                foreach ($letters as $l) {
                    // Surat yang pernah dibatalkan bukan alasan untuk
                    // menyembunyikan kandidatnya: alpha hari ini tetap bicara.
                    if (($l->status ?? 'aktif') !== 'aktif') {
                        continue;
                    }
                    $sudahPunya[static::intVal($l->id_siswa)] = true;
                }

                foreach ($rekap as $idSiswa => $r) {
                    if (isset($sudahPunya[$idSiswa])) {
                        continue;
                    }
                    if (static::intVal($r['alpha']) < SuratPanggilanService::AMBANG[0]) {
                        continue;
                    }
                    $siswa = $db->table('master_siswa')
                        ->select('id_siswa', 'nama', 'nis')
                        ->where('id_siswa', $idSiswa)
                        ->first();
                    if (! $siswa) {
                        continue;
                    }
                    $kandidat[] = [
                        'id_siswa' => $idSiswa,
                        'nama' => $siswa->nama,
                        'nis' => $siswa->nis,
                        'alpha' => static::intVal($r['alpha']),
                        'terlambat' => static::intVal($r['terlambat']),
                        'level' => SuratPanggilanService::levelTercapai(static::intVal($r['alpha'])),
                    ];
                }

                usort($kandidat, static fn ($a, $b) => $b['alpha'] <=> $a['alpha']);
            } catch (\Throwable $e) {
                Log::error('[suratPanggilan] gagal hitung kandidat: '.$e->getMessage());
                $kandidat = [];
            }
        }

        return view('admin.presensi.surat_panggilan', [
            'title' => 'Surat Panggilan Orang Tua',
            'judul' => 'Surat Panggilan Orang Tua',
            'setting' => $setting,
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'letters' => $letters,
            'kandidat' => $kandidat,
            // Alpha live per siswa (dari data absen real saat ini) untuk
            // penanda drift: snapshot surat yang beda dari angka ini
            // berarti perlu Hitung Ulang.
            'alpha_live' => array_map(
                static fn ($r) => ['alpha' => static::intVal($r['alpha']), 'terlambat' => static::intVal($r['terlambat'])],
                $rekap
            ),
            'bulan' => $bulan,
            'tahun' => $tahun,
            'adaTabel' => $adaTabel,
            'teguranSiswa' => $teguranSiswa,
        ]);
    }

    /**
     * Kirim notifikasi WA/Telegram ke wali kelas untuk surat panggilan
     * yang sudah terbit pada bulan/tahun tertentu (manual trigger dari admin).
     *
     * POST /admin/presensi/surat-panggilan/notifikasi
     * Body: bulan, tahun
     */
    public function kirimNotifikasiPanggilan(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->respond(false, 'Method tidak diizinkan', null, null, 405);
        }

        $bulan = static::intVal($this->request->input('bulan') ?: date('n'));
        $tahun = static::intVal($this->request->input('tahun') ?: date('Y'));

        if ($bulan < 1 || $bulan > 12) {
            return $this->respond(false, 'Bulan tidak valid.', null, null, 422);
        }
        if ($tahun < 2000 || $tahun > 2100) {
            return $this->respond(false, 'Tahun tidak valid.', null, null, 422);
        }

        $db = DB::connection();
        if (! Schema::hasTable(SuratPanggilanService::TABEL)) {
            return $this->respond(false, 'Tabel surat panggilan belum dibuat.', null, null, 422);
        }

        try {
            $ctx = SuratPanggilanService::buildContext($bulan, $tahun);
            $hasil = SuratPanggilanService::generate($bulan, $tahun, $ctx);

            if (empty($hasil['detail'])) {
                return $this->respond(
                    true,
                    'Tidak ada surat panggilan baru untuk periode ini.',
                    ['diterbitkan' => 0, 'terkirim' => 0]
                );
            }

            $daftar = SuratPanggilanService::buildDaftarPanggilanDenganWaliKelas(
                $bulan,
                $tahun,
                $hasil['detail']
            );

            $notification = new NotificationService;
            $terkirim = $notification->notifySuratPanggilan($daftar, static::strVal($bulan), static::strVal($tahun));
            $ortuTerkirim = $notification->lastPanggilanOrtuTerkirim;

            return $this->respond(
                true,
                'Notifikasi terkirim ke '.$terkirim.' wali kelas'
                    .($ortuTerkirim > 0
                        ? ' dan WA langsung ke orang tua sebanyak '.$ortuTerkirim.' pesan.'
                        : '. WA langsung ke orang tua tidak terkirim (nomor HP orang tua kosong atau kanal WA personal nonaktif).'),
                [
                    'diterbitkan' => static::intVal($hasil['diterbitkan']),
                    'terkirim' => static::intVal($terkirim),
                    'ortu_terkirim' => static::intVal($ortuTerkirim),
                    'gagal' => static::intVal($hasil['gagal']),
                ]
            );
        } catch (\Throwable $e) {
            Log::error('[kirimNotifikasiPanggilan] '.$e->getMessage());

            return $this->respond(false, 'Gagal mengirim notifikasi — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Buat surat panggilan manual.
     *
     * POST /admin/presensi/surat-panggilan/buat
     * Body: id_siswa, bulan, tahun, level, keterangan
     */
    public function buatSuratPanggilan(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->respond(false, 'Method tidak diizinkan', null, null, 405);
        }

        $idSiswa = static::intVal($this->request->input('id_siswa') ?? 0);
        $bulan = static::intVal($this->request->input('bulan') ?: date('n'));
        $tahun = static::intVal($this->request->input('tahun') ?: date('Y'));
        $level = static::intVal($this->request->input('level') ?? 0);
        $ket = trim(static::strVal($this->request->input('keterangan') ?? ''));

        if ($idSiswa <= 0) {
            return $this->respond(false, 'Pilih siswa terlebih dahulu.');
        }

        $hasil = SuratPanggilanService::buatManual($idSiswa, $bulan, $tahun, $level, $ket);

        if (! $hasil['ok']) {
            return $this->respond(false, $hasil['message'], null, null, 422);
        }

        $db = DB::connection();
        $nama = $db->table('master_siswa')->select('nama')->where('id_siswa', $idSiswa)->first();
        $namaSiswa = $nama->nama ?? ('siswa #'.$idSiswa);

        return $this->respond(
            true,
            'Surat panggilan untuk '.$namaSiswa.' berhasil dibuat.',
            ['id' => $hasil['id'] ?? null]
        );
    }

    /**
     * Terbitkan surat teguran guru secara manual.
     *
     * POST /admin/presensi/surat-teguran/buat
     * Body: id_guru, bulan, tahun, keterangan (opsional)
     *
     * Level TIDAK diterima dari request. Alfa guru dihitung ulang di sini dan
     * tingkat yang terbit ditentukan SuratTeguranService — level terberat yang
     * sudah dilampaui. Menerima level dari klien berarti operator bisa membuat
     * surat tingkat I untuk guru yang sudah punya tingkat III.
     *
     * Alpha juga dicek ulang di sini. Tombol di halaman sudah menampilkan
     * kandidat, tapi angka itu bisa basi beberapa detik setelahnya; lebih baik
     * menolak dengan jelas daripada menerbitkan surat ke orang yang Sending
     * sudah kembali hadir.
     *
     * Catatan: keputusan untuk mengabaikan angka alpha dan menerbitkan
     * surat paksa tetap perlu dibiarkan ada di sistem, tapi harus lewat
     * keputusan sadar — bukan tombol yang diam-diam mengabaikan perhitungan.
     */
    public function buatSuratTeguran(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->respond(false, 'Method tidak diizinkan', null, null, 405);
        }

        $idGuru = static::intVal($this->request->input('id_guru') ?? 0);
        $bulan = static::intVal($this->request->input('bulan') ?: date('n'));
        $tahun = static::intVal($this->request->input('tahun') ?: date('Y'));

        if ($idGuru <= 0) {
            return $this->respond(false, 'Pilih guru terlebih dahulu.');
        }

        $db = DB::connection();
        $absenSetting = (new AttendanceSettingModel)->first();

        // Alpha dihitung dari user, bukan dari id_guru: yang punya catatan
        // absensi adalah akun guru. id_guru → id_user selalu dari master_guru,
        // dan kalau kolomnya kosong alpha tidak bisa dihitung sama sekali —
        // surat yang terbit dengan angka tebakan akan masuk arsip sekolah.
        $guru = $db->table('master_guru')
            ->select('id_user', 'nama_guru')
            ->where('id_guru', $idGuru)
            ->first();

        if (! $guru) {
            return $this->respond(false, 'Data guru tidak ditemukan.', null, null, 404);
        }

        $userId = static::intVal($guru->id_user ?? 0);
        if ($userId <= 0) {
            return $this->respond(false, 'Guru ini belum terhubung ke akun presensi, alpha tidak bisa dihitung.');
        }

        $alpha = (new AttendancePenaltyService)
            ->calculateTeacherMonthlyAlpha($userId, $bulan, $tahun, $absenSetting);

        $svc = new SuratTeguranService;
        $svc->sinkronkan($idGuru, $alpha, static::strVal($bulan), static::strVal($tahun));

        $terbit = $svc->terbitkan($idGuru, $alpha, static::strVal($bulan), static::strVal($tahun));

        if ($terbit === null) {
            return $this->respond(
                false,
                'Surat tidak diterbitkan. Kemungkinan: guru sudah punya surat di periode ini, '
                .'atau alpha-nya belum melewati ambang.',
                null,
                null,
                422
            );
        }

        // Notifikasi best-effort: jalur cron mengirim via notifyWarningLetter,
        // jalur manual selama ini diam sehingga surat terbit tanpa kabar ke
        // guru. Kegagalan kirim tak membatalkan surat yang sudah terbit.
        $hasil = $this->kirimNotifikasiTeguran(
            static::strVal($guru->nama_guru ?? ''),
            static::intVal($terbit['level']),
            $bulan,
            $tahun,
            $userId
        );

        return $this->respond(
            true,
            'Surat teguran berhasil dibuat. '.$hasil['pesan'],
            ['id' => $terbit['id'], 'level' => $terbit['level']]
        );
    }

    /**
     * Batalkan surat teguran.
     *
     * POST /admin/presensi/surat-teguran/batal/{id}
     *
     * Dibatalkan, bukan dihapus — surat yang sudah keluar dari sekolah tetap
     * harus bisa dibuktikan keberadaannya. Ditandai pembatalan MANUAL supaya
     * sinkronisasi otomatis tidak menghidupkan kembalinya: keputusan operator
     * tidak ditimpa perhitungan alpha.
     */
    public function batalkanSuratTeguran(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID surat tidak valid.');
        }

        $db = DB::connection();
        $alasan = trim(static::strVal($this->request->input('alasan') ?? ''));
        $letter = $db->table('absensi_surat_teguran')->where('id', $id)->first();

        if (! $letter) {
            return $this->respond(false, 'Surat tidak ditemukan.', null, null, 404);
        }

        $update = [
            'status' => 'dibatalkan',
            'keterangan_batal' => $alasan !== ''
                ? $alasan
                : 'Dibatalkan manual oleh operator',
        ];

        // Tanpa penanda ini, sinkronkan() akan menghidupkan kembali surat ini
        // pada evaluation berikutnya begitu alpha-nya kembali di atas ambang.
        if (Schema::hasColumn('absensi_surat_teguran', 'dibatalkan_otomatis')) {
            $update['dibatalkan_otomatis'] = 0;
        }

        $db->table('absensi_surat_teguran')->where('id', $id)->update($update);

        return $this->respond(true, 'Surat teguran dibatalkan.');
    }

    /**
     * Kirim FILE PDF surat teguran ke WA/Telegram PERSONAL guru.
     *
     * POST /admin/presensi/surat-teguran/kirim/{id}
     *
     * Untuk surat yang terbit sebelum notifikasi manual ada, atau yang
     * pengirimannya gagal — tanpa menerbitkan surat baru. Isi PDF identik
     * dengan unduhan (satu builder data). Sengaja HANYA ke personal, tanpa
     * fallback/pengumuman grup: dokumen pribadi tidak boleh terekspos.
     */
    public function kirimSuratTeguran(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->respond(false, 'Method tidak diizinkan', null, null, 405);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID surat tidak valid.');
        }

        $db = DB::connection();
        $letter = $db->table('absensi_surat_teguran as a')
            ->select('a.*', 'g.nama_guru', 'g.id_user')
            ->join('master_guru as g', 'g.id_guru', '=', 'a.id_guru')
            ->where('a.id', $id)
            ->first();

        if (! $letter) {
            return $this->respond(false, 'Surat tidak ditemukan.', null, null, 404);
        }

        if (($letter->status ?? 'aktif') === 'dibatalkan') {
            return $this->respond(false, 'Surat sudah dibatalkan, PDF tidak dikirim.', null, null, 422);
        }

        $userId = static::intVal($letter->id_user ?? 0);
        if ($userId <= 0) {
            return $this->respond(false, 'Guru belum terhubung ke akun presensi, tujuan personal tidak diketahui.', null, null, 422);
        }

        // Render PDF arsip ke berkas sementara (isi identik dengan unduhan).
        $tmpFile = '';
        try {
            $viewData = $this->dataPdfSuratTeguran($letter);
            $html = view('members.guru.surat_teguran_pdf', $viewData);

            $dompdf = new Dompdf;
            $dompdf->set_option('isHtml5ParserEnabled', true);
            $dompdf->set_option('isRemoteEnabled', true);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();

            $tmpDir = storage_path('app').'/'.'temp'.DIRECTORY_SEPARATOR;
            if (! is_dir($tmpDir)) {
                mkdir($tmpDir, 0755, true);
            }
            $namaFile = 'Surat_Teguran_'.static::intVal($letter->level ?? 0).'_Hari_'
                .preg_replace('/[^A-Za-z0-9_-]+/', '_', static::strVal($letter->nama_guru ?? 'Guru')).'.pdf';
            $tmpFile = $tmpDir.'teguran_'.$id.'_'.date('YmdHis').'.pdf';
            file_put_contents($tmpFile, $dompdf->output());
        } catch (\Throwable $e) {
            Log::error('[SuratTeguran] render PDF kirim gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal membuat berkas PDF — periksa log aplikasi.');
        }

        try {
            $caption = 'Surat Teguran '.SuratTeguranLevel::label(static::intVal($letter->level ?? 0))
                .' — '.($letter->nama_guru ?? '');
            $notif = new NotificationService;
            $hasil = $notif->kirimDokumenPersonal(
                'teguran',
                $userId,
                $tmpFile,
                $namaFile,
                $caption,
                'teguran'
            );

            if ($hasil['ok']) {
                return $this->respond(
                    true,
                    'File PDF terkirim ke '.($hasil['channel'] === 'whatsapp' ? 'WhatsApp' : 'Telegram').' personal guru.',
                    ['channel' => $hasil['channel']]
                );
            }

            return $this->respond(false, 'PDF gagal dikirim ke personal: '.$hasil['error']);
        } catch (\Throwable $e) {
            Log::error('[SuratTeguran] kirim PDF gagal: '.$e->getMessage());

            return $this->respond(false, 'PDF gagal dikirim ke personal — periksa log aplikasi.');
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * Kirim notifikasi surat teguran (grup + personal) secara best-effort.
     *
     * Dipakai jalur buat-manual dan kirim-ulang. Kegagalan kirim tak
     * membatalkan surat yang sudah terbit.
     *
     * @return array{ok:bool, pesan:string, channel:string}
     */
    private function kirimNotifikasiTeguran(string $namaGuru, int $level, int|string $bulan, int|string $tahun, int $userId): array
    {
        try {
            $notif = new NotificationService;
            $notif->notifyWarningLetter($namaGuru, $level, static::strVal($bulan), static::strVal($tahun), $userId);
            // lastChannel = hasil kaki personal: whatsapp/telegram (DM sampai),
            // grup (DM gagal, sudah diumumkan di grup), preferensi-mati,
            // tidak-terkirim, '' (kanal personal mati — hanya kaki grup jalan).
            $via = static::strVal($notif->lastChannel);
            $err = trim(static::strVal($notif->lastError));
            if (in_array($via, ['whatsapp', 'telegram'], true)) {
                return [
                    'ok' => true,
                    'pesan' => 'Notifikasi terkirim ke guru via '
                        .($via === 'whatsapp' ? 'WhatsApp.' : 'Telegram.'),
                    'channel' => $via,
                ];
            }
            if ($via === 'grup') {
                return [
                    'ok' => true,
                    'pesan' => 'Pesan pribadi gagal terkirim, tetapi sudah diumumkan di grup.',
                    'channel' => $via,
                ];
            }
            if ($via === 'preferensi-mati') {
                return [
                    'ok' => true,
                    'pesan' => 'Guru menonaktifkan notifikasi teguran; pengumuman grup tetap dikirim bila kanal grup aktif.'
                        .($err !== '' ? ' ('.$err.')' : ''),
                    'channel' => $via,
                ];
            }
            if ($via === '' && $err === '') {
                return ['ok' => true, 'pesan' => 'Kanal personal mati; pengumuman grup dikirim.', 'channel' => 'grup'];
            }
            $pesan = 'Notifikasi gagal dikirim'.($err !== '' ? ': '.$err : '.');
            Log::error('[SuratTeguran] notifikasi gagal untuk '.$namaGuru.': '.$pesan);

            return ['ok' => false, 'pesan' => $pesan, 'channel' => $via !== '' ? $via : 'tidak-terkirim'];
        } catch (\Throwable $e) {
            Log::error('[SuratTeguran] notifikasi gagal untuk '.$namaGuru.': '.$e->getMessage());

            return ['ok' => false, 'pesan' => 'Notifikasi gagal dikirim.', 'channel' => 'tidak-terkirim'];
        }
    }

    /**
     * Batalkan surat panggilan.
     *
     * POST /admin/presensi/surat-panggilan/batal/{id}
     *
     * Dibatalkan, bukan dihapus — surat yang sudah keluar dari sekolah tetap
     * harus bisa dibuktikan keberadaannya.
     */
    public function batalkanSuratPanggilan(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID surat tidak valid.');
        }

        $alasan = trim(static::strVal($this->request->input('alasan') ?? ''));
        $ok = SuratPanggilanService::batalkan($id, $alasan);

        if (! $ok) {
            return $this->respond(false, 'Surat tidak ditemukan atau gagal dibatalkan.', null, null, 404);
        }

        return $this->respond(true, 'Surat panggilan dibatalkan.');
    }

    /**
     * Hitung ulang surat panggilan satu periode agar sesuai data absen real.
     *
     * POST /admin/presensi/surat-panggilan/hitung-ulang
     * Body: bulan, tahun
     *
     * Snapshot jumlah_alpha/jumlah_terlambat surat aktif dihitung ulang
     * dari tabel presensi siswa (aturan hari efektif yang sama dengan
     * cron & rekap). Surat yang syarat alphanya sudah gugur dibatalkan
     * otomatis. Level dan penerima tidak diubah.
     */
    public function hitungUlangSuratPanggilan(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->respond(false, 'Method tidak diizinkan', null, null, 405);
        }

        $bulan = static::intVal($this->request->input('bulan') ?: date('n'));
        $tahun = static::intVal($this->request->input('tahun') ?: date('Y'));
        if ($bulan < 1 || $bulan > 12) {
            return $this->respond(false, 'Bulan tidak valid.');
        }
        if ($tahun < 2000 || $tahun > 2100) {
            return $this->respond(false, 'Tahun tidak valid.');
        }

        $db = DB::connection();
        if (! Schema::hasTable(SuratPanggilanService::TABEL)) {
            return $this->respond(false, 'Tabel surat panggilan belum dibuat. Jalankan php artisan migrate.');
        }

        try {
            $absenSetting = (new AttendanceSettingModel)->first();
            $setting = $this->getSettingRow();
            $ctx = SuratPanggilanService::buildContext($bulan, $tahun);
            $hasil = SuratPanggilanService::hitungUlang($bulan, $tahun, $ctx);
        } catch (\Throwable $e) {
            Log::error('[hitungUlangSuratPanggilan] '.$e->getMessage());

            return $this->respond(false, 'Gagal menghitung ulang — periksa log aplikasi.');
        }

        return $this->respond(
            true,
            'Hitung ulang selesai: '.static::intVal($hasil['dicek']).' surat dicek, '
                .static::intVal($hasil['diperbarui']).' diperbarui, '
                .static::intVal($hasil['dibatalkan']).' dibatalkan otomatis.',
            $hasil
        );
    }

    /**
     * Cetak PDF satu surat panggilan.
     *
     * GET /admin/presensi/surat-panggilan/{id}/pdf
     *
     * Angka alpha & keterlambatan memakai SNAPSHOT yang tersimpan saat surat
     * terbit, bukan dihitung ulang. Kalau dihitung ulang, surat yang dicetak
     * ulang tahun depan akan menampilkan angka berbeda dari yang pernah
     * dibaca orang tua — dan arsip jadi tidak bisa dipercaya.
     */
    public function downloadSuratPanggilan(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $id = static::intVal($id);
        $db = DB::connection();

        $letter = $db->table(SuratPanggilanService::TABEL.' as p')
            ->select('p.*', 's.nama', 's.nis', 's.nisn', 's.kelas_awal', 's.nama_ayah', 's.nohp_ayah', 's.nama_ibu', 's.nohp_ibu', 's.nama_wali', 's.nohp_wali')
            ->join('master_siswa as s', 's.id_siswa', '=', 'p.id_siswa')
            ->where('p.id', $id)
            ->first();

        if (! $letter) {
            return redirect()->back()->with('error', 'Data surat panggilan tidak ditemukan.');
        }

        if (($letter->status ?? 'aktif') === 'dibatalkan') {
            return redirect()->back()->with('error', 'Surat panggilan ini telah dibatalkan.');
        }

        $setting = $this->mergeSettingUntukSurat();

        $nomorSurat = SuratNomor::build(
            static::intVal($letter->nomor_urut ?? 0),
            (int) ($letter->bulan ?? date('n')),
            (int) ($letter->tahun ?? date('Y')),
            $setting,
            static::intVal($letter->level ?? 0),
            $letter->created_at ? date('d-m-Y', (strtotime(static::strVal($letter->created_at)) ?: time())) : null
        );

        $level = (int) ($letter->level ?? 3);
        $labelTingkat = SuratPanggilanService::LABEL_LEVEL[$level] ?? ('Tingkat ('.$level.')');

        // Penerima: pakai snapshot saat surat terbit; fallback ke data
        // sekarang hanya bila surat dibuat manual tanpa snapshot.
        $penerima = trim(static::strVal($letter->penerima ?? ''));
        if ($penerima === '') {
            $snap = SuratPanggilanService::snapshotPenerima(static::intVal($letter->id_siswa));
            $penerima = static::strVal($snap['penerima'] ?? '');
        }
        $nohp = trim(static::strVal($letter->nohp_penerima ?? ''));
        if ($nohp === '') {
            $snap = SuratPanggilanService::snapshotPenerima(static::intVal($letter->id_siswa));
            $nohp = static::strVal($snap['nohp_penerima'] ?? '');
        }

        $viewData = [
            'setting' => $setting,
            'letter' => $letter,
            'siswa' => $letter,
            'jumlah_alpha' => static::intVal($letter->jumlah_alpha ?? 0),
            'jumlah_terlambat' => static::intVal($letter->jumlah_terlambat ?? 0),
            'label_tingkat' => $labelTingkat,
            'penerima' => $penerima,
            'nohp_penerima' => $nohp,
            'nomor_surat' => $nomorSurat,
            'periode_bulan' => (int) ($letter->bulan ?? date('n')),
            'periode_tahun' => (int) ($letter->tahun ?? date('Y')),
            'logo_base64' => CetakGambar::dataUri($setting->logo_kiri ?? null),
            'kop_base64' => CetakGambar::dataUri($setting->kopsekolah ?? null),
        ];

        // QR TTE, sama seperti surat teguran — supaya surat panggilan bisa
        // diverifikasi tanpa harus menghubungi sekolah.
        $viewData['tte_kode'] = TteQr::verificationCode(
            $nomorSurat,
            static::intVal($letter->id_siswa),
            $level,
            static::intVal($letter->bulan),
            static::intVal($letter->tahun)
        );
        $viewData['tte_qr'] = TteQr::dataUri(
            TteQr::payload(
                $nomorSurat,
                static::strVal($letter->nama ?? '-'),
                static::strVal($letter->nis ?? '-'),
                $labelTingkat,
                static::intVal($letter->jumlah_alpha ?? 0),
                $viewData['tte_kode'],
                static::strVal($setting->kepsek ?? ''),
                static::strVal($setting->nip ?? ''),
                static::strVal($setting->sekolah ?? '')
            )
        );

        $html = view('admin.presensi.surat_panggilan_pdf', $viewData);

        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->set_option('isRemoteEnabled', true);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $namaFile = preg_replace('/[^A-Za-z0-9_-]+/', '_', static::strVal($letter->nama ?? 'Siswa'));

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="Surat_Panggilan_'.$namaFile.'.pdf"')
            ->body($dompdf->output());
    }

    /**
     * Gabungkan absensi_setting + setting global untuk kop surat.
     *
     * Dipisah supaya dipakai ulang oleh downloadSuratPanggilan() tanpa
     * menyalin 20 baris merge lagi.
     */
    private function mergeSettingUntukSurat(): \stdClass
    {
        $attSetting = (new AttendanceSettingModel)->first();

        $globalSetting = $this->getSettingRow();

        // stdClass dari atribut model: pemakai hanya membaca properti.
        $setting = (object) ($attSetting ? $attSetting->getAttributes() : []);
        if ($globalSetting) {
            foreach (get_object_vars($globalSetting) as $key => $val) {
                if (! isset($setting->$key)) {
                    $setting->$key = $val;
                }
            }
        }

        foreach (['logo_kiri' => null, 'nama_sekolah' => 'Sekolah', 'kota' => 'Kota', 'kepsek' => '..........................', 'nip' => '..........................'] as $k => $v) {
            if (! isset($setting->$k)) {
                $setting->$k = $v;
            }
        }

        return $setting;
    }

    // ─────────────────────────────────────────────────────────────────
    // KIRIM REKAP BULANAN PDF KE GRUP WA & TELEGRAM
    // ─────────────────────────────────────────────────────────────────
}

<?php

namespace App\Http\Controllers\Concerns;

use App\Services\AttendancePolicy;
use App\Services\PresensiBdrService;
use App\Services\SiswaDendaPembayaranService;
use App\Services\SiswaDendaService;
use App\Support\Attendance\Workday;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper presensi siswa untuk PresensiSiswaController (PresensiSiswaRekapHelpers).
 */
trait PresensiSiswaRekapHelpers
{
    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Rekap bulanan per kelas
    // ─────────────────────────────────────────────────────────────────────────

    public function rekapBulanan(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $idKelas = static::intVal($this->request->input('id_kelas'));
        $bulan = static::intVal($this->request->input('bulan'));
        $tahun = static::intVal($this->request->input('tahun'));
        $curYear = (int) date('Y');

        if (! $idKelas) {
            return $this->response->json(['status' => false, 'message' => 'Kelas wajib dipilih']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }
        if ($bulan < 1 || $bulan > 12 || $tahun < Workday::tahunTertua() || $tahun > $curYear + 1) {
            return $this->response->json(['status' => false, 'message' => 'Periode tidak valid']);
        }

        $rekap = $this->presensiModel->getRekapBulanan($idKelas, static::strVal($bulan), static::strVal($tahun));

        return $this->response->json(['status' => true, 'data' => $rekap]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HALAMAN REKAP PRESENSI BULANAN SISWA
    // Menampilkan rekapitulasi presensi bulanan siswa seperti guru di /admin/presensi/rekap
    // ─────────────────────────────────────────────────────────────────────────

    public function rekapBulananView(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->canManageSiswa()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $bulan = $this->request->query('bulan') ?? date('m');
        $tahun = $this->request->query('tahun') ?? date('Y');

        $data = $this->getRekapBulananData($bulan, $tahun, $this->idKelasRekapParam());
        if (($data['allowedKelas'] ?? null) === []) {
            return redirect()->to('dashboard')->with('error', 'Akun ini belum memiliki penugasan kelas.');
        }

        $data['user'] = $this->getUser();
        $data['judul'] = 'Rekap Presensi Siswa';
        $data['subjudul'] = 'Rekapitulasi Kehadiran Siswa Bulanan';
        $data['title'] = 'Rekap Presensi Bulanan Siswa';

        return view('admin.presensi.rekap_siswa', $data);
    }

    /**
     * Export Rekap Bulanan Siswa ke format Microsoft Excel (.xls)
     */
    public function exportRekapExcel(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $bulan = $this->request->query('bulan') ?? date('m');
        $tahun = $this->request->query('tahun') ?? date('Y');

        $data = $this->getRekapBulananData($bulan, $tahun, $this->idKelasRekapParam());
        if (($data['allowedKelas'] ?? null) === []) {
            return redirect()->to('dashboard')->with('error', 'Akun ini belum memiliki penugasan kelas.');
        }

        $data['user'] = $this->getUser();
        $kelasInfo = $data['kelasInfo'] ?? null;
        $namaKelasClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', is_object($kelasInfo) ? static::strVal($kelasInfo->nama_kelas ?? null) : 'Semua_Kelas');
        $filename = 'Rekap_Presensi_Siswa_'.$namaKelasClean.'_'.static::strVal($data['bulan'] ?? null).'-'.static::strVal($data['tahun'] ?? null).'.xls';

        $body = view('admin.presensi.rekap_siswa_excel', $data);

        return $this->response
            ->header('Content-Type', 'application/vnd.ms-excel; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->body($body);
    }

    /**
     * Export Rekap Bulanan Siswa ke format PDF (Dompdf A4 Landscape)
     */
    public function exportRekapPdf(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $bulan = $this->request->query('bulan') ?? date('m');
        $tahun = $this->request->query('tahun') ?? date('Y');

        $data = $this->getRekapBulananData($bulan, $tahun, $this->idKelasRekapParam());

        // Guru tanpa satu pun penugasan kelas tidak boleh jatuh ke rekap
        // semua kelas (id_kelas = 0 berarti seluruh kelas yang diizinkan).
        if (($data['allowedKelas'] ?? null) === []) {
            return redirect()->to('dashboard')->with('error', 'Akun ini belum memiliki penugasan kelas.');
        }

        $data['user'] = $this->getUser();
        $kelasInfoPdf = $data['kelasInfo'] ?? null;
        $namaKelasPdf = is_object($kelasInfoPdf) ? static::strVal($kelasInfoPdf->nama_kelas ?? null) : '';
        $data['title'] = 'Rekap Presensi Siswa '.($namaKelasPdf !== '' ? $namaKelasPdf : 'Semua Kelas')
            .' - '.static::strVal($data['bulan'] ?? null).'/'.static::strVal($data['tahun'] ?? null);

        $html = view('admin.presensi.rekap_siswa_pdf', $data);

        $dompdf = new Dompdf;
        $dompdf->set_option('isRemoteEnabled', true);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $namaKelasClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', is_object($kelasInfoPdf) ? static::strVal($kelasInfoPdf->nama_kelas ?? null) : 'Semua_Kelas');
        $filename = "Rekap_Presensi_Siswa_{$namaKelasClean}_{$bulan}-{$tahun}.pdf";
        $disposition = $this->request->query('download') ? 'attachment' : 'inline';

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', $disposition.'; filename="'.$filename.'"')
            ->body($dompdf->output());
    }

    /**
     * Daftar kelas yang boleh dipakai untuk rekap bulanan pengguna ini.
     * Dipakai dropdown kelas di modal "Rekap PDF" halaman mobile guru.
     */
    public function kelasRekapOptions(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->statusCode(403)->json([
                'status' => false,
                'message' => 'Akses ditolak',
            ]);
        }

        $hasBukuInduk = false;
        try {
            $hasBukuInduk = Schema::hasTable('buku_induk');
        } catch (\Throwable $e) {
            $hasBukuInduk = false;
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = $tp->id_tp ?? 1;
        $idSmt = $smt->id_smt ?? 1;

        [$kelases] = $this->daftarKelasRekap($hasBukuInduk, $idTp, $idSmt);

        $items = [];
        foreach ($kelases as $k) {
            $items[] = [
                'id' => static::intVal($k->id_kelas),
                'nama' => static::strVal($k->nama_kelas),
                'jumlah' => static::intVal($k->jumlah_siswa ?? 0),
            ];
        }

        return $this->response->json(['status' => true, 'kelas' => $items]);
    }

    /**
     * Parameter id_kelas: null = belum dipilih (pakai kelas pertama),
     * 0 = eksplisit "Semua Kelas", >0 = kelas tertentu.
     */
    private function idKelasRekapParam(): ?int
    {
        $raw = $this->request->query('id_kelas');
        if ($raw === null || $raw === '') {
            return null;
        }

        return max(0, static::intVal($raw));
    }

    /**
     * Daftar kelas aktif + batas akses guru untuk rekap bulanan.
     *
     * @return array{0: array<int, \stdClass>, 1: array<int, int>|null}
     */
    private function daftarKelasRekap(bool $hasBukuInduk, int $idTp, int $idSmt): array
    {
        $db = DB::connection();

        if ($hasBukuInduk) {
            $kelases = $db->table('master_kelas as mk')
                ->select('mk.id_kelas', 'mk.nama_kelas', 'mk.kode_kelas')
                ->selectRaw("COUNT(DISTINCT CASE WHEN bi.id_siswa IS NULL OR bi.status = '1' THEN ks.id_siswa END) as jumlah_siswa")
                ->leftJoin('kelas_siswa as ks', function ($join) use ($idTp, $idSmt) {
                    $join->on('ks.id_kelas', '=', 'mk.id_kelas')
                        ->where('ks.id_tp', '=', $idTp)
                        ->where('ks.id_smt', '=', $idSmt);
                })
                ->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ks.id_siswa')
                ->groupBy('mk.id_kelas', 'mk.nama_kelas', 'mk.kode_kelas')
                ->orderBy('mk.nama_kelas', 'asc')
                ->get()
                ->all();
        } else {
            $kelases = $db->table('master_kelas as mk')
                ->select('mk.id_kelas', 'mk.nama_kelas', 'mk.kode_kelas')
                ->selectRaw('COUNT(ks.id_siswa) as jumlah_siswa')
                ->leftJoin('kelas_siswa as ks', function ($join) use ($idTp, $idSmt) {
                    $join->on('ks.id_kelas', '=', 'mk.id_kelas')
                        ->where('ks.id_tp', '=', $idTp)
                        ->where('ks.id_smt', '=', $idSmt);
                })
                ->groupBy('mk.id_kelas', 'mk.nama_kelas', 'mk.kode_kelas')
                ->orderBy('mk.nama_kelas', 'asc')
                ->get()
                ->all();
        }

        $allowed = $this->allowedKelasIds();
        if ($allowed !== null) {
            $kelases = array_values(array_filter($kelases, fn ($k) => in_array(static::intVal($k->id_kelas), $allowed, true)));
        }

        return [$kelases, $allowed];
    }

    /**
     * Helper untuk mempersiapkan data rekapitulasi bulanan siswa
     *
     * @return array<string, mixed>
     */
    private function getRekapBulananData(?string $bulan, ?string $tahun, ?int $idKelas = null): array
    {
        $db = DB::connection();

        // Validasi periode: nilai cacat (mis. bulan=abc) tidak boleh menghasilkan
        // rentang tanggal "0000-00" yang membuat semua sel tampak alpha.
        $bulanInt = static::intVal($bulan ?? 0);
        if ($bulanInt < 1 || $bulanInt > 12) {
            $bulanInt = (int) date('n');
        }
        $tahunInt = static::intVal($tahun ?? 0);
        if ($tahunInt < 2000 || $tahunInt > 2100) {
            $tahunInt = (int) date('Y');
        }
        $bulan = sprintf('%02d', $bulanInt);
        $tahun = static::strVal($tahunInt);

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = $tp->id_tp ?? 1;
        $idSmt = $smt->id_smt ?? 1;

        // Ambil daftar kelas dengan jumlah siswa AKTIF saja
        // (buku_induk.status = '1'; LULUS/PINDAH/KELUAR tidak dihitung).
        $hasBukuInduk = false;
        try {
            $hasBukuInduk = Schema::hasTable('buku_induk');
        } catch (\Throwable $e) {
            $hasBukuInduk = false;
        }
        [$kelases, $allowed] = $this->daftarKelasRekap($hasBukuInduk, $idTp, $idSmt);

        // Scoping guru: hanya kelas sendiri yang terdaftar. Permintaan kelas
        // milik guru lain jatuh ke "semua kelas yang diizinkan", bukan ke
        // seluruh sekolah.
        if ($allowed !== null && $idKelas !== null && $idKelas > 0 && ! in_array($idKelas, $allowed, true)) {
            $idKelas = 0;
        }

        // Admin: id_kelas yang tidak dikenal diperlakukan sebagai
        // "belum memilih" agar tidak menampilkan tabel kosong dengan label
        // "Semua Kelas".
        if ($allowed === null && $idKelas !== null && $idKelas > 0) {
            $validKelasIds = array_map(static fn ($k) => static::intVal($k->id_kelas), $kelases);
            if (! in_array($idKelas, $validKelasIds, true)) {
                $idKelas = null;
            }
        }

        // Belum ada pilihan (kunjungan pertama / tautan tanpa id_kelas) →
        // pakai kelas pertama yang punya siswa agar tabel tidak langsung
        // memuat seluruh sekolah. id_kelas=0 yang eksplisit tetap "Semua Kelas".
        if ($idKelas === null) {
            $idKelas = 0;
            if (! empty($kelases)) {
                foreach ($kelases as $k) {
                    if (static::intVal($k->jumlah_siswa ?? 0) > 0) {
                        $idKelas = static::intVal($k->id_kelas);
                        break;
                    }
                }
                if ($idKelas === 0) {
                    $idKelas = static::intVal($kelases[0]->id_kelas);
                }
            }
        }

        // Kelas yang masuk cakupan rekap ini (dipakai untuk cakupan BDR dan
        // pembagi hari efektif per kelas).
        if ($idKelas > 0) {
            $scopeKelasIds = [$idKelas];
        } elseif ($allowed !== null) {
            $scopeKelasIds = $allowed;
        } else {
            $scopeKelasIds = array_map(static fn ($k) => static::intVal($k->id_kelas), $kelases);
        }
        $scopeKelasIds = array_values(array_unique(array_filter($scopeKelasIds)));

        // Info kelas terpilih
        $kelasInfo = null;
        if ($idKelas > 0) {
            foreach ($kelases as $k) {
                if (static::intVal($k->id_kelas) === $idKelas) {
                    $kelasInfo = $k;
                    break;
                }
            }
            if (! $kelasInfo) {
                $kelasInfo = $db->table('master_kelas')->where('id_kelas', $idKelas)->first();
            }
        }

        // Cari wali kelas jika ada
        $waliKelas = null;
        if ($idKelas > 0) {
            $waliRow = $db->table('jabatan_guru as jg')
                ->select('mg.nama_guru', 'mg.nip')
                ->join('master_guru as mg', 'mg.id_guru', '=', 'jg.id_guru')
                ->where('jg.id_kelas', $idKelas)
                ->where('jg.id_jabatan', '4') // 4 = Wali Kelas
                ->where('jg.id_tp', $idTp)
                ->where('jg.id_smt', $idSmt)
                ->first();
            if (! $waliRow) {
                // Cek guru_id di master_kelas
                $waliRow = $db->table('master_kelas as mk')
                    ->select('mg.nama_guru', 'mg.nip')
                    ->leftJoin('master_guru as mg', 'mg.id_guru', '=', 'mk.guru_id')
                    ->where('mk.id_kelas', $idKelas)
                    ->first();
            }
            $waliKelas = $waliRow;
        }

        // Ambil daftar siswa
        $siswaBuilder = $db->table('master_siswa as ms')
            ->select('ms.id_siswa', 'ms.nama', 'ms.nis', 'ms.nisn', 'ms.foto', 'ms.jenis_kelamin', 'mk.id_kelas', 'mk.nama_kelas')
            ->join('kelas_siswa as ks', 'ks.id_siswa', '=', 'ms.id_siswa')
            ->join('master_kelas as mk', 'mk.id_kelas', '=', 'ks.id_kelas')
            ->where('ks.id_tp', $idTp)
            ->where('ks.id_smt', $idSmt);
        if ($idKelas > 0) {
            $siswaBuilder->where('ks.id_kelas', $idKelas);
        } elseif ($allowed !== null) {
            if ($allowed === []) {
                $siswaBuilder->whereRaw('1 = 0');
            } else {
                $siswaBuilder->whereIn('ks.id_kelas', $allowed);
            }
        }
        if (Schema::hasTable('buku_induk')) {
            // Hanya AKTIF: filter di WHERE (bukan sekadar kondisi JOIN),
            // baris tanpa buku_induk (data lama) tetap lolos sebagai AKTIF.
            $siswaBuilder->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ms.id_siswa')
                ->where(function ($q) {
                    $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                });
        }
        $students = $siswaBuilder->orderBy('mk.nama_kelas', 'asc')->orderBy('ms.nama', 'asc')->get();

        // Ambil presensi siswa selama 1 bulan
        $daysInMonth = (int) date('t', (mktime(0, 0, 0, static::intVal($bulan), 1, static::intVal($tahun)) ?: time()));
        $tglAwal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $tglAkhir = sprintf('%04d-%02d-%02d', $tahun, $bulan, $daysInMonth);

        // Kolom denda (migrasi 20261106000000) dibaca bila ada: instalasi yang
        // belum bermigrasi tetap bisa membuka rekap, hanya tanpa angka denda.
        $kolomDenda = [];
        try {
            if (Schema::hasColumn('presensi_siswa', 'denda')
                && Schema::hasColumn('presensi_siswa', 'denda_jenis')) {
                $kolomDenda = ['ps.denda', 'ps.denda_jenis'];
                // Bolos hari berjalan baru tertagih setelah cron penutup hari
                // menandai barisnya, jadi penanda itu ikut dibaca ke sel.
                if (Schema::hasColumn('presensi_siswa', 'pulang_tidak_tercatat')) {
                    $kolomDenda[] = 'ps.pulang_tidak_tercatat';
                }
            }
        } catch (\Throwable $e) {
        }

        $attBuilder = $db->table('presensi_siswa as ps')
            ->select('ps.id', 'ps.id_siswa', 'ps.id_kelas', 'ps.tgl', 'ps.jam_masuk', 'ps.jam_keluar', 'ps.status', 'ps.keterangan')
            ->addSelect($kolomDenda)
            ->where('ps.tgl', '>=', $tglAwal)
            ->where('ps.tgl', '<=', $tglAkhir);
        if ($idKelas > 0) {
            $attBuilder->where('ps.id_kelas', $idKelas);
        } elseif ($allowed !== null) {
            if ($allowed === []) {
                $attBuilder->whereRaw('1 = 0');
            } else {
                $attBuilder->whereIn('ps.id_kelas', $allowed);
            }
        }
        if ($hasBukuInduk) {
            // Baris presensi milik siswa non-AKTIF tidak ikut rekap.
            $attBuilder->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ps.id_siswa')
                ->where(function ($q) {
                    $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                });
        }
        $attendances = $attBuilder->get();

        $mapBySiswa = [];
        foreach ($attendances as $att) {
            $mapBySiswa[$att->id_siswa][$att->tgl] = $att;
        }

        // Hari yang benar-benar tercatat per kelas. Tanggal tanpa satu baris
        // pun berarti absensi kelas itu belum dijalankan hari itu — bukan
        // seluruh kelas membolos — jadi selnya 'no_data' dan tidak ditagih
        // maupun memicu surat panggilan. Idem SiswaDendaService.
        $tercatatByKelas = [];
        foreach ($attendances as $att) {
            $kid = static::intVal($att->id_kelas ?? 0);
            $tercatatByKelas[$kid][substr(static::strVal($att->tgl), 0, 10)] = true;
        }

        // Hari libur nasional + jadwal kerja: peta milik AttendancePolicy,
        // supaya tampilan rekap dan hitungan server tidak pernah beda sumber.
        $holidays = AttendancePolicy::liburNasional();
        $jadwalKerja = AttendancePolicy::jadwalKerja();

        // Setting sekolah & absensi
        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['nama_sekolah' => 'absensi by ikasmedia'];
        }
        $absenSetting = $this->absenSettingModel->first();
        $hariLiburMingguan = AttendancePolicy::hariLiburMingguan();

        // Hari BDR per kelas. Hari yang dijadwalkan BDR tidak dihitung sebagai
        // hari efektif dan tidak boleh memunculkan alpha; BDR di luar jadwal
        // tetap tercatat tapi dikeluarkan dari pembagi persen.
        $bdrByKelas = [];
        try {
            $bdrService = new PresensiBdrService;
            foreach ($scopeKelasIds as $kid) {
                $bdrByKelas[$kid] = $bdrService->tanggalUntukKelas($tglAwal, $tglAkhir, $kid);
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswa::getRekapBulananData] BDR: '.$e->getMessage());
        }
        $bdrTanggal = $idKelas > 0 ? ($bdrByKelas[$idKelas] ?? []) : [];

        // Hari efektif dihitung sampai hari ini saja (sama seperti rekap guru),
        // supaya tanggal yang belum terjadi tidak menekan persentase. Periode
        // yang sudah lewat tetap dihitung penuh.
        $today = date('Y-m-d');
        $endHitung = $tglAkhir > $today ? $today : $tglAkhir;

        $hariEfektifBase = 0;
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $tglStr = sprintf('%04d-%02d-%02d', $tahun, $bulan, $d);
            if ($tglStr > $endHitung) {
                break;
            }
            if (AttendancePolicy::isLibur($tglStr)) {
                continue;
            }
            $hariEfektifBase++;
        }

        $hariEfektifByKelas = [];
        foreach ($scopeKelasIds as $kid) {
            $cut = 0;
            foreach (array_keys($bdrByKelas[$kid] ?? []) as $bdrDate) {
                if ($bdrDate < $tglAwal || $bdrDate > $endHitung) {
                    continue;
                }
                // BDR di akhir pekan/libur nasional sudah tidak masuk hitungan
                // dasar, jadi jangan dipotong dua kali.
                if (AttendancePolicy::isLibur(static::strVal($bdrDate))) {
                    continue;
                }
                $cut++;
            }
            $hariEfektifByKelas[$kid] = max(0, $hariEfektifBase - $cut);
        }

        $hariEfektif = $idKelas > 0
            ? ($hariEfektifByKelas[$idKelas] ?? 0)
            : $hariEfektifBase;
        $hariEfektifValues = array_values($hariEfektifByKelas);
        $hariEfektifMin = $hariEfektifValues ? min($hariEfektifValues) : $hariEfektifBase;
        $hariEfektifMax = $hariEfektifValues ? max($hariEfektifValues) : $hariEfektifBase;
        $hariEfektifLabel = $hariEfektifMin === $hariEfektifMax
            ? $hariEfektifMin.' hari efektif'
            : $hariEfektifMin.'–'.$hariEfektifMax.' hari efektif per kelas';

        // Jam batas masuk per hari dari AttendancePolicy: jadwal kerja per hari
        // → absensi_setting, lalu + grace dan inklusif sampai detik ke-59.
        // Angka yang sama dipakai scan, poin, dan arsip piket.
        $batasUntuk = static function (string $tglStr): string {
            return date('H:i:s', AttendancePolicy::batasAkhirMasukTs(
                $tglStr,
                AttendancePolicy::jadwalSiswa($tglStr)
            ));
        };
        $jamBatasMasuk = $batasUntuk($today);
        $jamBatasMasukPerHari = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $jamBatasMasukPerHari[$d] = $batasUntuk(sprintf('%04d-%02d-%02d', $tahun, $bulan, $d));
        }

        // Denda siswa sebulan: inilah angka kolom Denda di rekap HTML, Excel,
        // dan PDF. Perhitungannya ada di SiswaDendaService::ringkasBulan() dan
        // memakai fungsi penilai sel yang sama dengan view, jadi angka ini
        // tidak bisa berbeda dari kolom Alpha siswa yang sama — termasuk alpha
        // yang tidak punya baris presensi sama sekali.
        $dendaSiswa = [];
        try {
            $dendaSvc = new SiswaDendaService;
            $dendaSiswa = $dendaSvc->ringkasBulan([
                'bulan' => static::intVal($bulan),
                'tahun' => static::intVal($tahun),
                'students' => $students,
                'mapBySiswa' => $mapBySiswa,
                'bdrByKelas' => $bdrByKelas,
                'tercatatByKelas' => $tercatatByKelas,
            ]);
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswa::getRekapBulananData] denda siswa: '.$e->getMessage());
        }

        // Pembayaran denda siswa pada bulan rekap, untuk kolom Dibayar & Sisa.
        $bayarSiswa = [];
        try {
            $pembayaranSvc = new SiswaDendaPembayaranService;
            if ($pembayaranSvc->siap()) {
                $rowsBayar = DB::table(SiswaDendaPembayaranService::TABLE)
                    ->select('id_siswa')
                    ->selectRaw('SUM(nominal_bayar) as total')
                    ->where('bulan', static::intVal($bulan))
                    ->where('tahun', static::intVal($tahun))
                    ->where('status', '!=', 'batal')
                    ->groupBy('id_siswa')
                    ->get();
                foreach ($rowsBayar as $rb) {
                    $bayarSiswa[(int) $rb->id_siswa] = round((float) ($rb->total ?? 0), 2);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswa::getRekapBulananData] bayar denda siswa: '.$e->getMessage());
        }

        return [
            'bulan' => static::intVal($bulan),
            'tahun' => static::intVal($tahun),
            'idKelas' => $idKelas,
            'kelasInfo' => $kelasInfo,
            'kelases' => $kelases,
            'students' => $students,
            'mapBySiswa' => $mapBySiswa,
            'dendaSiswa' => $dendaSiswa,
            'bayarSiswa' => $bayarSiswa,
            'holidays' => $holidays,
            'bdrTanggal' => $bdrTanggal,
            'bdrByKelas' => $bdrByKelas,
            'tercatatByKelas' => $tercatatByKelas,
            'setting' => $setting,
            'absenSetting' => $absenSetting,
            'hariLiburMingguan' => $hariLiburMingguan,
            'jadwalKerja' => $jadwalKerja,
            'daysInMonth' => $daysInMonth,
            'hariEfektif' => $hariEfektif,
            'hariEfektifByKelas' => $hariEfektifByKelas,
            'hariEfektifLabel' => $hariEfektifLabel,
            'hariEfektifMin' => $hariEfektifMin,
            'hariEfektifMax' => $hariEfektifMax,
            'jamBatasMasuk' => $jamBatasMasuk,
            'jamBatasMasukPerHari' => $jamBatasMasukPerHari,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'waliKelas' => $waliKelas,
            'allowedKelas' => $allowed,
        ];
    }
}

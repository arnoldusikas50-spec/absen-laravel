<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Services\SiswaDendaPembayaranService;
use App\Services\SiswaDendaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Pencatatan pembayaran denda siswa (admin).
 *
 * Endpoint JSON:
 *   - bayar: catat pembayaran (sebagian atau lunas) untuk satu bulan tagihan
 *   - batal: batalkan satu pembayaran
 */
class DendaSiswaController extends BaseController
{
    /**
     * Halaman admin: daftar sisa denda per siswa per bulan + riwayat pembayaran.
     */
    public function index(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak.');
        }

        $svc = new SiswaDendaPembayaranService;
        $dendaSvc = new SiswaDendaService;
        $siap = $svc->siap();
        $idKelas = static::intVal($this->request->query('id_kelas'));

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $kelases = DB::table('master_kelas')->orderBy('nama_kelas')->get();

        $q = DB::table('master_siswa as ms')
            ->select('ms.id_siswa', 'ms.nama', 'ms.nis', 'ms.nisn', 'mk.id_kelas', 'mk.nama_kelas')
            ->join('kelas_siswa as ks', 'ks.id_siswa', '=', 'ms.id_siswa')
            ->join('master_kelas as mk', 'mk.id_kelas', '=', 'ks.id_kelas')
            ->where('ks.id_tp', $tp->id_tp ?? 1)
            ->where('ks.id_smt', $smt->id_smt ?? 1);
        if ($idKelas > 0) {
            $q->where('mk.id_kelas', $idKelas);
        }
        if (Schema::hasTable('buku_induk')) {
            $q->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ms.id_siswa')
                ->where(function ($g) {
                    $g->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                });
        }
        $students = $q->orderBy('mk.nama_kelas')->orderBy('ms.nama')->get();
        $studentIds = [];
        foreach ($students as $s) {
            $sid = (int) ($s->id_siswa ?? 0);
            if ($sid > 0) {
                $studentIds[$sid] = true;
            }
        }
        $studentIdSet = $studentIds;
        $studentIds = array_keys($studentIds);

        // Bulan yang perlu diperiksa: hanya bulan yang punya presensi siswa
        // dalam cakupan filter, ditambah bulan yang punya pembayaran (kredit).
        $bulanSet = [];
        if ($studentIds !== []) {
            try {
                $rowsTgl = DB::table('presensi_siswa')
                    ->whereIn('id_siswa', $studentIds)
                    ->selectRaw('DISTINCT substr(tgl, 1, 7) as ym')
                    ->get();
                foreach ($rowsTgl as $r) {
                    $ym = (string) ($r->ym ?? '');
                    if (preg_match('/^\d{4}-\d{2}$/', $ym)) {
                        $bulanSet[$ym] = true;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[DendaSiswaController::index] baca presensi: '.$e->getMessage());
            }
        }

        $pembayaran = [];
        $bayar = [];
        if ($siap) {
            try {
                $rows = DB::table(SiswaDendaPembayaranService::TABLE.' as p')
                    ->leftJoin('master_siswa as ms', 'ms.id_siswa', '=', 'p.id_siswa')
                    ->leftJoin('master_kelas as mk', 'mk.id_kelas', '=', 'p.id_kelas')
                    ->select('p.*', 'ms.nama as nama_siswa', 'mk.nama_kelas')
                    ->orderByDesc('p.paid_at')
                    ->orderByDesc('p.id')
                    ->get();
                foreach ($rows as $r) {
                    $pembayaran[] = $r;
                    $sid = (int) ($r->id_siswa ?? 0);
                    $bln = (int) ($r->bulan ?? 0);
                    $thn = (int) ($r->tahun ?? 0);
                    if ($sid <= 0 || $bln < 1 || $bln > 12 || $thn < 2000) {
                        continue;
                    }
                    $ym = sprintf('%04d-%02d', $thn, $bln);
                    if (! isset($studentIdSet[$sid])) {
                        continue;
                    }
                    $bulanSet[$ym] = true;
                    if ((string) ($r->status ?? '') !== 'batal') {
                        $bayar[$sid][$ym] = round(($bayar[$sid][$ym] ?? 0.0) + (float) ($r->nominal_bayar ?? 0), 2);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[DendaSiswaController::index] baca pembayaran: '.$e->getMessage());
            }
        }
        ksort($bulanSet);

        // Muat kunci bulan sekali untuk semua siswa supaya nilaiBaris() tidak
        // query per siswa per bulan saat ringkasBulan berjalan.
        $dendaSvc->muatKunciBulan($studentIds);
        $bdrService = new \App\Services\PresensiBdrService;
        $adaKolomPulang = false;
        try {
            $adaKolomPulang = Schema::hasColumn('presensi_siswa', 'pulang_tidak_tercatat');
        } catch (\Throwable $e) {
        }

        // Tagihan per siswa per bulan: angka yang sama dengan kolom Denda rekap.
        // Hanya siswa dan kelas yang punya presensi pada bulan itu yang dihitung.
        $tagihan = [];
        foreach (array_keys($bulanSet) as $ym) {
            [$thn, $bln] = explode('-', $ym);
            if ($studentIds === []) {
                continue;
            }
            try {
                $awal = $ym.'-01';
                $akhir = date('Y-m-t', (strtotime($awal) ?: time()));
                $kolom = ['id_siswa', 'id_kelas', 'tgl', 'status', 'jam_masuk', 'jam_keluar', 'denda', 'denda_jenis'];
                if ($adaKolomPulang) {
                    $kolom[] = 'pulang_tidak_tercatat';
                }
                $rowsBulan = DB::table('presensi_siswa')->select($kolom)
                    ->whereIn('id_siswa', $studentIds)
                    ->where('tgl', '>=', $awal)
                    ->where('tgl', '<=', $akhir)
                    ->get();

                $mapBySiswa = [];
                $tercatatByKelas = [];
                $kelasAda = [];
                foreach ($rowsBulan as $r) {
                    $sid = (int) ($r->id_siswa ?? 0);
                    $kid = (int) ($r->id_kelas ?? 0);
                    $tgl = substr((string) ($r->tgl ?? ''), 0, 10);
                    if ($sid <= 0 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
                        continue;
                    }
                    $mapBySiswa[$sid][$tgl] = $r;
                    $kelasAda[$kid] = true;
                    $tercatatByKelas[$kid][$tgl] = true;
                }

                $studentsBulan = [];
                $bdrByKelas = [];
                foreach ($students as $s) {
                    $sid = (int) ($s->id_siswa ?? 0);
                    $kid = (int) ($s->id_kelas ?? 0);
                    if (! isset($mapBySiswa[$sid]) && ! isset($kelasAda[$kid])) {
                        continue;
                    }
                    $studentsBulan[] = $s;
                    if ($kid > 0 && ! array_key_exists($kid, $bdrByKelas)) {
                        $bdrByKelas[$kid] = $bdrService->tanggalUntukKelas($awal, $akhir, $kid);
                    }
                }
                if ($studentsBulan === []) {
                    continue;
                }

                $ringkas = $dendaSvc->ringkasBulan([
                    'bulan' => (int) $bln,
                    'tahun' => (int) $thn,
                    'students' => $studentsBulan,
                    'mapBySiswa' => $mapBySiswa,
                    'bdrByKelas' => $bdrByKelas,
                    'tercatatByKelas' => $tercatatByKelas,
                ]);
                foreach ($ringkas as $sid => $r) {
                    $netto = round((float) ($r['netto'] ?? 0), 2);
                    if ($netto > 0) {
                        $tagihan[(int) $sid][$ym] = $netto;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[DendaSiswaController::index] ringkas '.$ym.': '.$e->getMessage());
            }
        }

        $tagihanBaris = [];
        $totalSisaAll = 0.0;
        $totalDibayarAll = 0.0;
        $jumlahSiswaNunggak = 0;
        $namaBulan = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];

        foreach ($students as $s) {
            $sid = (int) ($s->id_siswa ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $ledger = $svc->hitungSisa($tagihan[$sid] ?? [], $bayar[$sid] ?? []);
            if ($ledger['total_sisa'] <= 0) {
                continue;
            }
            $jumlahSiswaNunggak++;
            $totalSisaAll += (float) $ledger['total_sisa'];
            $totalDibayarAll += (float) array_sum($ledger['tagihan_per_bulan'] ?? []) - (float) $ledger['total_sisa'];
            foreach ($ledger['bulan'] as $b) {
                $tagihanBaris[] = [
                    'id_siswa' => $sid,
                    'nama' => (string) ($s->nama ?? ''),
                    'nis' => (string) ($s->nis ?? $s->nisn ?? ''),
                    'nama_kelas' => (string) ($s->nama_kelas ?? ''),
                    'bulan' => (int) $b['bulan'],
                    'tahun' => (int) $b['tahun'],
                    'label_bulan' => ($namaBulan[(int) $b['bulan']] ?? $b['bulan']).' '.$b['tahun'],
                    'total_denda' => (float) $b['total_denda'],
                    'sudah_dibayar' => (float) $b['sudah_dibayar'],
                    'sisa' => (float) $b['sisa'],
                ];
            }
        }

        return view('admin.presensi.denda_siswa', [
            'title' => 'Pembayaran Denda Siswa',
            'judul' => 'Pembayaran Denda Siswa',
            'kelases' => $kelases,
            'idKelas' => $idKelas,
            'tagihanBaris' => $tagihanBaris,
            'pembayaran' => $pembayaran,
            'siap' => $siap,
            'totalSisaAll' => round($totalSisaAll, 2),
            'totalDibayarAll' => round($totalDibayarAll, 2),
            'jumlahSiswaNunggak' => $jumlahSiswaNunggak,
            'namaBulan' => $namaBulan,
        ]);
    }

    public function bayar(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $service = new SiswaDendaPembayaranService;
        $hasil = $service->catatPembayaran([
            'id_siswa' => $this->request->input('id_siswa'),
            'bulan' => $this->request->input('bulan'),
            'tahun' => $this->request->input('tahun'),
            'nominal' => $this->request->input('nominal_bayar'),
            'metode' => $this->request->input('metode_bayar', 'TUNAI'),
            'tanggal_bayar' => $this->request->input('tanggal_bayar'),
            'keterangan' => $this->request->input('keterangan'),
            'idempotency_key' => $this->request->input('idempotency_key'),
        ], $this->getUserId());

        return $this->respond(
            (bool) $hasil['status'],
            (string) $hasil['message'],
            $hasil['data'] ?? null,
            null,
            (int) ($hasil['http'] ?? 200)
        );
    }

    public function batal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $service = new SiswaDendaPembayaranService;
        $hasil = $service->batalkanPembayaran(
            static::intVal($this->request->input('id')),
            static::strVal($this->request->input('alasan') ?? ''),
            $this->getUserId()
        );

        return $this->respond(
            (bool) $hasil['status'],
            (string) $hasil['message'],
            $hasil['data'] ?? null,
            null,
            (int) ($hasil['http'] ?? 200)
        );
    }
}

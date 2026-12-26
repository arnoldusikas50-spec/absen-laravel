<?php

namespace App\Services;

use App\Models\AuditLogModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Pencatatan pembayaran denda siswa.
 *
 * Tagihan per bulan diambil dari angka yang sama dengan kolom Denda rekap
 * (SiswaDendaService::ringkasBulan), lalu dikurangi pembayaran non-batal.
 * Lebih bayar tidak hilang: ia menjadi kredit yang digeser FIFO ke bulan
 * tertunggak tertua, lintas tahun.
 */
class SiswaDendaPembayaranService
{
    public const TABLE = 'absensi_pembayaran_denda_siswa';

    public const METODE = ['TUNAI', 'TRANSFER'];

    private ?SiswaDendaService $denda = null;

    private function denda(): SiswaDendaService
    {
        return $this->denda ??= new SiswaDendaService;
    }

    public function siap(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::siap] '.$e->getMessage());

            return false;
        }
    }

    /**
     * Hitung sisa tagihan per bulan dengan kredit lebih bayar FIFO.
     *
     * Murni, tanpa query. Bulan dengan tagihan 0 tetapi ada pembayaran
     * menyumbang kredit; bulan yang sudah lunas tidak muncul di 'bulan'.
     *
     * @param  array<string, float>  $tagihanPerBulan  'YYYY-MM' => tagihan
     * @param  array<string, float>  $bayarPerBulan  'YYYY-MM' => total dibayar non-batal
     * @return array{bulan: array<int, array{bulan:int, tahun:int, total_denda:float, sudah_dibayar:float, sisa:float}>, total_sisa: float, kredit_sisa: float}
     */
    public function hitungSisa(array $tagihanPerBulan, array $bayarPerBulan): array
    {
        $normal = static function (array $masuk): array {
            $keluar = [];
            foreach ($masuk as $kunci => $nilai) {
                if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', (string) $kunci, $m)) {
                    continue;
                }
                $keluar[$m[1].'-'.$m[2]] = (float) $nilai;
            }

            return $keluar;
        };
        $tagihan = $normal($tagihanPerBulan);
        $bayar = $normal($bayarPerBulan);

        $semuaBulan = array_unique(array_merge(array_keys($tagihan), array_keys($bayar)));
        sort($semuaBulan);

        $bulan = [];
        $kredit = 0.0;
        foreach ($semuaBulan as $kunci) {
            [$thn, $bln] = explode('-', $kunci);
            $total = $tagihan[$kunci] ?? 0.0;
            $sudah = $bayar[$kunci] ?? 0.0;
            if ($total <= 0) {
                $kredit += $sudah;

                continue;
            }
            if ($sudah > $total) {
                $kredit += $sudah - $total;
                $sudah = $total;
            }
            $sisa = max(0.0, $total - $sudah);
            if ($sisa > 0) {
                $bulan[] = [
                    'bulan' => (int) $bln,
                    'tahun' => (int) $thn,
                    'total_denda' => round($total, 2),
                    'sudah_dibayar' => round($sudah, 2),
                    'sisa' => round($sisa, 2),
                ];
            } else {
                $kredit += max(0.0, $sudah - $total);
            }
        }

        // Kredit FIFO ke tunggakan tertua.
        if ($kredit > 0) {
            foreach ($bulan as &$b) {
                if ($kredit <= 0) {
                    break;
                }
                $potong = min($b['sisa'], $kredit);
                $b['sudah_dibayar'] = round($b['sudah_dibayar'] + $potong, 2);
                $b['sisa'] = round($b['sisa'] - $potong, 2);
                $kredit -= $potong;
            }
            unset($b);
            $bulan = array_values(array_filter($bulan, static fn ($b) => $b['sisa'] > 0));
        }

        $totalSisa = 0.0;
        foreach ($bulan as $b) {
            $totalSisa += $b['sisa'];
        }

        return ['bulan' => $bulan, 'total_sisa' => round($totalSisa, 2), 'kredit_sisa' => round(max(0.0, $kredit), 2)];
    }

    /**
     * Tagihan bersih per bulan untuk satu siswa, memakai penilaian yang sama
     * dengan kolom Denda rekap.
     *
     * Bulan yang diperiksa: bulan yang punya presensi siswa, bulan yang punya
     * presensi kelasnya (bisa memuat alpha tanpa baris siswa ini), dan bulan
     * yang punya pembayaran (bisa berisi kredit).
     *
     * @return array<string, float> 'YYYY-MM' => tagihan
     */
    public function tagihanPerBulan(int $idSiswa): array
    {
        if ($idSiswa <= 0) {
            return [];
        }

        try {
            $idKelas = $this->kelasSiswa($idSiswa);

            $kolom = ['id_siswa', 'id_kelas', 'tgl', 'status', 'jam_masuk', 'jam_keluar', 'denda', 'denda_jenis'];
            if (Schema::hasColumn('presensi_siswa', 'pulang_tidak_tercatat')) {
                $kolom[] = 'pulang_tidak_tercatat';
            }
            $rows = DB::table('presensi_siswa')->select($kolom)
                ->where('id_siswa', $idSiswa)
                ->get()->all();
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::tagihanPerBulan] baca presensi: '.$e->getMessage());

            return [];
        }

        $barisSiswa = [];
        $bulanSet = [];
        foreach ($rows as $r) {
            $tgl = substr((string) ($r->tgl ?? ''), 0, 10);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
                continue;
            }
            $barisSiswa[$tgl] = $r;
            $bulanSet[substr($tgl, 0, 7)] = true;
        }

        if ($idKelas > 0) {
            try {
                $tglKelas = DB::table('presensi_siswa')->select('tgl')
                    ->where('id_kelas', $idKelas)
                    ->get()->all();
                foreach ($tglKelas as $r) {
                    $tgl = substr((string) ($r->tgl ?? ''), 0, 10);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
                        $bulanSet[substr($tgl, 0, 7)] = true;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[SiswaDendaPembayaranService::tagihanPerBulan] baca kelas: '.$e->getMessage());
            }
        }

        foreach (array_keys($this->bayarPerBulan($idSiswa)) as $ym) {
            $bulanSet[$ym] = true;
        }
        ksort($bulanSet);

        $tagihan = [];
        foreach (array_keys($bulanSet) as $ym) {
            if (! preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
                continue;
            }
            $bulan = (int) $m[2];
            $tahun = (int) $m[1];
            $mapBulan = array_filter(
                $barisSiswa,
                static fn ($tgl) => str_starts_with($tgl, $ym.'-'),
                ARRAY_FILTER_USE_KEY
            );

            try {
                $ringkas = $this->denda()->ringkasBulan([
                    'bulan' => $bulan,
                    'tahun' => $tahun,
                    'students' => [['id_siswa' => $idSiswa, 'id_kelas' => $idKelas]],
                    'mapBySiswa' => [$idSiswa => $mapBulan],
                    'bdrByKelas' => null,
                ]);
                $netto = round((float) ($ringkas[$idSiswa]['netto'] ?? 0), 2);
                if ($netto > 0) {
                    $tagihan[$ym] = $netto;
                }
            } catch (\Throwable $e) {
                Log::error('[SiswaDendaPembayaranService::tagihanPerBulan] ringkas '.$ym.': '.$e->getMessage());
            }
        }

        return $tagihan;
    }

    /**
     * Total pembayaran non-batal per bulan.
     *
     * @return array<string, float> 'YYYY-MM' => total
     */
    public function bayarPerBulan(int $idSiswa): array
    {
        if ($idSiswa <= 0 || ! $this->siap()) {
            return [];
        }

        try {
            $rows = DB::table(self::TABLE)
                ->select('bulan', 'tahun')
                ->selectRaw('SUM(nominal_bayar) as total')
                ->where('id_siswa', $idSiswa)
                ->where('status', '!=', 'batal')
                ->groupBy('bulan', 'tahun')
                ->get()->all();
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::bayarPerBulan] '.$e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $bulan = (int) ($r->bulan ?? 0);
            $tahun = (int) ($r->tahun ?? 0);
            if ($bulan < 1 || $bulan > 12 || $tahun < 2000) {
                continue;
            }
            $out[sprintf('%04d-%02d', $tahun, $bulan)] = round((float) ($r->total ?? 0), 2);
        }

        return $out;
    }

    /**
     * Tagihan bersih per siswa per bulan untuk sekumpulan siswa (satu kali
     * hitung per bulan, hanya siswa dan kelas yang punya presensi bulan itu).
     *
     * @param  iterable<object|array<string, mixed>>  $students  memuat id_siswa dan id_kelas
     * @param  iterable<string>  $ymList  daftar 'YYYY-MM'
     * @return array<int, array<string, float>> id_siswa => ['YYYY-MM' => netto]
     */
    public function tagihanBanyakSiswa(iterable $students, iterable $ymList): array
    {
        $daftar = [];
        $idSet = [];
        foreach ($students as $s) {
            $s = (object) $s;
            $sid = (int) ($s->id_siswa ?? 0);
            if ($sid <= 0 || isset($idSet[$sid])) {
                continue;
            }
            $idSet[$sid] = true;
            $daftar[] = $s;
        }
        $idList = array_keys($idSet);
        if ($idList === []) {
            return [];
        }

        $dendaSvc = $this->denda();
        try {
            $dendaSvc->muatKunciBulan($idList);
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::tagihanBanyakSiswa] kunci: '.$e->getMessage());
        }

        $adaKolomPulang = false;
        try {
            $adaKolomPulang = Schema::hasColumn('presensi_siswa', 'pulang_tidak_tercatat');
        } catch (\Throwable $e) {
        }
        $bdrService = new PresensiBdrService;
        $kolom = ['id_siswa', 'id_kelas', 'tgl', 'status', 'jam_masuk', 'jam_keluar', 'denda', 'denda_jenis'];
        if ($adaKolomPulang) {
            $kolom[] = 'pulang_tidak_tercatat';
        }

        $tagihan = [];
        foreach ($ymList as $ym) {
            if (! preg_match('/^(\d{4})-(\d{2})$/', (string) $ym, $m)) {
                continue;
            }
            $thn = (int) $m[1];
            $bln = (int) $m[2];
            if ($bln < 1 || $bln > 12 || $thn < 2000) {
                continue;
            }
            try {
                $awal = $ym.'-01';
                $akhir = date('Y-m-t', (strtotime($awal) ?: time()));
                $rowsBulan = DB::table('presensi_siswa')->select($kolom)
                    ->whereIn('id_siswa', $idList)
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
                foreach ($daftar as $s) {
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
                    'bulan' => $bln,
                    'tahun' => $thn,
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
                Log::error('[SiswaDendaPembayaranService::tagihanBanyakSiswa] '.$ym.': '.$e->getMessage());
            }
        }

        return $tagihan;
    }

    /**
     * Status bayar per siswa untuk SATU bulan (dipakai rekap siswa), memakai
     * ledger FIFO yang sama dengan halaman pembayaran denda siswa: kredit lebih
     * bayar bulan lain ikut menutup tunggakan, dan sisa dihitung setelah kredit.
     *
     * @param  array<int, float>  $nettoTarget  id_siswa => netto bulan target (kolom Denda)
     * @param  iterable<object|array<string, mixed>>  $students
     * @return array<int, array{total_denda:float, sudah_dibayar:float, sisa:float}>
     */
    public function statusBayarBulan(int $bulan, int $tahun, array $nettoTarget, iterable $students): array
    {
        $daftar = [];
        foreach ($students as $s) {
            $s = (object) $s;
            $sid = (int) ($s->id_siswa ?? 0);
            if ($sid > 0) {
                $daftar[] = $s;
            }
        }

        $ymTarget = sprintf('%04d-%02d', $tahun, $bulan);
        $hasil = [];
        foreach ($daftar as $s) {
            $sid = (int) ($s->id_siswa ?? 0);
            $total = round((float) ($nettoTarget[$sid] ?? 0), 2);
            $hasil[$sid] = [
                'total_denda' => $total,
                'sudah_dibayar' => 0.0,
                'sisa' => $total,
            ];
        }

        if (! $this->siap()) {
            return $hasil;
        }

        // Semua pembayaran non-batal (semua bulan), satu query.
        $bayarSemua = [];
        $punyaBayar = [];
        try {
            $rows = DB::table(self::TABLE)
                ->select('id_siswa', 'bulan', 'tahun')
                ->selectRaw('SUM(nominal_bayar) as total')
                ->where('status', '!=', 'batal')
                ->groupBy('id_siswa', 'bulan', 'tahun')
                ->get();
            foreach ($rows as $r) {
                $sid = (int) ($r->id_siswa ?? 0);
                $bln = (int) ($r->bulan ?? 0);
                $thn = (int) ($r->tahun ?? 0);
                if ($sid <= 0 || $bln < 1 || $bln > 12 || $thn < 2000) {
                    continue;
                }
                $bayarSemua[$sid][sprintf('%04d-%02d', $thn, $bln)] = round((float) ($r->total ?? 0), 2);
                $punyaBayar[$sid] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::statusBayarBulan] baca pembayaran: '.$e->getMessage());

            return $hasil;
        }

        // Siswa tanpa pembayaran sama sekali tidak punya kredit: sisa = netto.
        $siswaBayar = [];
        $idBayar = [];
        foreach ($daftar as $s) {
            $sid = (int) ($s->id_siswa ?? 0);
            if (isset($punyaBayar[$sid])) {
                $siswaBayar[] = $s;
                $idBayar[] = $sid;
            }
        }
        if ($siswaBayar === []) {
            return $hasil;
        }

        // Bulan yang perlu dihitung tagihannya untuk siswa yang punya bayar:
        // semua bulan pembayaran (kredit) + semua bulan presensi siswa itu +
        // bulan target. Bulan presensi lain ikut dihitung karena kredit FIFO
        // menutup tunggakan tertua lebih dulu.
        $bulanSet = [];
        foreach (array_keys($bayarSemua) as $sid) {
            if (! isset($punyaBayar[$sid])) {
                continue;
            }
            foreach (array_keys($bayarSemua[$sid]) as $ym) {
                $bulanSet[$ym] = true;
            }
        }
        try {
            $rowsTgl = DB::table('presensi_siswa')
                ->whereIn('id_siswa', $idBayar)
                ->selectRaw('DISTINCT substr(tgl, 1, 7) as ym')
                ->get();
            foreach ($rowsTgl as $r) {
                $ym = (string) ($r->ym ?? '');
                if (preg_match('/^\d{4}-\d{2}$/', $ym)) {
                    $bulanSet[$ym] = true;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::statusBayarBulan] bulan presensi: '.$e->getMessage());
        }
        $bulanSet[$ymTarget] = true;
        $ymList = array_keys($bulanSet);
        sort($ymList);

        $tagihan = $this->tagihanBanyakSiswa($siswaBayar, $ymList);
        foreach ($idBayar as $sid) {
            $netto = round((float) ($nettoTarget[$sid] ?? 0), 2);
            if ($netto > 0) {
                $tagihan[$sid][$ymTarget] = $netto;
            }
            $ledger = $this->hitungSisa($tagihan[$sid] ?? [], $bayarSemua[$sid] ?? []);
            $sisa = 0.0;
            foreach ($ledger['bulan'] as $b) {
                if ($b['bulan'] === $bulan && $b['tahun'] === $tahun) {
                    $sisa = round((float) $b['sisa'], 2);
                    break;
                }
            }
            $sisa = max(0.0, min($netto, $sisa));
            $hasil[$sid] = [
                'total_denda' => $netto,
                'sudah_dibayar' => round($netto - $sisa, 2),
                'sisa' => $sisa,
            ];
        }

        return $hasil;
    }

    /**
     * @return array{bulan: array<int, array{bulan:int, tahun:int, total_denda:float, sudah_dibayar:float, sisa:float}>, total_sisa: float, kredit_sisa: float, tagihan_per_bulan: array<string, float>, bayar_per_bulan: array<string, float>}
     */
    public function ledgerSiswa(int $idSiswa): array
    {
        $tagihan = $this->tagihanPerBulan($idSiswa);
        $bayar = $this->bayarPerBulan($idSiswa);
        $ledger = $this->hitungSisa($tagihan, $bayar);
        $ledger['tagihan_per_bulan'] = $tagihan;
        $ledger['bayar_per_bulan'] = $bayar;

        return $ledger;
    }

    /**
     * Catat satu pembayaran denda siswa.
     *
     * @param  array<string, mixed>  $data  id_siswa, bulan, tahun, nominal, metode, tanggal_bayar, keterangan, idempotency_key
     * @return array{status: bool, message: string, http: int, data?: array<string, mixed>}
     */
    public function catatPembayaran(array $data, ?int $actorId = null): array
    {
        if (! $this->siap()) {
            return ['status' => false, 'message' => 'Tabel pembayaran denda siswa belum ada — jalankan migrasi.', 'http' => 503];
        }

        $idSiswa = (int) ($data['id_siswa'] ?? 0);
        $bulan = (int) ($data['bulan'] ?? 0);
        $tahun = (int) ($data['tahun'] ?? 0);
        $nominal = round((float) ($data['nominal'] ?? 0), 2);
        $metode = strtoupper(trim((string) ($data['metode'] ?? 'TUNAI')));
        if (! in_array($metode, self::METODE, true)) {
            $metode = 'TUNAI';
        }
        $tanggalBayar = trim((string) ($data['tanggal_bayar'] ?? ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalBayar) || strtotime($tanggalBayar) === false) {
            $tanggalBayar = date('Y-m-d');
        }
        $keterangan = trim((string) ($data['keterangan'] ?? ''));
        $idemKey = $this->normalisasiIdempotencyKey($data['idempotency_key'] ?? null);

        if ($idSiswa <= 0 || $bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > 2100) {
            return ['status' => false, 'message' => 'Data tidak lengkap. Pastikan siswa, bulan, dan tahun terisi.', 'http' => 422];
        }
        if ($nominal <= 0) {
            return ['status' => false, 'message' => 'Nominal bayar harus lebih dari 0.', 'http' => 422];
        }

        try {
            $siswaAda = DB::table('master_siswa')->where('id_siswa', $idSiswa)->exists();
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::catatPembayaran] cek siswa: '.$e->getMessage());

            return ['status' => false, 'message' => 'Gagal memeriksa data siswa — periksa log aplikasi.', 'http' => 500];
        }
        if (! $siswaAda) {
            return ['status' => false, 'message' => 'Siswa tidak ditemukan.', 'http' => 404];
        }

        if ($idemKey !== null && $this->kunciSudahAda($idemKey)) {
            return ['status' => true, 'message' => 'Pembayaran denda siswa sudah tercatat sebelumnya.', 'http' => 200];
        }

        if (! $this->kunciSiswa($idSiswa)) {
            return ['status' => false, 'message' => 'Pembayaran lain untuk siswa ini masih diproses, ulangi sebentar lagi.', 'http' => 409];
        }

        $ledger = $this->ledgerSiswa($idSiswa);
        $match = null;
        foreach ($ledger['bulan'] as $b) {
            if ($b['bulan'] === $bulan && $b['tahun'] === $tahun) {
                $match = $b;
                break;
            }
        }
        if ($match === null) {
            return ['status' => false, 'message' => 'Denda bulan ini sudah lunas.', 'http' => 422];
        }

        $sisa = round((float) $match['sisa'], 2);
        if ($sisa <= 0) {
            return ['status' => false, 'message' => 'Denda bulan ini sudah lunas.', 'http' => 422];
        }
        if ($nominal > $sisa + 0.005) {
            return [
                'status' => false,
                'message' => 'Nominal melebihi sisa denda (sisa Rp '.number_format($sisa, 0, ',', '.').').',
                'http' => 422,
            ];
        }

        $status = $nominal >= $sisa - 0.005 ? 'lunas' : 'sebagian';
        $idKelas = $this->kelasSiswa($idSiswa);
        $now = date('Y-m-d H:i:s');

        DB::beginTransaction();
        try {
            if ($idemKey !== null && $this->kunciSudahAda($idemKey)) {
                DB::rollBack();

                return ['status' => true, 'message' => 'Pembayaran denda siswa sudah tercatat sebelumnya.', 'http' => 200];
            }

            $id = (int) DB::table(self::TABLE)->insertGetId([
                'id_siswa' => $idSiswa,
                'id_kelas' => $idKelas > 0 ? $idKelas : null,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'total_denda' => round((float) $match['total_denda'], 2),
                'nominal_bayar' => $nominal,
                'metode_bayar' => $metode,
                'status' => $status,
                'keterangan' => $keterangan !== '' ? $keterangan : null,
                'tanggal_bayar' => $tanggalBayar,
                'paid_at' => $now,
                'paid_by' => $actorId,
                'idempotency_key' => $idemKey,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            try {
                (new AuditLogModel)->log(
                    self::TABLE,
                    $id,
                    'INSERT',
                    null,
                    $actorId,
                    null,
                    [
                        'id_siswa' => $idSiswa,
                        'bulan' => $bulan,
                        'tahun' => $tahun,
                        'total_denda' => round((float) $match['total_denda'], 2),
                        'nominal_bayar' => $nominal,
                        'metode_bayar' => $metode,
                        'status' => $status,
                    ],
                    'Pembayaran Denda Siswa '.$bulan.'/'.$tahun.' via '.$metode
                );
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }

            if ($idemKey !== null && stripos($e->getMessage(), 'uplicate') !== false && $this->kunciSudahAda($idemKey)) {
                return ['status' => true, 'message' => 'Pembayaran denda siswa sudah tercatat sebelumnya.', 'http' => 200];
            }
            Log::error('[SiswaDendaPembayaranService::catatPembayaran] '.$e->getMessage());

            return ['status' => false, 'message' => 'Gagal mencatat pembayaran — periksa log aplikasi.', 'http' => 500];
        }

        $terbaru = $this->ledgerSiswa($idSiswa);

        return [
            'status' => true,
            'message' => 'Pembayaran denda siswa ('.$metode.') berhasil dicatat: Rp '.number_format($nominal, 0, ',', '.')
                .' — sisa Rp '.number_format((float) $terbaru['total_sisa'], 0, ',', '.'),
            'http' => 200,
            'data' => [
                'id' => $id,
                'id_siswa' => $idSiswa,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'nominal_bayar' => $nominal,
                'status' => $status,
                'total_sisa' => $terbaru['total_sisa'],
                'kredit_sisa' => $terbaru['kredit_sisa'],
            ],
        ];
    }

    /**
     * Batalkan satu pembayaran (status menjadi 'batal', baris tetap ada).
     *
     * @return array{status: bool, message: string, http: int, data?: array<string, mixed>}
     */
    public function batalkanPembayaran(int $pembayaranId, string $alasan = '', ?int $actorId = null): array
    {
        if (! $this->siap()) {
            return ['status' => false, 'message' => 'Tabel pembayaran denda siswa belum ada — jalankan migrasi.', 'http' => 503];
        }
        if ($pembayaranId <= 0) {
            return ['status' => false, 'message' => 'ID pembayaran tidak valid.', 'http' => 422];
        }

        try {
            $row = DB::table(self::TABLE)->where('id', $pembayaranId)->first();
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::batalkanPembayaran] baca: '.$e->getMessage());

            return ['status' => false, 'message' => 'Gagal membaca pembayaran — periksa log aplikasi.', 'http' => 500];
        }
        if (! $row) {
            return ['status' => false, 'message' => 'Pembayaran tidak ditemukan.', 'http' => 404];
        }
        if ((string) ($row->status ?? '') === 'batal') {
            return ['status' => false, 'message' => 'Pembayaran sudah dibatalkan.', 'http' => 422];
        }

        $idSiswa = (int) ($row->id_siswa ?? 0);
        if (! $this->kunciSiswa($idSiswa)) {
            return ['status' => false, 'message' => 'Pembayaran lain untuk siswa ini masih diproses, ulangi sebentar lagi.', 'http' => 409];
        }

        DB::beginTransaction();
        try {
            $berubah = DB::table(self::TABLE)
                ->where('id', $pembayaranId)
                ->where('status', '!=', 'batal')
                ->update(['status' => 'batal', 'updated_at' => date('Y-m-d H:i:s')]);
            if ($berubah === 0) {
                DB::rollBack();

                return ['status' => false, 'message' => 'Pembayaran sudah dibatalkan.', 'http' => 422];
            }

            try {
                (new AuditLogModel)->log(
                    self::TABLE,
                    $pembayaranId,
                    'UPDATE',
                    null,
                    $actorId,
                    ['status' => (string) $row->status],
                    ['status' => 'batal'],
                    trim($alasan) !== '' ? trim($alasan) : 'Pembatalan pembayaran denda siswa'
                );
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('[SiswaDendaPembayaranService::batalkanPembayaran] '.$e->getMessage());

            return ['status' => false, 'message' => 'Gagal membatalkan pembayaran — periksa log aplikasi.', 'http' => 500];
        }

        $terbaru = $this->ledgerSiswa($idSiswa);

        return [
            'status' => true,
            'message' => 'Pembayaran denda siswa dibatalkan — sisa Rp '.number_format((float) $terbaru['total_sisa'], 0, ',', '.'),
            'http' => 200,
            'data' => [
                'id' => $pembayaranId,
                'id_siswa' => $idSiswa,
                'total_sisa' => $terbaru['total_sisa'],
                'kredit_sisa' => $terbaru['kredit_sisa'],
            ],
        ];
    }

    /** Kelas siswa saat ini (tahun/semester aktif, fallback baris terakhir). */
    private function kelasSiswa(int $idSiswa): int
    {
        try {
            $tp = DB::table('master_tp')->where('active', 1)->first();
            $smt = DB::table('master_smt')->where('active', 1)->first();

            $q = DB::table('kelas_siswa')->where('id_siswa', $idSiswa);
            if ($tp && isset($tp->id_tp)) {
                $q->where('id_tp', $tp->id_tp);
            }
            if ($smt && isset($smt->id_smt)) {
                $q->where('id_smt', $smt->id_smt);
            }
            $row = $q->orderBy('id_kelas', 'desc')->first();
            if (! $row) {
                $row = DB::table('kelas_siswa')->where('id_siswa', $idSiswa)->orderBy('id_kelas', 'desc')->first();
            }

            return (int) ($row->id_kelas ?? 0);
        } catch (\Throwable $e) {
            Log::error('[SiswaDendaPembayaranService::kelasSiswa] '.$e->getMessage());

            return 0;
        }
    }

    private function normalisasiIdempotencyKey(mixed $nilai): ?string
    {
        $key = trim(is_scalar($nilai) ? (string) $nilai : '');
        if ($key === '' || ! preg_match('/^[A-Za-z0-9-]{8,80}$/', $key)) {
            return null;
        }

        return $key;
    }

    private function kunciSudahAda(string $key): bool
    {
        try {
            return DB::table(self::TABLE)
                ->where('idempotency_key', $key)
                ->where('status', '!=', 'batal')
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Kunci tulis per siswa (GET_LOCK di MySQL). Di SQLite/driver lain,
     * kegagalan query dianggap lolos — sama seperti modul denda guru.
     */
    private function kunciSiswa(int $idSiswa): bool
    {
        $nama = 'absen:denda-siswa:'.$idSiswa;
        try {
            $row = DB::connection()->select('SELECT GET_LOCK(?, 5) AS l', [$nama])[0] ?? null;
        } catch (\Throwable $e) {
            Log::error("[denda-siswa] GET_LOCK({$nama}) gagal: ".$e->getMessage());

            return true;
        }

        if ((int) ($row->l ?? 0) === 1) {
            return true;
        }

        Log::warning("[denda-siswa] pembayaran siswa {$idSiswa} ditunda: writer lain masih memegang lock.");

        return false;
    }
}

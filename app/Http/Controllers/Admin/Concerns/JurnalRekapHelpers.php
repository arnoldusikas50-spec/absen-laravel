<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\JurnalGuruModel;
use App\Services\AttendancePolicy;
use App\Services\WajibJurnalPulangService;
use Illuminate\Support\Facades\DB;

/**
 * Helper jurnal untuk JurnalController (JurnalRekapHelpers).
 */
trait JurnalRekapHelpers
{
    /**
     * Rekap Keterisian Jurnal Bulanan Seluruh Guru
     */
    public function rekap(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $r = $this->rekapData();

        return view('admin.jurnal.rekap', [
            'title' => 'Rekap Jurnal Mengajar Guru',
            'judul' => 'Rekap Jurnal Mengajar Guru',
            'subjudul' => 'Akumulasi Pengisian Jurnal Bulanan',
            'user' => $user,
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'gurus' => $r['gurus'],
            'stat_map' => $r['statMap'],
            'scheduled_map' => $r['scheduledMap'],
            'total_scheduled' => $r['totalScheduled'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'q' => $r['q'],
            'hanya_belum' => $r['hanyaBelum'],
            'total_guru' => $r['totalGuru'],
            'guru_mengisi' => $r['guruMengisi'],
            'total_jurnal' => $r['totalJurnal'],
            'ada_validasi' => $r['kolomValidasi'],
            'mode_validasi_ketat' => $r['modeKetat'],
            'total_disetujui' => $r['totalDisetujui'],
            'total_menunggu' => $r['totalMenunggu'],
            'total_ditolak' => $r['totalDitolak'],
        ]);
    }

    /**
     * Data rekap yang dipakai halaman, CSV, dan cetak.
     *
     * @return array{tp: ?\stdClass, smt: ?\stdClass, bulan: string, tahun: int, q: string, hanyaBelum: bool, gurus: array<array-key, \stdClass>, statMap: array<int, \stdClass>, scheduledMap: array<int, int>, totalScheduled: int, totalGuru: int, guruMengisi: int, totalJurnal: int, kolomValidasi: bool, modeKetat: bool, totalDisetujui: int, totalMenunggu: int, totalDitolak: int}
     */
    private function rekapData(): array
    {
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = (int) ($tp->id_tp ?? 1);
        $idSmt = (int) ($smt->id_smt ?? 1);

        $bulan = (int) ($this->request->query('bulan') ?: date('m'));
        if ($bulan < 1 || $bulan > 12) {
            $bulan = (int) date('m');
        }
        $bulan = sprintf('%02d', $bulan);
        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));
        if ($tahun < 2000 || $tahun > 2100) {
            $tahun = (int) date('Y');
        }

        $q = mb_substr(trim((string) $this->request->query('q')), 0, 100);
        $hanyaBelum = (string) $this->request->query('hanya_belum') === '1';

        $db = DB::connection();
        $allGurus = $db->table('master_guru')
            ->select('id_guru', 'nama_guru', 'nip')
            ->orderBy('nama_guru', 'asc')
            ->get();

        $kolomValidasi = $this->adaKolomValidasi();
        $statBuilder = $db->table('guru_jurnal')
            ->select('id_guru')
            ->selectRaw('COUNT(*) AS total_jurnal, COUNT(DISTINCT tanggal) AS hari_aktif, MAX(tanggal) AS last_tanggal')
            ->where('tanggal', '>=', $tahun.'-'.$bulan.'-01')
            ->where('tanggal', '<=', date('Y-m-t', (strtotime($tahun.'-'.$bulan.'-01') ?: time())))
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt);
        if ($kolomValidasi) {
            // Saring per status agar rekap tidak lagi hanya menghitung "ada
            // jurnal", tapi juga berapa banyak yang benar-benar disetujui.
            $statBuilder->selectRaw("SUM(validasi_status = '".JurnalGuruModel::VALIDASI_APPROVED."') AS jumlah_disetujui")
                ->selectRaw("SUM(validasi_status = '".JurnalGuruModel::VALIDASI_REJECTED."') AS jumlah_ditolak");
        }

        $statRows = $statBuilder->groupBy('id_guru')->get();

        $statMap = [];
        $totalJurnal = 0;
        $totalDisetujui = 0;
        $totalDitolak = 0;
        foreach ($statRows as $row) {
            $statMap[static::intVal($row->id_guru)] = $row;
            $totalJurnal += static::intVal($row->total_jurnal);
            if ($kolomValidasi) {
                $totalDisetujui += static::intVal($row->jumlah_disetujui ?? 0);
                $totalDitolak += static::intVal($row->jumlah_ditolak ?? 0);
            }
        }
        $totalMenunggu = $kolomValidasi ? max(0, $totalJurnal - $totalDisetujui - $totalDitolak) : 0;

        // Sesi terjadwal bulan terpilih, dihitung per guru hingga hari ini.
        $firstDay = $tahun.'-'.$bulan.'-01';
        $endDay = min(date('Y-m-t', (strtotime(static::strVal($firstDay)) ?: time())), date('Y-m-d'));
        $scheduled = $this->scheduledCountPerGuru($idTp, $idSmt, $firstDay, $endDay);
        $scheduledMap = $scheduled['per_guru'];
        $totalScheduled = $scheduled['total'];

        $gurus = $allGurus->all();
        if ($q !== '') {
            $gurus = array_values(array_filter($gurus, static function ($g) use ($q) {
                return mb_stripos(static::strVal($g->nama_guru), $q) !== false
                    || mb_stripos(static::strVal($g->nip ?? ''), $q) !== false;
            }));
        }
        if ($hanyaBelum) {
            $gurus = array_values(array_filter($gurus, static function ($g) use ($statMap) {
                return ! isset($statMap[static::intVal($g->id_guru)]);
            }));
        }

        return [
            'tp' => $tp,
            'smt' => $smt,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'q' => $q,
            'hanyaBelum' => $hanyaBelum,
            'gurus' => $gurus,
            'statMap' => $statMap,
            'scheduledMap' => $scheduledMap,
            'totalScheduled' => $totalScheduled,
            'totalGuru' => count($allGurus),
            'guruMengisi' => count($statMap),
            'totalJurnal' => $totalJurnal,
            'kolomValidasi' => $kolomValidasi,
            'modeKetat' => $kolomValidasi && WajibJurnalPulangService::butuhValidasi(AttendancePolicy::setting()),
            'totalDisetujui' => $totalDisetujui,
            'totalMenunggu' => $totalMenunggu,
            'totalDitolak' => $totalDitolak,
        ];
    }

    /** Ekspor rekap CSV sesuai filter pencarian. */
    public function rekapExport(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $r = $this->rekapData();

        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new \RuntimeException('Gagal membuat stream CSV sementara');
        }
        fwrite($fh, "\xEF\xBB\xBF");
        $header = ['No', 'Nama Guru', 'NIP', 'Sesi Terjadwal', 'Total Jurnal', 'Kepatuhan (%)', 'Hari Aktif', 'Terakhir Mengisi'];
        if ($r['kolomValidasi']) {
            $header = array_merge($header, ['Disetujui', 'Menunggu Validasi', 'Ditolak']);
        }
        fputcsv($fh, $header);

        $no = 1;
        foreach ($r['gurus'] as $g) {
            $stat = $r['statMap'][static::intVal($g->id_guru)] ?? null;
            $jurnal = $stat ? static::intVal($stat->total_jurnal) : 0;
            $terjadwal = static::intVal($r['scheduledMap'][static::intVal($g->id_guru)] ?? 0);
            $kepatuhan = $terjadwal > 0 ? min(100, (int) round($jurnal / $terjadwal * 100)) : null;
            $baris = [
                $no++,
                $g->nama_guru,
                $g->nip,
                $terjadwal,
                $jurnal,
                $kepatuhan === null ? '-' : $kepatuhan,
                $stat ? static::intVal($stat->hari_aktif) : 0,
                $stat && ! empty($stat->last_tanggal)
                    ? date('d/m/Y', (strtotime(static::strVal($stat->last_tanggal)) ?: time()))
                    : '-',
            ];
            if ($r['kolomValidasi']) {
                $disetujui = $stat ? static::intVal($stat->jumlah_disetujui ?? 0) : 0;
                $ditolak = $stat ? static::intVal($stat->jumlah_ditolak ?? 0) : 0;
                $baris[] = $disetujui;
                $baris[] = max(0, $jurnal - $disetujui - $ditolak);
                $baris[] = $ditolak;
            }
            fputcsv($fh, array_map([$this, 'csvSafe'], $baris));
        }

        $csv = stream_get_contents($fh, -1, 0);
        fclose($fh);

        $filename = 'rekap-jurnal-'.$r['tahun'].'-'.$r['bulan'].'.csv';

        return $this->response
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->body($csv);
    }

    /** Versi cetak rekap untuk kepala sekolah / arsip. */
    public function rekapCetak(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $r = $this->rekapData();

        return view('admin.jurnal.rekap_cetak', [
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'gurus' => $r['gurus'],
            'stat_map' => $r['statMap'],
            'scheduled_map' => $r['scheduledMap'],
            'total_scheduled' => $r['totalScheduled'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'q' => $r['q'],
            'hanya_belum' => $r['hanyaBelum'],
            'total_guru' => $r['totalGuru'],
            'guru_mengisi' => $r['guruMengisi'],
            'total_jurnal' => $r['totalJurnal'],
            'ada_validasi' => $r['kolomValidasi'],
        ]);
    }
}

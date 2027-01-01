<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Services\NotificationService;
use App\Services\PresensiBdrService;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper piket untuk PiketController (PiketLaporanHelpers).
 */
trait PiketLaporanHelpers
{
    public function laporan(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Rekap Kehadiran Guru');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $filterKelas = (int) ($this->request->query('kelas') ?? 0);
        $filterMapel = (int) ($this->request->query('mapel') ?? 0);
        $data['tanggal'] = $tanggal;
        $data['filter_kelas'] = $filterKelas;
        $data['filter_mapel'] = $filterMapel;

        [$report, $summary, $classList, , , $plus] = $this->buildLaporanReport($tanggal, $filterKelas, $filterMapel);

        $data['kelas_list'] = $classList;
        $data['mapel_list'] = $this->elearningModel->getMapelArray();
        $data['summary'] = $summary;
        $data['report'] = $report;
        $data['siswa_rekap'] = $plus['siswa'];
        $data['guru_rekap'] = $plus['guru'];
        $data['belajar_rekap'] = $plus['belajar'];
        // Monitoring KBM memakai ringkasan report agar angkanya persis sama
        // dengan daftar slot yang tampil (termasuk filter kelas/mapel).
        $data['monitoring'] = [
            'total_slot' => static::intVal($summary['total_slot']),
            'jurnal_isi' => static::intVal($summary['jurnal_isi']),
            'jurnal_kosong' => static::intVal($summary['jurnal_kosong']),
            'belum_dicek' => static::intVal($summary['belum_dicek']),
            'pengganti' => static::intVal($summary['pengganti']),
            'tanpa_scan' => static::intVal($summary['tanpa_scan']),
            'siswa_absen' => static::intVal($summary['siswa_absen']),
            'perlu_validasi' => static::intVal($summary['perlu_validasi']),
            'persen_jurnal' => static::intVal($summary['total_slot']) > 0
                ? (int) round(static::floatVal($summary['jurnal_isi'] ?? 0) / static::floatVal($summary['total_slot'] ?? 0) * 100)
                : 0,
        ];
        // Seluruh sekolah BDR pada tanggal ini: tombol kirim rekap diganti
        // keterangan, karena rekap piket memang tidak perlu masuk grup.
        $data['bdr_seluruh'] = null;
        try {
            $data['bdr_seluruh'] = (new PresensiBdrService)->seluruhSekolahBdr($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Piket::laporan] BDR: '.$e->getMessage());
        }

        // Selisih piket vs presensi formal (pindahan halaman Monitoring yang dilebur).
        $data['divergensi'] = [];
        try {
            $data['divergensi'] = $this->piketModel->getDivergensi($tanggal, $filterKelas > 0 ? $filterKelas : null, 50);
        } catch (\Throwable $e) {
            Log::error('[Piket::laporan] divergensi: '.$e->getMessage());
        }

        return view('members.guru.piket_laporan_mobile', $data);
    }

    public function laporanPdf(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $filterKelas = (int) ($this->request->query('kelas') ?? 0);
        $filterMapel = (int) ($this->request->query('mapel') ?? 0);

        [$report, $summary, , , , $plus] = $this->buildLaporanReport($tanggal, $filterKelas, $filterMapel);

        // Stats & Piket crew
        $hari_ini = $this->getHariIndo(date('l', (strtotime(static::strVal($tanggal)) ?: time())));
        $piket_crew = $this->piketJadwalModel->getPiketHariIni($hari_ini, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $tamu = $this->piketModel->getTamu($tanggal);
        $kejadian = $this->piketModel->getKejadian($tanggal, ($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $stats = $this->piketModel->getStats($tanggal);
        $setting = $this->getSettingRow();

        // Render PDF HTML
        $html = view('members.guru.piket_laporan_pdf', [
            'tanggal' => $tanggal,
            'hari_ini' => $hari_ini,
            'report' => $report,
            'summary' => $summary,
            'siswa_rekap' => $plus['siswa'],
            'guru_rekap' => $plus['guru'],
            'belajar_rekap' => $plus['belajar'],
            'piket_crew' => $piket_crew,
            'tamu' => $tamu,
            'kejadian' => $kejadian,
            'stats' => $stats,
            'setting' => $setting,
            'tp_active' => $this->tp,
            'smt_active' => $this->smt,
            'guru' => $this->guru,
        ]);

        $download = (int) ($this->request->query('download') ?? 0) === 1;
        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'Laporan_Piket_'.date('Y-m-d', (strtotime(static::strVal($tanggal)) ?: time())).'.pdf';
        $dompdf->stream($filename, ['Attachment' => $download]);
        exit;
    }

    /**
     * Kirim rekap piket harian ke grup WhatsApp/Telegram.
     * POST: tanggal. Hanya petugas piket hari ini (atau admin).
     */
    public function kirimRekap(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $tanggal = $this->tanggalLaporanAktif(trim(static::strVal($this->request->input('tanggal'))));

        // Seluruh sekolah BDR (jadwal /admin/bdr): rekap piket tidak perlu
        // dikirim ke grup WA/Telegram pada tanggal itu.
        $bdrSeluruh = null;
        try {
            $bdrSeluruh = (new PresensiBdrService)->seluruhSekolahBdr($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] BDR: '.$e->getMessage());
        }
        if ($bdrSeluruh !== null) {
            return $this->response->json([
                'status' => false,
                'skipped' => true,
                'message' => 'Rekap tidak perlu dikirim: seluruh sekolah belajar dari rumah ('.$bdrSeluruh.') pada tanggal ini.',
            ]);
        }

        $isToday = ($tanggal === date('Y-m-d'));
        $tpId = $isToday ? static::intVal($this->tp->id_tp ?? 0) : 0;
        $smtId = $isToday ? static::intVal($this->smt->id_smt ?? 0) : 0;

        try {
            [$report, $summary, , , , $plus] = $this->buildLaporanReport($tanggal, 0, 0);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] build: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyusun rekap']);
        }

        // Label tanggal Indonesia.
        $bulan = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
            7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];
        $ts = (strtotime(static::strVal($tanggal)) ?: time());
        $labelTgl = $this->getHariIndo(date('l', $ts)).', '.date('j', $ts).' '.$bulan[(int) date('n', $ts)].' '.date('Y', $ts);

        // Petugas piket tanggal tersebut.
        $petugas = [];
        try {
            foreach ($this->piketJadwalModel->getPiketHariIni($this->getHariIndo(date('l', $ts)), static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0)) as $c) {
                if (! empty($c->nama_guru)) {
                    $petugas[] = static::strVal($c->nama_guru);
                }
            }
        } catch (\Throwable $e) {
        }

        // Siswa per kelas + subtotal.
        $siswaRows = [];
        foreach (($plus['siswa']['kelas']) as $rk) {
            $siswaRows[] = [
                'nama_kelas' => static::strVal($rk->nama_kelas ?? '-'),
                'total' => static::intVal($rk->total ?? 0),
                'H' => static::intVal($rk->r_hadir ?? 0), 'S' => static::intVal($rk->r_sakit ?? 0),
                'I' => static::intVal($rk->r_izin ?? 0), 'A' => static::intVal($rk->r_alpha ?? 0),
                'B' => static::intVal($rk->r_bdr ?? 0),
                'T' => static::intVal($rk->r_telat ?? 0), 'masuk' => static::intVal($rk->masuk ?? 0),
                'pulang' => static::intVal($rk->pulang ?? 0),
                'tanpa_pulang' => static::intVal($rk->r_tanpa_pulang ?? 0),
                'belum' => static::intVal($rk->r_belum ?? 0),
            ];
        }
        $st = [];
        foreach (['total', 'H', 'S', 'I', 'A', 'B', 'T', 'masuk', 'pulang', 'tanpa_pulang', 'belum'] as $kk) {
            $map = ['H' => 'r_hadir', 'S' => 'r_sakit', 'I' => 'r_izin', 'A' => 'r_alpha', 'B' => 'r_bdr',
                'T' => 'r_telat', 'masuk' => 'masuk', 'pulang' => 'pulang', 'tanpa_pulang' => 'r_tanpa_pulang',
                'belum' => 'r_belum', 'total' => 'total'];
            $st[$kk] = (int) (($plus['siswa']['total'][$map[$kk]] ?? 0));
        }

        // Guru tidak hadir (+ alasan). Yang hadir tak ditampilkan di pesan.
        $absen = [];
        $alasanMap = [];
        try {
            $alasanMap = $this->piketModel->getAlasanGuruMap($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] alasan: '.$e->getMessage());
        }
        foreach (($plus['guru']['list']) as $g) {
            if (! empty($g->jam_masuk)) {
                continue;
            }
            $nama = static::strVal($g->nama_guru ?? 'Guru');
            $als = $alasanMap[static::intVal($g->id_guru ?? 0)] ?? 'Tanpa keterangan';
            $absen[] = [
                'nama' => $nama,
                'alasan' => $als,
                'alpha' => strncasecmp(trim(static::strVal($als)), 'alpha', 5) === 0,
            ];
        }

        $namaPengirim = static::strVal($this->guru->nama_guru ?? '');
        $pengirim = trim($namaPengirim !== '' ? $namaPengirim : static::strVal($this->user->username ?? ''));

        // Bolos: masuk tanpa absen pulang. Nama tampil di pesan hanya bila
        // sudah lewat jam pulang; sebelumnya masih wajar belum pulang.
        $bolosRows = [];
        $bolosResmi = false;
        try {
            $bolosResmi = $this->piketModel->sudahLewatJamPulang($tanggal);
            if ($bolosResmi) {
                foreach ($this->piketModel->getSiswaTanpaPulang($tanggal, null, $tpId, $smtId) as $b) {
                    $bolosRows[] = [
                        'nama' => static::strVal($b->nama ?? 'Siswa'),
                        'kelas' => static::strVal($b->nama_kelas ?? ''),
                        'jam' => substr(static::strVal($b->jam_masuk ?? ''), 0, 5),
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] bolos: '.$e->getMessage());
        }

        try {
            $notif = new NotificationService;
            if ($notif->isGrupDisabled('rekap_piket')) {
                return $this->response->json(['status' => false, 'message' => 'Kedua kanal grup (TG + WA) dinonaktifkan untuk Rekap Piket di Pengaturan → Channel Notifikasi.']);
            }
            $ok = $notif->notifyRekapPiket([
                'tanggal' => $labelTgl,
                'petugas' => $petugas,
                'siswa' => $siswaRows,
                'siswa_total' => $st,
                'siswa_bolos' => $bolosRows,
                'bolos_resmi' => $bolosResmi,
                'guru_absen' => $absen,
                'pengirim' => $pengirim,
            ]);
        } catch (\Throwable $e) {
            Log::error('[Piket::kirimRekap] kirim: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mengirim — periksa log aplikasi.']);
        }

        if (! $ok) {
            $err = trim(static::strVal($notif->lastError));
            Log::error('[Piket::kirimRekap] gateway: '.$err);

            return $this->response->json(['status' => false, 'message' => 'Gagal terkirim. '.$err]);
        }

        try {
            $db = DB::connection();
            if (Schema::hasTable('cron_notifikasi_log')) {
                $db->table('cron_notifikasi_log')->insert([
                    'jenis' => 'rekap_piket',
                    'periode' => $tanggal,
                    'terkirim' => 1,
                    'percobaan' => 1,
                    'catatan' => 'Manual oleh '.($pengirim !== '' ? $pengirim : 'piket'),
                ]);
            }
        } catch (\Throwable $e) {
        }

        $this->catatAksiPiket($tanggal, 'Kirim rekap piket');

        return $this->response->json(['status' => true, 'message' => 'Rekap terkirim ke grup ('.count($absen).' guru tidak hadir)']);
    }
}

<?php

namespace App\Http\Controllers\Concerns;

use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;

/**
 * Helper untuk monitoring harian presensi siswa.
 * Dipisahkan agar controller tetap ringkas dan mudah diuji.
 */
trait PresensiSiswaMonitoringHelpers
{
    // ─────────────────────────────────────────────────────────────────────────
    // HALAMAN: Monitoring harian siswa
    // ─────────────────────────────────────────────────────────────────────────

    public function monitoringHarian(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        // Monitoring memuat NIS/foto seluruh siswa — batasi untuk pengelola
        if (! $this->canManageSiswa()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $tgl = static::strVal($this->request->query('tgl'));
        if (! $this->validTgl($tgl) || $tgl > date('Y-m-d')) {
            $tgl = date('Y-m-d');
        }

        $kelass = ($tp && $smt)
            ? $this->dropdownModel->getAllKelas($tp->id_tp, $smt->id_smt)
            : [];

        $allowed = $this->allowedKelasIds();
        if ($allowed !== null) {
            $kelass = array_intersect_key($kelass, array_flip($allowed));
        }

        return view('presensi_siswa.monitoring', [
            'user' => $this->getUser(),
            'judul' => 'Monitoring Presensi Siswa',
            'subjudul' => 'Pantau kehadiran siswa harian',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'kelass' => $kelass,
            'tgl' => $tgl,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Data monitoring harian per kelas + tanggal
    // ─────────────────────────────────────────────────────────────────────────

    public function getMonitoringHarian(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $idKelas = static::intVal($this->request->input('id_kelas'));
        $tgl = static::strVal($this->request->input('tgl')) ?: date('Y-m-d');

        if (! $idKelas) {
            return $this->response->json(['status' => false, 'message' => 'Kelas wajib dipilih']);
        }
        if (! $this->kelasAllowed($idKelas)) {
            return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke kelas ini']);
        }
        if (! $this->validTgl($tgl) || $tgl > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid']);
        }

        // TP/SMT diambil dari server (aktif), bukan dari POST client
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = $tp?->id_tp;
        $idSmt = $smt?->id_smt;

        $db = DB::connection();
        // Pastikan kelas benar-benar ada (cegah id ngawur)
        if (! $db->table('master_kelas')->where('id_kelas', $idKelas)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak ditemukan']);
        }

        $data = $this->presensiModel->getMonitoringHarian($idKelas, $tgl, $idTp, $idSmt);
        foreach ($data as $row) {
            $row->foto_url = self::resolveFotoSiswa($row->foto, $row->nis);
        }

        $stat = $this->presensiModel->getStatHarian($idKelas, $tgl);

        return $this->response->json([
            'status' => true,
            'data' => $data,
            'stat' => self::hitungStatHarian($data, $stat),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PDF: Monitoring harian per kelas + tanggal (unduh otomatis)
    // GET: id_kelas, tgl
    // ─────────────────────────────────────────────────────────────────────────

    public function monitoringHarianPdf(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->canManageSiswa()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $idKelas = (int) ($this->request->query('id_kelas') ?? 0);
        $tgl = static::strVal($this->request->query('tgl')) ?: date('Y-m-d');
        if (! $idKelas || ! $this->validTgl($tgl) || $tgl > date('Y-m-d')) {
            return redirect()->to('admin/presensi/siswa/harian')->with('error', 'Pilih kelas dan tanggal yang valid terlebih dahulu');
        }
        if (! $this->kelasAllowed($idKelas)) {
            return redirect()->to('admin/presensi/siswa/harian')->with('error', 'Anda tidak memiliki akses ke kelas ini');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $db = DB::connection();
        $kelasRow = $db->table('master_kelas')->where('id_kelas', $idKelas)->first();
        if (! $kelasRow) {
            return redirect()->to('admin/presensi/siswa/harian')->with('error', 'Kelas tidak ditemukan');
        }

        $data = $this->presensiModel->getMonitoringHarian($idKelas, $tgl, $tp?->id_tp, $smt?->id_smt);
        $stat = $this->presensiModel->getStatHarian($idKelas, $tgl);

        $html = view('presensi_siswa.monitoring_pdf', [
            'setting' => $this->getSettingRow() ?: (object) ['nama_sekolah' => 'Sekolah'],
            'tgl' => $tgl,
            'kelasNama' => $kelasRow->nama_kelas ?? ('Kelas '.$idKelas),
            'data' => $data,
            'stat' => self::hitungStatHarian($data, $stat),
        ]);

        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $kelasClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', $kelasRow->nama_kelas ?? ('Kelas_'.$idKelas));
        $filename = "Monitoring_Siswa_{$kelasClean}_{$tgl}.pdf";

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->body($dompdf->output());
    }

    public static function resolveFotoSiswa(?string $foto, ?string $nis): ?string
    {
        $foto = trim(static::strVal($foto));
        $nis = trim(static::strVal($nis));

        if ($foto !== '' && ! in_array(strtolower(static::strVal($foto)), ['siswa.png', 'default.png', 'null'], true)) {
            $cleanFoto = ltrim($foto, '/');
            if (file_exists(public_path().'/'.$cleanFoto) && is_file(public_path().'/'.$cleanFoto)) {
                return url($cleanFoto);
            }
            if (file_exists(public_path().'/'.'uploads/foto_siswa/'.$cleanFoto) && is_file(public_path().'/'.'uploads/foto_siswa/'.$cleanFoto)) {
                return url('uploads/foto_siswa/'.$cleanFoto);
            }
            if (file_exists(public_path().'/'.'uploads/foto_siswa/'.$cleanFoto.'.png') && is_file(public_path().'/'.'uploads/foto_siswa/'.$cleanFoto.'.png')) {
                return url('uploads/foto_siswa/'.$cleanFoto.'.png');
            }
            if (file_exists(public_path().'/'.'uploads/foto_siswa/'.$cleanFoto.'.jpg') && is_file(public_path().'/'.'uploads/foto_siswa/'.$cleanFoto.'.jpg')) {
                return url('uploads/foto_siswa/'.$cleanFoto.'.jpg');
            }
        }

        if ($nis !== '') {
            if (file_exists(public_path().'/'.'uploads/foto_siswa/_'.$nis.'.png') && is_file(public_path().'/'.'uploads/foto_siswa/_'.$nis.'.png')) {
                return url('uploads/foto_siswa/_'.$nis.'.png');
            }
            if (file_exists(public_path().'/'.'uploads/foto_siswa/'.$nis.'.png') && is_file(public_path().'/'.'uploads/foto_siswa/'.$nis.'.png')) {
                return url('uploads/foto_siswa/'.$nis.'.png');
            }
            if (file_exists(public_path().'/'.'uploads/foto_siswa/'.$nis.'.jpg') && is_file(public_path().'/'.'uploads/foto_siswa/'.$nis.'.jpg')) {
                return url('uploads/foto_siswa/'.$nis.'.jpg');
            }
            if (file_exists(public_path().'/'.'uploads/foto_siswa/'.$nis.'.jpeg') && is_file(public_path().'/'.'uploads/foto_siswa/'.$nis.'.jpeg')) {
                return url('uploads/foto_siswa/'.$nis.'.jpeg');
            }
        }

        return null;
    }
}

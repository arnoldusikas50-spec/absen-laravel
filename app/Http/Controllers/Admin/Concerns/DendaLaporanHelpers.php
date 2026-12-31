<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Services\AttendancePenaltyService;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;

/**
 * Helper denda untuk DendaController (DendaLaporanHelpers).
 */
trait DendaLaporanHelpers
{
    public function laporanPembayaran(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $data = $this->getLaporanPembayaranData();

        return view('admin.presensi.laporan_pembayaran', $data);
    }

    /**
     * Unduh Laporan Pembayaran Denda sebagai PDF (filter ikut terbawa).
     */
    public function exportLaporanPdf(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $data = $this->getLaporanPembayaranData();

        $html = view('admin.presensi.laporan_pembayaran_pdf', $data);

        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $filename = 'Laporan_Pembayaran_Denda_'.(is_scalar($data['filterTglDari'] ?? null) ? (string) $data['filterTglDari'] : date('Y-m-d'))
            .'_sd_'.(is_scalar($data['filterTglSampai'] ?? null) ? (string) $data['filterTglSampai'] : date('Y-m-d')).'.pdf';

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->body($dompdf->output());
    }

    private function getLaporanPembayaranData(): array
    {

        $db = DB::connection();

        $filterUserId = $this->request->query('user_id');
        $filterTglDari = $this->request->query('tgl_dari') ?: date('Y-m-01');
        $filterTglSampai = $this->request->query('tgl_sampai') ?: date('Y-m-d');
        $filterMetode = $this->request->query('metode');

        $builder = $db->table('absensi_pembayaran_denda as pd')
            ->select('pd.*', 'mg.nama_guru', 'mg.nip', 'admin.first_name as admin_first', 'admin.last_name as admin_last')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'pd.user_id')
            ->leftJoin('users as admin', 'admin.id', '=', 'pd.paid_by')
            ->where('pd.status', '!=', 'batal');

        if ($filterUserId) {
            $builder->where('pd.user_id', $filterUserId);
        }
        $builder->where('pd.tanggal_bayar', '>=', $filterTglDari);
        $builder->where('pd.tanggal_bayar', '<=', $filterTglSampai);
        if ($filterMetode && in_array(strtoupper(static::strVal($filterMetode)), ['TUNAI', 'POIN', 'SALDO'])) {
            $builder->where('pd.metode_bayar', strtoupper(static::strVal($filterMetode)));
        }

        $payments = $builder->orderBy('pd.tanggal_bayar', 'desc')
            ->orderBy('pd.paid_at', 'desc')
            ->get();

        // Summary
        $totalNominal = 0;
        $totalTunai = 0;
        $totalPoin = 0;
        $totalSaldo = 0;
        foreach ($payments as $p) {
            $nominal = (float) ($p->nominal_bayar ?: $p->total_denda);
            $totalNominal += $nominal;
            switch (AttendancePenaltyService::kelasPembayaranDenda($p->metode_bayar, $p->keterangan ?? null)) {
                case 'POIN':
                    $totalPoin += $nominal;
                    break;
                case 'SALDO':
                    $totalSaldo += $nominal;
                    break;
                default:
                    $totalTunai += $nominal;
            }
        }

        // Guru list for filter dropdown
        $guruList = $db->table('users as u')
            ->select('u.id', 'g.nama_guru', 'g.nip')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->orderBy('g.nama_guru', 'asc')
            ->get();

        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        // Nama guru terfilter (untuk judul PDF)
        $filterGuruNama = null;
        if ($filterUserId) {
            foreach ($guruList as $g) {
                if (static::strVal($g->id) === static::strVal($filterUserId)) {
                    $filterGuruNama = $g->nama_guru;
                    break;
                }
            }
        }

        return [
            'title' => 'Laporan Pembayaran Denda',
            'judul' => 'Laporan Pembayaran',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'payments' => $payments,
            'guruList' => $guruList,
            'filterUserId' => $filterUserId,
            'filterGuruNama' => $filterGuruNama,
            'filterTglDari' => $filterTglDari,
            'filterTglSampai' => $filterTglSampai,
            'filterMetode' => $filterMetode,
            'totalNominal' => $totalNominal,
            'totalTunai' => $totalTunai,
            'totalPoin' => $totalPoin,
            'totalSaldo' => $totalSaldo,
        ];
    }
}

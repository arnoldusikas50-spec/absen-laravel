<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\JurnalGuruModel;
use Illuminate\Support\Facades\DB;

/**
 * Helper jurnal untuk JurnalController (JurnalDetailHelpers).
 */
trait JurnalDetailHelpers
{
    /**
     * Baca detail jurnal dari halaman monitoring (read-only).
     */
    public function detail(int $id): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return redirect()->to('admin/jurnal')->with('error', 'Jurnal tidak ditemukan.');
        }

        $db = DB::connection();
        $jurnal = $db->table('guru_jurnal as j')
            ->select('j.*')
            ->addSelect($db->raw('COALESCE(g.nama_guru, CONCAT("Guru #", j.id_guru)) AS nama_guru'))
            ->addSelect('g.nip')
            ->addSelect($db->raw('COALESCE(k.nama_kelas, CONCAT("Kelas #", j.id_kelas)) AS nama_kelas'))
            ->addSelect($db->raw('COALESCE(m.nama_mapel, CONCAT("Mapel #", j.id_mapel)) AS nama_mapel'))
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'j.id_guru')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel')
            ->where('j.id_jurnal', $id)
            ->first();

        if (! $jurnal) {
            return redirect()->to('admin/jurnal')->with('error', 'Jurnal tidak ditemukan.');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $kolomValidasi = $this->adaKolomValidasi();
        $statusValidasi = $kolomValidasi ? $this->normalisasiValidasi($jurnal->validasi_status ?? '') : '';

        // Parse siswa_absent (JSON ID siswa) menjadi daftar nama untuk ditampilkan
        $absensi = $this->piketModel->parseSiswaAbsent($jurnal->siswa_absent ?? null);
        $siswaAbsentNama = $absensi['nama'];
        if (! empty($absensi['ids'])) {
            $siswaAbsentNama = $this->piketModel->getSiswaNamesByIds($absensi['ids']);
        }

        return view('admin.jurnal.detail', [
            'title' => 'Detail Jurnal Mengajar',
            'judul' => 'Detail Jurnal Mengajar',
            'subjudul' => 'Rincian Pelaksanaan KBM',
            'user' => $user,
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'jurnal' => $jurnal,
            'ada_validasi' => $kolomValidasi,
            'status_validasi' => $statusValidasi,
            'nama_validator' => $kolomValidasi && $statusValidasi !== JurnalGuruModel::VALIDASI_PENDING
                ? ($this->validatorNames([$jurnal])[static::intVal($jurnal->validasi_oleh ?? 0)] ?? '')
                : '',
            'profil_list' => ! empty($jurnal->profil_pancasila)
                ? (json_decode($jurnal->profil_pancasila, true) ?: [])
                : [],
            'can_print' => $this->isAdmin() || $this->isKepsek(),
            'siswa_absent_nama' => $siswaAbsentNama,
            'siswa_absent_count' => count($siswaAbsentNama),
        ]);
    }
}

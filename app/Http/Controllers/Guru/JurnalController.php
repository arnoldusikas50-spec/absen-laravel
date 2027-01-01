<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\JurnalDataHelpers;
use App\Http\Controllers\Guru\Concerns\JurnalFormHelpers;
use App\Http\Controllers\Guru\Concerns\JurnalLaporanHelpers;
use App\Http\Controllers\Guru\Concerns\JurnalSimpanHelpers;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JurnalGuruModel;

/**
 * Jurnal Mengajar Guru
 *
 * Controller hanya menata alur: mengambil data guru/periode aktif, memanggil
 * query terpusat pada JurnalGuruModel, dan menyiapkan data untuk view.
 * Validasi simpan dilakukan bertahap agar pesan kesalahan mudah diikuti guru.
 */
class JurnalController extends BaseController
{
    use JurnalDataHelpers;
    use JurnalFormHelpers;
    use JurnalLaporanHelpers;
    use JurnalSimpanHelpers;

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
    }
}

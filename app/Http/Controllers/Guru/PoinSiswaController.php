<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\MasterModel;
use App\Models\PoinSiswaModel;
use Illuminate\Support\Facades\DB;

/**
 * Pencatatan poin disiplin siswa oleh guru (piket).
 * Bisa record manual dari master kategori + lihat riwayat.
 * Tanpa akses CRUD master kategori.
 */
class PoinSiswaController extends BaseController
{
    protected DashboardModel $dashboardModel;

    protected MasterModel $masterModel;

    protected PoinSiswaModel $poinModel;

    public function __construct()
    {
        parent::__construct();
        $this->dashboardModel = new DashboardModel;
        $this->masterModel = new MasterModel;
        $this->poinModel = new PoinSiswaModel;
        $this->poinModel->ensureTables();
    }

    public function index(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isGuru() && ! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idKelas = (int) ($this->request->query('kelas') ?? 0);
        $kelasList = [];
        if ($tp && $smt) {
            try {
                $kelasList = $this->masterModel->getAllKelas(static::intVal($tp->id_tp), static::intVal($smt->id_smt));
            } catch (\Throwable $e) {
                $kelasList = [];
            }
        }

        return view('members.guru.poin_siswa', [
            'user' => $this->getUser(),
            'judul' => 'Disiplin Siswa',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'kelas_list' => $kelasList,
            'filter_kelas' => $idKelas,
            'leaderboard' => $this->poinModel->getLeaderboard($idKelas ?: null),
            'kategori' => $this->poinModel->getKategori(true),
        ]);
    }

    public function record(): mixed
    {
        if (! $this->isLoggedIn() || (! $this->isGuru() && ! $this->isAdmin())) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }
        $res = $this->poinModel->recordManual(
            static::intVal($this->request->input('id_siswa')),
            static::intVal($this->request->input('kategori_id')),
            static::strVal($this->request->input('keterangan') ?? ''),
            $this->getUserId()
        );

        return $this->respond($res['status'], $res['message'], $res['skor'] ?? null);
    }

    public function history(int $idSiswa): mixed
    {
        if (! $this->isLoggedIn() || (! $this->isGuru() && ! $this->isAdmin())) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        return $this->respond(true, 'OK', [
            'skor' => $this->poinModel->getSkor(static::intVal($idSiswa)),
            'history' => $this->poinModel->getRiwayat(static::intVal($idSiswa), 30),
        ]);
    }
}

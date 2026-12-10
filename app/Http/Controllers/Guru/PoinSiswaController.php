<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\MasterModel;
use App\Models\PoinSiswaModel;
use App\Support\SerializedData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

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
        $idSiswa = static::intVal($this->request->input('id_siswa'));
        if (! $this->guruBolehKelolaSiswa($idSiswa)) {
            return $this->respond(false, 'Anda hanya dapat mencatat poin untuk siswa di kelas yang Anda ampu/wali, atau saat Anda bertugas piket hari ini.', null, null, 403);
        }
        $res = $this->poinModel->recordManual(
            $idSiswa,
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
        if (! $this->guruBolehKelolaSiswa(static::intVal($idSiswa))) {
            return $this->respond(false, 'Anda hanya dapat melihat poin siswa di kelas yang Anda ampu/wali, atau saat Anda bertugas piket hari ini.', null, null, 403);
        }

        return $this->respond(true, 'OK', [
            'skor' => $this->poinModel->getSkor(static::intVal($idSiswa)),
            'history' => $this->poinModel->getRiwayat(static::intVal($idSiswa), 30),
        ]);
    }

    /**
     * Guru hanya boleh mencatat/melihat poin siswa yang berada di kelas
     * ampu atau perwaliannya, guru piket/BK yang bertugas, atau admin.
     * Sebelumnya guru mana pun bisa mengubah skor disiplin siswa mana pun
     * hanya dengan menebak id_siswa.
     */
    private function guruBolehKelolaSiswa(int $idSiswa): bool
    {
        if ($idSiswa <= 0) {
            return false;
        }
        if ($this->isAdmin()) {
            return true;
        }

        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_guru')) {
                return false;
            }
            $kolomGuru = ['id_guru'];
            if (Schema::hasColumn('master_guru', 'tgs_tambahan')) {
                $kolomGuru[] = 'tgs_tambahan';
            }
            if (Schema::hasColumn('master_guru', 'tugas_tambahan')) {
                $kolomGuru[] = 'tugas_tambahan';
            }
            $guru = $db->table('master_guru')
                ->select($kolomGuru)
                ->where('id_user', (int) $this->getUserId())
                ->first();
            if (! $guru) {
                return false;
            }
            $idGuru = static::intVal($guru->id_guru);
            if ($idGuru <= 0) {
                return false;
            }

            // Tugas tambahan piket/BK (mengacu pola checkAuthorization).
            foreach ([$guru->tgs_tambahan ?? null, $guru->tugas_tambahan ?? null] as $tgs) {
                $tgsNorm = strtolower(trim(static::strVal($tgs)));
                if ($tgsNorm !== '' && (str_contains($tgsNorm, 'piket') || str_contains($tgsNorm, 'bk'))) {
                    return true;
                }
            }

            $tp = Schema::hasTable('master_tp') ? $db->table('master_tp')->where('active', 1)->first() : null;
            $smt = Schema::hasTable('master_smt') ? $db->table('master_smt')->where('active', 1)->first() : null;

            // Piket hari ini.
            if (Schema::hasTable('piket_jadwal')) {
                $hariIndo = match (date('l')) {
                    'Sunday' => 'Minggu',
                    'Monday' => 'Senin',
                    'Tuesday' => 'Selasa',
                    'Wednesday' => 'Rabu',
                    'Thursday' => 'Kamis',
                    'Friday' => 'Jumat',
                    'Saturday' => 'Sabtu',
                };
                $piket = $db->table('piket_jadwal')->where('id_guru', $idGuru)->where('hari', $hariIndo);
                if ($tp && $smt) {
                    $piket->where(function ($q) use ($tp, $smt): void {
                        $q->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt)->orWhere('id_tp', 0);
                    });
                }
                if ($piket->count() > 0) {
                    return true;
                }
            }

            // Kelas aktif siswa.
            if (! Schema::hasTable('kelas_siswa')) {
                return false;
            }
            $ks = $db->table('kelas_siswa')->select('id_kelas')->where('id_siswa', $idSiswa);
            if ($tp && Schema::hasColumn('kelas_siswa', 'id_tp')) {
                $ks->where('id_tp', $tp->id_tp);
            }
            if ($smt && Schema::hasColumn('kelas_siswa', 'id_smt')) {
                $ks->where('id_smt', $smt->id_smt);
            }
            $kelasSiswa = $ks->first();
            if (! $kelasSiswa) {
                return false;
            }
            $idKelas = static::intVal($kelasSiswa->id_kelas);
            if ($idKelas <= 0) {
                return false;
            }

            // Wali kelas (master_kelas.guru_id).
            if (Schema::hasTable('master_kelas') && Schema::hasColumn('master_kelas', 'guru_id')) {
                $wali = $db->table('master_kelas')
                    ->where('id_kelas', $idKelas)
                    ->where('guru_id', $idGuru)
                    ->count() > 0;
                if ($wali) {
                    return true;
                }
            }

            // Kelas ampu (jabatan_guru.id_kelas atau mapel_kelas).
            if (Schema::hasTable('jabatan_guru')) {
                $jb = $db->table('jabatan_guru')->select('id_kelas', 'mapel_kelas')->where('id_guru', $idGuru);
                if ($tp && Schema::hasColumn('jabatan_guru', 'id_tp')) {
                    $jb->where('id_tp', $tp->id_tp);
                }
                if ($smt && Schema::hasColumn('jabatan_guru', 'id_smt')) {
                    $jb->where('id_smt', $smt->id_smt);
                }
                foreach ($jb->get() as $r) {
                    if (static::intVal($r->id_kelas ?? 0) === $idKelas) {
                        return true;
                    }
                    $mapelKelas = SerializedData::decode($r->mapel_kelas ?? null);
                    $kandidat = [];
                    if (is_array($mapelKelas)) {
                        foreach ($mapelKelas as $kunci => $nilai) {
                            // Dua bentuk tersimpan: daftar id_kelas langsung,
                            // atau peta id_kelas => [...mapel].
                            if (is_int($kunci) && is_numeric($nilai)) {
                                $kandidat[] = (int) $nilai;
                            }
                            if (is_numeric($kunci)) {
                                $kandidat[] = (int) $kunci;
                            }
                        }
                    }
                    if (in_array($idKelas, $kandidat, true)) {
                        return true;
                    }
                }
            }

            return false;
        } catch (\Throwable $e) {
            Log::error('[GuruPoinSiswa] cek akses kelas gagal: '.$e->getMessage());

            return false;
        }
    }
}

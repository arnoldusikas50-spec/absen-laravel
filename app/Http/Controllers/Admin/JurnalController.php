<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JurnalGuruModel;
use App\Models\PiketModel;
use App\Services\AttendancePolicy;
use App\Services\WajibJurnalPulangService;
use App\Support\Attendance\IndonesianDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class JurnalController extends BaseController
{
    protected DashboardModel $dashboardModel;

    protected ElearningModel $elearningModel;

    protected JurnalGuruModel $jurnalModel;

    protected PiketModel $piketModel;

    public function __construct()
    {
        parent::__construct();
        $this->dashboardModel = new DashboardModel;
        $this->elearningModel = new ElearningModel;
        $this->jurnalModel = new JurnalGuruModel;
        $this->jurnalModel->initialize();
        $this->piketModel = new PiketModel;
    }

    /** Admin dan kepala sekolah boleh memantau jurnal. */
    private function canMonitor(): bool
    {
        return $this->isAdmin() || $this->isKepsek();
    }

    /**
     * Monitoring Jurnal Harian Seluruh Guru
     */
    public function index(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = (int) ($tp->id_tp ?? 1);
        $idSmt = (int) ($smt->id_smt ?? 1);

        $p = $this->monitoringParams();
        $modeBulanan = $p['mode_bulanan'];
        $kolomValidasi = $this->adaKolomValidasi();

        $jurnals = $this->monitoringBuilder($idTp, $idSmt, $p)
            ->orderBy('j.tanggal', 'desc')
            ->orderBy('j.jam_ke', 'asc')
            ->get();

        // Ambil daftar guru, kelas, dan mapel untuk filter. Opsi kelas mengikuti
        // TP/SMT aktif agar kelas tahun lalu tidak muncul.
        $db = DB::connection();
        $gurus = $db->table('master_guru')->orderBy('nama_guru', 'asc')->get();
        $kelasBuilder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
        if (Schema::hasColumn('master_kelas', 'id_tp')) {
            $kelasBuilder->where('id_tp', $idTp);
        }
        if (Schema::hasColumn('master_kelas', 'id_smt')) {
            $kelasBuilder->where('id_smt', $idSmt);
        }
        $kelases = $kelasBuilder->orderBy('nama_kelas', 'asc')->get();
        if ($kelases->isEmpty()) {
            $kelases = $db->table('master_kelas')->select('id_kelas', 'nama_kelas')
                ->orderBy('nama_kelas', 'asc')->get();
        }
        $mapels = $db->table('master_mapel')->select('id_mapel', 'nama_mapel')
            ->orderBy('nama_mapel', 'asc')->get();

        // Ringkasan sesi terpilih.
        $guruMengajar = [];
        $kelasTercakup = [];
        foreach ($jurnals as $j) {
            $guruMengajar[static::intVal($j->id_guru ?? 0)] = true;
            $kelasTercakup[static::intVal($j->id_kelas ?? 0)] = true;
        }
        $totalSesi = count($jurnals);
        $totalGuruMengajar = count($guruMengajar);
        $totalKelasTercakup = count($kelasTercakup);

        // Kehadiran guru untuk cross-check. Kunci per tanggal+guru karena mode
        // bulanan memuat banyak tanggal; baris tanpa jam_masuk (Alpa, Izin,
        // Sakit, Dinas) bukan "Hadir".
        $mulai = $modeBulanan
            ? sprintf('%04d-%02d-01', $p['tahun'], $p['bulan'])
            : $p['tanggal'];
        $selesai = $modeBulanan ? date('Y-m-t', (strtotime(static::strVal($mulai)) ?: time())) : $p['tanggal'];
        $presensiRows = $this->presensiRange($mulai, $selesai);

        $guruHadirMap = [];
        $guruHadirList = [];
        foreach ($presensiRows as $ph) {
            $gid = static::intVal($ph->id_guru ?? 0);
            $tgl = static::strVal($ph->tgl ?? '');
            $guruHadirMap[$tgl.'|'.$gid] = $ph;

            if (! $modeBulanan && $this->hasCheckIn($ph) && $gid > 0 && ! isset($guruHadirList[$gid])) {
                $guruHadirList[$gid] = $ph;
            }
        }

        // Sesi yang seharusnya berjalan menurut jadwal pelajaran. Dihitung
        // sebelum daftar "belum jurnal" agar kewajiban menulis jurnal hanya
        // menyasar guru yang memang punya jadwal pada tanggal ini.
        //
        // Sesi yang belum dimulai dipisahkan: guru baru diwajibkan menulis
        // jurnal setelah jam sesinya tiba, sama seperti gerbang absen pulang.
        $scheduledSessions = [];
        $totalTerjadwal = 0;
        $totalTerjadwalSudah = 0;
        $totalTerjadwalBelum = 0;
        $totalTerjadwalAkan = 0;
        $totalTerjadwalMenunggu = 0;
        $guruWajibJurnal = [];
        $guruSudahJurnal = [];
        $sesiBelumPerGuru = [];
        // Selama mode ketat aktif, jurnal yang belum disetujui piket belum
        // memenuhi kewajiban — angka monitoring harus sama dengan gerbang
        // absen pulang guru, tidak boleh lebih optimis.
        $modeKetat = $kolomValidasi && WajibJurnalPulangService::butuhValidasi(AttendancePolicy::setting());
        if (! $modeBulanan) {
            $scheduledSessions = $this->scheduledSessions($idTp, $idSmt, $p);
            $totalTerjadwal = count($scheduledSessions);
            foreach ($scheduledSessions as $sesi) {
                $gid = static::intVal($sesi['id_guru'] ?? 0);
                if ($gid > 0) {
                    $guruWajibJurnal[$gid] = true;
                }
                if (! empty($sesi['terisi'])) {
                    $menunggu = $modeKetat && ! empty($sesi['menunggu_validasi']);
                    if (! $menunggu) {
                        $totalTerjadwalSudah++;
                        if ($gid > 0) {
                            $guruSudahJurnal[$gid] = true;
                        }

                        continue;
                    }

                    $totalTerjadwalMenunggu++;
                    $berjalan = ! empty($sesi['berjalan']);
                    if ($gid > 0 && $berjalan) {
                        $sesiBelumPerGuru[$gid][] = $this->sesiBelumLabel($sesi);
                    }

                    continue;
                }
                if (empty($sesi['berjalan'])) {
                    $totalTerjadwalAkan++;

                    continue;
                }

                $totalTerjadwalBelum++;
                if ($gid > 0) {
                    $sesiBelumPerGuru[$gid][] = $this->sesiBelumLabel($sesi);
                }
            }
        }

        // Guru yang sudah tercatat hadir tetapi belum melengkapi jurnal pada
        // tanggal terpilih. Kewajiban menulis jurnal hanya melekat pada guru
        // yang punya sesi menurut jadwal; guru tanpa jadwal tidak diwajibkan.
        // Guru yang sudah mengisi sebagian sesi tetap masuk daftar agar sisa
        // sesi yang belum dijurnal bisa ditindaklanjuti.
        $guruBelumJurnal = [];
        $totalGuruHadirBerjadwal = 0;
        $totalGuruSudahJurnal = count($guruSudahJurnal);
        if (! $modeBulanan) {
            foreach ($guruHadirList as $gid => $ph) {
                // Tanpa jadwal pada tanggal ini, guru tidak diwajibkan menulis
                // jurnal — sekalipun ia tercatat hadir.
                if (! isset($guruWajibJurnal[$gid])) {
                    continue;
                }
                $totalGuruHadirBerjadwal++;
                if (! empty($sesiBelumPerGuru[$gid])) {
                    $guruBelumJurnal[] = $ph;
                }
            }
            usort($guruBelumJurnal, static function ($a, $b) {
                return strcmp(static::strVal($a->nama_guru ?? ''), static::strVal($b->nama_guru ?? ''));
            });
        }

        // Mode bulanan: kewajiban melekat pada guru yang punya sesi terjadwal
        // sampai hari ini, bukan pada seluruh guru di master.
        $totalGuruWajibJurnal = count($guruWajibJurnal);
        if ($modeBulanan) {
            $scheduledBulan = $this->scheduledCountPerGuru(
                $idTp,
                $idSmt,
                $mulai,
                min(date('Y-m-t', (strtotime(static::strVal($mulai)) ?: time())), date('Y-m-d'))
            );
            $wajibBulanan = array_keys($scheduledBulan['per_guru']);
            $penulisBulanan = [];
            foreach ($db->table('guru_jurnal')->select('id_guru')
                ->where('id_tp', $idTp)
                ->where('id_smt', $idSmt)
                ->where('tanggal', '>=', $mulai)
                ->where('tanggal', '<=', $selesai)
                ->groupBy('id_guru')
                ->get() as $row) {
                $penulisBulanan[static::intVal($row->id_guru)] = true;
            }
            $totalGuruWajibJurnal = count($wajibBulanan);
            $totalGuruSudahJurnal = count(array_filter(
                $wajibBulanan,
                static fn (int $gid): bool => isset($penulisBulanan[$gid])
            ));
            $totalBelumJurnal = max(0, $totalGuruWajibJurnal - $totalGuruSudahJurnal);
        } else {
            $totalBelumJurnal = count($guruBelumJurnal);
        }

        // Backlog validasi pada periode + filter yang sama, dihitung tanpa
        // saring status agar angkanya tidak berubah saat layar disaring.
        $validasiStats = $this->validasiCounts($idTp, $idSmt, $p);
        $petugasValidasi = ($modeKetat && ! $modeBulanan && $p['tanggal'] !== '')
            ? WajibJurnalPulangService::petugasValidasi($p['tanggal'])
            : [];

        $periodeLabel = $modeBulanan
            ? IndonesianDate::buatTanggal(date('F Y', (mktime(0, 0, 0, $p['bulan'], 1, $p['tahun']) ?: time())))
            : IndonesianDate::buatTanggal(date('l, d F Y', (strtotime(static::strVal($p['tanggal'])) ?: time())));

        $data = [
            'title' => 'Monitoring Jurnal Mengajar',
            'judul' => 'Monitoring Jurnal Mengajar',
            'subjudul' => 'Pemantauan Pelaksanaan KBM Guru',
            'user' => $user,
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'jurnals' => $jurnals,
            'tanggal' => $p['tanggal'],
            'mode_bulanan' => $modeBulanan,
            'bulan' => $p['bulan'],
            'tahun' => $p['tahun'],
            'periode_label' => $periodeLabel,
            'id_guru_pilih' => $p['id_guru'],
            'id_kelas_pilih' => $p['id_kelas'],
            'id_mapel_pilih' => $p['id_mapel'],
            'validasi_pilih' => $p['validasi'],
            'kolom_validasi' => $kolomValidasi,
            'mode_validasi_ketat' => $modeKetat,
            'validasi_stats' => $validasiStats,
            'petugas_validasi' => $petugasValidasi,
            'gurus' => $gurus,
            'kelases' => $kelases,
            'mapels' => $mapels,
            'guru_hadir_map' => $guruHadirMap,
            'guru_belum_jurnal' => $guruBelumJurnal,
            'total_sesi' => $totalSesi,
            'total_jurnal_hari_ini' => $totalSesi,
            'total_guru_mengajar' => $totalGuruMengajar,
            'total_guru_sudah_jurnal' => $totalGuruSudahJurnal,
            'total_kelas_tercakup' => $totalKelasTercakup,
            'total_guru_hadir' => count($guruHadirList),
            'total_guru_hadir_berjadwal' => $totalGuruHadirBerjadwal,
            'total_belum_jurnal' => $totalBelumJurnal,
            'total_guru' => count($gurus),
            'total_guru_wajib_jurnal' => $totalGuruWajibJurnal,
            'guru_wajib_jurnal' => $guruWajibJurnal,
            'guru_belum_sesi' => $sesiBelumPerGuru,
            'sesi_terjadwal' => $scheduledSessions,
            'total_terjadwal' => $totalTerjadwal,
            'total_terjadwal_sudah' => $totalTerjadwalSudah,
            'total_terjadwal_menunggu' => $totalTerjadwalMenunggu,
            'total_terjadwal_belum' => $totalTerjadwalBelum,
            'total_terjadwal_akan' => $totalTerjadwalAkan,
        ];

        return view('admin.jurnal.index', $data);
    }

    /**
     * Bandingkan jadwal pelajaran pada tanggal terpilih dengan jurnal yang
     * benar-benar terisi. Satu baris jadwal dapat menghasilkan beberapa baris
     * bila kelas:mapel ditugaskan ke lebih dari satu guru.
     *
     * Pencocokan jurnal memakai aturan yang sama dengan gerbang wajib jurnal
     * di halaman guru (JurnalGuruModel::cocokkanJurnalKeSlot), sehingga admin
     * dan guru tidak pernah berbeda status untuk sesi yang sama.
     *
     * @param  array{mode_bulanan: bool, bulan: int, tahun: int, tanggal: string, id_guru: int, id_kelas: int, id_mapel: int, validasi: string}  $p
     * @return list<array<string, mixed>>
     */
    private function scheduledSessions(int $idTp, int $idSmt, array $p): array
    {
        $tanggal = $p['tanggal'];
        if ($tanggal === '') {
            return [];
        }

        $weekday = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $db = DB::connection();

        $builder = $db->table('kelas_jadwal_mapel as jm')
            ->select('jm.id_jadwal', 'jm.id_kelas', 'jm.id_mapel', 'jm.jam_ke', 'jm.dari', 'jm.sampai', 'k.nama_kelas', 'm.nama_mapel')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'jm.id_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'jm.id_mapel')
            ->where('jm.id_tp', $idTp)
            ->where('jm.id_smt', $idSmt)
            ->where('jm.id_hari', $weekday)
            ->where('jm.id_mapel', '>', 0);

        if (! empty($p['id_kelas'])) {
            $builder->where('jm.id_kelas', static::intVal($p['id_kelas']));
        }
        if (! empty($p['id_mapel'])) {
            $builder->where('jm.id_mapel', static::intVal($p['id_mapel']));
        }

        $rows = $builder->orderBy('jm.dari', 'asc')->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $assignments = $this->elearningModel->getGuruAssignmentMap($idTp, $idSmt);

        // Seluruh jurnal hari itu dikelompokkan per guru, lalu tiap guru
        // dicocokkan ke slot-slotnya sendiri.
        $jurnalByGuru = [];
        $validasiByJurnal = [];
        $kolomValidasi = $this->adaKolomValidasi();
        foreach ($db->table('guru_jurnal')
            ->select($kolomValidasi
                ? ['id_guru', 'id_jurnal', 'id_jadwal', 'id_kelas', 'id_mapel', 'jam_ke', 'validasi_status']
                : ['id_guru', 'id_jurnal', 'id_jadwal', 'id_kelas', 'id_mapel', 'jam_ke'])
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('tanggal', $tanggal)
            ->orderBy('id_jurnal', 'asc')
            ->get() as $j) {
            $jurnalByGuru[static::intVal($j->id_guru)][] = $j;
            if ($kolomValidasi) {
                $validasiByJurnal[static::intVal($j->id_jurnal)] = strtoupper(trim(static::strVal($j->validasi_status ?? '')));
            }
        }

        $sessions = [];
        $tanpaGuru = [];
        $slotsByGuru = [];
        $namaByGuru = [];

        foreach ($rows as $row) {
            $key = static::intVal($row->id_kelas).':'.static::intVal($row->id_mapel);
            $teachers = $assignments[$key] ?? [];

            $base = [
                'id_jadwal' => static::intVal($row->id_jadwal),
                'id_guru' => 0,
                'nama_guru' => '',
                'id_kelas' => static::intVal($row->id_kelas),
                'nama_kelas' => static::strVal($row->nama_kelas ?? ''),
                'id_mapel' => static::intVal($row->id_mapel),
                'nama_mapel' => static::strVal($row->nama_mapel ?? ''),
                'jam_ke' => static::intVal($row->jam_ke),
                'dari' => substr(static::strVal($row->dari), 0, 5),
                'sampai' => substr(static::strVal($row->sampai), 0, 5),
                'terisi' => false,
                'id_jurnal' => 0,
                'validasi_status' => '',
                'berjalan' => $this->sesiSudahMulai($tanggal, substr(static::strVal($row->dari), 0, 5), substr(static::strVal($row->sampai), 0, 5)),
            ];

            if (empty($teachers)) {
                // Slot tanpa guru pengampu tidak pernah bisa dijurnal; tetap
                // ditampilkan agar admin bisa melengkapi penugasannya.
                $tanpaGuru[] = $base;

                continue;
            }

            foreach ($teachers as $idGuru => $namaGuru) {
                $idGuru = static::intVal($idGuru);
                if (! empty($p['id_guru']) && $idGuru !== static::intVal($p['id_guru'])) {
                    continue;
                }

                $namaByGuru[$idGuru] = static::strVal($namaGuru);
                $slotsByGuru[$idGuru][] = (object) [
                    'id_jadwal' => static::intVal($row->id_jadwal),
                    'id_kelas' => static::intVal($row->id_kelas),
                    'id_mapel' => static::intVal($row->id_mapel),
                    'jam_ke' => static::intVal($row->jam_ke),
                    'dari' => substr(static::strVal($row->dari), 0, 5),
                    'sampai' => substr(static::strVal($row->sampai), 0, 5),
                    'nama_kelas' => static::strVal($row->nama_kelas ?? ''),
                    'nama_mapel' => static::strVal($row->nama_mapel ?? ''),
                ];
            }
        }

        foreach ($slotsByGuru as $idGuru => $slots) {
            $status = JurnalGuruModel::cocokkanJurnalKeSlot($slots, $jurnalByGuru[$idGuru] ?? []);
            foreach ($status as $row) {
                $slot = $row['slot'];
                $dari = static::strVal($slot->dari ?? '');
                $sampai = static::strVal($slot->sampai ?? '');
                $validasi = (string) ($validasiByJurnal[static::intVal($row['id_jurnal'])] ?? '');
                $terisi = ! empty($row['sudah_dijurnal']);

                $sessions[] = [
                    'id_jadwal' => static::intVal($slot->id_jadwal ?? 0),
                    'id_guru' => $idGuru,
                    'nama_guru' => $namaByGuru[$idGuru] ?? '',
                    'id_kelas' => static::intVal($slot->id_kelas ?? 0),
                    'nama_kelas' => static::strVal($slot->nama_kelas ?? ''),
                    'id_mapel' => static::intVal($slot->id_mapel ?? 0),
                    'nama_mapel' => static::strVal($slot->nama_mapel ?? ''),
                    'jam_ke' => static::intVal($slot->jam_ke ?? 0),
                    'dari' => $dari,
                    'sampai' => $sampai,
                    'terisi' => $terisi,
                    'id_jurnal' => static::intVal($row['id_jurnal']),
                    // Jurnal terisi tapi belum disetujui piket: dihitung belum
                    // memenuhi kewajiban selama mode ketat aktif, sama seperti
                    // gerbang absen pulang guru.
                    'validasi_status' => $validasi,
                    'menunggu_validasi' => $terisi && $validasi !== JurnalGuruModel::VALIDASI_APPROVED,
                    'berjalan' => $this->sesiSudahMulai($tanggal, $dari, $sampai),
                ];
            }
        }

        $sessions = array_merge($sessions, $tanpaGuru);

        usort($sessions, static function ($a, $b) {
            return strcmp(
                $a['dari'].$a['nama_kelas'].sprintf('%02d', $a['jam_ke']),
                $b['dari'].$b['nama_kelas'].sprintf('%02d', $b['jam_ke'])
            );
        });

        return $sessions;
    }

    /**
     * Ringkasan sesi untuk daftar "guru belum melengkapi jurnal".
     * Status validasi ikut dibawa agar admin tahu bedanya sesi yang belum
     * ditulis dan sesi yang tulisannya menunggu persetujuan piket.
     *
     * @param  array<string, mixed>  $sesi
     * @return array{jam_ke: int, dari: string, sampai: string, nama_kelas: string, nama_mapel: string, id_jurnal: int, validasi_status: string, menunggu_validasi: bool}
     */
    private function sesiBelumLabel(array $sesi): array
    {
        return [
            'jam_ke' => static::intVal($sesi['jam_ke'] ?? 0),
            'dari' => static::strVal($sesi['dari'] ?? ''),
            'sampai' => static::strVal($sesi['sampai'] ?? ''),
            'nama_kelas' => static::strVal($sesi['nama_kelas'] ?? ''),
            'nama_mapel' => static::strVal($sesi['nama_mapel'] ?? ''),
            'id_jurnal' => static::intVal($sesi['id_jurnal'] ?? 0),
            'validasi_status' => static::strVal($sesi['validasi_status'] ?? ''),
            'menunggu_validasi' => ! empty($sesi['menunggu_validasi']),
        ];
    }

    /**
     * Apakah sesi sudah dimulai pada tanggal tersebut? Kewajiban menulis
     * jurnal mengikuti gerbang absen pulang: sesi yang belum dimulai belum
     * menagih jurnal.
     */
    private function sesiSudahMulai(string $tanggal, string $dari, string $sampai): bool
    {
        $hariIni = date('Y-m-d');
        if ($tanggal < $hariIni) {
            return true;
        }
        if ($tanggal > $hariIni) {
            return false;
        }

        // Slot tanpa jam mulai dan jam selesai tidak bisa dinilai sudah lewat;
        // gerbang absen pulang guru juga tidak menahannya.
        if ($dari === '' && $sampai === '') {
            return false;
        }

        $sekarang = date('H:i');
        if ($dari !== '') {
            return strcmp($dari, $sekarang) <= 0;
        }

        return strcmp($sampai, $sekarang) <= 0;
    }

    /**
     * Jumlah sesi terjadwal per guru pada rentang tanggal: kemunculan tiap hari
     * (Senin–Sabtu) dikali slot jadwal pada hari itu. Dipakai rekap bulanan dan
     * kartu "belum jurnal" mode bulanan agar angka tetap konsisten.
     *
     * @return array{per_guru: array<int,int>, total: int}
     */
    private function scheduledCountPerGuru(int $idTp, int $idSmt, string $firstDay, string $endDay): array
    {
        $out = ['per_guru' => [], 'total' => 0];
        if ($firstDay === '' || $endDay === '' || $endDay < $firstDay) {
            return $out;
        }

        $dayCounts = [];
        for ($ts = (strtotime(static::strVal($firstDay)) ?: time()); $ts <= strtotime(static::strVal($endDay)); $ts = (strtotime('+1 day', $ts) ?: time())) {
            $w = (int) date('N', $ts);
            if ($w <= 6) {
                $dayCounts[$w] = ($dayCounts[$w] ?? 0) + 1;
            }
        }
        if (empty($dayCounts)) {
            return $out;
        }

        $db = DB::connection();
        $slots = $db->table('kelas_jadwal_mapel')
            ->select('id_hari', 'id_kelas', 'id_mapel')
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('id_mapel', '>', 0)
            ->get();
        if ($slots->isEmpty()) {
            return $out;
        }

        $assignmentMap = $this->elearningModel->getGuruAssignmentMap($idTp, $idSmt);
        foreach ($slots as $slot) {
            $mult = $dayCounts[static::intVal($slot->id_hari)] ?? 0;
            if ($mult <= 0) {
                continue;
            }

            $teachers = $assignmentMap[static::intVal($slot->id_kelas).':'.static::intVal($slot->id_mapel)] ?? [];
            foreach (array_keys($teachers) as $idGuru) {
                $out['per_guru'][static::intVal($idGuru)] = ($out['per_guru'][static::intVal($idGuru)] ?? 0) + $mult;
                $out['total'] += $mult;
            }
        }

        return $out;
    }

    /**
     * Parameter filter monitoring yang dipakai halaman & ekspor CSV.
     *
     * @return array{mode_bulanan: bool, bulan: int, tahun: int, tanggal: string, id_guru: int, id_kelas: int, id_mapel: int, validasi: string}
     */
    private function monitoringParams(): array
    {
        $bulan = (int) ($this->request->query('bulan') ?: 0);
        $tahun = (int) ($this->request->query('tahun') ?: 0);
        $modeBulanan = $bulan >= 1 && $bulan <= 12 && $tahun >= 2000 && $tahun <= 2100;

        $tanggalParam = trim((string) ($this->request->query('tanggal') ?? ''));
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $tanggalParam);
        $tanggalValid = $d && $d->format('Y-m-d') === $tanggalParam;

        // Tanggal eksplisit menang atas mode bulanan, supaya memilih tanggal
        // dari mode bulanan langsung kembali ke tampilan harian.
        if ($modeBulanan && $tanggalValid) {
            $modeBulanan = false;
        }
        $tanggal = $tanggalValid ? $tanggalParam : date('Y-m-d');
        if ($modeBulanan) {
            $tanggal = '';
        }

        $validasi = strtoupper(trim((string) ($this->request->query('validasi') ?? '')));
        if (! in_array($validasi, JurnalGuruModel::validasiStatusList(), true)) {
            $validasi = '';
        }

        return [
            'mode_bulanan' => $modeBulanan,
            'bulan' => $modeBulanan ? $bulan : 0,
            'tahun' => $modeBulanan ? $tahun : 0,
            'tanggal' => $tanggal,
            'id_guru' => (int) ($this->request->query('id_guru') ?: 0),
            'id_kelas' => (int) ($this->request->query('id_kelas') ?: 0),
            'id_mapel' => (int) ($this->request->query('id_mapel') ?: 0),
            'validasi' => $validasi,
        ];
    }

    /** Kolom status validasi baru ada setelah patch; tanpa kolom, filter diabaikan. */
    private function adaKolomValidasi(): bool
    {
        static $ada = null;
        if ($ada === null) {
            try {
                $ada = Schema::hasColumn('guru_jurnal', 'validasi_status');
            } catch (\Throwable $e) {
                $ada = false;
            }
        }

        return $ada;
    }

    /** Status validasi baris jurnal; kolom kosong (data lama) = belum divalidasi. */
    private function normalisasiValidasi(mixed $status): string
    {
        $st = strtoupper(trim(static::strVal($status ?? '')));

        return in_array($st, JurnalGuruModel::validasiStatusList(), true)
            ? $st
            : JurnalGuruModel::VALIDASI_PENDING;
    }

    /** @param array{mode_bulanan: bool, bulan: int, tahun: int, tanggal: string, id_guru: int, id_kelas: int, id_mapel: int, validasi: string} $p */
    private function monitoringBuilder(int $idTp, int $idSmt, array $p, bool $saringValidasi = true): Builder
    {
        $db = DB::connection();
        $builder = $db->table('guru_jurnal as j')
            ->select('j.*')
            ->addSelect($db->raw('COALESCE(g.nama_guru, CONCAT("Guru #", j.id_guru)) AS nama_guru'))
            ->addSelect('g.nip')
            ->addSelect($db->raw('COALESCE(k.nama_kelas, CONCAT("Kelas #", j.id_kelas)) AS nama_kelas'))
            ->addSelect($db->raw('COALESCE(m.nama_mapel, CONCAT("Mapel #", j.id_mapel)) AS nama_mapel'))
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'j.id_guru')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'j.id_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'j.id_mapel');

        return $this->terapkanFilterMonitoring($builder, $idTp, $idSmt, $p, $saringValidasi);
    }

    /**
     * Saring query jurnal dengan periode + filter aktif. Hanya kolom bertype
     * jurnal yang dipakai, jadi query agregat tanpa join boleh memakai filter
     * yang sama.
     *
     * $saringValidasi=false dipakai kartu hitungan status: jumlahnya harus tetap
     * menunjukkan seluruh periode walau layar sedang disaring per status.
     *
     * @param  array{mode_bulanan: bool, bulan: int, tahun: int, tanggal: string, id_guru: int, id_kelas: int, id_mapel: int, validasi: string}  $p
     */
    private function terapkanFilterMonitoring(Builder $builder, int $idTp, int $idSmt, array $p, bool $saringValidasi = true): Builder
    {
        $builder->where('j.id_tp', $idTp)->where('j.id_smt', $idSmt);

        if ($p['mode_bulanan']) {
            $mulai = sprintf('%04d-%02d-01', $p['tahun'], $p['bulan']);
            $builder->where('j.tanggal', '>=', $mulai)
                ->where('j.tanggal', '<=', date('Y-m-t', (strtotime(static::strVal($mulai)) ?: time())));
        } else {
            $builder->where('j.tanggal', $p['tanggal']);
        }

        if ($p['id_guru'] > 0) {
            $builder->where('j.id_guru', $p['id_guru']);
        }
        if ($p['id_kelas'] > 0) {
            $builder->where('j.id_kelas', $p['id_kelas']);
        }
        if ($p['id_mapel'] > 0) {
            $builder->where('j.id_mapel', $p['id_mapel']);
        }

        $validasi = $p['validasi'];
        if ($saringValidasi && $validasi !== '' && $this->adaKolomValidasi()) {
            if ($validasi === JurnalGuruModel::VALIDASI_PENDING) {
                // Jurnal lama dibuat sebelum fitur validasi ada, jadi ikut
                // antrean "menunggu" dan tidak hilang dari hasil.
                $builder->where(function ($q) {
                    $q->where('j.validasi_status', JurnalGuruModel::VALIDASI_PENDING)->orWhere('j.validasi_status', '')->orWhere('j.validasi_status', null);
                });
            } else {
                $builder->where('j.validasi_status', $validasi);
            }
        }

        return $builder;
    }

    /**
     * Hitungan status validasi pada periode + filter aktif (tanpa saring status).
     *
     * @param  array{mode_bulanan: bool, bulan: int, tahun: int, tanggal: string, id_guru: int, id_kelas: int, id_mapel: int, validasi: string}  $p
     * @return array{total:int,disetujui:int,menunggu:int,ditolak:int}
     */
    private function validasiCounts(int $idTp, int $idSmt, array $p): array
    {
        $out = ['total' => 0, 'disetujui' => 0, 'menunggu' => 0, 'ditolak' => 0];
        if (! $this->adaKolomValidasi()) {
            return $out;
        }

        try {
            $rows = $this->terapkanFilterMonitoring(
                DB::connection()->table('guru_jurnal as j')->select('j.validasi_status'),
                $idTp,
                $idSmt,
                $p,
                false
            )->get();

            foreach ($rows as $row) {
                $out['total']++;
                $st = $this->normalisasiValidasi($row->validasi_status ?? '');
                if ($st === JurnalGuruModel::VALIDASI_APPROVED) {
                    $out['disetujui']++;
                } elseif ($st === JurnalGuruModel::VALIDASI_REJECTED) {
                    $out['ditolak']++;
                } else {
                    $out['menunggu']++;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Admin\Jurnal] hitungan validasi gagal: '.$e->getMessage());
        }

        return $out;
    }

    /**
     * Baris presensi guru pada rentang tanggal (untuk cross-check jurnal).
     *
     * @return array<int, \stdClass>
     */
    private function presensiRange(string $mulai, string $selesai): array
    {
        $db = DB::connection();

        // Penting: select() menimpa kolom yang sudah dipilih, jadi kolom
        // tambahan harus memakai addSelect(). Kalau tidak, hasil query hanya
        // berisi `g.nip` dan kolom `tgl`/`id_guru` tidak tersedia.
        return $db->table('absensi_harian as a')
            ->select('a.id_guru', 'a.tgl', 'a.status_masuk', 'a.jam_masuk')
            ->addSelect($db->raw('COALESCE(g.nama_guru, CONCAT("Guru #", a.id_guru)) AS nama_guru'))
            ->addSelect('g.nip')
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'a.id_guru')
            ->where('a.tgl', '>=', $mulai)
            ->where('a.tgl', '<=', $selesai)
            ->orderBy('a.jam_masuk', 'asc')
            ->get()
            ->all();
    }

    private function hasCheckIn(?\stdClass $row): bool
    {
        if (! $row) {
            return false;
        }

        $jam = trim(static::strVal($row->jam_masuk ?? ''));

        return $jam !== '' && $jam !== '00:00:00' && ! str_starts_with($jam, '0000-00-00');
    }

    /** Label status presensi guru yang ramah dibaca (tanpa menampilkan tanggal). */
    private function presenceMeta(?\stdClass $row): string
    {
        if (! $row) {
            return 'Belum Absen';
        }

        $status = strtoupper(trim(static::strVal($row->status_masuk ?? '')));
        if ($this->hasCheckIn($row)) {
            $jam = static::strVal($row->jam_masuk);
            $clock = strlen(static::strVal($jam)) >= 16 ? substr(static::strVal($jam), 11, 5) : substr(static::strVal($jam), 0, 5);

            return 'Hadir ('.$clock.')';
        }

        return match ($status) {
            'IJIN' => 'Izin',
            'SAKIT' => 'Sakit',
            'DINAS_APPROVED' => 'Dinas',
            'ALPHA' => 'Alpa',
            default => 'Belum Absen',
        };
    }

    /**
     * Ekspor CSV jurnal sesuai filter monitoring aktif.
     */
    public function export(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = (int) ($tp->id_tp ?? 1);
        $idSmt = (int) ($smt->id_smt ?? 1);
        $p = $this->monitoringParams();

        $jurnals = $this->monitoringBuilder($idTp, $idSmt, $p)
            ->orderBy('j.tanggal', 'asc')
            ->orderBy('j.jam_ke', 'asc')
            ->get()
            ->all();

        $mulai = $p['mode_bulanan']
            ? sprintf('%04d-%02d-01', $p['tahun'], $p['bulan'])
            : $p['tanggal'];
        $selesai = $p['mode_bulanan'] ? date('Y-m-t', (strtotime(static::strVal($mulai)) ?: time())) : $p['tanggal'];

        $hadirMap = [];
        foreach ($this->presensiRange($mulai, $selesai) as $ph) {
            $hadirMap[$ph->tgl.'|'.static::intVal($ph->id_guru)] = $ph;
        }

        $kolomValidasi = $this->adaKolomValidasi();
        $namaValidator = $kolomValidasi ? $this->validatorNames($jurnals) : [];

        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new \RuntimeException('Gagal membuat stream CSV sementara');
        }
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_merge([
            'Tanggal', 'Hari', 'Jam Ke', 'Guru', 'NIP', 'Kelas', 'Mata Pelajaran',
            'Materi Pokok', 'Tujuan Pembelajaran', 'Model/Metode', 'Kegiatan',
            'Asesmen', 'Profil Pancasila', 'Siswa Tidak Hadir', 'Refleksi',
            'Tindak Lanjut', 'Catatan Khusus', 'Presensi Guru', 'Diperbarui',
        ], $kolomValidasi ? ['Status Validasi', 'Validator', 'Validasi Pada', 'Catatan Validasi'] : []));

        $hari = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
        foreach ($jurnals as $j) {
            $profilDecoded = json_decode(static::strVal($j->profil_pancasila), true);
            $profil = ! empty($j->profil_pancasila) && is_array($profilDecoded)
                ? implode(', ', array_map(static fn ($v): string => static::strVal($v), $profilDecoded))
                : '';
            $hadir = $hadirMap[$j->tanggal.'|'.static::intVal($j->id_guru)] ?? null;

            $baris = array_map([$this, 'csvSafe'], [
                $j->tanggal,
                $hari[(int) date('N', (strtotime(static::strVal($j->tanggal)) ?: time()))],
                $j->jam_ke,
                $j->nama_guru,
                $j->nip,
                $j->nama_kelas,
                $j->nama_mapel,
                $j->materi_pokok,
                $j->tujuan_pembelajaran,
                $j->model_belajar,
                $j->kegiatan_belajar,
                $j->jenis_asesmen,
                $profil,
                $j->siswa_absent,
                $j->refleksi,
                $j->tindak_lanjut,
                $j->catatan_khusus,
                $this->presenceMeta($hadir),
                $j->updated_at,
            ]);

            if ($kolomValidasi) {
                $status = $this->normalisasiValidasi($j->validasi_status ?? '');
                $baris = array_merge($baris, array_map([$this, 'csvSafe'], [
                    $status === JurnalGuruModel::VALIDASI_APPROVED ? 'Disetujui'
                        : ($status === JurnalGuruModel::VALIDASI_REJECTED ? 'Ditolak' : 'Menunggu validasi'),
                    $status === JurnalGuruModel::VALIDASI_PENDING
                        ? ''
                        : ($namaValidator[static::intVal($j->validasi_oleh ?? 0)] ?? ''),
                    static::strVal($j->validasi_pada ?? ''),
                    static::strVal($j->validasi_catatan ?? ''),
                ]));
            }

            fputcsv($fh, $baris);
        }

        $csv = stream_get_contents($fh, -1, 0);
        fclose($fh);

        $filename = 'jurnal-mengajar-'.($p['mode_bulanan']
            ? sprintf('%04d-%02d', $p['tahun'], $p['bulan'])
            : $p['tanggal']).'.csv';

        return $this->response
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->body($csv);
    }

    /**
     * Nama penanda tangan validasi: users.id => nama. validasi_oleh menyimpan
     * id akun, bukan id_guru, jadi lookup-nya ke tabel users.
     *
     * @param  array<int, \stdClass>  $jurnals
     * @return array<int, string>
     */
    private function validatorNames(array $jurnals): array
    {
        $ids = [];
        foreach ($jurnals as $j) {
            $oleh = static::intVal($j->validasi_oleh ?? 0);
            if ($oleh > 0) {
                $ids[$oleh] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        $nama = [];
        try {
            // users tidak punya kolom `name`; nama dirakit dari first/last name.
            $rows = DB::connection()->table('users')
                ->select('id')
                ->selectRaw('TRIM(CONCAT_WS(" ", first_name, last_name)) AS nama')
                ->whereIn('id', array_keys($ids))
                ->get();
            foreach ($rows as $r) {
                $nama[static::intVal($r->id)] = trim(static::strVal($r->nama ?? ''));
            }
        } catch (\Throwable $e) {
            Log::error('[Admin\Jurnal] nama validator gagal dimuat: '.$e->getMessage());
        }

        return $nama;
    }

    /** Cegah formula injection saat CSV dibuka di spreadsheet. */
    private function csvSafe(mixed $value): string
    {
        $value = static::strVal($value ?? '');
        // '-' tunggal hanya penanda kosong, bukan awal formula.
        if ($value === '-' || $value === '') {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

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

    // ── Rekap jurnal per kelas (format jurnal Kurikulum Merdeka) ──────

    /**
     * Rekap jurnal satu kelas pada satu bulan: ringkasan per guru + rincian
     * pertemuan. Filter guru/mapel opsional dipakai untuk mencetak rekap
     * per guru-kelas.
     *
     * GET /admin/jurnal/rekap-kelas?bulan=MM&tahun=YYYY&id_kelas=&id_guru=&id_mapel=
     */
    public function rekapKelas(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $r = $this->rekapKelasData();

        return view('admin.jurnal.rekap_kelas', [
            'title' => 'Rekap Jurnal per Kelas',
            'judul' => 'Rekap Jurnal per Kelas',
            'subjudul' => 'Jurnal mengajar format Kurikulum Merdeka',
            'user' => $user,
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'kelases' => $r['kelases'],
            'kelas' => $r['kelas'],
            'gurus' => $r['gurus'],
            'mapels' => $r['mapels'],
            'id_kelas_pilih' => $r['id_kelas'],
            'id_guru_pilih' => $r['id_guru'],
            'id_mapel_pilih' => $r['id_mapel'],
            'jurnals' => $r['jurnals'],
            'per_guru' => $r['per_guru'],
            'total_pertemuan' => $r['total_pertemuan'],
            'total_guru' => $r['total_guru'],
            'total_mapel' => $r['total_mapel'],
        ]);
    }

    /**
     * Versi cetak/simpan-PDF rekap jurnal per kelas (A4 landscape).
     *
     * GET /admin/jurnal/rekap-kelas/cetak?bulan=MM&tahun=YYYY&id_kelas=&id_guru=&id_mapel=
     */
    public function rekapKelasCetak(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $r = $this->rekapKelasData();

        return view('admin.jurnal.rekap_kelas_cetak', [
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'kelas' => $r['kelas'],
            'gurus' => $r['gurus'],
            'mapels' => $r['mapels'],
            'id_guru_pilih' => $r['id_guru'],
            'id_mapel_pilih' => $r['id_mapel'],
            'jurnals' => $r['jurnals'],
            'per_guru' => $r['per_guru'],
            'total_pertemuan' => $r['total_pertemuan'],
            'total_guru' => $r['total_guru'],
            'total_mapel' => $r['total_mapel'],
            'fase' => $r['fase'],
            'absen_map' => $r['absenMap'],
        ]);
    }

    /**
     * Data rekap jurnal per kelas untuk layar dan cetak.
     *
     * Query jurnal memakai monitoringBuilder() supaya periode TP/semester,
     * filter guru/kelas/mapel, dan aturan tampilan sama dengan halaman
     * monitoring — rekap tidak boleh memuat jurnal periode lain.
     *
     * @return array{
     *   tp:?object, smt:?object, bulan:int, tahun:int, kelases:array<int,object>,
     *   kelas:?object, gurus:array<int,object>, mapels:array<int,object>,
     *   id_kelas:int, id_guru:int, id_mapel:int, jurnals:array<int,object>,
     *   per_guru:array<int,array<string,mixed>>, total_pertemuan:int,
     *   total_guru:int, total_mapel:int, fase:string, absenMap:array<int,string>
     * }
     */
    private function rekapKelasData(): array
    {
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = (int) ($tp->id_tp ?? 1);
        $idSmt = (int) ($smt->id_smt ?? 1);

        $bulan = (int) ($this->request->query('bulan') ?: date('n'));
        if ($bulan < 1 || $bulan > 12) {
            $bulan = (int) date('n');
        }
        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));
        if ($tahun < 2000 || $tahun > 2100) {
            $tahun = (int) date('Y');
        }

        $idKelas = (int) ($this->request->query('id_kelas') ?: 0);
        $idGuru = (int) ($this->request->query('id_guru') ?: 0);
        $idMapel = (int) ($this->request->query('id_mapel') ?: 0);

        $db = DB::connection();

        $kelasQuery = function () use ($db): array {
            return $db->table('master_kelas as k')
                ->select('k.id_kelas', 'k.nama_kelas')
                ->addSelect($db->raw('COALESCE(g.nama_guru, \'\') AS nama_wali'))
                ->leftJoin('master_guru as g', 'g.id_guru', '=', 'k.guru_id')
                ->orderBy('k.nama_kelas', 'asc')
                ->get()->all();
        };

        $kelasBuilder = $db->table('master_kelas as k')
            ->select('k.id_kelas', 'k.nama_kelas')
            ->addSelect($db->raw('COALESCE(g.nama_guru, \'\') AS nama_wali'))
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'k.guru_id');
        if (Schema::hasColumn('master_kelas', 'id_tp')) {
            $kelasBuilder->where('k.id_tp', $idTp);
        }
        if (Schema::hasColumn('master_kelas', 'id_smt')) {
            $kelasBuilder->where('k.id_smt', $idSmt);
        }
        $kelases = $kelasBuilder->orderBy('k.nama_kelas', 'asc')->get()->all();
        if (empty($kelases)) {
            // Kelas bisa belum diberi id_tp/id_smt; rekap tetap harus bisa dicetak.
            $kelases = $kelasQuery();
        }

        $kelas = null;
        foreach ($kelases as $k) {
            if (static::intVal($k->id_kelas) === $idKelas) {
                $kelas = $k;

                break;
            }
        }
        if (! $kelas && ! empty($kelases)) {
            $kelas = $kelases[0];
            $idKelas = static::intVal($kelas->id_kelas);
        }

        $jurnals = [];
        if ($idKelas > 0) {
            $p = [
                'mode_bulanan' => true,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'tanggal' => '',
                'id_guru' => $idGuru,
                'id_kelas' => $idKelas,
                'id_mapel' => $idMapel,
                'validasi' => '',
            ];
            $jurnals = $this->monitoringBuilder($idTp, $idSmt, $p)
                ->orderBy('j.tanggal', 'asc')
                ->orderBy('j.jam_ke', 'asc')
                ->get()->all();
        }

        $gurus = $db->table('master_guru')->select('id_guru', 'nama_guru', 'nip')
            ->orderBy('nama_guru', 'asc')->get()->all();
        $mapels = $db->table('master_mapel')->select('id_mapel', 'nama_mapel')
            ->orderBy('nama_mapel', 'asc')->get()->all();

        // Ringkasan per guru di kelas ini — inti "rekap per guru/kelas".
        $perGuru = [];
        $mapelKelas = [];
        foreach ($jurnals as $j) {
            $gid = static::intVal($j->id_guru);
            if (! isset($perGuru[$gid])) {
                $perGuru[$gid] = [
                    'id_guru' => $gid,
                    'nama' => static::strVal($j->nama_guru ?? ''),
                    'nip' => static::strVal($j->nip ?? ''),
                    'mapel' => [],
                    'pertemuan' => 0,
                    'terakhir' => '',
                ];
            }
            $namaMapel = trim(static::strVal($j->nama_mapel ?? ''));
            if ($namaMapel !== '') {
                $perGuru[$gid]['mapel'][$namaMapel] = true;
                $mapelKelas[$namaMapel] = true;
            }
            $perGuru[$gid]['pertemuan']++;
            if (static::strVal($j->tanggal) > $perGuru[$gid]['terakhir']) {
                $perGuru[$gid]['terakhir'] = static::strVal($j->tanggal);
            }
        }
        foreach ($perGuru as $gid => $row) {
            $perGuru[$gid]['mapel'] = array_keys($row['mapel']);
        }

        return [
            'tp' => $tp,
            'smt' => $smt,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'kelases' => $kelases,
            'kelas' => $kelas,
            'gurus' => $gurus,
            'mapels' => $mapels,
            'id_kelas' => $idKelas,
            'id_guru' => $idGuru,
            'id_mapel' => $idMapel,
            'jurnals' => $jurnals,
            'per_guru' => array_values($perGuru),
            'total_pertemuan' => count($jurnals),
            'total_guru' => count($perGuru),
            'total_mapel' => count($mapelKelas),
            'fase' => $this->faseKelas(static::strVal($kelas->nama_kelas ?? '')),
            'absenMap' => $this->namaSiswaAbsen($jurnals),
        ];
    }

    /**
     * Fase Kurikulum Merdeka dari nama kelas: X = E, XI/XII = F, 7–9 = D.
     */
    private function faseKelas(string $namaKelas): string
    {
        $nama = strtoupper(trim(static::strVal($namaKelas)));
        if (preg_match('/^(XII|XI|X|12|11|10|9|8|7)\b/', $nama, $m) !== 1) {
            return '-';
        }

        return match ($m[1]) {
            'X', '10' => 'E',
            'XI', 'XII', '11', '12' => 'F',
            default => 'D',
        };
    }

    /**
     * Nama siswa untuk kolom "tidak hadir". siswa_absent menyimpan JSON id
     * siswa; mencetak id mentah tidak berguna di dokumen cetak.
     *
     * @param  array<int, \stdClass>  $jurnals
     * @return array<int, string>
     */
    private function namaSiswaAbsen(array $jurnals): array
    {
        $ids = [];
        foreach ($jurnals as $j) {
            $raw = trim(static::strVal($j->siswa_absent ?? ''));
            if ($raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $sid) {
                if (static::intVal($sid) > 0) {
                    $ids[static::intVal($sid)] = true;
                }
            }
        }
        if (empty($ids)) {
            return [];
        }

        $map = [];
        try {
            foreach (DB::connection()->table('master_siswa')
                ->select('id_siswa', 'nama')
                ->whereIn('id_siswa', array_keys($ids))
                ->get() as $s) {
                $map[static::intVal($s->id_siswa)] = static::strVal($s->nama);
            }
        } catch (\Throwable $e) {
            Log::error('[Admin\\Jurnal] gagal membaca nama siswa tidak hadir: '.$e->getMessage());
        }

        return $map;
    }
}

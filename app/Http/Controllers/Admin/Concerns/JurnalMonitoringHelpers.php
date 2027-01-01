<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\JurnalGuruModel;
use App\Services\AttendancePolicy;
use App\Services\WajibJurnalPulangService;
use App\Support\Attendance\IndonesianDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper jurnal untuk JurnalController (JurnalMonitoringHelpers).
 */
trait JurnalMonitoringHelpers
{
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
}

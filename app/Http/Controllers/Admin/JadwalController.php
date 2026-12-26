<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JabatanGuruModel;
use App\Models\JurnalGuruModel;
use App\Services\JadwalBentrokService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Reader\Xml as XmlReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

class JadwalController extends BaseController
{
    protected ElearningModel $elearningModel;

    protected DashboardModel $dashboardModel;

    protected JabatanGuruModel $jabatanModel;

    public function __construct()
    {
        parent::__construct();
        $this->elearningModel = new ElearningModel;
        $this->dashboardModel = new DashboardModel;
        $this->jabatanModel = new JabatanGuruModel;
    }

    protected function getTpSmt(): \stdClass
    {
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        return (object) ['tp' => $tp, 'smt' => $smt];
    }

    public function index(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $tpSmt = $this->getTpSmt();
        $tp = $tpSmt->tp;
        $smt = $tpSmt->smt;

        // Safety Checks for Null Objects
        if (! $tp) {
            $tp = (object) ['id_tp' => 0, 'tahun' => '-'];
        }
        if (! $smt) {
            $smt = (object) ['id_smt' => 0, 'smt' => '-'];
        }

        // Get Data
        $jadk = $this->elearningModel->getJadwalKbm($tp->id_tp, $smt->id_smt);

        $settingKbm = (object) [
            'libur' => '7',
            'istirahat' => [],
            'ada' => false,
        ];

        if (! empty($jadk)) {
            $firstKey = array_key_first($jadk);
            $jadwal = $jadk[$firstKey];

            // Safe Decode Istirahat (Expect Array)
            $ist = json_decode($jadwal->istirahat ?? '');
            $jadwal->istirahat = is_array($ist) ? $ist : [];

            // Safe Decode Upacara (Expect Object)
            $upc = json_decode($jadwal->upacara ?? '');
            $jadwal->upacara = is_object($upc) ? $upc : (object) [];

            $settingKbm = $jadwal;
            $settingKbm->ada = true;
        }

        $allKelas = $this->elearningModel->getAllKelasSort($tp->id_tp, $smt->id_smt);
        $mapels = $this->elearningModel->getMapelArray();
        $gurus = $this->elearningModel->getAllGuru();
        $penugasanKosong = $this->elearningModel->getUnassignedSchedulePairs(static::intVal($tp->id_tp), static::intVal($smt->id_smt));

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_sekolah' => 'absensi by ikasmedia', 'logo' => null, 'website' => ''];
        }

        $data = [
            'title' => 'Jadwal Pelajaran',
            'judul' => 'Jadwal Pelajaran',
            'subjudul' => 'Pengaturan Jadwal',
            'tp_active' => $tp,
            'smt_active' => $smt,
            'user' => $this->getUser(),
            'setting' => $setting, // App Setting (Logo etc)
            'setting_kbm' => $settingKbm,
            'kelas' => $allKelas,
            'mapels' => $mapels,
            'gurus' => $gurus,
            'penugasan_kosong' => $penugasanKosong,
            'is_admin' => true,
            'id_hari' => '-1',
        ];

        return view('admin.elearning.jadwal', $data);
    }

    /**
     * AJAX: Get Jadwal Harian & Timeline
     */
    public function get_jadwal(?string $hari = null): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Access Denied']);
        }

        // Route dengan path (get_jadwal/{hari}) mengirim hari lewat URL,
        // route POST tanpa path (get-jadwal) mengirimnya lewat body/query.
        $hari = trim(static::strVal($hari ?? $this->request->input('hari', $this->request->input('day', ''))));
        if ($hari === '') {
            return $this->response->json(['status' => false, 'message' => 'Parameter hari belum diisi']);
        }
        if (! preg_match('/^[0-9]{1,2}$/', $hari) || static::intVal($hari) < 1 || static::intVal($hari) > 7) {
            return $this->response->json(['status' => false, 'message' => 'Parameter hari tidak valid']);
        }
        $hari = (string) static::intVal($hari);

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tp = $tpSmt->tp;
        $smt = $tpSmt->smt;

        $allKelas = $this->elearningModel->getAllKelasSort($tp->id_tp, $smt->id_smt);
        $jadk = $this->elearningModel->getJadwalKbm($tp->id_tp, $smt->id_smt);
        $jadwalMapel = $this->elearningModel->getJadwalHarian($tp->id_tp, $smt->id_smt, static::intVal($hari));

        // Dummy jadwal jika kosong
        if (empty($jadwalMapel)) {
            foreach ($allKelas as $keyKls => $kelasName) {
                // Initialize empty slots (optional, skipping for now as UI handles it)
            }
        }

        // 1. Calculate Min/Max Time
        $minTime = '23:59';
        $maxTime = '06:00';
        $kelasKeys = array_keys($allKelas);

        foreach ($jadk as $idKelas => $kelasObj) {
            if (! in_array($idKelas, $kelasKeys)) {
                continue;
            }

            if ($kelasObj->kbm_jam_selesai > $maxTime) {
                $maxTime = $kelasObj->kbm_jam_selesai;
            }
            if ($kelasObj->kbm_jam_mulai < $minTime) {
                $minTime = $kelasObj->kbm_jam_mulai;
            }
        }

        // Fallback defaults
        if ($minTime == '23:59') {
            $minTime = '07:00';
            $maxTime = '15:00';
        }

        // 2. Generate Time Slots (5 minutes interval)
        $longDay = round(abs(strtotime(static::strVal($maxTime)) - strtotime(static::strVal($minTime))) / 60, 2) + 5;
        // Safety cap
        if ($longDay > 1440) {
            $longDay = 1440;
        }

        $startTime = new \DateTime($minTime);
        $timeSlots = [];

        for ($m = 0; $m < ($longDay / 5); $m++) {
            $formattedStart = $startTime->format('H:i');

            // Logic to merge slots logic (ported loosely)
            // Ideally we just send the raw slots and JS handles rendering rowspans?

            $timeSlots[] = ['start' => $formattedStart];
            $startTime->add(new \DateInterval('PT5M'));
        }

        // 3. Process Per-Class Detail
        $assignmentMap = $this->elearningModel->getGuruAssignmentMap(static::intVal($tp->id_tp), static::intVal($smt->id_smt));
        $jadwalData = [];
        foreach ($allKelas as $idKelas => $namaKelas) {
            $mapelKls = $jadwalMapel[$idKelas] ?? [];

            foreach ($mapelKls as $row) {
                $teachers = $assignmentMap[static::intVal($row->id_kelas).':'.static::intVal($row->id_mapel)] ?? [];
                $row->guru_ids = array_keys($teachers);
                $row->guru_nama = implode(', ', array_values($teachers));
            }

            $jadwalData[$idKelas] = $mapelKls;
        }

        return $this->response->json([
            'status' => true,
            'data' => [
                'times' => $timeSlots,
                'min_time' => $minTime,
                'max_time' => $maxTime,
                'mapel' => $jadwalData,
                'kbm' => $jadk,
            ],
        ]);
    }

    /**
     * Save Global Setting Jadwal (AJAX)
     */
    public function save_setting(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Access Denied']);
        }

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tp = static::intVal($tpSmt->tp->id_tp);
        $smt = static::intVal($tpSmt->smt->id_smt);

        $mulai = $this->normalizeTime(static::strVal($this->request->input('jam_mulai')));
        $selesai = $this->normalizeTime(static::strVal($this->request->input('jam_selesai')));
        $libur = static::strVal($this->request->input('hari_libur') ?? '7');
        $formatted = $this->request->input('format') === 'on';

        if ($mulai === null || $selesai === null) {
            return $this->response->json(['status' => false, 'message' => 'Format jam tidak valid (HH:MM)']);
        }
        if ($mulai >= $selesai) {
            return $this->response->json(['status' => false, 'message' => 'Jam masuk harus lebih awal dari jam pulang']);
        }
        if (! in_array($libur, ['0', '1', '2', '3', '4', '5', '6', '7'], true)) {
            return $this->response->json(['status' => false, 'message' => 'Hari libur tidak valid']);
        }

        // Upacara
        $upacara = [
            'id_hari' => $this->request->input('hari_upacara'),
            'jam_ke' => $this->request->input('jam_upacara'),
            'durasi' => $this->request->input('durasi_upacara'),
        ];

        // Format details
        $jamMapel = $this->request->input('jam_mapel');
        $jmlMapel = $this->request->input('jml_mapel');

        $istirahat = [];
        $jmlIst = static::intVal($this->request->input('jum_ist'));
        for ($i = 0; $i < $jmlIst; $i++) {
            $istirahat[] = [
                'ist' => $this->request->input('ist'.$i),
                'dur' => $this->request->input('dur_ist'.$i),
            ];
        }

        // Logic Save
        $allKelas = $this->elearningModel->getAllKelas($tp, $smt);
        $jadk = $this->elearningModel->getJadwalKbm($tp, $smt); // keyed by id_kelas

        $insertKbm = [];
        $updateKbm = [];

        foreach ($allKelas as $kelas) {
            $idKelas = $kelas->id_kelas;
            $data = [
                'kbm_jam_mulai' => $mulai,
                'kbm_jam_selesai' => $selesai,
                'libur' => $libur,
                'upacara' => json_encode($upacara),
            ];

            if ($formatted) {
                $data['kbm_jam_pel'] = $jamMapel;
                $data['kbm_jml_mapel_hari'] = $jmlMapel;
                $data['istirahat'] = json_encode($istirahat);
            }

            if (isset($jadk[$idKelas])) {
                // Update
                $data['id_kbm'] = $jadk[$idKelas]->id_kbm;
                $updateKbm[] = $data;
            } else {
                // Insert
                $data['id_tp'] = $tp;
                $data['id_smt'] = $smt;
                $data['id_kelas'] = $idKelas;
                $insertKbm[] = $data;
            }
        }

        if (empty($insertKbm) && empty($updateKbm)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada rombel pada periode aktif']);
        }

        // insertBatch/updateBatch mengembalikan false tanpa melempar
        // exception, jadi kegagalan sebagian harus dicek lewat nilai
        // kembali dan status transaksi, bukan lewat catch saja.
        $db = DB::connection();
        DB::beginTransaction();
        try {
            $gagal = [];
            if (! empty($insertKbm) && $this->elearningModel->insertBatchKbm($insertKbm) === false) {
                $gagal[] = 'pengaturan '.count($insertKbm).' rombel baru';
            }
            if (! empty($updateKbm) && $this->elearningModel->updateBatchKbm($updateKbm) === false) {
                $gagal[] = 'pengaturan '.count($updateKbm).' rombel lama';
            }
            if (! empty($gagal)) {
                DB::rollBack();
                Log::error('[save_setting] gagal menyimpan KBM: '.implode('; ', $gagal));

                return $this->response->json([
                    'status' => false,
                    'message' => 'Pengaturan jadwal gagal disimpan ('.implode('; ', $gagal).') — perubahan tidak diterapkan.',
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[save_setting] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan pengaturan jadwal']);
        }

        // Terapkan susunan waktu ke seluruh kelas. Baris istirahat/upacara
        // selalu disinkronkan; slot kosong hanya dibuat bila format dicentang.
        $susun = $this->syncKbmLayout($tp, $smt, $formatted);

        return $this->response->json([
            'status' => true,
            'message' => $susun
                ? 'Pengaturan jadwal berhasil disimpan'
                : 'Pengaturan jam tersimpan, tetapi susunan slot istirahat/upacara gagal disusun ulang. Cek log atau simpan sekali lagi.',
        ]);
    }

    /**
     * Save Mapel per Slot (AJAX).
     * Guru pengajar disimpan pada jabatan_guru.mapel_kelas agar jadwal
     * otomatis muncul sebagai quick-pick pada form jurnal guru.
     */
    public function save_mapel_slot(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Access Denied']);
        }

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tp = static::intVal($tpSmt->tp->id_tp);
        $smt = static::intVal($tpSmt->smt->id_smt);

        $idJadwal = static::intVal($this->request->input('jadwal'));
        $idKelas = static::intVal($this->request->input('kelas'));
        $idHari = static::intVal($this->request->input('hari'));
        $idMapel = static::intVal($this->request->input('id_mapel'));
        $idGuru = static::intVal($this->request->input('id_guru'));
        $jumlahJam = static::intVal($this->request->input('jumlah_jam'));
        $jamMulai = $this->normalizeTime(static::strVal($this->request->input('jam_mulai')));
        $jamSelesai = $this->normalizeTime(static::strVal($this->request->input('jam_selesai')));

        if ($idHari < 1 || $idHari > 7) {
            return $this->response->json(['status' => false, 'message' => 'Hari tidak valid']);
        }
        if ($jamMulai === null) {
            return $this->response->json(['status' => false, 'message' => 'Format jam tidak valid (HH:MM)']);
        }
        if ($jumlahJam < 0 || $jumlahJam > 20) {
            return $this->response->json(['status' => false, 'message' => 'Jumlah jam pelajaran tidak valid']);
        }

        $allKelas = $this->elearningModel->getAllKelasSort($tp, $smt);
        if (! isset($allKelas[$idKelas])) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak ditemukan pada periode aktif']);
        }

        // Satu sesi mapel diisi sekali saja: jumlah jam menentukan jam selesai,
        // sehingga mapel 2 jam pelajaran tidak perlu dibuat dua baris terpisah.
        $kbmMap = $this->elearningModel->getJadwalKbm($tp, $smt);
        $kbmRow = $kbmMap[$idKelas] ?? null;
        $jamPel = static::intVal($kbmRow->kbm_jam_pel ?? 0);

        if ($idMapel > 0 && $jumlahJam > 0 && $jamPel > 0) {
            $jamSelesai = $this->minutesToTime($this->timeToMinutes($jamMulai) + ($jumlahJam * $jamPel));
        }
        if ($jamSelesai === null) {
            return $this->response->json(['status' => false, 'message' => 'Format jam tidak valid (HH:MM)']);
        }
        if ($jamMulai >= $jamSelesai) {
            return $this->response->json(['status' => false, 'message' => 'Jam mulai harus lebih awal dari jam selesai']);
        }

        $jamPulang = $this->normalizeTime(static::strVal($kbmRow->kbm_jam_selesai ?? ''));
        if ($jamPulang !== null && $jamSelesai > $jamPulang) {
            return $this->response->json([
                'status' => false,
                'message' => 'Rentang '.($jumlahJam > 0 ? $jumlahJam.' jam ' : '').'melebihi jam pulang ('.$jamPulang.')',
            ]);
        }

        $db = DB::connection();
        if ($idMapel > 0 && ! $db->table('master_mapel')->where('id_mapel', $idMapel)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Mata pelajaran tidak ditemukan']);
        }
        if ($idMapel > 0 && $idGuru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Pilih guru pengajar agar jadwal terhubung ke jurnal']);
        }

        $guruNama = '';
        if ($idGuru > 0) {
            $guruRow = $db->table('master_guru')->select('id_guru', 'nama_guru')->where('id_guru', $idGuru)->first();
            if (! $guruRow) {
                return $this->response->json(['status' => false, 'message' => 'Guru pengajar tidak ditemukan']);
            }
            $guruNama = static::strVal($guruRow->nama_guru);
        }

        $oldRow = null;
        if ($idJadwal > 0) {
            $oldRow = $db->table('kelas_jadwal_mapel')
                ->where('id_jadwal', $idJadwal)
                ->where('id_tp', $tp)
                ->where('id_smt', $smt)
                ->first();
            if (! $oldRow) {
                return $this->response->json(['status' => false, 'message' => 'Jadwal tidak ditemukan pada periode aktif']);
            }
        }

        // Kelas tidak boleh memiliki dua mapel pada waktu yang beririsan.
        $classConflict = $db->table('kelas_jadwal_mapel')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_kelas', $idKelas)
            ->where('id_hari', $idHari)
            ->where('id_mapel', '!=', 0)
            ->where('dari', '<', $jamSelesai)
            ->where('sampai', '>', $jamMulai)
            ->where('id_jadwal', '!=', $idJadwal)
            ->orderBy('dari', 'asc')
            ->first();
        if ($classConflict) {
            $conflictLabel = 'jadwal';
            if (static::intVal($classConflict->id_mapel) === -1) {
                $conflictLabel = 'Istirahat';
            } elseif (static::intVal($classConflict->id_mapel) === -2) {
                $conflictLabel = 'Upacara';
            }

            return $this->response->json([
                'status' => false,
                'message' => 'Bentrok: kelas sudah memiliki '.$conflictLabel.' '.substr(static::strVal($classConflict->dari), 0, 5).'-'.substr(static::strVal($classConflict->sampai), 0, 5),
            ]);
        }

        // Guru tidak boleh mengajar dua kelas pada waktu yang beririsan.
        $pairs = $this->elearningModel->getGuruAssignedPairs($idGuru, $tp, $smt);
        $pairs[$idKelas.':'.$idMapel] = true;

        $teacherRows = $db->table('kelas_jadwal_mapel as jm')
            ->select('jm.id_jadwal', 'jm.id_kelas', 'jm.id_mapel', 'jm.dari', 'jm.sampai', 'k.nama_kelas')
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'jm.id_kelas')
            ->where('jm.id_tp', $tp)
            ->where('jm.id_smt', $smt)
            ->where('jm.id_hari', $idHari)
            ->where('jm.id_mapel', '>', 0)
            ->where('jm.dari', '<', $jamSelesai)
            ->where('jm.sampai', '>', $jamMulai)
            ->get();

        foreach ($teacherRows as $tr) {
            if (static::intVal($tr->id_jadwal) === $idJadwal) {
                continue;
            }
            if (isset($pairs[static::intVal($tr->id_kelas).':'.static::intVal($tr->id_mapel)])) {
                return $this->response->json([
                    'status' => false,
                    'message' => 'Bentrok guru: '.($guruNama ?: 'guru ini').' sudah mengajar di '.($tr->nama_kelas ?: ('kelas #'.$tr->id_kelas)).' pada jam tersebut',
                ]);
            }
        }

        $data = [
            'id_tp' => $tp,
            'id_smt' => $smt,
            'id_kelas' => $idKelas,
            'id_hari' => $idHari,
            'id_mapel' => $idMapel,
            'dari' => $jamMulai,
            'sampai' => $jamSelesai,
        ];

        DB::beginTransaction();
        try {
            if ($idJadwal > 0) {
                $db->table('kelas_jadwal_mapel')->where('id_jadwal', $idJadwal)->update($data);
                $msg = 'Jadwal berhasil diperbarui';
            } else {
                $data['jam_ke'] = 0;
                $db->table('kelas_jadwal_mapel')->insert($data);
                $idJadwal = (int) DB::getPdo()->lastInsertId();
                $msg = 'Jadwal berhasil ditambahkan';
            }

            // Slot kosong (placeholder hasil format otomatis) yang tertimpa
            // dilebur ke baris mapel ini agar sesi multi-jam cukup diisi sekali.
            $db->table('kelas_jadwal_mapel')
                ->where('id_tp', $tp)
                ->where('id_smt', $smt)
                ->where('id_kelas', $idKelas)
                ->where('id_hari', $idHari)
                ->where('id_mapel', 0)
                ->where('id_jadwal', '!=', $idJadwal)
                ->where('dari', '<', $jamSelesai)
                ->where('sampai', '>', $jamMulai)
                ->delete();

            $this->reindexJamKe($tp, $smt, $idKelas, $idHari);

            // Slot ini bisa saja baru saja dipindah kelas/mapelnya, padahal
            // ada jurnal lama yang masih menautkan id_jadwal ke slot tersebut.
            (new JurnalGuruModel)->detachStaleJadwalLinks($tp, $smt);

            // Satu pasangan kelas:mapel diampu satu guru agar quick-pick
            // jurnal dan monitoring tidak menampilkan sesi ganda.
            $this->removePairFromOtherTeachers($tp, $smt, $idKelas, $idMapel, $idGuru);
            $this->assignTeacherPair($tp, $smt, $idGuru, $idKelas, $idMapel);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[save_mapel_slot] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan jadwal']);
        }

        // Bersihkan penugasan pasangan lama yang sudah tidak punya slot.
        if ($oldRow && static::intVal($oldRow->id_mapel) > 0) {
            $oldKey = static::intVal($oldRow->id_kelas).':'.static::intVal($oldRow->id_mapel);
            if (static::intVal($oldRow->id_kelas) !== $idKelas || static::intVal($oldRow->id_mapel) !== $idMapel) {
                $this->cleanupPairAssignments($tp, $smt, [$oldKey => true]);
            }
        }

        return $this->response->json([
            'status' => true,
            'message' => $msg,
            'id_jadwal' => $idJadwal,
            'guru' => $guruNama,
        ]);
    }

    /**
     * Delete Jadwal Mapel ID (AJAX)
     */
    public function delete_mapel(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Access Denied']);
        }

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tp = static::intVal($tpSmt->tp->id_tp);
        $smt = static::intVal($tpSmt->smt->id_smt);

        $id = static::intVal($this->request->input('id_jadwal'));
        if (! $id) {
            return $this->response->json(['status' => false, 'message' => 'ID Jadwal tidak ditemukan']);
        }

        $db = DB::connection();
        $row = $db->table('kelas_jadwal_mapel')
            ->where('id_jadwal', $id)
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->first();
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Jadwal tidak ditemukan pada periode aktif']);
        }

        DB::beginTransaction();
        try {
            $deleted = $this->elearningModel->deleteJadwalMapel($id);
            if (! $deleted) {
                DB::rollBack();

                return $this->response->json(['status' => false, 'message' => 'Gagal menghapus jadwal']);
            }

            $this->reindexJamKe($tp, $smt, static::intVal($row->id_kelas), static::intVal($row->id_hari));

            // Jurnal yang tertaut ke slot terhapus tidak boleh menggantung:
            // tautan basi menutupi fallback pencocokan kelas:mapel:jam.
            (new JurnalGuruModel)->detachStaleJadwalLinks($tp, $smt);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[delete_mapel] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus jadwal']);
        }

        if (static::intVal($row->id_mapel) > 0) {
            $this->cleanupPairAssignments($tp, $smt, [static::intVal($row->id_kelas).':'.static::intVal($row->id_mapel) => true]);
        }

        return $this->response->json(['status' => true, 'message' => 'Jadwal mapel berhasil dihapus']);
    }

    /**
     * Delete Jadwal - Handles Single Day or All Days
     */
    public function delete_jadwal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Access Denied']);
        }

        $type = $this->request->input('type');
        $all = $this->request->input('all') === 'true'; // string from JS FormData
        $idHari = static::intVal($this->request->input('id_hari'));

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tp = static::intVal($tpSmt->tp->id_tp);
        $smt = static::intVal($tpSmt->smt->id_smt);

        $db = DB::connection();
        $builder = $db->table('kelas_jadwal_mapel')
            ->select('id_kelas', 'id_mapel', 'id_hari')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt);

        if ($type == 'r1' && $idHari) {
            $builder->where('id_hari', $idHari);
        }

        $affected = $builder->get();
        if ($affected->isEmpty()) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada jadwal pada periode ini'.($idHari ? ' untuk hari tersebut' : '')]);
        }

        DB::beginTransaction();
        try {
            $terhapus = $this->elearningModel->deleteJadwalHarian($tp, $smt, ($type == 'r1' && $idHari) ? $idHari : null, true);
            if (! $terhapus) {
                DB::rollBack();

                return $this->response->json(['status' => false, 'message' => 'Gagal menghapus jadwal']);
            }

            // Sama seperti delete_mapel: jurnal yang tertaut ke slot hari ini
            // harus dilepas, bukan dibiarkan menunjuk id_jadwal yang sudah
            // tidak ada.
            (new JurnalGuruModel)->detachStaleJadwalLinks($tp, $smt);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[delete_jadwal] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus jadwal']);
        }

        $pairs = [];
        foreach ($affected as $row) {
            if (static::intVal($row->id_mapel) > 0) {
                $pairs[static::intVal($row->id_kelas).':'.static::intVal($row->id_mapel)] = true;
            }
        }
        $this->cleanupPairAssignments($tp, $smt, $pairs);

        return $this->response->json([
            'status' => true,
            'message' => count($affected).' slot jadwal berhasil dihapus',
        ]);
    }

    public function reformat_jadwal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Access Denied']);
        }

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tp = static::intVal($tpSmt->tp->id_tp);
        $smt = static::intVal($tpSmt->smt->id_smt);

        // Ambil range min/max dari detail mapel
        $jadwal_mapel = $this->elearningModel->getAllJadwalHarianFull($tp, $smt);
        $jadwal_kbm = $this->elearningModel->getJadwalKbm($tp, $smt);

        $minTime = '23:59';
        $maxTime = '06:00';
        if (count($jadwal_mapel) > 0) {
            foreach ($jadwal_mapel as $mapel) {
                if ($mapel->sampai > $maxTime) {
                    $maxTime = $mapel->sampai;
                }
                if ($mapel->dari < $minTime) {
                    $minTime = $mapel->dari;
                }
            }

            // Update KBM settings
            $updateKbm = [];
            foreach ($jadwal_kbm as $idKelas => $kbm) {
                $updateKbm[] = [
                    'id_kbm' => $kbm->id_kbm,
                    'kbm_jam_mulai' => ($minTime != '23:59') ? $minTime : $kbm->kbm_jam_mulai,
                    'kbm_jam_selesai' => ($minTime != '23:59') ? $maxTime : $kbm->kbm_jam_selesai,
                ];
            }
            if (! empty($updateKbm)) {
                $this->elearningModel->updateBatchKbm($updateKbm);
            }
        }

        return $this->response->json([
            'status' => true,
            'min_time' => $minTime,
            'max_time' => $maxTime,
            'message' => 'Jadwal berhasil diformat ulang',
        ]);
    }

    public function copy_jadwal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Access Denied']);
        }

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tp = static::intVal($tpSmt->tp->id_tp);
        $smt = static::intVal($tpSmt->smt->id_smt);

        $thnLaluStr = static::strVal($this->request->input('thnLalu'));
        $smtLalu = static::intVal($this->request->input('smtLalu'));

        $thnLalu = $this->elearningModel->getTpByTahun($thnLaluStr);
        if (! $thnLalu) {
            return $this->response->json(['status' => false, 'message' => 'Tahun lalu tidak ditemukan']);
        }
        if ($smtLalu <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Semester sumber tidak valid']);
        }

        // Menyalin periode ke dirinya sendiri akan menghapus jadwal lebih
        // dulu lalu membaca sumber yang sudah kosong — hasil akhirnya
        // semester ini bersih tanpa data. Tolak sebelum apa pun ditulis.
        if (static::intVal($thnLalu->id_tp) === $tp && $smtLalu === $smt) {
            return $this->response->json(['status' => false, 'message' => 'Periode sumber sama dengan periode aktif — salin dari periode lain.']);
        }

        // Baca sumber sebelum transaksi penghapusan. Kalau sumbernya kosong,
        // penyalinan hanya akan membabat jadwal yang sudah ada.
        $jadwalKbmLalu = $this->elearningModel->getAllJadwalKbmFull($thnLalu->id_tp, $smtLalu);
        $jadwalMapelLalu = $this->elearningModel->getAllJadwalHarianFull($thnLalu->id_tp, $smtLalu);
        if (empty($jadwalKbmLalu) && empty($jadwalMapelLalu)) {
            return $this->response->json(['status' => false, 'message' => 'Periode sumber tidak punya jadwal untuk disalin — jadwal aktif tidak diubah.']);
        }

        // 1. Delete Existing for Current TP/SMT
        // Warning: This deletes KBM settings too!
        // We will simulate this using clean delete logic.
        // Assuming model doesn't have deleteKbm methods, use DB builder or add model method.
        // For brevity, deleting mapel is supported. Deleting KBM needs access.
        // If we don't delete, duplicates might happen or old data remains.

        // I'll add direct query here for simplicity or model method.
        // Direct builder access in controller is acceptable for bulk ops.
        $db = DB::connection();

        // Penghapusan di bawah ini bersifat permanen untuk TP/SMT berjalan.
        // Tanpa transaksi, kegagalan di tahap baca/sisip berikutnya membuat
        // jadwal semester ini hilang sementara salinan gagal terbentuk.
        DB::beginTransaction();
        try {
            $db->table('kelas_jadwal_kbm')->where('id_tp', $tp)->where('id_smt', $smt)->delete();
            $db->table('kelas_jadwal_mapel')->where('id_tp', $tp)->where('id_smt', $smt)->delete();

            // 2. Prepare Mapping (Normalized Kode Kelas)
            $kelasNow = $this->elearningModel->getAllKelas($tp, $smt);
            $mapKelas = [];
            foreach ($kelasNow as $kls) {
                $mapKelas[$this->normalize($kls->kode_kelas)] = $kls->id_kelas;
            }

            // 3. Process KBM
            $insertKbm = [];

            foreach ($jadwalKbmLalu as $kbm) {
                $kode = $this->normalize($kbm->kode_kelas); // grabbed from join
                if (isset($mapKelas[$kode])) {
                    $idKelasBaru = $mapKelas[$kode];
                    $insertKbm[] = [
                        'id_tp' => $tp,
                        'id_smt' => $smt,
                        'id_kelas' => $idKelasBaru,
                        'kbm_jam_pel' => $kbm->kbm_jam_pel,
                        'kbm_jam_mulai' => $kbm->kbm_jam_mulai,
                        'kbm_jam_selesai' => $kbm->kbm_jam_selesai,
                        'kbm_jml_mapel_hari' => $kbm->kbm_jml_mapel_hari,
                        'istirahat' => $kbm->istirahat,
                        'libur' => $kbm->libur,
                        'upacara' => $kbm->upacara,
                    ];
                }
            }
            if (! empty($insertKbm)) {
                $this->elearningModel->insertBatchKbm($insertKbm);
            }

            // 4. Process Mapel
            $insertMapel = [];
            $lewatKelas = [];

            foreach ($jadwalMapelLalu as $mapel) {
                $kode = $this->normalize($mapel->kode_kelas);
                if (isset($mapKelas[$kode])) {
                    $idKelasBaru = $mapKelas[$kode];
                    $insertMapel[] = [
                        'id_tp' => $tp,
                        'id_smt' => $smt,
                        'id_kelas' => $idKelasBaru,
                        'id_hari' => $mapel->id_hari,
                        'jam_ke' => $mapel->jam_ke,
                        'id_mapel' => $mapel->id_mapel,
                        'dari' => $mapel->dari,
                        'sampai' => $mapel->sampai,
                    ];
                } else {
                    // Kode kelas lama tidak lagi ada sebagai rombel periode
                    // ini. Dulu dilewati diam-diam, padahal jadwal lama sudah
                    // terlanjur dihapus di awal transaksi.
                    $lewatKelas[(string) ($mapel->kode_kelas ?: '?')] = true;
                }
            }
            if (! empty($insertMapel)) {
                $this->elearningModel->insertBatchJadwal($insertMapel);
            }

            // Slot lama periode ini sudah dihapus total, jadi semua tautan
            // jurnal periode ini menunjuk ke baris yang tidak ada lagi.
            (new JurnalGuruModel)->detachStaleJadwalLinks($tp, $smt);

            // 5. Salin penugasan guru (kelas:mapel) dari periode sumber.
            $oldAssign = $this->elearningModel->getGuruAssignmentMap(static::intVal($thnLalu->id_tp), static::intVal($smtLalu));
            foreach ($jadwalMapelLalu as $mapel) {
                if (static::intVal($mapel->id_mapel) <= 0) {
                    continue;
                }

                $kode = $this->normalize($mapel->kode_kelas);
                if (! isset($mapKelas[$kode])) {
                    continue;
                }

                // Semua guru pada pasangan kelas:mapel itu ikut disalin.
                // Sebelumya hanya array_key_first() yang dipakai, sehingga
                // guru kedua (mapel yang diampu dua orang) hilang tanpa jejak.
                // Catatan bentuk data: key = id_guru, value = nama_guru.
                $teachers = $oldAssign[static::intVal($mapel->id_kelas).':'.static::intVal($mapel->id_mapel)] ?? [];
                foreach (array_keys($teachers) as $idGuruLama) {
                    $idGuruLama = static::intVal($idGuruLama);
                    if ($idGuruLama > 0) {
                        $this->assignTeacherPair($tp, $smt, $idGuruLama, static::intVal($mapKelas[$kode]), static::intVal($mapel->id_mapel));
                    }
                }
            }
            $this->pruneAllUnusedPairAssignments($tp, $smt);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[copy_jadwal] '.$e->getMessage().' | baris '.$e->getLine());

            return $this->response->json([
                'status' => false,
                'message' => 'Jadwal gagal disalin — jadwal lama Anda tidak diubah. Silakan ulangi.',
            ]);
        }

        $pesan = 'Jadwal berhasil disalin';
        if (! empty($lewatKelas)) {
            $kodeLewat = array_keys($lewatKelas);
            Log::warning('[copy_jadwal] rombel dilewati karena kode tidak dikenali: '.implode(', ', $kodeLewat));
            $pesan .= ' — '.count($kodeLewat).' rombel tidak ikut tersalin karena kode kelasnya tidak ada pada periode aktif ('
                .implode(', ', array_slice($kodeLewat, 0, 5)).(count($kodeLewat) > 5 ? ' …' : ')')
                .'. Perbaiki kode rombel lalu salin ulang.';
        }

        return $this->response->json([
            'status' => true,
            'message' => $pesan,
            'lewat' => array_keys($lewatKelas),
        ]);
    }

    /**
     * Sinkronkan baris istirahat & upacara seluruh kelas dengan pengaturan KBM.
     * Slot mapel yang sudah terisi tidak diubah. Bila $withEmptySlots benar,
     * slot kosong (id_mapel = 0) untuk setiap jam pelajaran juga dibuat.
     */
    private function syncKbmLayout(int $tp, int $smt, bool $withEmptySlots): bool
    {
        $kbmByKelas = $this->elearningModel->getJadwalKbm($tp, $smt);
        if (empty($kbmByKelas)) {
            return true;
        }

        $db = DB::connection();
        $beres = true;

        foreach ($this->elearningModel->getAllKelasSort($tp, $smt) as $idKelas => $namaKelas) {
            $kbm = $kbmByKelas[$idKelas] ?? null;
            if (! $kbm) {
                continue;
            }

            $mulai = $this->timeToMinutes($kbm->kbm_jam_mulai ?? '') ?? (7 * 60);
            $selesai = $this->timeToMinutes($kbm->kbm_jam_selesai ?? '') ?? (15 * 60);
            if ($selesai <= $mulai) {
                continue;
            }

            $jamMapel = max(1, (int) ($kbm->kbm_jam_pel ?: 45));
            $jmlMapel = max(1, (int) ($kbm->kbm_jml_mapel_hari ?: 10));
            $libur = static::strVal($kbm->libur ?? '7');

            $istirahat = json_decode(static::strVal($kbm->istirahat ?? ''), true);
            if (! is_array($istirahat)) {
                $istirahat = [];
            }
            $istirahat = array_values(array_filter($istirahat, static fn ($v): bool => is_array($v)));

            $upacara = json_decode(static::strVal($kbm->upacara ?? ''), true);
            if (! is_array($upacara)) {
                $upacara = [];
            }

            for ($hari = 1; $hari <= 7; $hari++) {
                if ($libur !== '0' && $libur === static::strVal($hari)) {
                    continue;
                }

                $beres = $this->syncDayLayout(
                    $db,
                    $tp,
                    $smt,
                    static::intVal($idKelas),
                    $hari,
                    $mulai,
                    $selesai,
                    $jamMapel,
                    $jmlMapel,
                    $istirahat,
                    $upacara,
                    $withEmptySlots
                ) && $beres;
            }
        }

        return $beres;
    }

    /**
     * @param  array<array-key, array<array-key, mixed>>  $istirahat
     * @param  array<string, mixed>  $upacara
     */
    private function syncDayLayout(Connection $db, int $tp, int $smt, int $idKelas, int $hari, int $mulai, int $selesai, int $jamMapel, int $jmlMapel, array $istirahat, array $upacara, bool $withEmptySlots): bool
    {
        $rows = $db->table('kelas_jadwal_mapel')
            ->where(['id_tp' => $tp, 'id_smt' => $smt, 'id_kelas' => $idKelas, 'id_hari' => $hari])
            ->orderBy('dari', 'asc')
            ->get();

        // Hari tanpa jadwal dibiarkan apa adanya kecuali sedang membuat format penuh.
        if ($rows->isEmpty() && ! $withEmptySlots) {
            return true;
        }

        $lessons = [];
        foreach ($rows as $row) {
            if (static::intVal($row->id_mapel) <= 0) {
                continue;
            }

            $from = $this->timeToMinutes($row->dari ?? '');
            $to = $this->timeToMinutes($row->sampai ?? '');
            if ($from !== null && $to !== null && $to > $from) {
                $lessons[] = [$from, $to];
            }
        }

        $breaks = [];
        $lastBreak = 0;
        foreach ($istirahat as $item) {
            $ke = static::intVal($item['ist'] ?? 0);
            $dur = static::intVal($item['dur'] ?? 0);
            if ($ke < 1 || $dur < 1) {
                continue;
            }

            $breaks[$ke] = ($breaks[$ke] ?? 0) + $dur;
            $lastBreak = max($lastBreak, $ke);
        }

        $upacaraHari = static::intVal($upacara['id_hari'] ?? 0);
        $upacaraJamKe = max(1, static::intVal($upacara['jam_ke'] ?? 1));
        $upacaraDur = static::intVal($upacara['durasi'] ?? 0);
        $hasUpacara = $upacaraHari === $hari && $upacaraDur > 0;

        // Istirahat tetap dibuat walaupun jumlahnya melebihi jml mapel/hari.
        $slotCount = max($jmlMapel, $lastBreak);

        $placeholders = [];
        $emptySlots = [];
        $cursor = $mulai;

        $add = function (int $from, int $to, int $idMapel, int $jamKe, bool $placeholder) use (&$placeholders, &$emptySlots, $selesai): void {
            if ($from >= $selesai) {
                return;
            }
            $to = min($to, $selesai);
            if ($to <= $from) {
                return;
            }

            $range = ['start' => $from, 'end' => $to, 'id_mapel' => $idMapel, 'jam_ke' => $jamKe];
            if ($placeholder) {
                $placeholders[] = $range;
            } else {
                $emptySlots[] = $range;
            }
        };

        if ($hasUpacara && $upacaraJamKe === 1) {
            $add($cursor, $cursor + $upacaraDur, -2, 0, true);
            $cursor += $upacaraDur;
        }

        for ($i = 1; $i <= $slotCount; $i++) {
            $add($cursor, $cursor + $jamMapel, 0, $i, false);
            $cursor += $jamMapel;

            if ($hasUpacara && $upacaraJamKe === $i + 1) {
                $add($cursor, $cursor + $upacaraDur, -2, 0, true);
                $cursor += $upacaraDur;
            }

            if (isset($breaks[$i])) {
                $add($cursor, $cursor + $breaks[$i], -1, 0, true);
                $cursor += $breaks[$i];
            }

            if ($cursor >= $selesai) {
                break;
            }
        }

        $overlapsLesson = function (int $from, int $to) use ($lessons): bool {
            foreach ($lessons as $lesson) {
                if ($from < $lesson[1] && $to > $lesson[0]) {
                    return true;
                }
            }

            return false;
        };

        $insert = [];
        foreach ($placeholders as $range) {
            if ($overlapsLesson($range['start'], $range['end'])) {
                continue;
            }

            $insert[] = [
                'id_tp' => $tp,
                'id_smt' => $smt,
                'id_kelas' => $idKelas,
                'id_hari' => $hari,
                'jam_ke' => $range['jam_ke'],
                'id_mapel' => $range['id_mapel'],
                'dari' => $this->minutesToTime($range['start']),
                'sampai' => $this->minutesToTime($range['end']),
            ];
        }

        if ($withEmptySlots) {
            foreach ($emptySlots as $range) {
                if ($overlapsLesson($range['start'], $range['end'])) {
                    continue;
                }

                $insert[] = [
                    'id_tp' => $tp,
                    'id_smt' => $smt,
                    'id_kelas' => $idKelas,
                    'id_hari' => $hari,
                    'jam_ke' => $range['jam_ke'],
                    'id_mapel' => 0,
                    'dari' => $this->minutesToTime($range['start']),
                    'sampai' => $this->minutesToTime($range['end']),
                ];
            }
        }

        DB::beginTransaction();
        try {
            $placeholderIds = $withEmptySlots ? [-2, -1, 0] : [-2, -1];

            $db->table('kelas_jadwal_mapel')
                ->where(['id_tp' => $tp, 'id_smt' => $smt, 'id_kelas' => $idKelas, 'id_hari' => $hari])
                ->whereIn('id_mapel', $placeholderIds)
                ->delete();

            if (! empty($insert)) {
                $db->table('kelas_jadwal_mapel')->insert($insert);
            }

            $this->reindexJamKe($tp, $smt, $idKelas, $hari);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[syncKbmLayout] '.$e->getMessage());

            return false;
        }

        return true;
    }

    /** Konversi jam "HH:MM[:SS]" ke menit sejak tengah malam. */
    private function timeToMinutes(?string $time): ?int
    {
        if ($time === null || trim(static::strVal($time)) === '') {
            return null;
        }
        if (! preg_match('/^(\d{1,2}):(\d{2})/', trim(static::strVal($time)), $m)) {
            return null;
        }

        $hour = static::intVal($m[1]);
        $minute = static::intVal($m[2]);
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return ($hour * 60) + $minute;
    }

    private function minutesToTime(int $minutes): string
    {
        $minutes = max(0, min((24 * 60) - 1, $minutes));

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Normalisasi waktu ke HH:MM, atau null bila tidak valid. */
    private function normalizeTime(string $value): ?string
    {
        $value = trim(static::strVal($value));
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m)) {
            return null;
        }

        $hour = static::intVal($m[1]);
        $minute = static::intVal($m[2]);
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /** Urutkan ulang jam_ke berdasarkan waktu mulai slot pada satu kelas/hari. */
    private function reindexJamKe(int $tp, int $smt, int $idKelas, int $idHari): void
    {
        $db = DB::connection();
        $rows = $db->table('kelas_jadwal_mapel')
            ->select('id_jadwal', 'jam_ke')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_kelas', $idKelas)
            ->where('id_hari', $idHari)
            ->orderBy('dari', 'asc')
            ->orderBy('id_jadwal', 'asc')
            ->get();

        $jamKe = 1;
        foreach ($rows as $row) {
            if (static::intVal($row->jam_ke) !== $jamKe) {
                $db->table('kelas_jadwal_mapel')->where('id_jadwal', $row->id_jadwal)->update(['jam_ke' => $jamKe]);
            }
            $jamKe++;
        }
    }

    /** Tambahkan pasangan kelas:mapel ke penugasan guru pada jabatan_guru. */
    private function assignTeacherPair(int $tp, int $smt, int $idGuru, int $idKelas, int $idMapel): void
    {
        if ($idGuru <= 0 || $idKelas <= 0 || $idMapel <= 0) {
            return;
        }

        $db = DB::connection();
        $row = $this->jabatanModel->findForGuru($idGuru, $tp, $smt);

        $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $row ? $this->elearningModel->decodeMapelKelasAssignments($row->mapel_kelas) : []);
        $namaMapel = (string) ($db->table('master_mapel')->select('nama_mapel')
            ->where('id_mapel', $idMapel)->first()->nama_mapel ?? ('Mapel #'.$idMapel));

        $found = false;
        foreach ($mapels as $i => $item) {
            if (static::intVal($item['id_mapel'] ?? 0) !== $idMapel) {
                continue;
            }

            $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
            $hasKelas = false;
            foreach ($kelasList as $km) {
                if (static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0) === $idKelas) {
                    $hasKelas = true;
                    break;
                }
            }
            if (! $hasKelas) {
                $kelasList[] = ['kelas' => $idKelas];
            }

            $mapels[$i]['kelas_mapel'] = array_values($kelasList);
            $mapels[$i]['nama_mapel'] = $mapels[$i]['nama_mapel'] ?? $namaMapel;
            $found = true;
            break;
        }

        if (! $found) {
            $mapels[] = [
                'id_mapel' => $idMapel,
                'nama_mapel' => $namaMapel,
                'kelas_mapel' => [['kelas' => $idKelas]],
            ];
        }

        $payload = ['mapel_kelas' => json_encode(array_values($mapels))];
        $this->jabatanModel->upsert($idGuru, $tp, $smt, $payload);
    }

    /** Lepas pasangan kelas:mapel dari guru lain selain guru terpilih. */
    private function removePairFromOtherTeachers(int $tp, int $smt, int $idKelas, int $idMapel, int $keepGuru): void
    {
        if ($idKelas <= 0 || $idMapel <= 0) {
            return;
        }

        $db = DB::connection();
        $rows = $db->table('jabatan_guru')
            ->select('id_jabatan_guru', 'id_guru', 'mapel_kelas')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_guru', '!=', $keepGuru)
            ->get();

        foreach ($rows as $row) {
            $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $this->elearningModel->decodeMapelKelasAssignments($row->mapel_kelas));
            $changed = false;

            foreach ($mapels as $i => $item) {
                if (static::intVal($item['id_mapel'] ?? 0) !== $idMapel) {
                    continue;
                }

                $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
                $sisa = [];
                foreach ($kelasList as $km) {
                    $kls = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($kls === $idKelas) {
                        $changed = true;

                        continue;
                    }
                    $sisa[] = $km;
                }

                if (empty($sisa)) {
                    unset($mapels[$i]);
                } else {
                    $mapels[$i]['kelas_mapel'] = $sisa;
                }
            }

            if ($changed) {
                $db->table('jabatan_guru')
                    ->where('id_jabatan_guru', $row->id_jabatan_guru)
                    ->update(['mapel_kelas' => json_encode(array_values($mapels))]);
            }
        }
    }

    /**
     * Hapus pasangan kelas:mapel dari semua guru pada periode, tetapi hanya
     * untuk pasangan yang sudah tidak memiliki slot jadwal.
     *
     * @param  array<string, mixed>  $pairs
     */
    private function cleanupPairAssignments(int $tp, int $smt, array $pairs): void
    {
        if (empty($pairs)) {
            return;
        }

        $db = DB::connection();
        $unused = [];
        foreach ($pairs as $key => $_) {
            [$idKelas, $idMapel] = array_map('intval', explode(':', $key));
            if ($idKelas <= 0 || $idMapel <= 0) {
                continue;
            }

            $masihAda = $db->table('kelas_jadwal_mapel')
                ->where('id_tp', $tp)
                ->where('id_smt', $smt)
                ->where('id_kelas', $idKelas)
                ->where('id_mapel', $idMapel)
                ->count();

            if ($masihAda === 0) {
                $unused[$idKelas.':'.$idMapel] = true;
            }
        }

        if (empty($unused)) {
            return;
        }

        $rows = $db->table('jabatan_guru')
            ->select('id_jabatan_guru', 'mapel_kelas')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->get();

        foreach ($rows as $row) {
            $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $this->elearningModel->decodeMapelKelasAssignments($row->mapel_kelas));
            $changed = false;

            foreach ($mapels as $i => $item) {
                $idMapel = static::intVal($item['id_mapel'] ?? 0);
                $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
                $sisa = [];

                foreach ($kelasList as $km) {
                    $idKelas = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($idKelas > 0 && isset($unused[$idKelas.':'.$idMapel])) {
                        $changed = true;

                        continue;
                    }
                    $sisa[] = $km;
                }

                if (empty($sisa)) {
                    unset($mapels[$i]);
                } else {
                    $mapels[$i]['kelas_mapel'] = $sisa;
                }
            }

            if ($changed) {
                $db->table('jabatan_guru')
                    ->where('id_jabatan_guru', $row->id_jabatan_guru)
                    ->update(['mapel_kelas' => json_encode(array_values($mapels))]);
            }
        }
    }

    /** Buang penugasan guru yang pasangannya tidak lagi ada di jadwal periode. */
    private function pruneAllUnusedPairAssignments(int $tp, int $smt): void
    {
        $db = DB::connection();
        $rows = $db->table('kelas_jadwal_mapel')
            ->select('id_kelas', 'id_mapel')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_mapel', '>', 0)
            ->get();

        $used = [];
        foreach ($rows as $row) {
            $used[static::intVal($row->id_kelas).':'.static::intVal($row->id_mapel)] = true;
        }

        $unused = [];
        foreach ($this->elearningModel->getGuruAssignmentMap($tp, $smt) as $key => $_) {
            if (! isset($used[$key])) {
                $unused[$key] = true;
            }
        }

        $this->cleanupPairAssignments($tp, $smt, $unused);
    }

    private function normalize(string $str): string
    {
        return strtoupper(str_replace([' ', '-', '/'], '', $str));
    }

    // ══════════════════════════════════════════════════════════════
    // EXPORT TEMPLATE EXCEL JADWAL PELAJARAN
    // ══════════════════════════════════════════════════════════════

    /** Nama worksheet template pada file impor. */
    private const IMPORT_SHEET_NAME = 'Template Import Jadwal';

    /**
     * Export template Excel (.xlsx) untuk import jadwal pelajaran.
     * File dibangun dengan PhpSpreadsheet sehingga selalu valid di Excel.
     */
    public function export_template_jadwal(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $tpSmt = $this->getTpSmt();
        $tp = $tpSmt->tp;
        $smt = $tpSmt->smt;

        if (! $tp || ! $smt) {
            return redirect()->back()->with('error', 'Tahun pelajaran/semester aktif belum diset');
        }

        $kelas = $this->elearningModel->getAllKelas($tp->id_tp, $smt->id_smt);
        $mapels = $this->elearningModel->getAllMapel();
        $gurus = $this->elearningModel->getAllGuru();

        try {
            $spreadsheet = $this->buildTemplateSpreadsheet($kelas, $mapels, $gurus);
        } catch (\Throwable $e) {
            Log::error('[export_template_jadwal] '.$e->getMessage());

            return redirect()->back()->with('error', 'Gagal membuat template Excel');
        }

        $filename = 'template_jadwal_'.($tp->tahun ?? 'tp').'_smt'.($smt->smt ?? '0').'.xlsx';

        $tmpFile = tempnam(sys_get_temp_dir(), 'jadwal_template_');
        try {
            (new XlsxWriter($spreadsheet))->save($tmpFile);
            $content = file_get_contents($tmpFile);
        } catch (\Throwable $e) {
            Log::error('[export_template_jadwal] '.$e->getMessage());

            return redirect()->back()->with('error', 'Gagal membuat template Excel');
        } finally {
            if ($tmpFile !== false && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
            $spreadsheet->disconnectWorksheets();
        }

        if ($content === false || $content === '') {
            return redirect()->back()->with('error', 'Gagal membuat template Excel');
        }

        return $this->response
            ->contentType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->header('Cache-Control', 'no-cache, must-revalidate')
            ->body($content);
    }

    /**
     * Susun workbook template: sheet isian + dua sheet referensi.
     *
     * @param  array<array-key, \stdClass>  $kelas
     * @param  array<array-key, \stdClass>  $mapels
     * @param  array<array-key, \stdClass>  $gurus
     */
    private function buildTemplateSpreadsheet(array $kelas, array $mapels, array $gurus): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator('Sistem Presensi Ikasmedia')
            ->setTitle('Template Import Jadwal Pelajaran');

        // Sheet 1: template isian.
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::IMPORT_SHEET_NAME);
        $sheet->fromArray(
            ['Kode Kelas', 'Nama Kelas', 'Hari', 'Mata Pelajaran', 'Kode Guru', 'Jam Mulai', 'Jam Selesai'],
            null,
            'A1'
        );

        $contoh = [];
        $kelasContoh = $kelas[0] ?? null;
        $mapelContoh = $mapels[0] ?? null;
        $guruContoh = $gurus[0] ?? null;
        if ($kelasContoh && $mapelContoh && $guruContoh) {
            $contoh[] = [
                static::strVal($kelasContoh->kode_kelas ?? ''),
                static::strVal($kelasContoh->nama_kelas ?? ''),
                'Senin',
                static::strVal($mapelContoh->nama_mapel ?? ''),
                static::strVal($guruContoh->kode_guru ?? ''),
                '07:00',
                '07:45',
            ];
            $sheet->fromArray($contoh, null, 'A2');
            $sheet->getStyle('A2:G2')->applyFromArray([
                'font' => ['color' => ['rgb' => '666666']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFF7E6']],
            ]);
        }

        $sheet->getStyle('A1:G1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4338CA']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        foreach (['A' => 14, 'B' => 22, 'C' => 11, 'D' => 30, 'E' => 14, 'F' => 12, 'G' => 12] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->freezePane('A2');

        // Sheet 2: referensi kelas.
        $refKelas = $spreadsheet->createSheet();
        $refKelas->setTitle('Data Kelas');
        $rowsKelas = [['Kode Kelas', 'Nama Kelas']];
        foreach ($kelas as $k) {
            $rowsKelas[] = [static::strVal($k->kode_kelas ?? ''), static::strVal($k->nama_kelas ?? '')];
        }
        $refKelas->fromArray($rowsKelas, null, 'A1');
        $this->styleImportReferenceSheet($refKelas, ['A' => 16, 'B' => 24]);

        // Sheet 3: referensi mapel & guru.
        $refMapel = $spreadsheet->createSheet();
        $refMapel->setTitle('Data Mapel & Guru');
        $mapelArr = $mapels;
        $guruArr = $gurus;
        $rowsRef = [['Kode Mapel', 'Nama Mapel', 'Kode Guru', 'Nama Guru']];
        $maxRow = max(count($mapelArr), count($guruArr));
        for ($i = 0; $i < $maxRow; $i++) {
            $rowsRef[] = [
                static::strVal($mapelArr[$i]->kode ?? ''),
                static::strVal($mapelArr[$i]->nama_mapel ?? ''),
                static::strVal($guruArr[$i]->kode_guru ?? ''),
                static::strVal($guruArr[$i]->nama_guru ?? ''),
            ];
        }
        $refMapel->fromArray($rowsRef, null, 'A1');
        $this->styleImportReferenceSheet($refMapel, ['A' => 14, 'B' => 30, 'C' => 14, 'D' => 30]);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Header + lebar kolom untuk sheet referensi pada template impor.
     *
     * @param  array<string, int>  $widths
     */
    private function styleImportReferenceSheet(Worksheet $sheet, array $widths): void
    {
        $lastColumn = Coordinate::stringFromColumnIndex(count($widths));
        $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4338CA']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->freezePane('A2');
    }

    // ══════════════════════════════════════════════════════════════
    // IMPORT EXCEL JADWAL PELAJARAN
    // ══════════════════════════════════════════════════════════════

    /**
     * Import jadwal dari file .xlsx, .xls, Excel XML Spreadsheet 2003, atau CSV.
     */
    public function import_jadwal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tpSmt = $this->getTpSmt();
        $tp = $tpSmt->tp;
        $smt = $tpSmt->smt;

        if (! $tp || ! $smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tpId = static::intVal($tp->id_tp);
        $smtId = static::intVal($smt->id_smt);

        $file = $this->request->file('jadwal_file');
        if (! $file || ! $file->isValid()) {
            return $this->response->json(['status' => false, 'message' => 'File tidak valid atau tidak diunggah']);
        }

        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls', 'xml', 'csv'], true)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Format file tidak didukung. Gunakan .xlsx, .xls, .xml (Excel 2003) atau .csv',
            ]);
        }

        try {
            $rows = $this->readImportRows($file->getPathname(), $ext);
        } catch (\Throwable $e) {
            Log::error('[import_jadwal] baca file gagal: '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'message' => 'Gagal membaca file. Pastikan isinya benar-benar .xlsx, .xls, .xml (Excel 2003) atau .csv',
            ]);
        }

        if (empty($rows)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data valid yang ditemukan dalam file']);
        }

        // Baris judul template bukan data jadwal — jangan dilaporkan gagal.
        $firstRowNo = array_key_first($rows);
        if ($this->isImportHeaderRow($rows[$firstRowNo])) {
            unset($rows[$firstRowNo]);
        }

        // Lookup maps
        $kelasMap = [];  // kode_kelas => id_kelas
        foreach ($this->elearningModel->getAllKelas($tpId, $smtId) as $k) {
            $kelasMap[strtoupper(trim(static::strVal($k->kode_kelas ?? '')))] = static::intVal($k->id_kelas);
            $kelasMap[strtoupper(trim(static::strVal($k->nama_kelas ?? '')))] = static::intVal($k->id_kelas);
        }

        $mapelMap = []; // nama_mapel => id_mapel
        foreach ($this->elearningModel->getMapelArray() as $id => $nama) {
            $mapelMap[strtoupper(trim(static::strVal($nama)))] = static::intVal($id);
        }

        $guruMap = []; // kode_guru => id_guru
        foreach ($this->elearningModel->getAllGuru() as $g) {
            $guruMap[strtoupper(trim(static::strVal($g->kode_guru ?? '')))] = static::intVal($g->id_guru);
            $guruMap[strtoupper(trim(static::strVal($g->nama_guru ?? '')))] = static::intVal($g->id_guru);
        }

        $hariMap = [
            'SENIN' => 1, 'SELASA' => 2, 'RABU' => 3, 'KAMIS' => 4,
            'JUMAT' => 5, 'SABTU' => 6, 'MINGGU' => 7,
            '1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7,
        ];

        $db = DB::connection();
        $insert = [];
        $rowMeta = [];
        $errorRows = [];
        $success = 0;

        // Preload penugasan guru satu kali agar import tidak melakukan N+1 query.
        $assignmentMap = $this->elearningModel->getGuruAssignmentMap($tpId, $smtId);
        $guruPairsMap = [];
        foreach ($assignmentMap as $pairKey => $teachers) {
            foreach (array_keys($teachers) as $gid) {
                $guruPairsMap[static::intVal($gid)][$pairKey] = true;
            }
        }

        foreach ($rows as $lineNo => $r) {
            $kodeKelas = strtoupper(trim(static::strVal($r[0] ?? '')));
            $namaKelas = strtoupper(trim(static::strVal($r[1] ?? '')));
            $hari = strtoupper(trim(static::strVal($r[2] ?? '')));
            $namaMapel = strtoupper(trim(static::strVal($r[3] ?? '')));
            $kodeGuru = strtoupper(trim(static::strVal($r[4] ?? '')));
            $jamMulai = trim(static::strVal($r[5] ?? ''));
            $jamSelesai = trim(static::strVal($r[6] ?? ''));

            // Validasi kolom wajib
            if ($kodeKelas === '' && $namaKelas === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Kelas kosong'];

                continue;
            }
            if ($hari === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Hari kosong'];

                continue;
            }
            if ($namaMapel === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Mata pelajaran kosong'];

                continue;
            }
            if ($jamMulai === '' || $jamSelesai === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Jam masuk/keluar kosong'];

                continue;
            }

            // Resolve ID kelas
            $idKelas = $kelasMap[$kodeKelas] ?? $kelasMap[$namaKelas] ?? null;
            if (! $idKelas) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Kelas tidak ditemukan: '.($kodeKelas ?: $namaKelas)];

                continue;
            }

            // Resolve ID mapel
            $idMapel = $mapelMap[$namaMapel] ?? null;
            if (! $idMapel) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Mata pelajaran tidak ditemukan: '.$namaMapel];

                continue;
            }

            // Resolve ID guru (opsional)
            $idGuru = $guruMap[$kodeGuru] ?? null;
            if ($kodeGuru !== '' && ! $idGuru) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Guru tidak ditemukan: '.$kodeGuru];

                continue;
            }

            // Resolve hari
            $idHari = $hariMap[$hari] ?? null;
            if ($idHari === null) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Hari tidak valid: '.$hari];

                continue;
            }

            // Validasi waktu
            if (! preg_match('/^(\d{1,2}):(\d{2})$/', $jamMulai, $m1) ||
                ! preg_match('/^(\d{1,2}):(\d{2})$/', $jamSelesai, $m2)) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Format jam tidak valid (HH:MM)'];

                continue;
            }
            $jamMulaiNorm = sprintf('%02d:%02d', static::intVal($m1[1]), static::intVal($m1[2]));
            $jamSelesaiNorm = sprintf('%02d:%02d', static::intVal($m2[1]), static::intVal($m2[2]));
            if ($jamMulaiNorm >= $jamSelesaiNorm) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Jam mulai harus lebih awal dari jam selesai'];

                continue;
            }

            // Cek bentrok terhadap baris lain di file impor yang sama (anti self-conflict).
            $batchConflict = JadwalBentrokService::adaBentrokDiBatch(
                $rowMeta,
                $idHari,
                $idKelas,
                static::intVal($idGuru ?? 0),
                $jamMulaiNorm,
                $jamSelesaiNorm
            );
            if ($batchConflict !== null) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => $batchConflict];

                continue;
            }

            // Cek bentrok kelas pada hari yang sama di database.
            $conflict = $db->table('kelas_jadwal_mapel')
                ->where('id_tp', $tpId)
                ->where('id_smt', $smtId)
                ->where('id_kelas', $idKelas)
                ->where('id_hari', $idHari)
                ->where('id_mapel', '!=', 0)
                ->where('dari', '<', $jamSelesaiNorm)
                ->where('sampai', '>', $jamMulaiNorm)
                ->first();
            if ($conflict) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Bentrok jadwal kelas pada '.substr(static::strVal($conflict->dari), 0, 5).'-'.substr(static::strVal($conflict->sampai), 0, 5)];

                continue;
            }

            // Cek bentrok guru HANYA terhadap guru baris ini ($idGuru).
            $idGuruRow = static::intVal($idGuru ?? 0);
            if ($idGuruRow > 0) {
                $pairsGuru = $guruPairsMap[$idGuruRow] ?? [];
                $pairsGuru[$idKelas.':'.$idMapel] = true;

                $teacherConflict = $db->table('kelas_jadwal_mapel as jm')
                    ->select('jm.id_jadwal', 'jm.id_kelas', 'jm.id_mapel', 'jm.dari', 'jm.sampai', 'k.nama_kelas')
                    ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'jm.id_kelas')
                    ->where('jm.id_tp', $tpId)
                    ->where('jm.id_smt', $smtId)
                    ->where('jm.id_hari', $idHari)
                    ->where('jm.id_mapel', '>', 0)
                    ->where('jm.dari', '<', $jamSelesaiNorm)
                    ->where('jm.sampai', '>', $jamMulaiNorm)
                    ->get();

                foreach ($teacherConflict as $tc) {
                    $pairKey = static::intVal($tc->id_kelas).':'.static::intVal($tc->id_mapel);
                    if (isset($pairsGuru[$pairKey])) {
                        $namaKlsBentrok = static::strVal($tc->nama_kelas ?? ('kelas #'.$tc->id_kelas));
                        $errorRows[] = [
                            'baris' => $lineNo,
                            'pesan' => 'Bentrok guru: sudah mengajar di '.$namaKlsBentrok.' pada '.substr(static::strVal($tc->dari), 0, 5).'-'.substr(static::strVal($tc->sampai), 0, 5),
                        ];

                        continue 2;
                    }
                }
            }

            $insert[] = [
                'id_tp' => $tpId,
                'id_smt' => $smtId,
                'id_kelas' => $idKelas,
                'id_hari' => $idHari,
                'id_mapel' => $idMapel,
                'dari' => $jamMulaiNorm,
                'sampai' => $jamSelesaiNorm,
                'jam_ke' => 0,
            ];
            $rowMeta[] = [
                'id_kelas' => $idKelas,
                'id_hari' => $idHari,
                'id_mapel' => $idMapel,
                'id_guru' => $idGuruRow,
                'dari' => $jamMulaiNorm,
                'sampai' => $jamSelesaiNorm,
            ];
            if ($idGuruRow > 0) {
                $guruPairsMap[$idGuruRow][$idKelas.':'.$idMapel] = true;
            }
            $success++;
        }

        if (empty($insert) && ! empty($errorRows)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Semua baris gagal diimpor',
                'errors' => $errorRows,
            ]);
        }

        DB::beginTransaction();
        try {
            if (! empty($insert)) {
                $db->table('kelas_jadwal_mapel')->insert($insert);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[import_jadwal] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mengimpor jadwal']);
        }

        // Reindex jam_ke untuk semua kelas yang terpengaruh
        $touchedKelas = array_unique(array_column($insert, 'id_kelas'));
        $touchedHari = array_unique(array_column($insert, 'id_hari'));
        foreach ($touchedKelas as $k) {
            foreach ($touchedHari as $h) {
                $this->reindexJamKe($tpId, $smtId, static::intVal($k), static::intVal($h));
            }
        }

        // Sync penugasan guru (kelas:mapel) sesuai guru masing-masing baris (bukan guru baris terakhir).
        foreach ($rowMeta as $meta) {
            if (static::intVal($meta['id_mapel']) > 0 && static::intVal($meta['id_guru']) > 0) {
                $this->removePairFromOtherTeachers($tpId, $smtId, static::intVal($meta['id_kelas']), static::intVal($meta['id_mapel']), static::intVal($meta['id_guru']));
                $this->assignTeacherPair($tpId, $smtId, static::intVal($meta['id_guru']), static::intVal($meta['id_kelas']), static::intVal($meta['id_mapel']));
            }
        }

        $pesan = 'Berhasil mengimpor '.$success.' jadwal pelajaran';
        if (! empty($errorRows)) {
            $pesan .= ' ('.count($errorRows).' baris gagal)';
        }

        return $this->response->json([
            'status' => true,
            'message' => $pesan,
            'inserted' => $success,
            'errors' => $errorRows,
        ]);
    }

    // ══════════════════════════════════════════════════════════════
    // PARSING HELPERS
    // ══════════════════════════════════════════════════════════════

    /**
     * AJAX: Audit menyeluruh anti-bentrok jadwal pelajaran periode aktif.
     * GET/POST /admin/jadwal/cek-bentrok
     */
    public function cek_bentrok(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }

        $audit = (new JadwalBentrokService)->audit(
            static::intVal($tpSmt->tp->id_tp),
            static::intVal($tpSmt->smt->id_smt)
        );

        return $this->response->json([
            'status' => true,
            'message' => $audit['clean']
                ? 'Jadwal bersih — tidak ditemukan bentrok.'
                : 'Ditemukan '.$audit['total'].' potensi bentrok/anomali pada jadwal.',
            'data' => $audit,
        ]);
    }

    /**
     * Baca file impor menjadi baris [A..G => teks] dengan nomor baris aslinya.
     * Nilai dibaca per sel, sehingga sel kosong tidak menggeser kolom.
     *
     * @return array<int, list<string>>
     */
    private function readImportRows(string $path, string $ext): array
    {
        $spreadsheet = null;
        $lastError = null;

        foreach ($this->importReaders($ext) as $reader) {
            if ($reader instanceof CsvReader) {
                $reader->setInputEncoding('UTF-8');
                $reader->setDelimiter($this->detectCsvDelimiter($path));
            }
            try {
                $spreadsheet = $reader->load($path);
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        if ($spreadsheet === null) {
            throw new \RuntimeException($lastError ? $lastError->getMessage() : 'Reader tidak tersedia');
        }

        // Utamakan sheet template; file tanpa sheet itu dibaca dari sheet pertama.
        $sheet = $spreadsheet->getSheetByName(self::IMPORT_SHEET_NAME) ?: $spreadsheet->getSheet(0);

        $rows = [];
        $lastRow = $sheet->getHighestDataRow();
        for ($row = 1; $row <= $lastRow; $row++) {
            $cells = [];
            for ($col = 1; $col <= 7; $col++) {
                $coordinate = Coordinate::stringFromColumnIndex($col).$row;
                // Kolom F & G berisi jam.
                $cells[] = $this->importCellText($sheet->getCell($coordinate), $col >= 6);
            }
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[$row] = $cells;
        }

        $spreadsheet->disconnectWorksheets();

        return $rows;
    }

    /**
     * Reader yang dicoba sesuai ekstensi, termasuk file yang salah ekstensi.
     *
     * @return list<CsvReader|XlsReader|XmlReader|XlsxReader>
     */
    private function importReaders(string $ext): array
    {
        return match ($ext) {
            'xlsx' => [new XlsxReader, new XlsReader, new XmlReader],
            'xls' => [new XlsReader, new XmlReader, new XlsxReader],
            'xml' => [new XmlReader, new XlsxReader],
            'csv' => [new CsvReader],
            default => [],
        };
    }

    /** Teks satu sel impor; jam berbentuk pecahan Excel dikonversi ke HH:MM. */
    private function importCellText(Cell $cell, bool $isTime): string
    {
        $value = $cell->getValue();

        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $isTime ? $value->format('H:i') : $value->format('Y-m-d');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_numeric($value)) {
            $number = static::floatVal($value);
            if ($isTime && $number > 0 && $number < 1) {
                $minutes = (int) round($number * 1440) % 1440;

                return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
            }

            return trim((string) $cell->getFormattedValue());
        }

        return trim((string) $cell->getFormattedValue());
    }

    /** Deteksi pemisah CSV (koma, titik koma, atau tab) dari baris pertama. */
    private function detectCsvDelimiter(string $path): string
    {
        $handle = @fopen($path, 'r');
        if (! $handle) {
            return ',';
        }
        $line = (string) fgets($handle, 4096);
        fclose($handle);

        $counts = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
        ];
        arsort($counts);
        $best = (string) array_key_first($counts);

        return $counts[$best] > 0 ? $best : ',';
    }

    /**
     * True bila baris dianggap judul kolom template.
     *
     * @param  array<array-key, mixed>  $cells
     */
    private function isImportHeaderRow(array $cells): bool
    {
        $text = strtoupper(static::strVal(preg_replace('/\s+/', '', implode('', array_map(static fn ($v): string => static::strVal($v), $cells)))));

        return str_contains($text, 'KODEKELAS')
            || str_contains($text, 'NAMAKELAS')
            || str_contains($text, 'MATAPELAJARAN');
    }
}

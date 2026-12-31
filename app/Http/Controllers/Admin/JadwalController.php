<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\JadwalImportHelpers;
use App\Http\Controllers\Admin\Concerns\JadwalLayoutHelpers;
use App\Http\Controllers\Admin\Concerns\JadwalPairHelpers;
use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JabatanGuruModel;
use App\Models\JurnalGuruModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JadwalController extends BaseController
{
    use JadwalImportHelpers;
    use JadwalLayoutHelpers;
    use JadwalPairHelpers;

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

    private function normalize(string $str): string
    {
        return strtoupper(str_replace([' ', '-', '/'], '', $str));
    }
}

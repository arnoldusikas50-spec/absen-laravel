<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\BaseController;
use App\Jobs\NotifyLateCheckinJob;
use App\Libraries\RouterosAPI;
use App\Models\AttendanceLocationModel;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\AuthModel;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JurnalGuruModel;
use App\Models\LeaveModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\AttendanceRecorder;
use App\Services\AvatarService;
use App\Services\FaceDescriptorService;
use App\Services\GuruTerawalService;
use App\Services\NotificationService;
use App\Services\SuratTeguranService;
use App\Services\WajibJurnalPulangService;
use App\Services\WajibPiketPulangService;
use App\Support\Geo;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Mobile Attendance Controller
 */
class AttendanceController extends BaseController
{
    use AttendancePenaltyHelpers;
    use Concerns\AttendanceSettingsHelper;
    use Concerns\CheckoutHelpers;
    use Concerns\GeoPresensiHelpers;
    use Concerns\PatchAbsensiGuruTables;
    use Concerns\ResolveIdGuruHelper;
    use Concerns\TeguranHelpers;

    protected AttendanceModel $attendanceModel;

    protected AttendanceSettingModel $settingModel;

    protected LeaveModel $leaveModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->settingModel = new AttendanceSettingModel;
        $this->leaveModel = new LeaveModel;
        $this->authModel = new AuthModel;
    }

    private function countConsecutiveAlphaDays(int $userId, string $todayDate): int
    {
        try {
            $penaltyService = new AttendancePenaltyService;

            return $penaltyService->getConsecutiveAlphaStreak(static::intVal($userId), $todayDate);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Catat surat teguran saat guru check-in melewati ambang.
     *
     * Terbitkan lewat SuratTeguranService supaya aturan monotonic dan slot
     * permanen berlaku sama seperti di cron — jalur ini punya implementasi
     * sendiri yang tidak sengaja salah aturan.
     *
     * @return array{id:int,level:int}|null Surat yang terbit, null kalau tidak
     */
    private function recordSuratTeguran(int $userId, int $idGuru, int $level, int|string $bulan, int|string $tahun): ?array
    {
        $svc = new SuratTeguranService;

        if (! $svc->tabelAda()) {
            return null;
        }

        // id_guru = 0 berarti guru tidak punya baris master_guru. Surat
        // tidak bisa diatribusikan ke siapa pun: tidak muncul di daftar admin
        // (INNER JOIN), tidak bisa diunduh, tidak bisa dibatalkan — tapi tetap
        // membakar nomor urut serta memblokir slot guru lain lewat unique key.
        // Sembilan baris seperti ini sudah terlanjur ada (Juni–Agustus 2026);
        // itu sebabnya jalur ini menolak menebaknya.
        if ($idGuru <= 0) {
            Log::error('[recordSuratTeguran] dilewati: guru user '
                .static::intVal($userId).' belum punya baris master_guru, surat tidak bisa '
                .'diatribusikan (ambang level '.static::intVal($level).').');

            return null;
        }

        $alpha = $this->countAlphaCurrentMonth(static::intVal($userId));

        // Selaraskan dulu, supaya surat yang kembali sah hidup kembali
        // sebelum percobaan menerbitkan yang baru.
        $svc->sinkronkan($idGuru, $alpha, static::strVal($bulan), static::strVal($tahun));

        return $svc->terbitkan($idGuru, $alpha, static::strVal($bulan), static::strVal($tahun));
    }

    /**
     * Guru check-in endpoint (AJAX)
     * expects POST lat, lng, foto(optional base64)
     */
    public function checkIn(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        try {
            // Rate Limiting - Max 5 requests per minute

            $ipKey = 'attendance_'.md5($this->request->ip().auth()->id());
            if ($this->throttleCheck($ipKey, 5, 60) === false) {
                return $this->respond(false, 'Terlalu banyak permintaan. Silakan tunggu 1 menit.', null, null, 429);
            }

            $lat = static::floatVal($this->request->input('lat'));
            $lng = static::floatVal($this->request->input('lng'));
            $foto = static::strVal($this->request->input('foto'));
            $accuracy = static::floatVal($this->request->input('accuracy'));
            $faceDescriptor = static::strVal($this->request->input('face_descriptor'));
            $isWfh = $this->request->input('is_wfh') === '1';

            $db = DB::connection();
            $this->patchAbsensiHarianTable();
            $setting = $this->settingModel->first();

            // --- GATE SURAT TEGURAN (absen Face ID) ---
            // Guru tetap boleh absen seperti biasa, TETAPI harus lebih dulu
            // membaca dan mengonfirmasi surat teguran bulan berjalan. Gate ini
            // hanya berlaku untuk check-in Face ID; absen QR (qrCheckin) dan
            // absen Pulang tidak tersentuh.
            //
            // Filter bulan: surat bulan lalu tidak lagi memblokir. Filter
            // ack_at: begitu dikonfirmasi, guru lanjut absen normal.
            $gateIdGuru = $this->resolveIdGuru((int) auth()->id());
            $pendingTeguran = $this->pendingTeguranGate($gateIdGuru, (int) date('n'), (int) date('Y'), $db);
            if ($pendingTeguran !== []) {
                return $this->respond(false, 'Anda memiliki surat teguran yang belum dikonfirmasi. Baca dan konfirmasi terlebih dahulu sebelum absen.', [
                    'require_teguran_ack' => true,
                    'letters' => $this->teguranListPayload($pendingTeguran),
                ], null, 403);
            }

            // WFH validation
            if ($isWfh) {
                if (! $setting || ! static::intVal($setting->wfh_enabled ?? 0)) {
                    return $this->respond(false, 'Fitur WFH tidak aktif. Hubungi admin.');
                }
                // Check WFH quota
                $wfhCount = $db->table('absensi_harian')
                    ->where('user_id', auth()->id())
                    ->where('is_wfh', 1)
                    ->where('tgl', '>=', date('Y-m-01'))
                    ->where('tgl', '<', date('Y-m-01', strtotime('first day of next month')))
                    ->count();
                $maxWfh = (int) ($setting->wfh_max_per_bulan ?? 5);
                if ($wfhCount >= $maxWfh) {
                    return $this->respond(false, "Kuota WFH bulan ini habis ($maxWfh hari). Absen di kantor atau hubungi admin.");
                }
                // Skip GPS accuracy checks for WFH
            }

            // GPS & Mock Location Detection (skip for WFH).
            // Sinyal mock KUAT langsung ditolak; akurasi rendah (>100m) hanya ditandai
            // untuk verifikasi admin agar absen sah di dalam gedung tidak ikut gagal.
            $isMockLocation = 0;
            $mockWarning = '';

            if (! $isWfh) {
                if (! $this->isValidCoordinate($lat, $lng)) {
                    return $this->respond(false, 'Lokasi tidak valid');
                }
                if ($accuracy < 0) {
                    return $this->respond(false, 'Akurasi GPS tidak valid');
                }
                // Akurasi >1 km tidak lagi bisa dijadikan dasar geofence;
                // samakan ambang dengan jalur NFC (NfcAttendanceService).
                if ($accuracy > 1000) {
                    return $this->respond(false, 'Akurasi GPS terlalu rendah. Nyalakan GPS dan coba lagi.');
                }

                $mockCheck = $this->detectMockLocation($lat, $lng, $accuracy);
                $isMockLocation = $mockCheck['is_mock'];
                if ($mockCheck['strong']) {
                    return $this->respond(false, 'Terdeteksi lokasi palsu (mock location). Matikan aplikasi Fake GPS dan coba lagi.', null, null, 400);
                }
                if ($isMockLocation) {
                    $mockWarning = ' ⚠️ Akurasi GPS rendah, data tercatat untuk verifikasi.';
                }
            }

            // Mode dinas HANYA dari flag eksplisit aplikasi + wajib keterangan.
            // (Dulu: kata kunci di keterangan otomatis memicu dinas → celah bypass
            // geofence & verifikasi wajah cukup dengan mengetik "dinas".)
            $keteranganInput = static::strVal($this->request->input('keterangan') ?? '');
            $isDinas = ($this->request->input('is_dinas') === '1')
                || ($this->request->input('is_dinas') === 'true')
                || ($this->request->input('is_dinas') === 1)
                || ($this->request->input('is_dinas') === true);

            if ($isDinas && $isWfh) {
                return $this->respond(false, 'Pilih salah satu antara Mode Dinas atau WFH.');
            }

            if ($isDinas && empty(trim(static::strVal($keteranganInput)))) {
                return $this->respond(false, 'Absen dinas di luar lokasi wajib mengisi keterangan / alasan tugas luar.');
            }

            $faceRequired = false;
            if ($isDinas) {
                $faceRequired = false;
            } elseif ($isWfh) {
                $faceRequired = (int) ($setting->wfh_wajib_wajah ?? 1) === 1;
            } else {
                $faceRequired = static::intVal($setting->foto_wajib ?? 0) === 1;
            }

            $isAiMatch = ($setting->face_match_mode ?? 'ai_match') === 'ai_match';
            if ($faceRequired && $isAiMatch) {
                if (empty($faceDescriptor)) {
                    return $this->respond(false, 'Verifikasi wajah gagal: data wajah tidak ditemukan. Silakan coba lagi.');
                }
                $descriptorArr = json_decode($faceDescriptor, true);
                if (! is_array($descriptorArr) || count($descriptorArr) !== 128) {
                    return $this->respond(false, 'Verifikasi wajah gagal: data wajah tidak valid.');
                }
                $storedRow = $db->table('users')
                    ->select('face_descriptor')
                    ->where('id', auth()->id())
                    ->first();
                $storedDescriptor = $storedRow->face_descriptor ?? null;

                $storedArr = FaceDescriptorService::descriptor($storedDescriptor);
                if ($storedArr === null) {
                    return $this->respond(false, 'Silakan daftarkan wajah terlebih dahulu di menu Profil sebelum absen.');
                }
                if (count($storedArr) !== 128) {
                    return $this->respond(false, 'Data wajah profil rusak. Silakan daftarkan ulang di menu Profil.');
                }

                $distance = $this->euclideanDistance(array_map(static fn ($v): float => static::floatVal($v), array_values($descriptorArr)), array_map(static fn ($v): float => static::floatVal($v), array_values($storedArr)));
                $faceThreshold = isset($setting->face_threshold) && static::floatVal($setting->face_threshold) > 0 ? min(static::floatVal($setting->face_threshold), 0.65) : 0.6;
                $matchScore = $this->calculateSimilarity($distance);

                if ($distance > $faceThreshold) {
                    return $this->respond(false, 'Wajah tidak cocok dengan data profil (Tingkat kemiripan: '.$matchScore.'%). Pastikan pencahayaan cukup dan wajah menghadap kamera.', [
                        'face_match_score' => $matchScore,
                        'face_distance' => round($distance, 3),
                        'face_match' => false,
                    ]);
                }
            }

            $userId = (int) auth()->id();
            $idGuru = $this->resolveIdGuru($userId);
            $teguranLevel = null; // diisi di blok warning bila ambang alpha tercapai

            // Handle Offline Timestamp — toleransi ±5 menit dari jam server.
            // Mencegah backdate: timestamp mundur >5 menit (mis. telat dimundurkan ke pagi) ditolak.
            $timestampLocal = $this->request->input('timestamp');
            if ($timestampLocal && strtotime(static::strVal($timestampLocal))) {
                $ts = (strtotime(static::strVal($timestampLocal)) ?: time());
                $serverNow = time();
                if (abs($serverNow - $ts) > 300) {
                    return $this->respond(false, 'Waktu perangkat tidak valid (selisih lebih dari 5 menit dari server)');
                }
                if (date('Y-m-d', $ts) !== date('Y-m-d', $serverNow)) {
                    return $this->respond(false, 'Sync offline hanya bisa untuk hari ini');
                }
                $today = date('Y-m-d', $ts);
                $now = date('H:i:s', $ts);
                $recordedTime = date('Y-m-d H:i:s', $ts);
            } else {
                $today = date('Y-m-d');
                $now = date('H:i:s');
                $recordedTime = date('Y-m-d H:i:s');
            }

            // --- VALIDASI RENTANG WAKTU ---
            $dayOfWeek = date('N', (strtotime(static::strVal($today)) ?: time()));
            $jadwal = null;

            // Ambil Jadwal Kerja
            if (Schema::hasTable('absensi_jadwal_kerja')) {
                $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
            }

            if ($isWfh) {
                // WFH: use WFH schedule
                $jamMasukLimit = ($setting->wfh_mulai ?? '08:00:00');
                $waktuBukaMasuk = date('H:i:s', strtotime(static::strVal($jamMasukLimit)) - (1 * 3600));
                $waktuTutupMasuk = date('H:i:s', strtotime(static::strVal($jamMasukLimit)) + (4 * 3600));
            } else {
                // Jadwal efektif: shift per guru (bila ditugaskan) → jadwal harian → setting global
                $shiftModel = new ShiftModel;
                $workSchedule = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
                $jamMasukLimit = $workSchedule['jam_masuk'];

                // Hitung Rentang Waktu (Buka 1 jam sblm, Tutup 3 jam stlh)
                $waktuBukaMasuk = date('H:i:s', strtotime(static::strVal($jamMasukLimit)) - (1 * 3600));
                $waktuTutupMasuk = date('H:i:s', strtotime(static::strVal($jamMasukLimit)) + (3 * 3600));
            }

            if (! $isDinas) {
                if ($now < $waktuBukaMasuk) {
                    return $this->respond(false, "Absen Masuk belum dibuka. Jadwal: $jamMasukLimit (Dibuka $waktuBukaMasuk)");
                }
                if ($now > $waktuTutupMasuk) {
                    return $this->respond(false, "Waktu Absen Masuk habis. Batas: $waktuTutupMasuk");
                }
            }
            // --- END VALIDASI ---
            if ($this->attendanceModel->where('user_id', $userId)->where('tgl', $today)->first()) {
                return $this->respond(false, 'Anda sudah absen masuk hari ini (Tgl: '.$today.')');
            }

            if (! $isDinas) {
                $holidayMsg = $this->checkIsHoliday($today);
                if ($holidayMsg) {
                    return $this->respond(false, $holidayMsg);
                }
            }

            // Validate geofence (skip for Dinas & WFH)
            $validDistance = 0;
            $lokasiId = null;

            if (! $isDinas && ! $isWfh) {
                $locationRows = [];
                try {
                    $locationRows = $db->table('absensi_lokasi')->get();
                } catch (\Throwable $ex) {
                    // Ignore, means table missing or empty
                }

                if (count($locationRows) === 0) {
                    return $this->respond(false, 'Titik lokasi kantor belum dikonfigurasi oleh admin. Hubungi admin sekolah.');
                }

                $validDistance = null;
                foreach ($locationRows as $loc) {
                    $locLat = static::floatVal($loc->lat);
                    $locLng = static::floatVal($loc->lng);
                    $radius = (float) (! empty($loc->radius_meter) ? $loc->radius_meter : ($setting->radius_meter ?? 100));
                    $dist = Geo::distanceMeter($lat, $lng, $locLat, $locLng);
                    if (Geo::effectiveDistanceMeter($dist, $accuracy) <= $radius) {
                        $validDistance = $dist;
                        $lokasiId = $loc->id;
                        break;
                    }
                }

                if ($validDistance === null) {
                    return $this->respond(false, 'Di luar area lokasi absensi. Absen di luar lokasi hanya diperbolehkan jika menggunakan Mode Dinas atau WFH.');
                }
            }

            // handle foto upload if provided & required
            // Nama file unik per hari: tidak menimpa foto hari sebelumnya.
            $fotoPath = null;
            if (! empty($foto)) {
                $fotoPath = $this->saveAbsenPhoto($foto, static::intVal($userId), 'masuk');
            }

            if ($fotoPath === null && ! $isWfh && static::intVal($setting->foto_wajib ?? 0) === 1) {
                return $this->respond(false, 'Foto wajib diunggah dan harus valid');
            }

            if ($isDinas) {
                $statusMasuk = 'DINAS_PENDING';
                $telatMenit = 0;
                $points = 0;
                $denda = 0;
                $keteranganDenda = null;
                $datangAwalMenit = 0;
            } elseif ($isWfh) {
                $statusMasuk = 'WFH';
                $telatMenit = 0;
                $points = 0;
                $denda = 0;
                $keteranganDenda = null;
            } else {
                // Jadwal efektif per guru (shift → jadwal harian → setting)
                $dayOfWeek = date('N', (strtotime(static::strVal($today)) ?: time()));
                $jadwal = null;
                // $db already defined above
                if (Schema::hasTable('absensi_jadwal_kerja')) {
                    $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
                }

                $shiftModel = new ShiftModel;
                $workSchedule = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
                $jamMasukLimit = $workSchedule['jam_masuk'];
                $graceMins = (int) ($workSchedule['grace_menit'] ?? ($setting->grace_period ?? 15));

                // Status masuk, poin & denda progresif lewat
                // AttendanceRecorder (rumus baku yang sama untuk semua kanal).
                $computedIn = (new AttendanceRecorder)->computeCheckin(static::intVal($userId), $today, $recordedTime, $setting, [
                    'jam_masuk' => $jamMasukLimit,
                    'grace_menit' => $graceMins,
                ]);
                $statusMasuk = $computedIn['status_masuk'];
                $telatMenit = $computedIn['telat_menit'];
                $datangAwalMenit = $computedIn['datang_awal_menit'];
                $points = $computedIn['points'];
                $denda = $computedIn['denda'];
                $keteranganDenda = $computedIn['keterangan_denda'];

                // --- WARNING SYSTEM FOR ABSENCES (3, 7, 10 Days) ---
                // Cap denda dihitung ulang DI DALAM transaksi (dengan kunci) tepat
                // sebelum insert, agar dua check-in paralel tidak sama-sama lolos cap.
                // Level teguran hanya dicatat SETELAH insert absen sukses (lihat bawah),
                // agar teguran tidak tercatat bila insert gagal.
                $teguranLevel = null;
                $confirm = $this->request->input('confirm');

                // 1. Cek berturut-turut (Peringatan jika >= 3)
                $consecutiveAlpha = $this->countConsecutiveAlphaDays($userId, $today);
                if ($consecutiveAlpha >= 3) {
                    if (! $confirm) {
                        return $this->respond(false, "Peringatan Keras: Anda tidak hadir selama {$consecutiveAlpha} hari kerja berturut-turut. Mohon perbaiki tingkat kehadiran Anda. Lanjutkan absen?", [
                            'warning_level' => 'consecutive',
                            'require_confirm' => true,
                            '_token' => csrf_token(),
                        ]);
                    }
                }

                $alphaCount = $this->countAlphaCurrentMonth($userId);

                // If 10+ days, force status to pending verification regardless of confirmation
                if ($alphaCount >= 10) {
                    $teguranLevel = 10;
                    // But first, we must warn the user if they haven't confirmed yet
                    if (! $confirm) {
                        return $this->respond(false, "Peringatan Tingkat III: Anda memiliki $alphaCount hari ketidakhadiran (Alpha) bulan ini. Absensi ini MEMERLUKAN VERIFIKASI sebelum tercatat. Lanjutkan?", [
                            'warning_level' => 10,
                            'require_confirm' => true,
                            '_token' => csrf_token(),
                        ]);
                    }
                    // If confirmed, proceed but set status
                    $statusMasuk = 'PENDING_VERIFICATION';
                }
                // If 7-9 days
                elseif ($alphaCount >= 7) {
                    $teguranLevel = 7;
                    if (! $confirm) {
                        return $this->respond(false, "Peringatan Tingkat II: Anda memiliki $alphaCount hari ketidakhadiran (Alpha) bulan ini. Harap tingkatkan kehadiran Anda. Lanjutkan?", [
                            'warning_level' => 7,
                            'require_confirm' => true,
                            '_token' => csrf_token(),
                        ]);
                    }
                }
                // If 3-6 days
                elseif ($alphaCount >= 3) {
                    $teguranLevel = 3;
                    if (! $confirm) {
                        return $this->respond(false, "Peringatan Tingkat I: Anda memiliki $alphaCount hari ketidakhadiran (Alpha) bulan ini. Lanjutkan?", [
                            'warning_level' => 3,
                            'require_confirm' => true,
                            '_token' => csrf_token(),
                        ]);
                    }
                }
                // --- END WARNING SYSTEM ---
            }

            $data = [
                'user_id' => $userId,
                'id_guru' => $idGuru ?: 0,
                'tgl' => $today,
                'jam_masuk' => $recordedTime,
                'lat_masuk' => $lat,
                'lng_masuk' => $lng,
                'lokasi_masuk_id' => $lokasiId,
                'jarak_masuk' => (int) round($validDistance),
                'foto_masuk' => $fotoPath,
                'status_masuk' => $statusMasuk,
                'points' => $points,
                'denda' => $denda,
                'keterangan_denda' => $keteranganDenda,
                'keterangan' => $this->request->input('keterangan'),
            ];

            if (Schema::hasColumn('absensi_harian', 'telat_menit')) {
                $data['telat_menit'] = $telatMenit;
            }
            if (Schema::hasColumn('absensi_harian', 'datang_awal_menit')) {
                $data['datang_awal_menit'] = $datangAwalMenit ?? 0;
            }
            if (Schema::hasColumn('absensi_harian', 'ip_address')) {
                $data['ip_address'] = $this->request->ip();
            }
            if (Schema::hasColumn('absensi_harian', 'device_info')) {
                $userAgent = (string) $this->request->userAgent();
                if ($timestampLocal) {
                    $userAgent .= ' (Offline Mode Sync)';
                }
                $data['device_info'] = $userAgent;
            }
            if (Schema::hasColumn('absensi_harian', 'gps_accuracy')) {
                $data['gps_accuracy'] = $accuracy > 0 ? $accuracy : null;
            }
            if (Schema::hasColumn('absensi_harian', 'is_mock_location')) {
                $data['is_mock_location'] = $isMockLocation;
            }
            if (Schema::hasColumn('absensi_harian', 'is_wfh')) {
                $data['is_wfh'] = $isWfh ? 1 : 0;
            }

            // Insert protektif terhadap race condition: UNIQUE(user_id, tgl) di DB
            // adalah penjaga akhir bila dua request paralel lolos cek di atas.
            DB::beginTransaction();
            // Cap denda dihitung di sini (terkunci FOR UPDATE) agar konsisten
            // dengan baris yang akan di-insert tepat di bawah.
            if ($denda > 0) {
                $penaltyService = new AttendancePenaltyService;
                $capped = $penaltyService->applyMonthlyCap(static::intVal($userId), $today, static::floatVal($denda), $setting, null, true);
                if ($capped['capped']) {
                    $denda = $capped['total'];
                    $capRp = number_format(static::floatVal($setting->max_denda_bulan ?? 0), 0, ',', '.');
                    $keteranganDenda = trim($keteranganDenda." (dibatasi cap bulanan Rp{$capRp})");
                    $data['denda'] = $denda;
                    $data['keterangan_denda'] = $keteranganDenda;
                }
            }
            try {
                $insertedId = $this->attendanceModel->newQuery()->insertGetId($data);
            } catch (\Throwable $e) {
                DB::rollBack();
                if ($this->isDuplicateKeyError($e)) {
                    return $this->respond(false, 'Anda sudah absen masuk hari ini (Tgl: '.$today.')');
                }
                throw $e;
            }
            DB::commit();

            // Pengumuman "guru paling awal hari ini" — dikirim tepat di saat
            // absensi tercatat, bukan lewat cron terpisah. Idempoten per hari,
            // jadi aman dipanggil dari semua jalur check-in.
            try {
                GuruTerawalService::afterCheckIn($today, $userId);
            } catch (\Throwable $e) {
                Log::error('Pengumuman guru terawal gagal: '.$e->getMessage());
            }

            // Surat teguran dicatat SETELAH insert sukses (bukan sebelumnya).
            if (! empty($teguranLevel)) {
                try {
                    $this->recordSuratTeguran($userId, $idGuru, $teguranLevel, date('m', (strtotime(static::strVal($today)) ?: time())), date('Y', ((strtotime(static::strVal($today)) ?: time()) ?: time())));
                } catch (\Throwable $e) {
                    Log::error('Gagal mencatat surat teguran: '.$e->getMessage());
                }
            }

            // AUDIT LOG
            try {
                $auditModel = new AuditLogModel;
                $auditModel->log(
                    'absensi_harian',
                    $insertedId,
                    'CREATE',
                    $userId,
                    $userId,
                    null,
                    $data,
                    $isDinas ? 'Absen Masuk (Dinas)' : ($isWfh ? 'Absen Masuk (WFH)' : 'Absen Masuk')
                );
            } catch (\Throwable $ex) {
                Log::error('Failed to create audit log: '.$ex->getMessage());
            }

            // POIN HISTORY: Sync to poin_history ledger (skip for WFH & Dinas)
            if (! $isDinas && ! $isWfh) {
                $poinModel = new PoinHistoryModel;
                $poinModel->syncAttendancePoint($insertedId);
            }

            // MIKROTIK INTEGRATION: Enable Hotspot User (skip for WFH)
            if (! $isWfh) {
                $this->enableHotspotUser($userId);
            }

            $msg = 'Check-in berhasil';
            if ($isDinas) {
                $msg = 'Absen Dinas dicatat. Menunggu verifikasi admin.';
            }
            if ($isWfh) {
                $msg = 'Absen WFH berhasil dicatat.';
            }
            $msg .= $mockWarning;

            if ($timestampLocal) {
                $msg .= ' (Data Offline Tersimpan)';
            }

            // Add Motivation if Late (not for WFH/Dinas)
            if (! $isDinas && ! $isWfh && ($statusMasuk === 'LATE' || $telatMenit > 0)) {
                $msg .= "\n\n".$this->getRandomMotivation();
            }

            // Siapkan informasi panggilan & suara ucapan (Text-to-Speech)
            $namaGuruLengkap = '';
            $sapaan = 'Bapak atau Ibu';
            if ($idGuru && Schema::hasTable('master_guru')) {
                $guruRow = $db->table('master_guru')->select('nama_guru', 'jenis_kelamin')->where('id_guru', $idGuru)->first();
                if ($guruRow) {
                    $namaGuruLengkap = $guruRow->nama_guru ?? '';
                    $jk = strtoupper(trim(static::strVal($guruRow->jenis_kelamin ?? '')));
                    if ($jk === 'L' || strpos($jk, 'LAKI') !== false) {
                        $sapaan = 'Bapak';
                    } elseif ($jk === 'P' || strpos($jk, 'PEREMPUAN') !== false) {
                        $sapaan = 'Ibu';
                    }
                }
            }
            if (empty($namaGuruLengkap)) {
                $uRow = $db->table('users')->select('first_name', 'last_name')->where('id', $userId)->first();
                if ($uRow) {
                    $namaGuruLengkap = trim(($uRow->first_name ?? '').' '.($uRow->last_name ?? ''));
                }
            }

            // Bersihkan gelar akademik agar pelafalan TTS terdengar wajar dan alami
            $namaBersih = preg_replace('/,.*$/', '', $namaGuruLengkap);
            $namaBersih = preg_replace('/\b(Drs|Dra|Ir|Prof|Dr|H|Hj|Ust|Kh)\.?\b/i', '', $namaBersih);
            $namaBersih = trim((string) (preg_replace('/\s+/', ' ', is_string($namaBersih) ? $namaBersih : '') ?? ''));

            // Ambil hanya nama depan saja untuk panggilan suara TTS
            $namaWords = array_values(array_filter(explode(' ', $namaBersih), static function ($w) {
                return strlen(rtrim($w, '.')) > 1;
            }));
            $namaDepan = array_shift($namaWords) ?? (explode(' ', $namaBersih)[0]);
            if ($namaDepan !== '') {
                $namaDepan = mb_convert_case($namaDepan, MB_CASE_TITLE, 'UTF-8');
            }
            if ($namaBersih !== '') {
                $namaBersih = mb_convert_case($namaBersih, MB_CASE_TITLE, 'UTF-8');
            }

            $isLate = (! $isDinas && ! $isWfh && ($statusMasuk === 'LATE' || $telatMenit > 0));
            $panggilanLengkap = $namaDepan !== '' ? "$sapaan $namaDepan" : $sapaan;

            if ($isDinas) {
                $voiceText = "Terima kasih $panggilanLengkap. Presensi dinas luar berhasil dicatat. Selamat bertugas.";
            } elseif ($isWfh) {
                $voiceText = "Terima kasih $panggilanLengkap. Presensi WFH berhasil dicatat. Selamat bertugas.";
            } elseif ($isLate) {
                $voiceText = "Perhatian $panggilanLengkap. Presensi masuk berhasil, Anda terlambat $telatMenit menit. Mohon tingkatkan kedisiplinan.";
            } else {
                $voiceText = "Terima kasih $panggilanLengkap. Presensi masuk berhasil, hadir tepat waktu. Selamat bertugas!";
            }

            // Notifikasi keterlambatan ke grup/channel (best-effort, jangan gagalkan check-in)
            if ($isLate) {
                try {
                    NotifyLateCheckinJob::send(
                        $namaGuruLengkap !== '' ? $namaGuruLengkap : ('User '.$userId),
                        substr(static::strVal($recordedTime), 11, 5),
                        static::intVal($telatMenit),
                        // Dipakai untuk memberi tahu guru yang telat secara
                        // personal, bukan hanya ke grup.
                        $userId
                    );
                } catch (\Throwable $e) {
                    Log::error('Notifikasi telat gagal: '.$e->getMessage());
                }
            }

            // Absen Mode Dinas → DINAS_PENDING: kabari grup + guru bahwa ada
            // antrean verifikasi baru. Tanpa ini admin tidak tahu pengajuan
            // dinas masuk kecuali membuka menu pending secara manual.
            if ($isDinas) {
                try {
                    (new NotificationService)->notifyDinasSubmitted(
                        $namaGuruLengkap !== '' ? $namaGuruLengkap : ('User '.$userId),
                        $today,
                        $keteranganInput,
                        static::intVal($userId)
                    );
                } catch (\Throwable $e) {
                    Log::error('Notifikasi pengajuan dinas gagal: '.$e->getMessage());
                }
            }

            return $this->respond(true, $msg, [
                'status_masuk' => $statusMasuk,
                'telat_menit' => static::intVal($telatMenit),
                'is_late' => $isLate,
                'nama_guru' => $namaGuruLengkap,
                'nama_bersih' => $namaBersih,
                'nama_depan' => $namaDepan,
                'sapaan' => $sapaan,
                'voice_text' => $voiceText,
            ]);
        } catch (\Throwable $e) {
            Log::error('Check-in Error: '.$e->getMessage().' | Line: '.$e->getLine());

            return $this->respond(false, 'Terjadi kesalahan sistem — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Guru check-out endpoint
     */
    public function checkOut(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        try {
            // Rate Limiting - Max 5 requests per minute

            $ipKey = 'attendance_out_'.md5($this->request->ip().auth()->id());
            if ($this->throttleCheck($ipKey, 5, 60) === false) {
                return $this->respond(false, 'Terlalu banyak permintaan. Silakan tunggu 1 menit.', null, null, 429);
            }

            $lat = static::floatVal($this->request->input('lat'));
            $lng = static::floatVal($this->request->input('lng'));
            $accuracy = static::floatVal($this->request->input('accuracy') ?? 0);
            $foto = static::strVal($this->request->input('foto'));
            $faceDescriptor = static::strVal($this->request->input('face_descriptor'));

            $userId = (int) auth()->id();
            $idGuru = $this->resolveIdGuru($userId);

            // Handle Offline Timestamp — toleransi ±5 menit dari jam server (anti backdate).
            $timestampLocal = $this->request->input('timestamp');
            if ($timestampLocal && strtotime(static::strVal($timestampLocal))) {
                $ts = (strtotime(static::strVal($timestampLocal)) ?: time());
                $serverNow = time();
                if (abs($serverNow - $ts) > 300) {
                    return $this->respond(false, 'Waktu perangkat tidak valid (selisih lebih dari 5 menit dari server)');
                }
                if (date('Y-m-d', $ts) !== date('Y-m-d', $serverNow)) {
                    return $this->respond(false, 'Sync offline hanya bisa untuk hari ini');
                }
                $checkOutDate = date('Y-m-d', $ts);
                $recordedTime = date('Y-m-d H:i:s', $ts);
                $now = date('H:i:s', $ts);
            } else {
                $checkOutDate = date('Y-m-d');
                $recordedTime = date('Y-m-d H:i:s');
                $now = date('H:i:s');
            }

            $todayAttendance = $this->attendanceModel
                ->where('user_id', $userId)
                ->where('tgl', $checkOutDate)
                ->first();

            if (! $todayAttendance) {
                return $this->respond(false, 'Anda belum absen masuk pada tanggal '.$checkOutDate);
            }

            // Baris bisa sudah ada tanpa jam_masuk: alpha dari cron, izin/sakit/
            // cuti yang disetujui admin, atau dinas yang disetujui retroactive.
            // Keberadaan baris BUKAN bukti sudah absen masuk — hanya jam_masuk
            // yang membuktikan. Tanpa guard ini guru bisa absen pulang di baris
            // yang tidak pernah ia masuki.
            if (empty($todayAttendance->jam_masuk)) {
                return $this->respond(false, 'Anda belum absen masuk pada tanggal '.$checkOutDate
                    .'. Absen pulang hanya bisa dilakukan setelah absen masuk tercatat.');
            }

            if ($todayAttendance->jam_pulang) {
                return $this->respond(false, 'Anda sudah absen pulang');
            }

            $isWfh = static::intVal($todayAttendance->is_wfh ?? 0) === 1;

            // GPS Validation (skip for WFH)
            if ($isWfh) {
                $isMockLocation = 0;
                $mockWarning = '';
            } else {
                if (! $this->isValidCoordinate($lat, $lng)) {
                    return $this->respond(false, 'Lokasi tidak valid');
                }
                $accuracy = static::floatVal($this->request->input('accuracy'));
                if ($accuracy < 0) {
                    return $this->respond(false, 'Akurasi GPS tidak valid');
                }
                // Akurasi >1 km tidak lagi bisa dijadikan dasar geofence;
                // samakan ambang dengan jalur NFC (NfcAttendanceService).
                if ($accuracy > 1000) {
                    return $this->respond(false, 'Akurasi GPS terlalu rendah. Nyalakan GPS dan coba lagi.');
                }

                $isMockLocation = 0;
                $mockWarning = '';

                $mockCheck = $this->detectMockLocation($lat, $lng, $accuracy);
                $isMockLocation = $mockCheck['is_mock'];
                if ($mockCheck['strong']) {
                    return $this->respond(false, 'Terdeteksi lokasi palsu (mock location). Matikan aplikasi Fake GPS dan coba lagi.', null, null, 400);
                }
                if ($isMockLocation) {
                    $mockWarning = ' ⚠️ Akurasi GPS rendah, data tercatat untuk verifikasi.';
                }
            }

            // --- FACE VERIFICATION (same as checkIn) ---
            $db = DB::connection();
            $setting = $this->settingModel->first();
            if (! $setting) {
                $setting = $this->getDefaultSettings();
            }
            // Status dinas saat check-out HANYA mengikuti record check-in yang sudah
            // berstatus DINAS*. Client tidak bisa menaikkan status jadi dinas lewat
            // POST is_dinas maupun kata kunci di keterangan (celah bypass geofence).
            $isDinas = WajibJurnalPulangService::isStatusDinas($todayAttendance->status_masuk ?? '');

            $faceRequired = false;
            if ($isDinas) {
                $faceRequired = false;
            } elseif ($isWfh) {
                $faceRequired = (int) ($setting->wfh_wajib_wajah ?? 1) === 1;
            } else {
                $faceRequired = static::intVal($setting->foto_wajib ?? 0) === 1;
            }

            $isAiMatch = ($setting->face_match_mode ?? 'ai_match') === 'ai_match';
            if ($faceRequired && $isAiMatch) {
                $faceCheck = $this->verifyFaceDescriptor(static::strVal($faceDescriptor), $db, $setting);
                if (! $faceCheck['ok']) {
                    return $this->respond(false, $faceCheck['message'], $faceCheck['data'] ?? null);
                }
            }

            // --- VALIDASI JAM PULANG ---
            $dayOfWeek = date('N', (strtotime(static::strVal($checkOutDate)) ?: time()));
            $jadwal = null;
            if (Schema::hasTable('absensi_jadwal_kerja')) {
                $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
            }

            // Izin pulang awal: flag eksplisit + wajib alasan tertulis (teraudit di kolom keterangan).
            // Menerima flag baru 'izin_pulang_awal' maupun nilai legacy 'is_dinas=2' dari aplikasi lama.
            $isEarly = ($this->request->input('izin_pulang_awal') === '1')
                || ($this->request->input('is_dinas') === '2');
            if ($isEarly && empty(trim(static::strVal($this->request->input('keterangan') ?? '')))) {
                return $this->respond(false, 'Pulang awal wajib mengisi alasan pada kolom keterangan.');
            }

            if ($isWfh) {
                // WFH: use WFH schedule
                $jamPulangLimit = ($setting->wfh_selesai ?? '16:00:00');
            } else {
                // Jadwal efektif per guru (shift → jadwal harian → setting)
                $shiftModel = new ShiftModel;
                $workSchedule = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
                $jamPulangLimit = $workSchedule['jam_pulang'];
            }

            // STRICT: Tidak boleh pulang sebelum waktunya (kecuali Dinas ATAU WFH ATAU Izin/Early)
            if (! $isDinas && ! $isWfh && ! $isEarly && $now < $jamPulangLimit) {
                return $this->respond(false, "Belum waktunya pulang. Jadwal: $jamPulangLimit");
            }
            // --- END VALIDASI ---

            // --- WAJIB JURNAL SEBELUM PULANG ---
            // Kebijakan opsional dari Pengaturan. Guru dengan sesi terjadwal hari
            // ini wajib sudah mengisi jurnal untuk tiap sesi yang sudah dimulai.
            // Dinas dikecualikan karena guru tidak mengajar di sekolah; hari libur
            // juga dikecualikan karena tidak ada KBM yang harus dijurnal.
            if (! $isDinas) {
                $sesiKurang = $this->getSessionsBlockingCheckout(
                    static::intVal($idGuru),
                    $checkOutDate,
                    static::intVal($dayOfWeek),
                    $now,
                    $setting
                );

                if (! empty($sesiKurang)) {
                    $gate = $this->formatBlockingSessions($sesiKurang, $setting, $checkOutDate);

                    return $this->respond(false, $gate['message'], $gate['data']);
                }
            }
            // --- END WAJIB JURNAL ---

            // --- START WAJIB PIKET SEBELUM PULANG (opt-in) ---
            if (! $isDinas) {
                $piketGate = WajibPiketPulangService::gate(
                    static::intVal($idGuru),
                    $checkOutDate,
                    $setting
                );
                if ($piketGate !== null && $piketGate['blocked']) {
                    return $this->respond(false, $piketGate['message'], $piketGate['data']);
                }
            }
            // --- END WAJIB PIKET ---

            // Validate geofence (skip for Dinas & WFH)
            $validDistance = 0;
            $lokasiId = null;

            if (! $isDinas && ! $isWfh) {
                $locationRows = [];
                try {
                    $locationRows = $db->table('absensi_lokasi')->get();
                } catch (\Throwable $e) {
                    Log::error('Failed to load absensi_lokasi table: '.$e->getMessage());
                }

                if (count($locationRows) === 0) {
                    return $this->respond(false, 'Titik lokasi kantor belum dikonfigurasi oleh admin. Hubungi admin sekolah.');
                }

                $validDistance = null;
                foreach ($locationRows as $loc) {
                    $locLat = static::floatVal($loc->lat);
                    $locLng = static::floatVal($loc->lng);
                    $radius = (float) (! empty($loc->radius_meter) ? $loc->radius_meter : ($setting->radius_meter ?? 100));
                    $dist = Geo::distanceMeter($lat, $lng, $locLat, $locLng);
                    if (Geo::effectiveDistanceMeter($dist, $accuracy) <= $radius) {
                        $validDistance = $dist;
                        $lokasiId = $loc->id;
                        break;
                    }
                }

                if ($validDistance === null) {
                    return $this->respond(false, 'Di luar area lokasi absensi. Absen pulang di luar lokasi hanya diperbolehkan jika menggunakan Mode Dinas atau WFH.');
                }
            }

            $fotoPath = null;
            if (! empty($foto)) {
                $fotoPath = $this->saveAbsenPhoto($foto, static::intVal($userId), 'pulang');
            }

            if ($fotoPath === null && ! $isWfh && static::intVal($setting->foto_wajib ?? 0) === 1) {
                return $this->respond(false, 'Foto wajib diunggah dan harus valid');
            }

            $checkoutResult = $this->storeCheckout(
                static::intVal($userId),
                $todayAttendance,
                $checkOutDate,
                $recordedTime,
                $jamPulangLimit,
                $isWfh,
                $isDinas,
                $lat,
                $lng,
                $lokasiId,
                $validDistance,
                $fotoPath,
                $accuracy,
                static::intVal($isMockLocation),
                is_scalar($this->request->input('keterangan')) ? (string) $this->request->input('keterangan') : null,
                $setting,
                $isDinas ? 'Absen Pulang (Dinas)' : ($isWfh ? 'Absen Pulang (WFH)' : 'Absen Pulang'),
                $isEarly
            );

            if (! $checkoutResult['ok']) {
                return $this->respond(false, $checkoutResult['message']);
            }

            $statusPulang = $checkoutResult['status_pulang'];
            $pulangCepatMenit = $checkoutResult['pulang_cepat_menit'];
            $totalDenda = $checkoutResult['total_denda'];
            $existingDenda = $checkoutResult['existing_denda'];

            $msg = 'Absen Pulang berhasil';
            if ($isWfh) {
                $msg = 'Absen Pulang WFH berhasil.';
            }
            if ($timestampLocal) {
                $msg .= ' (Sync Offline)';
            }
            $msg .= $mockWarning;

            $izinPulangPending = ! empty($checkoutResult['izin_pulang_pending']);

            // Add Motivation if Early — bukan untuk klaim izin yang masih
            // menunggu verifikasi admin (alasan belum tentu disetujui).
            if (! $isWfh && ! $izinPulangPending && ($statusPulang === 'EARLY' || $pulangCepatMenit > 0)) {
                $msg .= "\n\n".$this->getRandomMotivation();
            }
            if ($izinPulangPending) {
                $msg .= "\n\nIzin pulang awal (sakit/berhalangan) tercatat dan menunggu verifikasi admin.";
            }

            // Siapkan informasi panggilan & suara ucapan pulang (Text-to-Speech)
            $namaGuruLengkap = '';
            $sapaan = 'Bapak atau Ibu';
            $idGuru = $idGuru ?: static::intVal($todayAttendance->id_guru ?? 0);
            if ($idGuru && Schema::hasTable('master_guru')) {
                $guruRow = $db->table('master_guru')->select('nama_guru', 'jenis_kelamin')->where('id_guru', $idGuru)->first();
                if ($guruRow) {
                    $namaGuruLengkap = $guruRow->nama_guru ?? '';
                    $jk = strtoupper(trim(static::strVal($guruRow->jenis_kelamin ?? '')));
                    if ($jk === 'L' || strpos($jk, 'LAKI') !== false) {
                        $sapaan = 'Bapak';
                    } elseif ($jk === 'P' || strpos($jk, 'PEREMPUAN') !== false) {
                        $sapaan = 'Ibu';
                    }
                }
            }
            if (empty($namaGuruLengkap)) {
                $uRow = $db->table('users')->select('first_name', 'last_name')->where('id', $userId)->first();
                if ($uRow) {
                    $namaGuruLengkap = trim(($uRow->first_name ?? '').' '.($uRow->last_name ?? ''));
                }
            }
            $namaBersih = preg_replace('/,.*$/', '', $namaGuruLengkap);
            $namaBersih = preg_replace('/\b(Drs|Dra|Ir|Prof|Dr|H|Hj|Ust|Kh)\.?\b/i', '', $namaBersih);
            $namaBersih = trim((string) (preg_replace('/\s+/', ' ', is_string($namaBersih) ? $namaBersih : '') ?? ''));

            // Ambil hanya nama depan saja untuk panggilan suara TTS
            $namaWords = array_values(array_filter(explode(' ', $namaBersih), static function ($w) {
                return strlen(rtrim($w, '.')) > 1;
            }));
            $namaDepan = array_shift($namaWords) ?? (explode(' ', $namaBersih)[0]);
            if ($namaDepan !== '') {
                $namaDepan = mb_convert_case($namaDepan, MB_CASE_TITLE, 'UTF-8');
            }
            if ($namaBersih !== '') {
                $namaBersih = mb_convert_case($namaBersih, MB_CASE_TITLE, 'UTF-8');
            }
            $panggilanLengkap = $namaDepan !== '' ? "$sapaan $namaDepan" : $sapaan;
            if (! $isWfh && ! $izinPulangPending && ($statusPulang === 'EARLY' || $pulangCepatMenit > 0)) {
                $voiceText = "Perhatian $panggilanLengkap. Presensi pulang berhasil, Anda pulang ".static::intVal($pulangCepatMenit).' menit lebih awal. Hati-hati di jalan .';
            } elseif ($izinPulangPending) {
                $voiceText = "Terima kasih $panggilanLengkap. Presensi pulang berhasil. Izin pulang awal Anda menunggu verifikasi. Hati-hati di jalan .";
            } else {
                $voiceText = "Terima kasih $panggilanLengkap. Presensi pulang berhasil. Hati-hati di jalan .";
            }

            $this->notifyEarlyCheckoutDenda(
                static::intVal($userId),
                static::intVal($idGuru),
                $isDinas,
                $isWfh,
                $statusPulang,
                static::intVal($pulangCepatMenit),
                static::floatVal($totalDenda),
                static::floatVal($existingDenda),
                $namaGuruLengkap
            );

            return $this->respond(true, $msg, [
                'status_pulang' => $statusPulang,
                'pulang_cepat_menit' => static::intVal($pulangCepatMenit),
                'nama_guru' => $namaGuruLengkap,
                'nama_bersih' => $namaBersih,
                'nama_depan' => $namaDepan,
                'sapaan' => $sapaan,
                'voice_text' => $voiceText,
                'izin_pulang_pending' => $izinPulangPending,
            ]);
        } catch (\Throwable $e) {
            Log::error('Check-out Error: '.$e->getMessage().' | Line: '.$e->getLine());

            return $this->respond(false, 'Terjadi kesalahan sistem saat check-out — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Verifikasi deskriptor wajah (128 float) terhadap profil tersimpan.
     * Return: ['ok' => bool, 'message' => string, 'data' => ?array]
     *
     * @return array{ok: bool, message: string, data?: mixed}
     */
    private function verifyFaceDescriptor(string $faceDescriptor, Connection $db, ?object $setting): array
    {
        if (empty($faceDescriptor)) {
            return ['ok' => false, 'message' => 'Verifikasi wajah gagal: data wajah tidak ditemukan. Silakan coba lagi.'];
        }
        $descriptorArr = json_decode($faceDescriptor, true);
        if (! is_array($descriptorArr) || count($descriptorArr) !== 128) {
            return ['ok' => false, 'message' => 'Verifikasi wajah gagal: data wajah tidak valid.'];
        }
        $storedRow = $db->table('users')
            ->select('face_descriptor')
            ->where('id', auth()->id())
            ->first();
        $storedDescriptor = $storedRow->face_descriptor ?? null;
        $storedArr = FaceDescriptorService::descriptor($storedDescriptor);
        if ($storedArr === null) {
            return ['ok' => false, 'message' => 'Silakan daftarkan wajah terlebih dahulu di menu Profil sebelum absen.'];
        }
        if (count($storedArr) !== 128) {
            return ['ok' => false, 'message' => 'Data wajah profil rusak. Silakan daftarkan ulang di menu Profil.'];
        }
        $distance = $this->euclideanDistance(array_map(static fn ($v): float => static::floatVal($v), array_values($descriptorArr)), array_map(static fn ($v): float => static::floatVal($v), array_values($storedArr)));
        $faceThreshold = isset($setting->face_threshold) && static::floatVal($setting->face_threshold) > 0 ? min(static::floatVal($setting->face_threshold), 0.65) : 0.6;
        $matchScore = $this->calculateSimilarity($distance);
        if ($distance > $faceThreshold) {
            return [
                'ok' => false,
                'message' => 'Wajah tidak cocok dengan data profil (Tingkat kemiripan: '.$matchScore.'%). Pastikan pencahayaan cukup dan wajah menghadap kamera.',
                'data' => [
                    'face_match_score' => $matchScore,
                    'face_distance' => round($distance, 3),
                    'face_match' => false,
                ],
            ];
        }

        return ['ok' => true, 'message' => 'Wajah cocok.'];
    }

    /**
     * Full-screen mobile page
     */
    /**
     * Kartu "Aktivitas Rekan" hanya butuh satu entri terbaru per guru.
     * Menghilangkan duplikat akibat guru absen dua kali sehari, izin ganda pada tanggal sama, atau join master_guru yang mengembalikan >1 baris,
     * lalu memastikan urutan "Terbaru" benar setelah event izin digabung.
     */
    /**
     * @param  iterable<object>  $rows
     * @return list<object>
     */
    private function unikkanKartuActivity(iterable $rows): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $uid = static::intVal($row->user_id ?? 0);
            if ($uid > 0 && isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;
            $out[] = $row;
        }
        usort($out, static fn ($a, $b) => strcmp(static::strVal($b->updated_at ?? ''), static::strVal($a->updated_at ?? '')));

        return array_slice($out, 0, 10);
    }

    public function mobile(): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $db = null;
        try {
            $db = DB::connection();
            $this->patchAbsensiHarianTable();
            $this->patchAbsensiKoreksiTable();
        } catch (\Throwable $e) {
            $db = null;
        }

        $setting = $this->getDefaultSettings();
        try {
            if ($db && Schema::hasTable('absensi_setting')) {
                $loadedSetting = $this->settingModel->first();
                if ($loadedSetting) {
                    $setting = $loadedSetting;
                }
            }
        } catch (\Throwable $e) {
        }

        $todayAttendance = null;
        try {
            if ($db && Schema::hasTable('absensi_harian')) {
                $builder = $this->attendanceModel
                    ->select('absensi_harian.*')
                    ->where('absensi_harian.user_id', auth()->id())
                    ->where('absensi_harian.tgl', date('Y-m-d'));

                if (Schema::hasTable('absensi_lokasi')) {
                    $builder
                        ->addSelect('loc_in.nama_lokasi as nama_lokasi_masuk', 'loc_out.nama_lokasi as nama_lokasi_pulang')
                        ->leftJoin('absensi_lokasi as loc_in', 'loc_in.id', '=', 'absensi_harian.lokasi_masuk_id')
                        ->leftJoin('absensi_lokasi as loc_out', 'loc_out.id', '=', 'absensi_harian.lokasi_pulang_id');
                }

                $todayAttendance = $builder->first();

                // Auto-normalize lembur (pulang_akhir_menit) jika kurang dari 1 jam (60 menit)
                if ($todayAttendance && ! empty($todayAttendance->jam_pulang) && ! empty($todayAttendance->pulang_akhir_menit)) {
                    $jadwalPulang = $todayAttendance->jadwal_pulang ?? ($setting->jam_pulang ?? '15:00:00');
                    // tgl ber-cast 'date' (Carbon): jangan digabung apa adanya dengan
                    // jam jadwal, karena hasilnya "2026-11-24 00:00:00 14:00:00" dan
                    // strtotime() gagal (0). Dulu itu membuat lembur = epoch/60
                    // (~29 juta menit) dan skor guru meledak menjadi jutaan.
                    $tglAbsen = $todayAttendance->tgl->format('Y-m-d');
                    $dayOfWeek = (int) date('N', (strtotime(static::strVal($tglAbsen)) ?: time()));
                    if (Schema::hasTable('absensi_jadwal_kerja')) {
                        $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
                        if ($jadwal && ! empty($jadwal->jam_pulang)) {
                            $jadwalPulang = $jadwal->jam_pulang;
                        }
                    }
                    $tsThreshold = strtotime($tglAbsen.' '.$jadwalPulang);
                    $tsPulang = strtotime(static::strVal($todayAttendance->jam_pulang));
                    if ($tsThreshold !== false && $tsPulang !== false && $tsPulang > $tsThreshold) {
                        $diffMin = (int) floor(($tsPulang - $tsThreshold) / 60);
                        $correctLembur = ($diffMin >= 60) ? ($diffMin - 60) : 0;
                        $correctLembur = max(0, min($correctLembur, AttendancePolicy::MAKS_LEMBUR_MENIT));
                        if (static::intVal($todayAttendance->pulang_akhir_menit) !== $correctLembur) {
                            $todayAttendance->pulang_akhir_menit = $correctLembur;
                            $db->table('absensi_harian')->where('id', $todayAttendance->id)->update(['pulang_akhir_menit' => $correctLembur]);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $todayAttendance = null;
        }

        $todayPermit = null;
        try {
            if ($db && Schema::hasTable('absensi_izin')) {
                $todayDate = date('Y-m-d');
                $todayPermit = $db->table('absensi_izin')
                    ->where('user_id', auth()->id())
                    ->where('status', 'approved')
                    ->whereRaw('? BETWEEN tgl_mulai AND tgl_selesai', [$todayDate])
                    ->orderBy('id', 'desc')
                    ->first();

                if (! $todayPermit) {
                    $todayPermit = $db->table('absensi_izin')
                        ->where('user_id', auth()->id())
                        ->whereIn('status', LeaveModel::STATUS_PENDING)
                        ->whereRaw('? BETWEEN tgl_mulai AND tgl_selesai', [$todayDate])
                        ->orderBy('id', 'desc')
                        ->first();
                }
            }
        } catch (\Throwable $e) {
            $todayPermit = null;
        }

        try {
            $user = $this->authModel->user((int) auth()->id());
        } catch (\Throwable $e) {
            $user = null;
        }
        if (! $user) {
            return redirect()->to('auth')->with('error', 'Sesi tidak valid');
        }

        $this->resolveIdGuru(static::intVal($user->id));
        if ($db && Schema::hasTable('master_guru')) {
            $guruRow = $db->table('master_guru')->where('id_user', $user->id)->first();
            if ($guruRow) {
                if (! empty($guruRow->nama_guru)) {
                    $user->nama_guru = $guruRow->nama_guru;
                }
                if (! empty($guruRow->foto)) {
                    $user->foto = $guruRow->foto;
                }
                $user->nip = $guruRow->nip ?? '';
                $user->kode_guru = $guruRow->kode_guru ?? '';
                $user->nuptk = $guruRow->nuptk ?? '';
                $user->id_guru = static::intVal($guruRow->id_guru ?? 0);
                $user->jenis_ptk = $guruRow->jenis_ptk ?? '';
                $user->tgs_tambahan = $guruRow->tgs_tambahan ?? '';
            }
        }

        // Check if face is registered
        $faceRegistered = ! empty($user->face_descriptor);

        // Dynamic Greeting
        $holidayReason = null;
        try {
            $holidayReason = $this->checkIsHoliday(date('Y-m-d'));
        } catch (\Throwable $e) {
            $holidayReason = null;
        }
        $greetingMsg = 'Selamat Beraktivitas!';

        if ($holidayReason) {
            if (strpos($holidayReason, 'mingguan') !== false) {
                $greetingMsg = 'Selamat berakhir pekan! Nikmati waktu istirahat Anda.';
            } else {
                $cleanReason = str_replace('Hari ini libur: ', '', $holidayReason);
                $greetingMsg = 'Selamat berlibur! '.$cleanReason;
            }
        }

        // Data Absensi Guru Lain Hari Ini (Comparison)
        $others = [];
        try {
            if ($db && Schema::hasTable('absensi_harian')) {
                $hasIzinTable = Schema::hasTable('absensi_izin');
                $selectFields = ['ah.*', 'users.first_name', 'users.last_name', 'users.foto as user_foto', 'users.username', 'mg.nama_guru', 'mg.foto as guru_foto'];

                if ($hasIzinTable) {
                    if (Schema::hasColumn('absensi_izin', 'keterangan')) {
                        $selectFields[] = 'ai.keterangan as izin_keterangan';
                    }
                    if (Schema::hasColumn('absensi_izin', 'alasan')) {
                        $selectFields[] = 'ai.alasan as izin_alasan';
                    }
                    if (Schema::hasColumn('absensi_izin', 'jenis')) {
                        $selectFields[] = 'ai.jenis as izin_jenis';
                    }

                    $builder = $db->table('absensi_harian as ah')
                        ->select($selectFields)
                        ->join('users', 'users.id', '=', 'ah.user_id')
                        ->leftJoin('master_guru as mg', function ($join) {
                            $join->on('mg.id_user', '=', 'users.id')->orOn('mg.id_guru', '=', 'ah.id_guru');
                        })
                        ->leftJoin('absensi_izin as ai', function ($join) {
                            $join->on('ai.user_id', '=', 'ah.user_id')
                                ->where('ai.status', '=', 'approved')
                                ->whereRaw('? BETWEEN ai.tgl_mulai AND ai.tgl_selesai', [date('Y-m-d')]);
                        })
                        ->where('ah.tgl', date('Y-m-d'))
                        ->where('ah.user_id', '!=', $user->id)
                        ->orderBy('ah.updated_at', 'desc')
                        ->limit(10);
                    $others = $builder->get()->all();
                    $others = $this->unikkanKartuActivity($others);

                    // Juga sertakan guru yang izin/sakit/cuti disetujui hari ini namun belum tercatat di absensi_harian
                    $existingUserIds = array_filter(array_map(fn ($item) => static::intVal($item->user_id ?? 0), $others));
                    $existingUserIds[] = static::intVal($user->id);

                    $leaveSelect = ['ai.user_id', 'ai.id_guru', 'ai.jenis as izin_jenis', 'ai.updated_at', 'users.first_name', 'users.last_name', 'users.foto as user_foto', 'users.username', 'mg.nama_guru', 'mg.foto as guru_foto'];
                    if (Schema::hasColumn('absensi_izin', 'keterangan')) {
                        $leaveSelect[] = 'ai.keterangan as izin_keterangan';
                    }
                    if (Schema::hasColumn('absensi_izin', 'alasan')) {
                        $leaveSelect[] = 'ai.alasan as izin_alasan';
                    }

                    $leavesTodayBuilder = $db->table('absensi_izin as ai')
                        ->select($leaveSelect)
                        ->join('users', 'users.id', '=', 'ai.user_id')
                        ->leftJoin('master_guru as mg', function ($join) {
                            $join->on('mg.id_user', '=', 'users.id')->orOn('mg.id_guru', '=', 'ai.id_guru');
                        })
                        ->where('ai.status', 'approved')
                        ->whereRaw('? BETWEEN ai.tgl_mulai AND ai.tgl_selesai', [date('Y-m-d')]);

                    $leavesTodayBuilder->whereNotIn('ai.user_id', $existingUserIds);

                    $leavesToday = $leavesTodayBuilder->limit(5)->get()->all();
                    foreach ($leavesToday as $l) {
                        $jUpper = strtoupper(static::strVal($l->izin_jenis ?? 'IZIN'));
                        if (in_array($jUpper, ['IJIN', 'IZIN'])) {
                            $jUpper = 'IJIN';
                        }
                        $l->status_masuk = $jUpper;
                        $l->status_pulang = $jUpper;
                        $l->keterangan = $l->izin_keterangan ?? $l->izin_alasan ?? '';
                        $l->jam_masuk = null;
                        $l->jam_pulang = null;
                        $others[] = $l;
                    }

                    // Gabungan aktivitas + izin disatukan lagi: satu kartu per
                    // guru, entri terbaru, maksimal 10.
                    $others = $this->unikkanKartuActivity($others);
                } else {
                    $others = $this->attendanceModel
                        ->select('absensi_harian.*', 'users.first_name', 'users.last_name', 'users.foto as user_foto', 'users.username', 'mg.nama_guru', 'mg.foto as guru_foto')
                        ->join('users', 'users.id', '=', 'absensi_harian.user_id')
                        ->leftJoin('master_guru as mg', function ($join) {
                            $join->on('mg.id_user', '=', 'users.id')->orOn('mg.id_guru', '=', 'absensi_harian.id_guru');
                        })
                        ->where('absensi_harian.tgl', date('Y-m-d'))
                        ->where('absensi_harian.user_id', '!=', $user->id)
                        ->orderBy('absensi_harian.updated_at', 'desc')
                        ->limit(10)
                        ->get();
                    $others = $this->unikkanKartuActivity($others);
                }
            }
        } catch (\Throwable $e) {
            $others = [];
        }

        $disciplineRanking = [];
        $lazyRanking = [];
        $monthStart = date('Y-m-01');
        $monthEnd = date('Y-m-01', strtotime('first day of next month'));
        try {
            if ($db && Schema::hasTable('absensi_harian') && Schema::hasTable('users') && Schema::hasTable('users_groups')) {
                $monthPrefix = date('Y-m');
                $monthStart = $monthPrefix.'-01';
                $monthEnd = date('Y-m-01', strtotime('first day of next month'));
                $hasTelatMenit = Schema::hasColumn('absensi_harian', 'telat_menit');
                $hasPulangCepat = Schema::hasColumn('absensi_harian', 'pulang_cepat_menit');
                $hasDatangAwal = Schema::hasColumn('absensi_harian', 'datang_awal_menit');
                $hasPulangAkhir = Schema::hasColumn('absensi_harian', 'pulang_akhir_menit');

                // Rumus skor kanonik ada di AttendancePolicy supaya angka di
                // presensi, ranking, dan poin_history guru tidak berbeda lagi.
                $scoreExpr = AttendancePolicy::sqlExprSkorHarian('a', [
                    'telat_menit' => $hasTelatMenit,
                    'pulang_cepat_menit' => $hasPulangCepat,
                    'datang_awal_menit' => $hasDatangAwal,
                    'pulang_akhir_menit' => $hasPulangAkhir,
                ]);

                $builder = $db->table('absensi_harian as a')
                    ->select('a.user_id', 'u.first_name', 'u.last_name', 'u.username', 'u.foto as user_foto', 'mg.nama_guru', 'mg.foto as guru_foto')
                    ->selectRaw(AttendancePolicy::sqlTermHadir('a').' as total_hadir')
                    ->selectRaw("SUM(CASE WHEN a.status_masuk = 'ONTIME' OR a.status_masuk LIKE 'DINAS%' THEN 1 ELSE 0 END) as ontime")
                    ->selectRaw("SUM(CASE WHEN a.status_masuk = 'LATE' AND a.status_masuk NOT LIKE 'DINAS%' THEN 1 ELSE 0 END) as late")
                    ->selectRaw($hasTelatMenit ? "COALESCE(SUM(CASE WHEN a.status_masuk LIKE 'DINAS%' THEN 0 ELSE a.telat_menit END), 0) as total_telat_menit" : '0 as total_telat_menit')
                    ->selectRaw($hasDatangAwal ? 'COALESCE(SUM(a.datang_awal_menit), 0) as total_datang_awal' : '0 as total_datang_awal')
                    ->selectRaw($hasPulangAkhir ? 'COALESCE(SUM(a.pulang_akhir_menit), 0) as total_pulang_akhir' : '0 as total_pulang_akhir')
                    ->selectRaw("SUM(COALESCE(CASE WHEN a.status_masuk LIKE 'DINAS%' OR a.status_pulang LIKE 'DINAS%' THEN 0 ELSE a.denda END, 0)) as total_denda")
                    ->selectRaw("$scoreExpr as score", [AttendancePolicy::hariIniWita()])
                    ->join('users as u', 'u.id', '=', 'a.user_id')
                    ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                    ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
                    ->where('ug.group_id', 2)
                    // Kecualikan akun yang juga terdaftar sebagai siswa (cegah siswa nyasar ke ranking guru)
                    ->whereRaw('u.id NOT IN (SELECT user_id FROM users_groups WHERE group_id = 3)')
                    ->where('u.active', 1)
                    ->where('a.tgl', '>=', $monthStart)
                    ->where('a.tgl', '<', $monthEnd)
                    ->groupBy('a.user_id', 'u.first_name', 'u.last_name', 'u.username', 'u.foto', 'mg.nama_guru', 'mg.foto');

                // 3 Guru Paling Disiplin (Top Skor)
                $disciplineRanking = (clone $builder)->orderBy('score', 'desc')->limit(3)->get()->all();

                // Kriteria Guru Perlu Perhatian: diutamakan jumlah alpha terbanyak, lalu jumlah terlambat terbanyak (ambil 3 teratas)
                try {
                    $candidates = $db->table('users as u')
                        ->select('u.id as user_id', 'u.first_name', 'u.last_name', 'u.username', 'u.foto as user_foto', 'mg.nama_guru', 'mg.foto as guru_foto')
                        ->selectRaw(AttendancePolicy::sqlTermHadir('a').' as total_hadir')
                        ->selectRaw("SUM(CASE WHEN a.status_masuk = 'ONTIME' OR a.status_masuk LIKE 'DINAS%' THEN 1 ELSE 0 END) as ontime")
                        ->selectRaw("SUM(CASE WHEN a.status_masuk = 'LATE' AND a.status_masuk NOT LIKE 'DINAS%' THEN 1 ELSE 0 END) as late")
                        ->selectRaw($hasTelatMenit ? "COALESCE(SUM(CASE WHEN a.status_masuk LIKE 'DINAS%' THEN 0 ELSE a.telat_menit END), 0) as total_telat_menit" : '0 as total_telat_menit')
                        ->selectRaw("SUM(COALESCE(CASE WHEN a.status_masuk LIKE 'DINAS%' OR a.status_pulang LIKE 'DINAS%' THEN 0 ELSE a.denda END, 0)) as total_denda")
                        ->selectRaw("COALESCE($scoreExpr, 0) as score")
                        ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                        ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
                        ->leftJoin('absensi_harian as a', function ($join) use ($monthStart, $monthEnd) {
                            $join->on('a.user_id', '=', 'u.id')->where('a.tgl', '>=', $monthStart)->where('a.tgl', '<', $monthEnd);
                        })
                        ->where('ug.group_id', 2)
                        // Kecualikan akun yang juga terdaftar sebagai siswa (cegah siswa nyasar ke ranking guru)
                        ->whereRaw('u.id NOT IN (SELECT user_id FROM users_groups WHERE group_id = 3)')
                        ->where('u.active', 1)
                        ->groupBy('u.id', 'u.first_name', 'u.last_name', 'u.username', 'u.foto', 'mg.nama_guru', 'mg.foto')
                        ->get()
                        ->all();

                    // Hitung alpha per kandidat menggunakan AttendancePenaltyService
                    $candIds = array_values(array_filter(array_map(static fn ($c) => static::intVal($c->user_id ?? 0), $candidates)));
                    $candAlphaMap = $this->getAlphaCountMapForUsersMonth($candIds, $monthPrefix, $db, $setting);
                    $alphaMapCache = $candAlphaMap;
                    foreach ($candidates as $c) {
                        $alpha = static::intVal($candAlphaMap[(int) ($c->user_id ?? 0)] ?? 0);
                        $c->alpha = $alpha;
                        $lateCount = static::intVal($c->late ?? 0);
                        $totalMenit = static::floatVal($c->total_telat_menit ?? 0);
                        $c->rata_telat = $lateCount > 0 ? ($totalMenit / $lateCount) : 0;
                    }

                    // Kandidat yang memiliki alpha > 0 atau terlambat > 0
                    $filtered = array_values(array_filter($candidates, static function ($c) {
                        return (static::intVal($c->alpha ?? 0) > 0) || (static::intVal($c->late ?? 0) > 0);
                    }));

                    // Urutan: 1. Jumlah alpha terbanyak, 2. Jumlah terlambat terbanyak, 3. Total menit telat terbanyak, 4. Total denda terbanyak
                    usort($filtered, static function ($a, $b) {
                        $cmpAlpha = (static::intVal($b->alpha ?? 0)) <=> (static::intVal($a->alpha ?? 0));
                        if ($cmpAlpha !== 0) {
                            return $cmpAlpha;
                        }

                        $cmpLate = (static::intVal($b->late ?? 0)) <=> (static::intVal($a->late ?? 0));
                        if ($cmpLate !== 0) {
                            return $cmpLate;
                        }

                        $cmpMenit = (static::floatVal($b->total_telat_menit ?? 0)) <=> (static::floatVal($a->total_telat_menit ?? 0));
                        if ($cmpMenit !== 0) {
                            return $cmpMenit;
                        }

                        return static::floatVal($b->total_denda ?? 0) <=> (static::floatVal($a->total_denda ?? 0));
                    });

                    $lazyRanking = array_slice($filtered, 0, 3);
                } catch (\Throwable $ex) {
                    $lazyRanking = [];
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Ranking Homepage] Error: '.$e->getMessage());
            $disciplineRanking = [];
            $lazyRanking = [];
        }

        try {
            $alphaFine = static::intVal($setting->denda_alpha_per_hari ?? 0);
            $allRankingUsers = array_merge($disciplineRanking, $lazyRanking);
            if ($db && ! empty($allRankingUsers)) {
                $userIds = array_map(static fn ($r) => static::intVal($r->user_id ?? 0), $allRankingUsers);
                $userIds = array_values(array_filter(array_unique($userIds)));
                // Peta alpha kandidat di atas SUDAH menghitung semua guru
                // aktif untuk bulan yang sama (monthPrefix = bulan ini) —
                // pakai ulang, hitung hanya ID yang belum ada di cache.
                if (isset($alphaMapCache)) {
                    $alphaMap = [];
                    $missing = [];
                    foreach ($userIds as $uid) {
                        if (array_key_exists($uid, $alphaMapCache)) {
                            $alphaMap[$uid] = $alphaMapCache[$uid];
                        } else {
                            $missing[] = $uid;
                        }
                    }
                    if ($missing !== []) {
                        $alphaMap += $this->getAlphaCountMapForUsersMonth($missing, date('Y-m'), $db, $setting);
                    }
                } else {
                    $alphaMap = $this->getAlphaCountMapForUsersMonth($userIds, date('Y-m'), $db, $setting);
                }

                $recordedAlphaDenda = [];
                $alphaRows = $db->table('absensi_harian')
                    ->select('user_id')->selectRaw('SUM(COALESCE(denda, 0)) as total_alpha_denda')
                    ->whereIn('user_id', $userIds)
                    ->where('tgl', '>=', $monthStart)
                    ->where('tgl', '<', $monthEnd)
                    ->whereIn('status_masuk', ['ALPHA', 'ALPA'])
                    ->groupBy('user_id')
                    ->get();
                foreach ($alphaRows as $ar) {
                    $recordedAlphaDenda[static::intVal($ar->user_id)] = static::floatVal($ar->total_alpha_denda);
                }

                foreach ($allRankingUsers as $r) {
                    $alphaCount = static::intVal($alphaMap[(int) ($r->user_id ?? 0)] ?? 0);
                    $r->alpha = $alphaCount;
                    $r->alpha_denda = $alphaCount * $alphaFine;
                    if ($alphaFine > 0) {
                        $unrecorded = max(0.0, ($alphaCount * $alphaFine) - ($recordedAlphaDenda[static::intVal($r->user_id ?? 0)] ?? 0.0));
                        $r->total_denda = static::floatVal($r->total_denda ?? 0) + $unrecorded;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        // Avatar leaderboard home tab memakai resolver yang sama dengan API
        // /presensi/ranking — keduanya kini dijamin mengarah ke file yang ada
        // atau avatar inisial lokal.
        foreach ([$disciplineRanking, $lazyRanking] as $barisRanking) {
            foreach ($barisRanking as $r) {
                $r->avatar = AvatarService::untukBaris($r);
            }
        }

        // Fetch Locations: Strong Fallback
        $locations = [];
        try {
            if ($db && Schema::hasTable('absensi_lokasi')) {
                $locationModel = new AttendanceLocationModel;
                $locations = $locationModel->newQuery()->get();

                if ($locations->isEmpty()) {
                    $locations = $db->table('absensi_lokasi')->get();
                }
            }
        } catch (\Throwable $e) {
            $locations = [];
        }

        // Jadwal Hari Ini — hanya pasangan kelas–mapel yang diampu guru ini.
        $jadwal = [];
        try {
            if ($db) {
                $guru = $db->table('master_guru')->where('id_user', $user->id)->first();
                $tp = $db->table('master_tp')->where('active', 1)->first();
                $smt = $db->table('master_smt')->where('active', 1)->first();
                if ($guru && $tp && $smt) {
                    $jadwalRows = (new ElearningModel)->getJadwalKbmGuruHariIni(
                        static::intVal($guru->id_guru),
                        (int) date('N'),
                        static::intVal($tp->id_tp),
                        static::intVal($smt->id_smt)
                    );

                    // Status jurnal per slot untuk menandai sesi yang sudah
                    // diisi, sehingga guru tahu sisa sesi sebelum absen pulang.
                    // Ikut aturan gerbang pulang: pada mode ketat sesi yang
                    // jurnalnya belum disetujui piket ditandai menunggu.
                    $statusJurnal = [];
                    try {
                        foreach ((new JurnalGuruModel)->getStatusJurnalHarian(
                            static::intVal($guru->id_guru),
                            static::intVal($tp->id_tp),
                            static::intVal($smt->id_smt),
                            (int) date('N'),
                            date('Y-m-d'),
                            WajibJurnalPulangService::butuhValidasi($setting)
                        ) as $row) {
                            $statusJurnal[static::intVal($row['slot']->id_jadwal)] = $row;
                        }
                    } catch (\Throwable $e) {
                        $statusJurnal = [];
                    }

                    foreach ($jadwalRows as $j) {
                        $status = $statusJurnal[static::intVal($j->id_jadwal)] ?? null;
                        $jadwal[] = [
                            'id_jadwal' => static::intVal($j->id_jadwal),
                            'id_kelas' => static::intVal($j->id_kelas),
                            'id_mapel' => static::intVal($j->id_mapel),
                            'jam_ke' => static::strVal($j->jam_ke ?? ''),
                            'nama_kelas' => $j->nama_kelas,
                            'nama_mapel' => $j->nama_mapel,
                            'dari' => substr(static::strVal($j->dari), 0, 5),
                            'sampai' => substr(static::strVal($j->sampai), 0, 5),
                            'sudah_dijurnal' => (bool) ($status['sudah_dijurnal'] ?? false),
                            'menunggu_validasi' => (bool) ($status['menunggu_validasi'] ?? false),
                            'validasi_status' => static::strVal($status['validasi_status'] ?? ''),
                            'id_jurnal' => static::intVal($status['id_jurnal'] ?? 0),
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            $jadwal = [];
        }

        // Upcoming Events
        $upcomingEvents = [];
        try {
            if ($db && Schema::hasTable('kalender_akademik')) {
                $upcomingEvents = $db->table('kalender_akademik')
                    ->where('tgl_mulai', '>=', date('Y-m-d'))
                    ->orderBy('tgl_mulai', 'asc')
                    ->limit(3)
                    ->get();
            }
        } catch (\Throwable $e) {
            $upcomingEvents = [];
        }

        // Jam kerja efektif hari ini (shift → jadwal harian → setting) untuk card Jam Kerja.
        $jamKerja = [
            'masuk' => substr(static::strVal($setting->jam_masuk ?? '07:00:00'), 0, 5),
            'pulang' => substr(static::strVal($setting->jam_pulang ?? '15:00:00'), 0, 5),
        ];
        try {
            if ($db) {
                $dayIso = (int) date('N');
                $jadwalHarian = Schema::hasTable('absensi_jadwal_kerja')
                    ? $db->table('absensi_jadwal_kerja')->where('hari', $dayIso)->first()
                    : null;
                $shiftModel = new ShiftModel;
                $schedHariIni = $shiftModel->getScheduleForUser(static::intVal($user->id), $dayIso, $jadwalHarian, $setting);
                if (! empty($schedHariIni['jam_masuk'])) {
                    $jamKerja['masuk'] = substr(static::strVal($schedHariIni['jam_masuk']), 0, 5);
                }
                if (! empty($schedHariIni['jam_pulang'])) {
                    $jamKerja['pulang'] = substr(static::strVal($schedHariIni['jam_pulang']), 0, 5);
                }
            }
        } catch (\Throwable $e) {
        }

        return view('members.guru.absen_mobile', [
            'setting' => $setting,
            'attendance' => $todayAttendance,
            'todayPermit' => $todayPermit,
            'user' => $user,
            'greeting' => $greetingMsg,
            'others' => $others,
            'disciplineRanking' => $disciplineRanking,
            'lazyRanking' => $lazyRanking,
            'is_holiday' => ! empty($holidayReason),
            'holiday_reason' => $holidayReason,
            'locations' => $locations,
            'jadwal' => $jadwal,
            'jamKerja' => $jamKerja,
            'upcomingEvents' => $upcomingEvents,
            'face_registered' => $faceRegistered,
        ]);
    }

    /**
     * Simpan foto selfie absen dengan nama file UNIK per user, slot & waktu
     * (masuk_{userId}_{Ymd_His}_{rand}.ext) sehingga URL foto tiap hari
     * berbeda — browser / Service Worker PWA tidak akan menyajikan foto
     * kemarin dari cache. Berkas lama dibersihkan otomatis (>30 hari)
     * saat upload baru + job bulanan PresensiAdmin.
     */
    private function saveAbsenPhoto(string $base64, int $userId, string $slot): ?string
    {
        $slot = ($slot === 'pulang') ? 'pulang' : 'masuk';
        if (preg_match('/^data:image\/(\w+);base64,/', $base64, $type)) {
            $base64 = substr(static::strVal($base64), strpos($base64, ',') + 1);
            $type = strtolower(static::strVal($type[1]));
            if (! in_array($type, ['jpg', 'jpeg', 'gif', 'png'], true)) {
                return null;
            }
            $decoded = base64_decode($base64, true);
            if ($decoded === false) {
                return null;
            }
            if (strlen(static::strVal($decoded)) > 2 * 1024 * 1024) {
                return null;
            }
            $folder = 'uploads/absen';
            $folderPath = public_path().'/'.$folder;
            if (! is_dir($folderPath)) {
                mkdir($folderPath, 0755, true);
            }

            // --- Resize + kompres (max 800px, quality 70%) ---
            $img = @imagecreatefromstring($decoded);
            if ($img !== false) {
                $w = imagesx($img);
                $h = imagesy($img);
                $max = 800;
                if ($w > $max || $h > $max) {
                    $ratio = min($max / $w, $max / $h);
                    $nw = (int) ($w * $ratio);
                    $nh = (int) ($h * $ratio);
                    $thumb = imagecreatetruecolor(max(1, $nw), max(1, $nh));
                    imagecopyresampled($thumb, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                    imagedestroy($img);
                    $img = $thumb;
                }
                ob_start();
                imagejpeg($img, null, 70);
                $decoded = ob_get_clean();
                imagedestroy($img);
                $type = 'jpg'; // hasil selalu jpg
            }
            // --------------------------------------------------

            try {
                $rand = bin2hex(random_bytes(3));
            } catch (\Throwable $e) {
                $rand = uniqid();
            }
            $fileName = $slot.'_'.$userId.'_'.date('Ymd_His').'_'.$rand.'.'.$type;
            $filePath = $folderPath.'/'.$fileName;
            if (file_put_contents($filePath, $decoded, LOCK_EX) === false) {
                return null;
            }

            // Auto-hapus file user ini > 30 hari
            $cutoff = time() - (30 * 86400);
            foreach ((glob($folderPath.'/'.$slot.'_'.$userId.'_*.*') ?: []) as $old) {
                if (is_file($old) && filemtime($old) < $cutoff) {
                    @unlink($old);
                }
            }

            return $folder.'/'.$fileName;
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $userIds
     * @return array<int, int>
     */
    private function getAlphaCountMapForUsersMonth(array $userIds, string $monthPrefix, Connection $db, ?object $setting): array
    {
        if (empty($userIds)) {
            return [];
        }
        if (! preg_match('/^\d{4}-\d{2}$/', $monthPrefix)) {
            $monthPrefix = date('Y-m');
        }

        $startDate = $monthPrefix.'-01';
        $endDate = date('Y-m-t', (strtotime(static::strVal($startDate)) ?: time()));

        try {
            $penaltyService = new AttendancePenaltyService;
            $absenSetting = Schema::hasTable('absensi_setting') ? $db->table('absensi_setting')->orderBy('id', 'asc')->first() : $setting;
            $summary = $penaltyService->calculateAllUsersPeriodAlphaSummary($startDate, $endDate, $absenSetting);

            $alphaMap = [];
            foreach ($userIds as $uid) {
                $alphaMap[static::intVal($uid)] = static::intVal($summary[static::intVal($uid)]['count'] ?? 0);
            }

            return $alphaMap;
        } catch (\Throwable $e) {
            Log::error('[getAlphaCountMapForUsersMonth] '.$e->getMessage());
            $alphaMap = [];
            foreach ($userIds as $uid) {
                $alphaMap[static::intVal($uid)] = 0;
            }

            return $alphaMap;
        }
    }

    private function enableHotspotUser(int $userId): void
    {
        try {
            $setting = (new DashboardModel)->getSettingRow();

            if (empty($setting->mikrotik_host) || empty($setting->mikrotik_user)) {
                return;
            }

            // Get User Identify (Username)
            $db = DB::connection();
            $user = $db->table('users')->select('username')->where('id', $userId)->first();

            if (! $user || empty($user->username)) {
                return;
            }

            $router = new RouterosAPI;
            $router->debug = false;

            if ($router->connect($setting->mikrotik_host, $setting->mikrotik_user, $setting->mikrotik_pass, (int) ($setting->mikrotik_port ?? 8728))) {

                // 1. Find the Hotspot User ID by name
                $router->write('/ip/hotspot/user/print', false);
                $router->write('?name='.$user->username);
                $hotspotUser = $router->read();

                if (! empty($hotspotUser) && isset($hotspotUser[0]['.id'])) {
                    // 2. Enable the User
                    $router->write('/ip/hotspot/user/enable', false);
                    $router->write('=.id='.$hotspotUser[0]['.id']);
                    $router->read();
                    // Log::info('MikroTik Hotspot Enabled for: ' . $user->username);
                }

                $router->disconnect();
            }
        } catch (\Exception $e) {
            Log::error('MikroTik Hook Failed: '.$e->getMessage());
        }
    }

    /**
     * Hitung alpha bulan berjalan untuk ambang peringatan — memakai sumber yang sama
     * dengan penerbitan surat teguran (calculateTeacherMonthlyAlpha: hormati hari ini
     * yang belum selesai & tanggal masuk guru), agar warning konsisten dengan SP terbit.
     */
    private function countAlphaCurrentMonth(int $userId): int
    {
        try {
            $penaltyService = new AttendancePenaltyService;

            return (int) $penaltyService->calculateTeacherMonthlyAlpha(
                static::intVal($userId),
                (int) date('m'),
                (int) date('Y')
            );
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function euclideanDistance(array $a, array $b): float
    {
        $sum = 0;
        for ($i = 0; $i < 128; $i++) {
            $diff = ($a[$i] ?? 0) - ($b[$i] ?? 0);
            $sum += $diff * $diff;
        }

        return sqrt($sum);
    }

    private function calculateSimilarity(float $distance): float
    {
        // Distance 0.0 -> 100%, Distance 0.50 -> 88%, Distance 0.72 -> 68%, Distance >= 1.1 -> 0%
        if ($distance <= 0.50) {
            return round(100 - ($distance / 0.50) * 12, 1);
        } elseif ($distance <= 0.72) {
            return round(88 - (($distance - 0.50) / 0.22) * 20, 1);
        } else {
            return max(0, round(68 - (($distance - 0.72) / 0.38) * 68, 1));
        }
    }

    // ── Preferensi Notifikasi Personal Guru ──────────────────────────
}

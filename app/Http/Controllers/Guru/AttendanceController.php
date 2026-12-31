<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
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
    use Concerns\AttendanceCheckInHelpers;
    use Concerns\AttendanceMobileHelpers;
    use Concerns\AttendanceSettingsHelper;
    use Concerns\CheckoutHelpers;
    use Concerns\GeoPresensiHelpers;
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
    // ── Preferensi Notifikasi Personal Guru ──────────────────────────
}

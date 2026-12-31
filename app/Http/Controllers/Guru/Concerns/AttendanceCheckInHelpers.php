<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Jobs\NotifyLateCheckinJob;
use App\Models\AuditLogModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendanceRecorder;
use App\Services\FaceDescriptorService;
use App\Services\GuruTerawalService;
use App\Services\NotificationService;
use App\Support\Geo;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper check-in guru: absensi masuk, verifikasi wajah, dan utilitas pencocokan.
 */
trait AttendanceCheckInHelpers
{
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
}

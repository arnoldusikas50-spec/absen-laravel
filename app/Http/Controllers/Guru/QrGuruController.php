<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\AttendanceSettingsHelper;
use App\Http\Controllers\Guru\Concerns\CheckoutHelpers;
use App\Http\Controllers\Guru\Concerns\GeoPresensiHelpers;
use App\Http\Controllers\Guru\Concerns\PatchAbsensiGuruTables;
use App\Http\Controllers\Guru\Concerns\ResolveIdGuruHelper;
use App\Jobs\NotifyLateCheckinJob;
use App\Libraries\QrToken;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendanceRecorder;
use App\Services\GuruTerawalService;
use App\Services\WajibJurnalPulangService;
use App\Services\WajibPiketPulangService;
use App\Support\Geo;
use App\Support\SchemaForge;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk presensi masuk/pulang via QR acara.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class QrGuruController extends BaseController
{
    use AttendancePenaltyHelpers;
    use AttendanceSettingsHelper;
    use CheckoutHelpers;
    use GeoPresensiHelpers;
    use PatchAbsensiGuruTables;
    use ResolveIdGuruHelper;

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

    /**
     * QR Code Check-in for Events/Meetings
     */
    public function qrCheckin(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        // Rate limit seperti check-in/out: cegah brute-force token & spam scan

        $qrKey = 'qr_checkin_'.md5($this->request->ip().auth()->id());
        if ($this->throttleCheck($qrKey, 5, 60) === false) {
            return $this->respond(false, 'Terlalu banyak permintaan. Silakan tunggu 1 menit.', null, null, 429);
        }

        $token = $this->request->input('token');
        $lat = static::floatVal($this->request->input('lat'));
        $lng = static::floatVal($this->request->input('lng'));

        if (empty($token)) {
            return $this->respond(false, 'Token QR tidak valid');
        }

        // QR tidak boleh tanpa lokasi: cegah token diteruskan via screenshot/chat
        // lalu di-scan dari luar lokasi acara.
        if (! $this->isValidCoordinate($lat, $lng)) {
            return $this->respond(false, 'Lokasi wajib diaktifkan untuk scan QR');
        }
        // Akurasi wajib dikirim klien; 0/hilang = sinyal mock atau GPS mati.
        // Dulu: (float) null → 0.0 → selalu ditolak sebagai mock bahkan saat sah.
        $qrAccuracyRaw = $this->request->input('accuracy');
        if ($qrAccuracyRaw === null || $qrAccuracyRaw === '') {
            return $this->respond(false, 'Data akurasi GPS tidak terbaca. Aktifkan GPS presisi tinggi lalu coba lagi.');
        }
        $qrAccuracy = static::floatVal($qrAccuracyRaw);
        $mockCheck = $this->detectMockLocation($lat, $lng, $qrAccuracy);
        if ($mockCheck['strong']) {
            return $this->respond(false, 'Terdeteksi lokasi palsu (mock location). Matikan aplikasi Fake GPS dan coba lagi.', null, null, 400);
        }

        $db = DB::connection();
        if (! Schema::hasTable('absensi_qr')) {
            return $this->respond(false, 'Fitur QR belum diaktifkan');
        }
        $this->patchAbsensiQrLogJenis($db);

        // Resolve event: token rotating (window ±1 interval) atau static.
        // Token rotating kedaluwarsa tiap 30–120 detik → screenshot/chat basi.
        $qr = QrToken::findEvent($db, static::strVal($token), date('Y-m-d'));

        if (! $qr) {
            return $this->respond(false, 'QR Code tidak valid, kedaluwarsa, atau sudah tidak aktif');
        }

        $now = date('H:i:s');
        if ($now < $qr->jam_mulai || $now > $qr->jam_selesai) {
            return $this->respond(false, "Waktu absen: {$qr->jam_mulai} - {$qr->jam_selesai}");
        }

        $userId = auth()->id();
        $scanBuilder = $db->table('absensi_qr_log')
            ->where('qr_id', $qr->id)
            ->where('user_id', $userId);
        if (Schema::hasColumn('absensi_qr_log', 'jenis')) {
            $scanBuilder->where('jenis', 'masuk');
        }
        $alreadyScanned = $scanBuilder->count();

        if ($alreadyScanned > 0) {
            return $this->respond(false, 'Anda sudah absen untuk acara ini');
        }

        // Kebijakan QR: tanpa pencocokan wajah. Pengaman tetap token berotasi,
        // sesi login, geofence, dan satu scan per event.
        $idGuru = $this->resolveIdGuru(static::intVal($userId));
        try {
            $logData = [
                'qr_id' => $qr->id,
                'user_id' => $userId,
                'id_guru' => $idGuru ?: 0,
                'scanned_at' => date('Y-m-d H:i:s'),
                'lat' => $lat ?: null,
                'lng' => $lng ?: null,
                'created_at' => date('Y-m-d H:i:s'),
            ];
            if (Schema::hasColumn('absensi_qr_log', 'jenis')) {
                $logData['jenis'] = 'masuk';
            }
            $db->table('absensi_qr_log')->insert($logData);
        } catch (\Throwable $e) {
            // UNIQUE(qr_id, user_id, jenis): scan ganda paralel tetap satu baris
            if ($this->isDuplicateKeyError($e)) {
                return $this->respond(false, 'Anda sudah absen untuk acara ini');
            }
            throw $e;
        }

        // Jembatani scan QR menjadi absen masuk harian (agar tercatat di
        // rekap, denda & poin — bukan sekadar log acara).
        $bridge = $this->bridgeQrCheckinToHarian(
            static::intVal($userId), static::intVal($idGuru), $lat, $lng, $qrAccuracy, $qr,
            static::intVal($mockCheck['is_mock'])
        );

        $msg = "Absen {$qr->nama_acara} berhasil";
        $data = ['qr_event' => $qr->nama_acara];
        if (! empty($bridge['bridged'])) {
            $msg .= $bridge['status_masuk'] === 'LATE'
                ? " + tercatat absen masuk (Terlambat {$bridge['telat_menit']} mnt)"
                : ' + tercatat absen masuk (Tepat Waktu)';
            $data['status_masuk'] = $bridge['status_masuk'];
            $data['telat_menit'] = static::intVal($bridge['telat_menit']);
            // Notifikasi keterlambatan via QR (best-effort)
            if ($bridge['status_masuk'] === 'LATE') {
                try {
                    $guruQr = $db->table('master_guru')->select('nama_guru')->where('id_user', $userId)->first();
                    $namaQr = $guruQr->nama_guru ?? ('User '.$userId);
                    NotifyLateCheckinJob::send(
                        $namaQr,
                        date('H:i'),
                        static::intVal($bridge['telat_menit']),
                        $userId === null ? null : static::intVal($userId)
                    );
                } catch (\Throwable $e) {
                    Log::error('Notifikasi telat QR gagal: '.$e->getMessage());
                }
            }
        } elseif (! empty($bridge['reason'])) {
            $data['harian_note'] = $bridge['reason'];
        }

        return $this->respond(true, $msg, $data);
    }

    /**
     * QR check-out: scan event yang sama dipakai untuk absen pulang.
     *
     * Gerbang sama dengan checkOut face kecuali kamera/verifikasi wajah:
     * jam pulang efektif, wajib jurnal, geofence, serta perhitungan
     * status/poin/denda. Absen QR tidak meminta foto sama sekali.
     */
    public function qrCheckout(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $qrKey = 'qr_checkout_'.md5($this->request->ip().auth()->id());
        if ($this->throttleCheck($qrKey, 5, 60) === false) {
            return $this->respond(false, 'Terlalu banyak permintaan. Silakan tunggu 1 menit.', null, null, 429);
        }

        $token = static::strVal($this->request->input('token') ?? '');
        $lat = static::floatVal($this->request->input('lat'));
        $lng = static::floatVal($this->request->input('lng'));

        if ($token === '') {
            return $this->respond(false, 'Token QR tidak valid');
        }
        if (! $this->isValidCoordinate($lat, $lng)) {
            return $this->respond(false, 'Lokasi wajib diaktifkan untuk scan QR');
        }
        $qrAccuracyRaw = $this->request->input('accuracy');
        if ($qrAccuracyRaw === null || $qrAccuracyRaw === '') {
            return $this->respond(false, 'Data akurasi GPS tidak terbaca. Aktifkan GPS presisi tinggi lalu coba lagi.');
        }
        $accuracy = static::floatVal($qrAccuracyRaw);
        if ($accuracy < 0) {
            return $this->respond(false, 'Akurasi GPS tidak valid');
        }
        if ($accuracy > 1000) {
            return $this->respond(false, 'Akurasi GPS terlalu rendah. Nyalakan GPS dan coba lagi.');
        }
        $mockCheck = $this->detectMockLocation($lat, $lng, $accuracy);
        if ($mockCheck['strong']) {
            return $this->respond(false, 'Terdeteksi lokasi palsu (mock location). Matikan aplikasi Fake GPS dan coba lagi.', null, null, 400);
        }
        $isMockLocation = static::intVal($mockCheck['is_mock']);
        $mockWarning = $isMockLocation ? ' ⚠️ Akurasi GPS rendah, data tercatat untuk verifikasi.' : '';

        $db = DB::connection();
        if (! Schema::hasTable('absensi_qr')) {
            return $this->respond(false, 'Fitur QR belum diaktifkan');
        }
        $this->patchAbsensiQrLogJenis($db);

        $qr = QrToken::findEvent($db, static::strVal($token), date('Y-m-d'));
        if (! $qr) {
            return $this->respond(false, 'QR Code tidak valid, kedaluwarsa, atau sudah tidak aktif');
        }

        $now = date('H:i:s');
        if ($now < $qr->jam_mulai || $now > $qr->jam_selesai) {
            return $this->respond(false, "Waktu absen: {$qr->jam_mulai} - {$qr->jam_selesai}");
        }

        $userId = (int) auth()->id();
        $idGuru = $this->resolveIdGuru($userId);
        $checkOutDate = date('Y-m-d');
        $recordedTime = date('Y-m-d H:i:s');

        $todayAttendance = $this->attendanceModel
            ->where('user_id', $userId)
            ->where('tgl', $checkOutDate)
            ->first();

        if (! $todayAttendance) {
            return $this->respond(false, 'Anda belum absen masuk pada tanggal '.$checkOutDate);
        }
        if (empty($todayAttendance->jam_masuk)) {
            return $this->respond(false, 'Anda belum absen masuk pada tanggal '.$checkOutDate
                .'. Absen pulang hanya bisa dilakukan setelah absen masuk tercatat.');
        }
        if ($todayAttendance->jam_pulang) {
            return $this->respond(false, 'Anda sudah absen pulang');
        }

        $isWfh = static::intVal($todayAttendance->is_wfh ?? 0) === 1;
        $setting = $this->settingModel->first();
        if (! $setting) {
            $setting = $this->getDefaultSettings();
        }

        // Status dinas hanya mengikuti record check-in (client tidak bisa menaikkannya).
        $isDinas = WajibJurnalPulangService::isStatusDinas($todayAttendance->status_masuk ?? '');

        // Kebijakan QR: tanpa kamera, foto, atau verifikasi wajah. Pengaman
        // tetap token, sesi login, jam pulang, jurnal, dan geofence.

        // Izin pulang awal: sama dengan checkOut — flag eksplisit + alasan.
        $isEarly = ($this->request->input('izin_pulang_awal') === '1')
            || ($this->request->input('is_dinas') === '2');
        $keterangan = trim(static::strVal($this->request->input('keterangan') ?? ''));
        if ($isEarly && $keterangan === '') {
            return $this->respond(false, 'Pulang awal wajib mengisi alasan pada kolom keterangan.');
        }

        $dayOfWeek = (int) date('N', (strtotime(static::strVal($checkOutDate)) ?: time()));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }

        if ($isWfh) {
            $jamPulangLimit = ($setting->wfh_selesai ?? '16:00:00');
        } else {
            $shiftModel = new ShiftModel;
            $workSchedule = $shiftModel->getScheduleForUser($userId, $dayOfWeek, $jadwal, $setting);
            $jamPulangLimit = $workSchedule['jam_pulang'];
        }

        if (! $isDinas && ! $isWfh && ! $isEarly && $now < $jamPulangLimit) {
            return $this->respond(false, "Belum waktunya pulang. Jadwal: $jamPulangLimit");
        }

        if (! $isDinas) {
            $sesiKurang = $this->getSessionsBlockingCheckout(
                $idGuru,
                $checkOutDate,
                $dayOfWeek,
                $now,
                $setting
            );
            if (! empty($sesiKurang)) {
                $gate = $this->formatBlockingSessions($sesiKurang, $setting, $checkOutDate);

                return $this->respond(false, $gate['message'], $gate['data']);
            }

            $piketGate = WajibPiketPulangService::gate(
                $idGuru,
                $checkOutDate,
                $setting
            );
            if ($piketGate !== null && $piketGate['blocked']) {
                return $this->respond(false, $piketGate['message'], $piketGate['data']);
            }
        }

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

        // Absen QR murni token + GPS: tanpa kamera, foto, atau pencocokan
        // wajah. Seluruh verifikasi biometrik hanya untuk jalur Face ID.
        $checkoutResult = $this->storeCheckout(
            $userId,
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
            null,
            $accuracy,
            $isMockLocation,
            $keterangan !== '' ? $keterangan : null,
            $setting,
            $isDinas ? 'Absen Pulang QR (Dinas)' : ($isWfh ? 'Absen Pulang QR (WFH)' : 'Absen Pulang QR'),
            $isEarly
        );

        if (! $checkoutResult['ok']) {
            return $this->respond(false, $checkoutResult['message']);
        }

        $this->notifyEarlyCheckoutDenda(
            $userId,
            (int) ($idGuru ?: ($todayAttendance->id_guru ?? 0)),
            $isDinas,
            $isWfh,
            static::strVal($checkoutResult['status_pulang']),
            static::intVal($checkoutResult['pulang_cepat_menit']),
            static::floatVal($checkoutResult['total_denda']),
            static::floatVal($checkoutResult['existing_denda'])
        );

        // Log scan pulang bersifat best-effort: absen harian sudah tercatat.
        try {
            $logData = [
                'qr_id' => $qr->id,
                'user_id' => $userId,
                'id_guru' => $idGuru ?: 0,
                'scanned_at' => date('Y-m-d H:i:s'),
                'lat' => $lat ?: null,
                'lng' => $lng ?: null,
                'created_at' => date('Y-m-d H:i:s'),
            ];
            if (Schema::hasColumn('absensi_qr_log', 'jenis')) {
                $logData['jenis'] = 'pulang';
            }
            $db->table('absensi_qr_log')->insert($logData);
        } catch (\Throwable $e) {
            Log::error('[qrCheckout] gagal mencatat log QR pulang: '.$e->getMessage());
        }

        $msg = 'Absen Pulang via QR berhasil: '.($qr->nama_acara ?? 'acara');
        if ($isWfh) {
            $msg = 'Absen Pulang WFH via QR berhasil: '.($qr->nama_acara ?? 'acara');
        }
        $msg .= $mockWarning;
        $izinPulangPendingQr = ! empty($checkoutResult['izin_pulang_pending']);
        if (! $isWfh && ! $izinPulangPendingQr && ($checkoutResult['status_pulang'] === 'EARLY' || static::intVal($checkoutResult['pulang_cepat_menit']) > 0)) {
            $msg .= "\n\n".$this->getRandomMotivation();
        }
        if ($izinPulangPendingQr) {
            $msg .= "\n\nIzin pulang awal (sakit/berhalangan) tercatat dan menunggu verifikasi admin.";
        }

        return $this->respond(true, $msg, [
            'qr_event' => $qr->nama_acara ?? '',
            'status_pulang' => $checkoutResult['status_pulang'],
            'pulang_cepat_menit' => static::intVal($checkoutResult['pulang_cepat_menit']),
            'izin_pulang_pending' => $izinPulangPendingQr,
        ]);
    }

    /**
     * Pastikan absensi_qr_log punya kolom jenis dan unique (qr_id,user_id,jenis).
     * Idempoten; menjadi jaring pengaman bila migrasi belum dijalankan.
     */
    private function patchAbsensiQrLogJenis(Connection $db): void
    {
        static $done = false;
        if ($done || ! Schema::hasTable('absensi_qr_log')) {
            return;
        }

        try {
            if (! Schema::hasColumn('absensi_qr_log', 'jenis')) {
                (new SchemaForge)->addColumn('absensi_qr_log', [
                    'jenis' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'masuk', 'null' => false],
                ]);
            }
            if (! Schema::hasColumn('absensi_qr_log', 'jenis')) {
                return;
            }

            $target = ['jenis', 'qr_id', 'user_id'];
            sort($target);
            $hasTarget = false;
            $indexes = [];
            foreach ($db->select('SHOW INDEX FROM `absensi_qr_log`') as $row) {
                if ((int) ($row->Non_unique ?? 1) !== 0) {
                    continue;
                }
                $indexes[$row->Key_name][static::intVal($row->Seq_in_index)] = $row->Column_name;
            }
            foreach ($indexes as $name => $cols) {
                ksort($cols);
                $sorted = array_values($cols);
                sort($sorted);
                if ($sorted === $target) {
                    $hasTarget = true;
                } elseif ($sorted === ['qr_id', 'user_id']) {
                    $db->select('ALTER TABLE `absensi_qr_log` DROP INDEX `'.str_replace('`', '``', $name).'`');
                }
            }
            if (! $hasTarget) {
                $db->select('ALTER TABLE `absensi_qr_log` ADD UNIQUE KEY `uq_qr_user_jenis` (`qr_id`, `user_id`, `jenis`)');
            }
            $done = true;
        } catch (\Throwable $e) {
            Log::error('[patchAbsensiQrLogJenis] '.$e->getMessage());
        }
    }

    /**
     * Jembatani scan QR menjadi absen masuk harian.
     *
     * Aturan sama dengan check-in face reguler (jadwal shift, ONTIME/LATE,
     * denda progresif + cap bulanan, geofence, hari libur, sinkron poin).
     * WFH/Dinas tidak berlaku untuk jalur QR.
     *
     * Return: ['bridged'=>bool, 'status_masuk'=>?, 'telat_menit'=>?, 'reason'=>?]
     * 'reason' adalah pesan ramah untuk UI bila harian tidak ikut tercatat
     * (scan acara QR tetap sah).
     *
     * @return array{bridged: bool, status_masuk: string|null, telat_menit: int|null, reason: string|null}
     */
    private function bridgeQrCheckinToHarian(
        int $userId, int $idGuru, float $lat, float $lng,
        float $accuracy, \stdClass $qr, int $isMock = 0
    ): array {
        try {
            $db = DB::connection();
            $this->patchAbsensiHarianTable();
            $setting = $this->settingModel->first();

            $today = date('Y-m-d');
            $now = date('H:i:s');
            $recordedTime = date('Y-m-d H:i:s');

            // Sudah absen masuk hari ini (mis. via face) → cukup catat acara.
            if ($this->attendanceModel->where('user_id', $userId)->where('tgl', $today)->first()) {
                return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Absen masuk hari ini sudah tercatat sebelumnya.'];
            }

            // Hari libur → acara tercatat, harian tidak.
            if ($this->checkIsHoliday($today)) {
                return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Hari libur: hanya tercatat sebagai peserta acara.'];
            }

            // Jendela absen masuk: jadwal shift → harian → setting (buka 1 jam
            // sebelum, tutup 3 jam sesudah — sama seperti check-in face).
            $dayOfWeek = date('N', (strtotime(static::strVal($today)) ?: time()));
            $jadwal = null;
            if (Schema::hasTable('absensi_jadwal_kerja')) {
                $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
            }
            $shiftModel = new ShiftModel;
            $workSchedule = $shiftModel->getScheduleForUser($userId, static::intVal($dayOfWeek), $jadwal, $setting);
            $jamMasukLimit = $workSchedule['jam_masuk'];
            $waktuBukaMasuk = date('H:i:s', strtotime(static::strVal($jamMasukLimit)) - (1 * 3600));
            $waktuTutupMasuk = date('H:i:s', strtotime(static::strVal($jamMasukLimit)) + (3 * 3600));
            if ($now < $waktuBukaMasuk || $now > $waktuTutupMasuk) {
                return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Di luar jam absen masuk. Hanya tercatat sebagai peserta acara.'];
            }

            // Geofence kantor (wajib — QR tanpa geofence = celah titip scan).
            $locationRows = [];
            try {
                $locationRows = $db->table('absensi_lokasi')->get();
            } catch (\Throwable $ex) {
            }
            if (count($locationRows) === 0) {
                return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Titik lokasi kantor belum dikonfigurasi. Hanya tercatat sebagai peserta acara.'];
            }
            $validDistance = null;
            $lokasiId = null;
            foreach ($locationRows as $loc) {
                $dist = Geo::distanceMeter($lat, $lng, static::floatVal($loc->lat), static::floatVal($loc->lng));
                $radius = (float) (! empty($loc->radius_meter) ? $loc->radius_meter : ($setting->radius_meter ?? 100));
                if (Geo::effectiveDistanceMeter($dist, $accuracy) <= $radius) {
                    $validDistance = $dist;
                    $lokasiId = $loc->id;
                    break;
                }
            }
            if ($validDistance === null) {
                return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Di luar area absensi. Hanya tercatat sebagai peserta acara.'];
            }

            // ONTIME / LATE + denda progresif lewat AttendanceRecorder
            // (rumus yang sama dengan check-in wajah dan NFC).
            $graceMins = (int) ($workSchedule['grace_menit'] ?? ($setting->grace_period ?? 15));
            $computedIn = (new AttendanceRecorder)->computeCheckin($userId, $today, $recordedTime, $setting, [
                'jam_masuk' => $jamMasukLimit,
                'grace_menit' => $graceMins,
            ]);
            $statusMasuk = $computedIn['status_masuk'];
            $telatMenit = $computedIn['telat_menit'];
            $datangAwalMenit = $computedIn['datang_awal_menit'];
            $points = $computedIn['points'];
            $denda = $computedIn['denda'];
            $keteranganDenda = $computedIn['keterangan_denda'];
            // Cap dihitung ulang DI DALAM transaksi (terkunci) tepat sebelum insert.

            $data = [
                'user_id' => $userId,
                'id_guru' => $idGuru ?: 0,
                'tgl' => $today,
                'jam_masuk' => $recordedTime,
                'lat_masuk' => $lat,
                'lng_masuk' => $lng,
                'lokasi_masuk_id' => $lokasiId,
                'jarak_masuk' => (int) round($validDistance),
                'foto_masuk' => null,
                'status_masuk' => $statusMasuk,
                'points' => $points,
                'denda' => $denda,
                'keterangan_denda' => $keteranganDenda,
                'keterangan' => 'Absen via QR: '.($qr->nama_acara ?? '-'),
            ];
            if (Schema::hasColumn('absensi_harian', 'telat_menit')) {
                $data['telat_menit'] = $telatMenit;
            }
            if (Schema::hasColumn('absensi_harian', 'datang_awal_menit')) {
                $data['datang_awal_menit'] = $datangAwalMenit;
            }
            $reqIp = $this->request->ip();
            $reqUa = (string) $this->request->userAgent();
            if (Schema::hasColumn('absensi_harian', 'ip_address')) {
                $data['ip_address'] = $reqIp;
            }
            if (Schema::hasColumn('absensi_harian', 'device_info')) {
                $data['device_info'] = $reqUa.' (QR Scan)';
            }
            if (Schema::hasColumn('absensi_harian', 'gps_accuracy')) {
                $data['gps_accuracy'] = $accuracy > 0 ? $accuracy : null;
            }
            if (Schema::hasColumn('absensi_harian', 'is_mock_location')) {
                $data['is_mock_location'] = $isMock;
            }

            DB::beginTransaction();
            // Cap denda dihitung di sini (terkunci FOR UPDATE) agar konsisten
            // dengan baris yang akan di-insert tepat di bawah.
            if ($denda > 0) {
                $penaltyService = new AttendancePenaltyService;
                $capped = $penaltyService->applyMonthlyCap($userId, $today, static::floatVal($denda), $setting, null, true);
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
                    return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Absen masuk hari ini sudah tercatat sebelumnya.'];
                }
                throw $e;
            }
            if (! $insertedId) {
                DB::rollBack();

                return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Gagal mencatat absen harian. Hanya tercatat sebagai peserta acara.'];
            }
            DB::commit();

            try {
                GuruTerawalService::afterCheckIn($today, $userId);
            } catch (\Throwable $e) {
                Log::error('Pengumuman guru terawal gagal: '.$e->getMessage());
            }

            // Sinkron poin (cermin checkIn).
            try {
                (new PoinHistoryModel)->syncAttendancePoint($insertedId);
            } catch (\Throwable $e) {
                Log::error('[bridgeQrCheckinToHarian] sync poin: '.$e->getMessage());
            }

            return ['bridged' => true, 'status_masuk' => $statusMasuk, 'telat_menit' => $telatMenit, 'reason' => null];
        } catch (\Throwable $e) {
            Log::error('[bridgeQrCheckinToHarian] '.$e->getMessage());

            return ['bridged' => false, 'status_masuk' => null, 'telat_menit' => null, 'reason' => 'Hanya tercatat sebagai peserta acara.'];
        }
    }

    /**
     * QR Page - Teacher scans this URL to check in or out for today.
     */
    public function qrPage(string $token): mixed
    {
        if (! auth()->check()) {
            return redirect()->to('auth');
        }
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth')->with('error', 'Halaman QR hanya untuk guru.');
        }

        $db = DB::connection();
        $qr = QrToken::findEvent($db, static::strVal($token), date('Y-m-d'));

        // Mode ditentukan dari absensi hari ini: belum masuk → check-in,
        // sudah masuk belum pulang → check-out, sudah lengkap → selesai.
        $userId = (int) auth()->id();
        $todayAttendance = null;
        if (Schema::hasTable('absensi_harian')) {
            try {
                $todayAttendance = $this->attendanceModel
                    ->where('user_id', $userId)
                    ->where('tgl', date('Y-m-d'))
                    ->first();
            } catch (\Throwable $e) {
                $todayAttendance = null;
            }
        }

        $mode = 'checkin';
        if ($todayAttendance) {
            if (! empty($todayAttendance->jam_pulang)) {
                $mode = 'done';
            } elseif (! empty($todayAttendance->jam_masuk)) {
                $mode = 'checkout';
            }
        }

        // Absen QR murni token + GPS: tanpa kamera, foto, atau verifikasi wajah.
        return view('members.guru.absen_qr', [
            'token' => $token,
            'qr' => $qr,
            'mode' => $mode,
            'today_attendance' => $todayAttendance,
        ]);
    }

    /**
     * Get Active QR Events for Today
     */
    public function getActiveQrEvents(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $db = DB::connection();
        if (! Schema::hasTable('absensi_qr')) {
            return $this->respond(true, '', []);
        }

        $events = $db->table('absensi_qr')
            ->where('active', 1)
            ->where('tanggal', date('Y-m-d'))
            ->orderBy('jam_mulai', 'asc')
            ->get();

        // Sertakan token kini per event (secret tidak ikut). Untuk rotating,
        // token berubah tiap interval — klien wajib refresh berkala.
        foreach ($events as $e) {
            $e->current_token = QrToken::displayToken($e);
            unset($e->secret);
        }

        return $this->respond(true, '', $events);
    }
}

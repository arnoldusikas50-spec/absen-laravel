<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\PatchAbsensiGuruTables;
use App\Http\Controllers\Guru\Concerns\ResolveIdGuruHelper;
use App\Models\AttendanceCorrectionModel;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Services\CutiKategoriService;
use App\Services\IzinKuotaService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Guru Controller untuk pengajuan izin, koreksi, dan daftar absensi guru yang login.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class IzinKoreksiController extends BaseController
{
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

    public function getWfhQuota(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = auth()->id();

        try {
            $db = DB::connection();
            $setting = $this->settingModel->first();

            $wfhEnabled = $setting && static::intVal($setting->wfh_enabled ?? 0) === 1;
            $maxWfh = (int) ($setting->wfh_max_per_bulan ?? 5);

            $wfhCount = 0;
            if ($wfhEnabled && Schema::hasTable('absensi_harian') && Schema::hasColumn('absensi_harian', 'is_wfh')) {
                $wfhCount = $db->table('absensi_harian')
                    ->where('user_id', $userId)
                    ->where('is_wfh', 1)
                    ->where('tgl', '>=', date('Y-m-01'))
                    ->where('tgl', '<', date('Y-m-01', strtotime('first day of next month')))
                    ->count();
            }

            // Check if already checked in today
            $today = date('Y-m-d');
            $todayRecord = $this->attendanceModel
                ->where('user_id', $userId)
                ->where('tgl', $today)
                ->first();
            $alreadyCheckedIn = ! empty($todayRecord);
            $todayIsWfh = $alreadyCheckedIn && static::intVal($todayRecord->is_wfh ?? 0) === 1;

            // Cek apakah sudah check-in dan bukan WFH — tidak bisa WFH lagi
            $alreadyCheckedInNonWfh = $alreadyCheckedIn && ! $todayIsWfh;

            return $this->respond(true, 'Kuota WFH', [
                'wfh_enabled' => $wfhEnabled,
                'wfh_count' => static::intVal($wfhCount),
                'wfh_max' => $maxWfh,
                'wfh_remaining' => max(0, $maxWfh - $wfhCount),
                'already_checked_in' => $alreadyCheckedIn,
                'today_is_wfh' => $todayIsWfh,
                'already_checked_in_non_wfh' => $alreadyCheckedInNonWfh,
            ]);
        } catch (\Throwable $e) {
            Log::error('Gagal mendapatkan kuota WFH: '.$e->getMessage());

            return $this->respond(false, 'Gagal mendapatkan kuota WFH', null, null, 500);
        }
    }

    /**
     * Ajukan izin/cuti
     */
    public function leaveRequest(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = auth()->id();

        // Check pending requests - maksimal 3 pending.
        // Bentuk angka legacy ikut dihitung supaya pengajuan lama tidak
        // lolos dari pembatas tiga ini di instalasi yang statusnya belum
        // dinormalisasi.
        $pendingCount = $this->leaveModel
            ->where('user_id', $userId)
            ->whereIn('status', LeaveModel::STATUS_PENDING)
            ->count();

        if ($pendingCount >= 3) {
            return $this->respond(false, 'Anda memiliki '.$pendingCount.' pengajuan yang belum disetujui. Mohon hubungi administrator untuk pengecekan pengajuan sebelumnya.');
        }

        // Check Duration
        $tglMulai = $this->request->input('tgl_mulai');
        $tglSelesai = $this->request->input('tgl_selesai');
        $jenis = strtolower(trim(static::strVal($this->request->input('jenis'))));

        // Validasi format tanggal & jenis (dulu: DateTime mentah bisa 500,
        // tgl_mulai > tgl_selesai tetap dihitung positif, jenis bebas vs ENUM DB)
        $allowedJenis = ['ijin', 'izin', 'sakit', 'cuti', 'dinas'];
        if (! in_array($jenis, $allowedJenis, true)) {
            return $this->respond(false, 'Jenis pengajuan tidak valid.');
        }
        if ($jenis === 'izin') {
            $jenis = 'ijin'; // normalisasi ke ENUM absensi_izin
        }
        try {
            $start = new \DateTime(static::strVal($tglMulai));
            $end = new \DateTime(static::strVal($tglSelesai));
        } catch (\Throwable $e) {
            return $this->respond(false, 'Format tanggal tidak valid (YYYY-MM-DD).');
        }
        if ($start->format('Y-m-d') !== substr(static::strVal($tglMulai), 0, 10)
            || $end->format('Y-m-d') !== substr(static::strVal($tglSelesai), 0, 10)) {
            return $this->respond(false, 'Format tanggal tidak valid (YYYY-MM-DD).');
        }
        if ($start > $end) {
            return $this->respond(false, 'Tanggal mulai tidak boleh setelah tanggal selesai.');
        }

        // Pengajuan tidak boleh mundur: minimal hari ini (appTimezone). Guru
        // yang meninggalkan tab lama terbuka, atau mengirim POST langsung,
        // tetap berhenti di sini — bukan hanya di browser.
        $hariIni = new \DateTime(date('Y-m-d'));
        if ($start < $hariIni) {
            return $this->respond(false, 'Tanggal pengajuan tidak boleh mundur. Ajukan mulai '
                .date('d/m/Y').' ke depan; untuk tanggal yang sudah lewat, gunakan pengajuan koreksi.');
        }

        // Cuti punya batas lebih ketat daripada jenis lain: harus diajukan
        // beberapa hari sebelum tanggal mulai (HARI_MAJU_PENGAJUAN), kecuali
        // kategori kedaruratan — ceknya di bawah, setelah kategori diketahui.
        $diff = $end->diff($start)->days + 1;

        // Bentuk kanonik dipakai seluruh query di bawah — bukan string
        // POST mentah, supaya tidak ada ruang berbeda antara yang
        // divalidasi dan yang disimpan.
        $tglMulai = $start->format('Y-m-d');
        $tglSelesai = $end->format('Y-m-d');

        // ── Kategori cuti (Cuti Tahunan/Besar/Melahirkan/Alasan Penting) ──
        //
        // Sesuai aturan hak cuti PNS, kini jenis `cuti` dibekali kategori
        // (kolom `kategori_cuti`). Kategori NULL tetap berlaku untuk
        // pegawai non-ASN: cuti generik yang memotong kuota cuti tahunan.
        $kategoriCuti = null;
        if ($jenis === 'cuti') {
            $kategoriCuti = strtolower(trim(static::strVal($this->request->input('kategori_cuti'))));
            if ($kategoriCuti !== '' && ! CutiKategoriService::valid($kategoriCuti)) {
                return $this->respond(false, 'Kategori cuti tidak valid.');
            }
            if ($kategoriCuti === '') {
                $kategoriCuti = null; // cuti generik (tanpa kategori)
            } else {
                // Eligibilitas: status kepegawaian, jenis kelamin, dan
                // masa kerja (TMT) dibaca langsung dari master_guru.
                $profilCuti = CutiKategoriService::profil(static::intVal($userId));
                $cekElig = CutiKategoriService::cekEligibilitas($kategoriCuti, $profilCuti, $tglMulai);
                if (! $cekElig['ok']) {
                    return $this->respond(false, $cekElig['pesan']);
                }

                // Batas durasi kategori memakai HARI KALENDER: "3 bulan"
                // tetap 3 bulan walau defisit hari kerja.
                $batasKat = CutiKategoriService::batasHariKategori($kategoriCuti);
                if ($batasKat > 0) {
                    $hariKal = CutiKategoriService::hariKalender($tglMulai, $tglSelesai);
                    if ($hariKal > $batasKat) {
                        $lblKat = CutiKategoriService::label($kategoriCuti);

                        return $this->respond(false, 'Maksimal durasi '.$lblKat.' adalah '.$batasKat.' hari. Pengajuan Anda: '.$hariKal.' hari.');
                    }
                }

                // Peminjam Cuti Besar hangus hak Cuti Tahunan pada tahun
                // yang berjalan — pengajuan kategori tahunan/generik pada
                // tahun yang sama ditolak.
                if (CutiKategoriService::pakaiKuotaTahunan(static::strVal($kategoriCuti))
                    && CutiKategoriService::besarAktifTahun(
                        static::intVal($userId),
                        (int) substr(static::strVal($tglMulai), 0, 4)
                    )) {
                    return $this->respond(false, 'Anda sedang/akan menjalankan Cuti Besar pada tahun ini, sehingga Cuti Tahunan tahun berjalan tidak dapat diajukan.');
                }
            }
        }

        // Cuti biasa (tahunan/besar/generik) wajib diajukan beberapa hari
        // maju; kategori kedaruratan (cap, melahirkan) dikecualikan karena
        // kejadiannya tidak bisa direncanakan — sumber daftarnya satu tempat
        // di CutiKategoriService, ikut dipakai frontend.
        if ($jenis === 'cuti' && CutiKategoriService::butuhHariMaju($kategoriCuti)) {
            $majuCuti = CutiKategoriService::HARI_MAJU_PENGAJUAN;
            $palingCepat = (clone $hariIni)->modify('+'.$majuCuti.' days');
            if ($start < $palingCepat) {
                return $this->respond(false, 'Cuti harus diajukan minimal '.$majuCuti.' hari sebelum tanggal mulai. '
                    .'Tanggal mulai paling cepat '.$palingCepat->format('d/m/Y').'.');
            }
        }

        // Satu instance dipakai untuk seluruh perhitungan di method ini
        // (konteks libur cukup dibaca satu kali).
        $kuota = new IzinKuotaService($this->settingModel->first());

        // Lampiran: dicek KETERSEDIAANNYA dulu, file-nya belum disentuh.
        $fileBukti = $this->request->file('bukti');
        $errorLampiran = '';

        if ($jenis === 'cuti') {
            $errorLampiran = 'Untuk pengajuan Cuti, wajib melampirkan surat cuti.';
        } elseif ($jenis === 'ijin') {
            $errorLampiran = 'Untuk pengajuan Izin, wajib melampirkan bukti screenshot ijin via wa/sms ke kepala sekolah.';
        } elseif ($jenis === 'sakit' && $kuota->hitungHari($tglMulai, $tglSelesai) > 3) {
            // Pakai hitungan yang sama dengan kuota. Kalau aturan ini memakai
            // hari kalender sementara kuota memakai hari kerja, sakit 3 hari
            // kerja yang membentang sampai akhir pekan tetap dipaksa lampirkan
            // surat dokter padahal tidak menyentuh kuota.
            $errorLampiran = 'Untuk sakit lebih dari 3 hari kerja, wajib melampirkan surat keterangan dokter.';
        }
        if ($errorLampiran !== '' && (! $fileBukti || ! $fileBukti->isValid())) {
            return $this->respond(false, $errorLampiran);
        }

        // Validasi mime + ukuran sebelum file dipindahkan, supaya file
        // tidak pernah menyentuh disk hanya untuk ditolak.
        if ($fileBukti && $fileBukti->isValid()) {
            // Tipe dibaca dari ISI file (guessExtension), bukan dari header
            // Content-Type kiriman browser: berkas skrip yang mengaku image/jpeg
            // dulu lolos whitelist klien, lalu getRandomName() memakai MIME asli
            // sehingga berkas yang tersimpan di uploads/izin ikut berekstensi php.
            if (! in_array(strtolower($fileBukti->guessExtension() ?? ''), ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                return $this->respond(false, 'Bukti harus berupa PDF/JPG/PNG.');
            }
            if ($fileBukti->getSize() > 2 * 1024 * 1024) {
                return $this->respond(false, 'Ukuran bukti maksimal 2 MB.');
            }
        }

        // ── Kuota: dicek SEBELUM file diunggah dan sebelum insert ──────────
        //
        // Urutannya penting. Sebelumnya file dipindahkan ke uploads/izin
        // lebih dulu, baru batas durasi dan kuota diperiksa; setiap
        // penolakan setelah titik itu meninggalkan berkas yatim di disk
        // yang tidak pernah dirujuk baris DB mana pun.
        //
        // Batas per pengajuan, kuota tahunan, dan hitungan hari kerja
        // efektif kini dipegang IzinKuotaService — sama persis dengan yang
        // dipakai Admin\PresensiAdmin::saveManualPermit(), jadi guru dan
        // admin tidak lagi bisa melihat angka berbeda.
        //
        // Hitung + insert dibungkus transaksi yang mengunci baris guru:
        // dua request yang datang bersamaan untuk guru yang sama tidak
        // lagi bisa membaca snapshot kuota yang sama lalu dua-duanya lolos.
        $db = DB::connection();
        $cek = null;
        $namaBaru = '';
        DB::beginTransaction();
        try {
            // Serialisasi per guru. Tanpa lock ini, dua tab yang dikirim
            // bersamaan sama-sama membaca kuota yang sama lalu sama-sama
            // lolos, sehingga kuota terlampaui.
            if (Schema::hasTable('users')) {
                try {
                    $db->select('SELECT id FROM '.'users'.' WHERE id = ? FOR UPDATE', [$userId]);
                } catch (\Throwable $e) {
                    // SQLite tidak mendukung FOR UPDATE; transaksi single-
                    // writer-nya sudah cukup untuk unit test SQLite.
                }
            }

            // Overlap diperiksa DI DALAM lock juga. Kalau dicek di luar,
            // dua request bersamaan bisa sama-sama lolos overlap maupun
            // kuota pada waktu yang sama.
            $overlap = $this->leaveModel
                ->where('user_id', $userId)
                ->whereIn('status', ['pending', 'approved'])
                ->where('tgl_mulai', '<=', $tglSelesai)
                ->where('tgl_selesai', '>=', $tglMulai)
                ->count();
            if ($overlap > 0) {
                DB::rollBack();

                return $this->respond(false, 'Rentang tanggal bertabrakan dengan pengajuan lain yang masih aktif.');
            }

            // Kuota dihitung ulang di dalam transaksi: nilai yang dipakai
            // adalah nilai saat lock didapat, bukan hasil baca di luar.
            // Kategori khusus (besar/melahirkan/cap) tidak makan kuota
            // tahunan — batasnya sudah divalidasi di atas.
            $cek = $kuota->cek(static::intVal($userId), $jenis, $tglMulai, $tglSelesai, 0, $kategoriCuti);
            if (! $cek['ok']) {
                DB::rollBack();

                return $this->respond(false, $cek['pesan']);
            }

            $buktiPath = null;
            if ($fileBukti && $fileBukti->isValid()) {
                // Disk privat: bukti izin adalah dokumen pribadi dan tidak
                // boleh dapat diunduh publik lewat URL-nya. Penyajian lewat
                // PersetujuanController@showBukti untuk admin.
                $newName = $fileBukti->hashName();
                $namaBaru = $newName;
                if (Storage::disk('private')->putFileAs('izin', $fileBukti, $newName) === false) {
                    throw new \RuntimeException('Gagal menyimpan berkas bukti ke disk privat');
                }
                $buktiPath = 'izin/'.$newName;
            }

            $this->leaveModel->newQuery()->insert([
                'user_id' => $userId,
                'id_guru' => $this->resolveIdGuru(static::intVal($userId)),
                'tgl_mulai' => $tglMulai,
                'tgl_selesai' => $tglSelesai,
                'jenis' => $jenis,
                // Cuti generik non-ASN → NULL, tidak dipaksa ''
                'kategori_cuti' => $kategoriCuti,
                'keterangan' => $this->request->input('keterangan'),
                'status' => 'pending',
                'bukti' => $buktiPath,
                // newQuery()->insert() melewati timestamp Eloquent, jadi
                // tanggal pengajuan wajib diisi manual. Tanpa ini baris baru
                // punya created_at NULL dan tenggelam di urutan DESC.
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            // Berkas sudah sempat naik ke disk sebelum insert gagal —
            // bersihkan supaya tidak jadi yatim.
            if ($namaBaru !== '') {
                try {
                    Storage::disk('private')->delete('izin/'.$namaBaru);
                } catch (\Throwable $ignored) {
                }
            }
            Log::error('Leave request gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyimpan pengajuan. Silakan coba lagi.', null, null, 500);
        }

        // Kabari grup agar admin tahu ada antrean menunggu penilaian.
        // Best-effort: kegagalan Telegram tidak boleh membatalkan pengajuan.
        try {
            $guruRow = $db->table('master_guru')->select('nama_guru')
                ->where('id_user', $userId)->first();
            $namaGuru = $guruRow->nama_guru ?? ('User '.$userId);
            (new NotificationService)->notifyPermitSubmitted(
                $namaGuru,
                $jenis,
                $start->format('d/m/Y'),
                $end->format('d/m/Y'),
                // Hari kerja efektif, bukan hari kalender: inilah angka
                // yang akan memotong kuota dan menghasilkan baris absensi.
                static::intVal($cek['hari']),
                // Kategori disertakan ke jalur notifikasi agar verifikator
                // tahu hak mana yang dipakai tanpa membuka DB.
                trim(($kategoriCuti !== null && CutiKategoriService::valid($kategoriCuti)
                        ? '['.CutiKategoriService::label($kategoriCuti).'] '
                        : '').static::strVal($this->request->input('keterangan') ?? '')),
                static::intVal($userId)
            );
        } catch (\Throwable $e) {
            Log::error('Notifikasi pengajuan izin gagal: '.$e->getMessage());
        }

        return $this->respond(true, 'Permohonan terkirim');
    }

    /**
     * Get pending leave request count for current user
     */
    public function getPendingLeaveCount(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = auth()->id();

        $pendingCount = $this->leaveModel
            ->where('user_id', $userId)
            ->whereIn('status', LeaveModel::STATUS_PENDING)
            ->count();

        return $this->respond(true, 'Pending count fetched', ['count' => $pendingCount]);
    }

    /**
     * Sisa kuota izin/cuti/sakit/dinas untuk guru yang sedang login.
     *
     * Sebelumnya guru hanya bisa tahu sisa kuotanya setelah submit
     * ditolak — jadi form sudah terisi, bukti sudah dipilih, baru muncul
     * error. Endpoint ini supaya form bisa menampilkan sisa kuota sejak
     * awal dan kategori yang sudah habis otomatis disables.
     */
    public function leaveQuota(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = (int) auth()->id();
        $tahun = (int) ($this->request->query('tahun') ?? date('Y'));
        if ($tahun < 2000 || $tahun > (int) date('Y') + 1) {
            $tahun = (int) date('Y');
        }

        try {
            $svc = new IzinKuotaService;
            $kuota = $svc->ringkasan($userId, $tahun);
        } catch (\Throwable $e) {
            Log::error('Gagal memuat sisa kuota izin: '.$e->getMessage());

            return $this->respond(false, 'Gagal memuat sisa kuota.', null, null, 500);
        }

        return $this->respond(true, 'Sisa kuota Loaded', [
            'tahun' => $tahun,
            'kuota' => $kuota,
        ]);
    }

    /**
     * Request Attendance Correction
     */
    public function correctionRequest(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        try {
            // Ensure table schema is up to date
            $this->patchAbsensiKoreksiTable();
            $this->patchAbsensiHarianTable();

            $attendanceId = $this->request->input('attendance_id');
            $fieldName = $this->request->input('field_name');
            $newValue = $this->request->input('new_value');
            $reason = $this->request->input('reason');

            if (empty($attendanceId) || empty($fieldName) || empty($reason)) {
                return $this->respond(false, 'Data tidak lengkap');
            }

            // Alasan koreksi wajib bermakna — "a"/"." tidak bisa ditelusuri
            // admin saat memutuskan, dan sering jadi pengajuan iseng.
            if (mb_strlen(trim(static::strVal($reason))) < 5) {
                return $this->respond(false, 'Alasan koreksi minimal 5 karakter.');
            }
            if (mb_strlen(trim(static::strVal($reason))) > 1000) {
                return $this->respond(false, 'Alasan koreksi maksimal 1000 karakter.');
            }

            $userId = auth()->id();

            // Whitelist field: hanya jam masuk/pulang yang bisa dikoreksi.
            // (Dulu: field_name bebas → mass-assignment kolom points/denda/status/user_id.)
            $allowedFields = ['jam_masuk', 'jam_pulang'];
            if (! in_array($fieldName, $allowedFields, true)) {
                return $this->respond(false, 'Field koreksi tidak didukung. Hanya jam masuk / jam pulang.');
            }

            // Validasi format jam HH:MM / HH:MM:SS — ambil token terakhir
            // supaya input "YYYY-MM-DD HH:MM" ikut terbaca, tapi tanggalnya
            // tidak dipercaya (disimpan ulang mengikuti tanggal absensi).
            $timeOnly = trim(static::strVal($newValue));
            if (strlen(static::strVal($timeOnly)) > 8) {
                $parts = explode(' ', $timeOnly);
                $timeOnly = end($parts);
            }
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $timeOnly)) {
                return $this->respond(false, 'Format jam tidak valid. Gunakan HH:MM (00:00–23:59).');
            }
            // Normalisasi ke HH:MM:SS supaya nilai tersimpan seragam.
            if (strlen(static::strVal($timeOnly)) === 5) {
                $timeOnly .= ':00';
            }

            // --- LIMIT CHECK (rentang tanggal eksplisit, hanya pending+approved yang makan kuota) ---
            $db = DB::connection();
            $today = date('Y-m-d');
            $todayStart = $today.' 00:00:00';
            $todayEnd = $today.' 23:59:59';
            $countToday = $db->table('absensi_koreksi')
                ->where('user_id', $userId)
                ->whereIn('status', ['pending', 'approved'])
                ->where('created_at', '>=', $todayStart)
                ->where('created_at', '<=', $todayEnd)
                ->count();

            if ($countToday >= 1) {
                return $this->respond(false, 'Batas pengajuan koreksi harian tercapai (Max 1x sehari).');
            }

            // 2. Monthly Limit (Max 5)
            $monthStart = date('Y-m-01 00:00:00');
            $monthEnd = date('Y-m-t 23:59:59');
            $countMonth = $db->table('absensi_koreksi')
                ->where('user_id', $userId)
                ->whereIn('status', ['pending', 'approved'])
                ->where('created_at', '>=', $monthStart)
                ->where('created_at', '<=', $monthEnd)
                ->count();

            if ($countMonth >= 5) {
                return $this->respond(false, 'Batas pengajuan koreksi bulanan tercapai (Max 5x sebulan).');
            }
            // --- END LIMIT CHECK ---

            // Tolak duplikat pending untuk (attendance, field) yang sama
            $dupPending = $db->table('absensi_koreksi')
                ->where('user_id', $userId)
                ->where('attendance_id', $attendanceId)
                ->where('field_name', $fieldName)
                ->where('status', 'pending')
                ->count();
            if ($dupPending > 0) {
                return $this->respond(false, 'Sudah ada pengajuan koreksi pending untuk data ini.');
            }

            // Verify the attendance belongs to the user
            $attendance = $this->attendanceModel->find(static::intVal($attendanceId));
            if (! $attendance || $attendance->user_id != auth()->id()) {
                return $this->respond(false, 'Data absensi tidak ditemukan');
            }

            // Batas umur koreksi: absensi lebih tua dari 30 hari kalender
            // tidak bisa dikoreksi mandiri (hindari ubah arsip; ajukan via
            // admin dengan bukti). Batas longgar & terdokumentasi.
            $tglAbsen = substr(static::strVal($attendance->tgl ?? ''), 0, 10);
            if ($tglAbsen !== '' && $tglAbsen < date('Y-m-d', strtotime('-30 days'))) {
                return $this->respond(false, 'Koreksi mandiri hanya untuk absensi maksimal 30 hari ke belakang. Hubungi admin untuk absensi lebih lama.');
            }

            // Get old value
            $oldValue = $attendance->{$fieldName} ?? null;

            // Tolak pengajuan yang tidak mengubah apa pun — hanya membuang
            // kuota harian/bulanan dan antrean admin.
            $oldTime = $oldValue ? date('H:i:s', (strtotime(static::strVal($oldValue)) ?: time())) : null;
            if ($oldTime !== null && $oldTime === $timeOnly) {
                return $this->respond(false, 'Jam baru sama dengan jam yang tercatat saat ini.');
            }

            // Baris status resmi (dinas/izin/WFH/alpha) tidak bisa dikoreksi
            // mandiri — admin menolaknya otomatis saat approval, jadi lebih
            // baik ditolak di sini sebelum masuk antrean.
            if ($this->barisAbsensiTerlindungi($attendance->toArray())) {
                return $this->respond(false, 'Absensi ini berstatus izin/dinas/WFH sehingga tidak bisa dikoreksi mandiri. Hubungi admin bila perlu.');
            }

            // Konsistensi jam: pulang tidak boleh mendahului masuk pada
            // tanggal yang sama (dua arah, memakai pasangan kolom lawannya).
            if ($tglAbsen > date('Y-m-d')) {
                return $this->respond(false, 'Tanggal absensi tidak boleh di masa depan.');
            }
            $pasangan = $fieldName === 'jam_masuk' ? 'jam_pulang' : 'jam_masuk';
            $pasanganValue = $attendance->{$pasangan} ?? null;
            if ($pasanganValue) {
                $pasanganTime = date('H:i:s', (strtotime(static::strVal($pasanganValue)) ?: time()));
                $newTs = strtotime($tglAbsen.' '.$timeOnly);
                $pasanganTs = strtotime($tglAbsen.' '.$pasanganTime);
                $invalid = ($fieldName === 'jam_pulang' && $newTs <= $pasanganTs)
                    || ($fieldName === 'jam_masuk' && $newTs >= $pasanganTs);
                if ($invalid) {
                    return $this->respond(false, 'Jam '.$fieldName.' tidak boleh melampaui jam '.str_replace('_', ' ', $pasangan).'.');
                }
            }

            // Simpan selalu sebagai datetime mengikuti tanggal absensi —
            // admin menormalkan ulang dari tgl saat approval.
            $formattedNewValue = $tglAbsen !== ''
                ? $tglAbsen.' '.$timeOnly
                : $timeOnly;

            // Create correction request
            $correctionModel = new AttendanceCorrectionModel;
            $correctionData = [
                'attendance_id' => $attendanceId,
                'user_id' => auth()->id(),
                'field_name' => $fieldName,
                'old_value' => $oldValue,
                'new_value' => $formattedNewValue,
                'reason' => $reason,
                'status' => 'pending',
            ];
            if (Schema::hasColumn('absensi_koreksi', 'requested_by')) {
                $correctionData['requested_by'] = $userId;
            }
            $correctionModel->newQuery()->insert($correctionData);

            // Kabari grup agar admin tahu ada koreksi yang perlu diperiksa.
            // Best-effort: kegagalan Telegram tidak boleh membatalkan pengajuan.
            try {
                $notif = new NotificationService;
                $guruRow = $db->table('master_guru')->select('nama_guru')
                    ->where('id_user', $userId)->first();
                $namaGuru = $guruRow->nama_guru ?? ('User '.$userId);
                $tanggal = $oldValue && preg_match('/(\d{4}-\d{2}-\d{2})/', static::strVal($oldValue), $m) === 1
                    ? date('d/m/Y', (strtotime(static::strVal($m[1])) ?: time()))
                    : date('d/m/Y');
                $notif->notifyKoreksiSubmitted(
                    $namaGuru,
                    $tanggal,
                    $notif->koreksiFieldLabel($fieldName),
                    $notif->normalizeKoreksiValue(static::strVal($oldValue ?? '')),
                    $notif->normalizeKoreksiValue(static::strVal($formattedNewValue)),
                    static::strVal($reason),
                    static::intVal($userId)
                );
            } catch (\Throwable $e) {
                Log::error('Notifikasi pengajuan koreksi gagal: '.$e->getMessage());
            }

            return $this->respond(true, 'Permintaan koreksi terkirim. Menunggu persetujuan admin.');
        } catch (\Throwable $e) {
            Log::error('Correction Request Error: '.$e->getMessage());

            return $this->respond(false, 'Terjadi kesalahan sistem — periksa log aplikasi.', null, null, 500);
        }
    }

    /**
     * Get user's correction history
     */
    public function myCorrections(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $correctionModel = new AttendanceCorrectionModel;
        $corrections = $correctionModel
            ->select('absensi_koreksi.*', 'a.tgl', 'a.jam_masuk', 'a.jam_pulang', 'a.status_masuk')
            ->leftJoin('absensi_harian as a', 'a.id', '=', 'absensi_koreksi.attendance_id')
            ->where('absensi_koreksi.user_id', auth()->id())
            ->orderBy('absensi_koreksi.created_at', 'desc')
            ->get();

        return $this->respond(true, 'Data koreksi', $corrections);
    }

    /**
     * Status absensi yang tidak bisa dikoreksi mandiri — daftar yang sama
     * dengan penjaga di PresensiAdminController::approveKoreksi (baris
     * dinas/izin/WFH/alpha adalah status resmi, bukan salah catat jam).
     *
     * @param  array<int|string, mixed>  $row
     */
    private function barisAbsensiTerlindungi(array $row): bool
    {
        $statusMasuk = strtoupper(static::strVal($row['status_masuk'] ?? ''));
        $statusPulang = strtoupper(static::strVal($row['status_pulang'] ?? ''));
        $isWfh = ! empty($row['is_wfh']) || $statusMasuk === 'WFH' || $statusPulang === 'WFH';
        $isLeave = in_array($statusMasuk, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true)
            || in_array($statusPulang, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true);

        return $isWfh || $isLeave
            || in_array($statusMasuk, ['ALPHA', 'ALPA'], true)
            || in_array($statusPulang, ['ALPHA', 'ALPA'], true);
    }

    /**
     * Get user's attendance records for correction selection
     */
    public function myAttendance(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $records = $this->attendanceModel
            ->where('user_id', auth()->id())
            ->orderBy('tgl', 'desc')
            ->limit(30)
            ->get();

        // Peta koreksi aktif per (absensi, field). Hanya pending/approved yang
        // menutup field — rejected tidak memblokir pengajuan ulang. Dulu semua
        // status dihitung dan properti dinamis dipasang pada model Eloquent
        // (tidak ikut terserialisasi ke JSON), sehingga status "Sudah
        // Dikoreksi" tidak pernah sampai ke UI.
        $koreksiPerField = [];
        $db = DB::connection();
        if (Schema::hasTable('absensi_koreksi')) {
            $corrections = $db->table('absensi_koreksi')
                ->select('attendance_id', 'field_name', 'status')
                ->where('user_id', auth()->id())
                ->whereIn('status', ['pending', 'approved'])
                ->get();

            foreach ($corrections as $corr) {
                $koreksiPerField[static::intVal($corr->attendance_id)][static::strVal($corr->field_name)] = static::strVal($corr->status);
            }
        }

        $data = [];
        foreach ($records as $rec) {
            $row = $rec->toArray();
            // Sama seperti history(): pakai nilai mentah agar jam tidak
            // bergeser zona waktu dan fmtJam menerima "YYYY-MM-DD HH:MM:SS".
            $row['tgl'] = $rec->getRawOriginal('tgl');
            $row['jam_masuk'] = $rec->getRawOriginal('jam_masuk');
            $row['jam_pulang'] = $rec->getRawOriginal('jam_pulang');
            $fields = $koreksiPerField[static::intVal($rec->id)] ?? [];
            $row['koreksi_fields'] = array_keys($fields);
            $row['koreksi_status'] = $fields;
            $row['bisa_dikoreksi'] = ! $this->barisAbsensiTerlindungi($row);
            $data[] = $row;
        }

        return $this->respond(true, 'Data absensi', $data);
    }
    // ==========================================
    // MIKROTIK INTEGRATION HOOKS
    // ==========================================
}

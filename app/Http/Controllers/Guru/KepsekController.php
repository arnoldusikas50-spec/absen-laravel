<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\KepsekAccessHelpers;
use App\Http\Controllers\Guru\Concerns\ResolveIdGuruHelper;
use App\Http\Controllers\Guru\Concerns\TeguranHelpers;
use App\Libraries\CetakGambar;
use App\Libraries\SuratNomor;
use App\Libraries\SuratTeguranLevel;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\AuthModel;
use App\Models\DashboardModel;
use App\Models\LeaveModel;
use App\Models\PoinHistoryModel;
use App\Services\AttendancePenaltyService;
use App\Services\IzinKuotaService;
use App\Services\NotificationService;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk halaman dan keputusan kepala sekolah (dinas, izin, teguran).
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class KepsekController extends BaseController
{
    use KepsekAccessHelpers;
    use ResolveIdGuruHelper;
    use TeguranHelpers;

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
     * Pengajuan ini milik approver yang sedang login? Approver tidak boleh
     * memproses permintaannya sendiri — keputusan itulah yang menulis baris
     * absensi atas namanya (IJIN/SAKIT/CUTI/DINAS, atau ALPHA + denda saat
     * ditolak), dan tidak ada orang lain yang meninjaunya.
     */
    private function adalahPemohon(mixed $row): bool
    {
        $approver = (int) (auth()->id() ?? 0);

        return $approver > 0 && (int) ($row->user_id ?? 0) === $approver;
    }

    /**
     * Normalisasi nilai tanggal izin (DateTime|int|string|null) ke Y-m-d.
     * date() mentah melempar TypeError bila diberi DateTime — pernah
     * tercatat di log ("Notifikasi pengajuan izin gagal: date(): ...").
     */
    private function tglIzinYmd(mixed $val, string $fallback = ''): string
    {
        try {
            if ($val instanceof \DateTimeInterface) {
                return $val->format('Y-m-d');
            }
            if (is_int($val) || (is_string($val) && ctype_digit(trim($val)))) {
                return date('Y-m-d', (int) $val);
            }
            $s = trim((string) ($val !== null && $val !== '' ? $val : $fallback));
            if ($s !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m) === 1) {
                return "{$m[1]}-{$m[2]}-{$m[3]}";
            }
            $ts = $s !== '' ? strtotime($s) : false;
            if ($ts !== false) {
                return date('Y-m-d', $ts);
            }
        } catch (\Throwable $e) {
        }

        return date('Y-m-d');
    }

    /** Label d/m/Y dari nilai tanggal izin campuran. */
    private function tglIzinLabel(mixed $val, string $fallback = ''): string
    {
        $ymd = $this->tglIzinYmd($val, $fallback);
        $ts = strtotime($ymd);

        return $ts !== false ? date('d/m/Y', $ts) : $ymd;
    }

    /**
     * [tahun, bulan] dari nilai tanggal izin campuran.
     *
     * @return array{0: int, 1: int}
     */
    private function tahunBulanIzin(mixed $val, string $fallback = ''): array
    {
        $ymd = $this->tglIzinYmd($val, $fallback);
        $parts = explode('-', $ymd);

        return [(int) $parts[0], (int) ($parts[1] ?? date('n'))];
    }

    public function kepsekDinasPage(): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $guard;
        }

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        $pending = [];
        try {
            if ($db && Schema::hasTable('absensi_harian')) {
                $builder = $db->table('absensi_harian as a')
                    ->select('a.*')
                    ->orderBy('a.created_at', 'desc')
                    ->where('a.status_masuk', 'DINAS_PENDING');

                if (Schema::hasTable('users')) {
                    $builder->addSelect('u.first_name', 'u.last_name', 'u.username', 'u.foto')->leftJoin('users as u', 'u.id', '=', 'a.user_id');
                }
                if (Schema::hasTable('master_guru')) {
                    $builder->addSelect('mg.nama_guru', 'mg.nip')->leftJoin('master_guru as mg', 'mg.id_user', '=', 'a.user_id');
                }

                $pending = $builder->get();
            }
        } catch (\Throwable $e) {
            $pending = [];
        }

        return view('members.guru.kepsek.verifikasi_dinas', [
            'pending' => $pending,
        ]);
    }

    public function kepsekApproveDinas(int $id): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $attendance = $this->attendanceModel->find($id);
        if (! $attendance) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (($attendance->status_masuk ?? '') !== 'DINAS_PENDING') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        $catatan = (string) ($this->request->input('catatan') ?? '');

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        if ($this->adalahPemohon($attendance)) {
            return $this->respond(false, 'Anda tidak dapat menyetujui pengajuan Anda sendiri', null, null, 403);
        }

        $absenSettingModel = new AttendanceSettingModel;
        $setting = $absenSettingModel->first();
        $pointHadir = (int) ($setting->point_hadir ?? 10);

        $data = [
            'status_masuk' => 'DINAS_APPROVED',
            'status_pulang' => 'DINAS_APPROVED',
            'points' => $pointHadir,
            'denda' => 0,
            'keterangan_denda' => null,
            'telat_menit' => 0,
            'pulang_cepat_menit' => 0,
        ];
        if ($db && Schema::hasTable('absensi_harian')) {
            if (Schema::hasColumn('absensi_harian', 'verifikasi_catatan')) {
                $data['verifikasi_catatan'] = $catatan;
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $data['verified_by'] = (int) (auth()->id() ?? 0);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $data['verified_at'] = date('Y-m-d H:i:s');
            }
        }

        // Atomik seperti Admin\PresensiAdmin::approveDinas: hanya DINAS_PENDING
        // yang bisa berpindah, cegah double-approve kepsek vs admin paralel.
        $affected = $db->table('absensi_harian')
            ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
            ->update($data);
        if ($affected !== 1) {
            return $this->respond(false, 'Status sudah diproses admin lain. Muat ulang halaman.');
        }
        (new PoinHistoryModel)->syncAttendancePoint($id);

        // Jalur admin mencatat keputusan dinas di audit log; jalur kepsek
        // sebelumnya diam total, padahal yang menyetujui di sini kepsek.
        try {
            (new AuditLogModel)->log('absensi_harian', (int) $id, 'KEPSEK_APPROVE_DINAS',
                (int) ($attendance->user_id ?? 0), (int) (auth()->id() ?? 0),
                ['status_masuk' => (string) ($attendance->status_masuk ?? '')],
                ['status_masuk' => 'DINAS_APPROVED', 'catatan' => (string) $catatan],
                'Dinas disetujui kepsek');
        } catch (\Throwable $ex) {
            Log::error('Audit kepsekApproveDinas gagal: '.$ex->getMessage());
        }

        // Evaluasi dan sinkronisasi pembatalan surat teguran jika hari alpha gugur
        try {
            $tglDinas = $attendance->tgl ?? date('Y-m-d');
            $blnDinas = (int) date('n', (strtotime($tglDinas) ?: time()));
            $thnDinas = (int) date('Y', (strtotime($tglDinas) ?: time()));
            $penaltySvc = new AttendancePenaltyService;
            $penaltySvc->syncSuratTeguranOnAttendanceChange((int) ($attendance->user_id ?? 0), $blnDinas, $thnDinas, $setting);
        } catch (\Throwable $ex) {
        }

        // Kabari guru + grup (best-effort, setelah penyimpanan selesai).
        try {
            $dinasUserId = (int) ($attendance->user_id ?? 0);
            $guruRow = $db
                ? $db->table('master_guru')->select('nama_guru')->where('id_user', $dinasUserId)->first()
                : null;
            (new NotificationService)->notifyDinasApproved(
                $guruRow->nama_guru ?? 'Guru',
                (string) ($attendance->tgl ?? date('Y-m-d')),
                $dinasUserId,
                $catatan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi kepsek approve dinas gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Dinas disetujui');
    }

    public function kepsekRejectDinas(int $id): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $attendance = $this->attendanceModel->find($id);
        if (! $attendance) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (($attendance->status_masuk ?? '') !== 'DINAS_PENDING') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        $catatan = (string) ($this->request->input('catatan') ?? '');

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        if ($this->adalahPemohon($attendance)) {
            return $this->respond(false, 'Anda tidak dapat menolak pengajuan Anda sendiri', null, null, 403);
        }

        $data = [
            'status_masuk' => 'DINAS_REJECTED',
            'status_pulang' => 'DINAS_REJECTED',
            'points' => 0,
            'denda' => 0,
            'keterangan_denda' => null,
            'telat_menit' => 0,
            'pulang_cepat_menit' => 0,
        ];
        if ($db && Schema::hasTable('absensi_harian')) {
            if (Schema::hasColumn('absensi_harian', 'verifikasi_catatan')) {
                $data['verifikasi_catatan'] = $catatan;
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $data['verified_by'] = (int) (auth()->id() ?? 0);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $data['verified_at'] = date('Y-m-d H:i:s');
            }
        }

        // Atomik + reset ledger seperti Admin::rejectDinas: klaim palsu
        // tidak boleh sisakan poin/denda, dan refresh ledger poin.
        $affected = $db->table('absensi_harian')
            ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
            ->update($data);
        if ($affected !== 1) {
            return $this->respond(false, 'Status sudah diproses admin lain. Muat ulang halaman.');
        }
        (new PoinHistoryModel)->syncAttendancePoint($id);

        try {
            (new AuditLogModel)->log('absensi_harian', (int) $id, 'KEPSEK_REJECT_DINAS',
                (int) ($attendance->user_id ?? 0), (int) (auth()->id() ?? 0),
                ['status_masuk' => (string) ($attendance->status_masuk ?? '')],
                ['status_masuk' => 'DINAS_REJECTED', 'catatan' => (string) $catatan],
                'Dinas ditolak kepsek');
        } catch (\Throwable $ex) {
            Log::error('Audit kepsekRejectDinas gagal: '.$ex->getMessage());
        }

        // Kabari guru + grup (best-effort). Sama seperti versi admin, alasan
        // penolakan ikut dikirim agar guru tahu dasar keputusannya.
        try {
            $dinasUserId = (int) ($attendance->user_id ?? 0);
            $guruRow = $db
                ? $db->table('master_guru')->select('nama_guru')->where('id_user', $dinasUserId)->first()
                : null;
            (new NotificationService)->notifyDinasRejected(
                $guruRow->nama_guru ?? 'Guru',
                (string) ($attendance->tgl ?? date('Y-m-d')),
                $dinasUserId,
                $catatan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi kepsek reject dinas gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Dinas ditolak');
    }

    public function kepsekPermitsPage(): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $guard;
        }

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        $permits = [];
        try {
            if ($db && Schema::hasTable('absensi_izin')) {
                $builder = $db->table('absensi_izin as i')
                    ->select('i.*')
                    ->orderBy('i.created_at', 'desc')
                    ->where('i.status', 'pending');
                if (Schema::hasTable('users')) {
                    $builder->addSelect('u.first_name', 'u.last_name', 'u.username', 'u.foto')->leftJoin('users as u', 'u.id', '=', 'i.user_id');
                }
                $permits = $builder->get();
            }
        } catch (\Throwable $e) {
            $permits = [];
        }

        return view('members.guru.kepsek.verifikasi_izin', [
            'permits' => $permits,
        ]);
    }

    public function kepsekApprovePermit(int $id): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $permit = $this->leaveModel->find($id);
        if (! $permit) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (($permit->status ?? '') !== 'pending') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        $catatan = (string) ($this->request->input('catatan') ?? '');

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        if ($this->adalahPemohon($permit)) {
            return $this->respond(false, 'Anda tidak dapat menyetujui pengajuan Anda sendiri', null, null, 403);
        }

        $update = ['status' => 'approved'];
        if ($db && Schema::hasTable('absensi_izin')) {
            if (Schema::hasColumn('absensi_izin', 'verifikasi_catatan')) {
                $update['verifikasi_catatan'] = $catatan;
            }
            if (Schema::hasColumn('absensi_izin', 'verified_by')) {
                $update['verified_by'] = (int) (auth()->id() ?? 0);
            }
            if (Schema::hasColumn('absensi_izin', 'verified_at')) {
                $update['verified_at'] = date('Y-m-d H:i:s');
            }
        }

        if ($db && Schema::hasTable('absensi_harian')) {
            $start = strtotime((string) $permit->tgl_mulai) ?: time();
            $end = strtotime((string) $permit->tgl_selesai) ?: time();

            // Samakan enum dengan Admin\PresensiAdmin::approvePermit ('IJIN', bukan 'IZIN')
            $statusMasuk = 'IJIN';
            $jenisLower = strtolower(trim((string) ($permit->jenis ?? '')));
            if ($jenisLower === 'sakit') {
                $statusMasuk = 'SAKIT';
            } elseif ($jenisLower === 'cuti') {
                $statusMasuk = 'CUTI';
            } elseif (in_array($jenisLower, ['dinas', 'dinas luar', 'tugas luar']) || strpos($jenisLower, 'dinas') !== false) {
                $statusMasuk = 'DINAS_APPROVED';
            }

            // Ambil pengaturan dulu SEBELUM dipakai
            $globalSetting = $this->settingModel->first();
            $point = 0;
            if ($statusMasuk === 'DINAS_APPROVED') {
                $point = (int) ($globalSetting->point_hadir_ontime ?? $globalSetting->point_hadir ?? 10);
            } elseif ($statusMasuk === 'SAKIT') {
                $point = (int) ($globalSetting->point_sakit ?? 0);
            } elseif ($statusMasuk === 'IJIN') {
                $point = (int) ($globalSetting->point_izin ?? 0);
            } elseif ($statusMasuk === 'CUTI') {
                $point = (int) ($globalSetting->point_cuti ?? 0);
            }

            $hasKeterangan = Schema::hasColumn('absensi_harian', 'keterangan');
            $punyaIzinId = Schema::hasColumn('absensi_harian', 'izin_id');
            $svcLibur = new IzinKuotaService;

            // Sama seperti approvePermit admin: hari yang sudah berisi scan
            // asli guru tidak ditimpa, dan baris yang ditulis dicap izin_id
            // supaya reject/delete mengembalikannya dengan tepat.
            $isAbsenNetral = in_array($statusMasuk, ['IJIN', 'IZIN', 'SAKIT', 'CUTI'], true);
            $dilewatiKecak = [];

            DB::beginTransaction();
            try {
                // Status permit diubah dalam transaksi yang sama dengan penulisan
                // absensi harian: gagal di tengah → rollback penuh, bisa retry.
                // Atomik: hanya baris pending yang bisa berpindah.
                //
                // Sengaja TETAP ketat ke bentuk kanonik 'pending', tidak
                // memakai LeaveModel::STATUS_PENDING. Ini guard transisi,
                // bukan pembacaan daftar: membukanya ke '0' berarti pengajuan
                // yang kondisinya sudah tidak jelas ikut berubah status diam-
                // diam. Baris legacy ditangani migrasi, bukan dibiarkan
                // lolos ke jalur tulis.
                $affected = $db->table('absensi_izin')
                    ->where('id', $id)->where('status', 'pending')
                    ->update($update);
                if ($affected !== 1) {
                    throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
                }

                for ($current = $start; $current <= $end; $current = (strtotime('+1 day', $current) ?: time())) {
                    $dateStr = date('Y-m-d', $current);

                    if ($svcLibur->isLibur($dateStr)) {
                        continue;
                    }

                    $exist = $db->table('absensi_harian')
                        ->select($punyaIzinId ? ['id', 'izin_id', 'jam_masuk'] : ['id', 'jam_masuk'])
                        ->where('user_id', $permit->user_id)
                        ->where('tgl', $dateStr)
                        ->first();

                    // Hari dengan scan asli dibiarkan utuh untuk semua jenis
                    // pengajuan — sama seperti Admin\PresensiAdmin::approvePermit.
                    // Menimpanya menghapus bukti kehadiran dan membuka kredit
                    // hantu (denda + telat_menit dinol-kan).
                    if ($exist && ! empty($exist->jam_masuk)) {
                        $dilewatiKecak[] = $dateStr;

                        continue;
                    }

                    $tambahan = [];
                    if ($punyaIzinId) {
                        $tambahan['izin_id'] = (int) $id;
                    }

                    if ($exist) {
                        $updateAbsen = [
                            'status_masuk' => $statusMasuk,
                            'status_pulang' => $statusMasuk,
                            'points' => $point,
                            'denda' => 0,
                            'keterangan_denda' => null,
                            'telat_menit' => 0,
                            'pulang_cepat_menit' => 0,
                            'updated_at' => date('Y-m-d H:i:s'),
                        ] + $tambahan;
                        if ($hasKeterangan) {
                            $updateAbsen['keterangan'] = (string) ($permit->keterangan ?? '');
                        }
                        if ($isAbsenNetral) {
                            $updateAbsen['jam_masuk'] = null;
                            $updateAbsen['jam_pulang'] = null;
                        }
                        $db->table('absensi_harian')->where('id', $exist->id)->update($updateAbsen);
                        (new PoinHistoryModel)->syncAttendancePoint($exist->id);
                    } else {
                        $insert = [
                            'user_id' => (int) $permit->user_id,
                            'id_guru' => (int) ($permit->id_guru ?? 0),
                            'tgl' => $dateStr,
                            'jam_masuk' => null,
                            'jam_pulang' => null,
                            'status_masuk' => $statusMasuk,
                            'status_pulang' => $statusMasuk,
                            'points' => $point,
                            'denda' => 0,
                            'keterangan_denda' => null,
                            'telat_menit' => 0,
                            'pulang_cepat_menit' => 0,
                            'created_at' => date('Y-m-d H:i:s'),
                            'updated_at' => date('Y-m-d H:i:s'),
                        ] + $tambahan;
                        if ($hasKeterangan) {
                            $insert['keterangan'] = (string) ($permit->keterangan ?? '');
                        }
                        $db->table('absensi_harian')->insert($insert);
                        $newId = DB::getPdo()->lastInsertId();
                        (new PoinHistoryModel)->syncAttendancePoint((int) $newId);
                    }
                }
                DB::commit();

                try {
                    (new AuditLogModel)->log('absensi_izin', (int) $id, 'KEPSEK_APPROVE',
                        (int) ($permit->user_id ?? 0), (int) (auth()->id() ?? 0),
                        ['status' => (string) ($permit->status ?? '')],
                        [
                            'status' => 'approved',
                            'hari_dilewati' => $dilewatiKecak,
                        ],
                        'Izin disetujui kepsek: '.$permit->jenis);
                } catch (\Throwable $ex) {
                    Log::error('Audit kepsekApprovePermit gagal: '.$ex->getMessage());
                }
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('Kepsek approve permit gagal: '.$e->getMessage());

                return $this->respond(false, 'Gagal menyetujui pengajuan.', null, null, 500);
            }

            // Evaluasi dan sinkronisasi pembatalan surat teguran jika hari alpha gugur
            try {
                $penaltySvc = new AttendancePenaltyService;
                [$thnPermit, $blnPermit] = $this->tahunBulanIzin($start, (string) ($permit->tgl_mulai ?? ''));
                $penaltySvc->syncSuratTeguranOnAttendanceChange((int) $permit->user_id, $blnPermit, $thnPermit, $globalSetting);
            } catch (\Throwable $ex) {
            }
        }
        // Kabari guru + grup. Best-effort, setelah transaksi selesai.
        try {
            $notif = new NotificationService;
            $permitUserId = (int) ($permit->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')
                ->where('id_user', $permitUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            // $start/$end dihitung di dalam blok absensi_harian; fallback
            // ke kolom izin agar notifikasi tetap benar bila blok dilewati.
            // Normalizer tahan DateTime|int|string (date() mentah melempar
            // TypeError untuk DateTime — pernah tercatat di log).
            $notif->notifyPermitApproved(
                $namaGuru,
                (string) ($permit->jenis ?? ''),
                $this->tglIzinLabel($start ?? null, (string) ($permit->tgl_mulai ?? '')),
                $this->tglIzinLabel($end ?? null, (string) ($permit->tgl_selesai ?? '')),
                $permitUserId,
                empty($dilewatiKecak)
                    ? $catatan
                    : trim($catatan.' | '.count($dilewatiKecak)
                        .' hari dilewati karena sudah ada scan kehadiran: '
                        .implode(', ', $dilewatiKecak))
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi kepsek approve izin gagal: '.$ex->getMessage());
        }

        $pesan = 'Pengajuan disetujui';
        if (! empty($dilewatiKecak)) {
            $pesan .= ' (catatan: '.count($dilewatiKecak)
                .' hari tidak diubah karena sudah ada scan kehadiran: '
                .implode(', ', $dilewatiKecak).')';
        }

        return $this->respond(true, $pesan);
    }

    public function kepsekRejectPermit(int $id): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $permit = $this->leaveModel->find($id);
        if (! $permit) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (($permit->status ?? '') !== 'pending') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        $catatan = (string) ($this->request->input('catatan') ?? '');

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }
        if (! $db) {
            return $this->respond(false, 'Koneksi database gagal', null, null, 500);
        }

        if ($this->adalahPemohon($permit)) {
            return $this->respond(false, 'Anda tidak dapat menolak pengajuan Anda sendiri', null, null, 403);
        }

        $update = ['status' => 'rejected'];
        if (Schema::hasTable('absensi_izin')) {
            if (Schema::hasColumn('absensi_izin', 'verifikasi_catatan')) {
                $update['verifikasi_catatan'] = $catatan;
            }
            if (Schema::hasColumn('absensi_izin', 'verified_by')) {
                $update['verified_by'] = (int) (auth()->id() ?? 0);
            }
            if (Schema::hasColumn('absensi_izin', 'verified_at')) {
                $update['verified_at'] = date('Y-m-d H:i:s');
            }
        }

        // Atomik + revert baris izin menjadi ALPHA seperti
        // Admin\PresensiAdmin::rejectPermit.
        //
        // `where('status', 'pending')` di bawah juga sengaja ketat ke
        // bentuk kanonik — lihat catatan pada kepsekApprovePermit().
        //
        // Catatan penting: method ini HANYA menerima pengajuan berstatus
        // 'pending' (dijaga guard di atas). Baris absensi baru ditulis saat
        // APPROVE — jadi pada jalur ini tidak ada satu pun baris yang
        // ditulis oleh pengajuan ini, dan tidak ada yang perlu dikembalikan.
        //
        // Loop revert yang ada sebelumnya justru membaca baris IJIN/SAKIT/
        // CUTI milik orang lain pada tanggal yang sama — misalnya hasil
        // input absen manual admin, atau izin disetujui manual lewat
        // saveManualPermit — lalu mengubahnya jadi ALPHA dan menagih denda
        // ke guru yang tidak melakukan apa-apa. Karena itu loop di bawah
        // hanya jalan bila pengajuan ini benar-benar pernah disetujui.
        DB::beginTransaction();
        try {
            $affected = $db->table('absensi_izin')
                ->where('id', $id)->where('status', 'pending')
                ->update($update);
            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            $setTolak = $this->settingModel->first() ?? (object) [];
            $flatAlpha = (float) ($setTolak->denda_alpha_per_hari ?? 5000);
            $poinAlpha = abs((int) ($setTolak->point_alpa ?? 5));
            $svcTolak = new AttendancePenaltyService;
            $mulai = strtotime((string) ($permit->tgl_mulai ?? ''));
            $selesai = strtotime((string) ($permit->tgl_selesai ?? ''));
            $svcLibur = new IzinKuotaService;
            $permitStatusTolak = $svcTolak->normalizeIzinStatus((string) ($permit->jenis ?? ''));
            $pernahDisetujuiTolak = strtolower(trim((string) ($permit->status ?? ''))) === 'approved';
            $blnSentuh = [];
            if ($pernahDisetujuiTolak && $mulai && $selesai && $mulai <= $selesai) {
                for ($i = $mulai; $i <= $selesai; $i = strtotime('+1 day', $i)) {
                    $tglStr = date('Y-m-d', $i);
                    if ($svcLibur->isLibur($tglStr)) {
                        continue;
                    }
                    $baris = $db->table('absensi_harian')
                        ->where('user_id', $permit->user_id)->where('tgl', $tglStr)->first();
                    if (! $baris) {
                        continue;
                    }
                    $st = strtoupper((string) ($baris->status_masuk ?? ''));
                    if (! in_array($st, ['IJIN', 'IZIN', 'SAKIT', 'CUTI', 'DINAS_APPROVED', 'DINAS'], true) && strpos($st, 'DINAS') !== 0) {
                        continue;
                    }
                    // Hanya baris milik pengajuan ini yang jadi ALPHA —
                    // lihat catatan pada Admin\PresensiAdmin::rejectPermit.
                    if (! AttendanceModel::apakahMilikIzin($baris, (int) $id, $permitStatusTolak)) {
                        continue;
                    }
                    $cap = $svcTolak->applyMonthlyCap((int) $permit->user_id, $tglStr, $flatAlpha, $setTolak, (int) $baris->id, true);
                    $db->table('absensi_harian')->where('id', $baris->id)->update([
                        'status_masuk' => 'ALPHA',
                        'status_pulang' => 'ALPHA',
                        'points' => -$poinAlpha,
                        'denda' => (float) $cap['total'],
                        'keterangan_denda' => 'Alpa (Rp '.number_format($flatAlpha, 0, ',', '.').')'.($cap['capped'] ? ' (dibatasi cap bulanan Rp '.number_format((float) $cap['total'], 0, ',', '.').')' : ''),
                        'keterangan' => 'Ditolak: '.$catatan,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    (new PoinHistoryModel)->syncAttendancePoint($baris->id);
                    $blnSentuh[substr($tglStr, 0, 7)] = true;
                }
            }
            DB::commit();

            try {
                (new AuditLogModel)->log('absensi_izin', (int) $id, 'KEPSEK_REJECT',
                    (int) ($permit->user_id ?? 0), (int) (auth()->id() ?? 0),
                    ['status' => (string) ($permit->status ?? '')],
                    [
                        'status' => 'rejected',
                        'alasan' => (string) $catatan,
                        'bulan_terpengaruh' => array_keys($blnSentuh),
                    ],
                    'Izin ditolak kepsek: '.$permit->jenis);
            } catch (\Throwable $ex) {
                Log::error('Audit kepsekRejectPermit gagal: '.$ex->getMessage());
            }

            foreach (array_keys($blnSentuh) as $ym) {
                try {
                    [$thS, $blS] = array_map('intval', explode('-', $ym));
                    $svcTolak->syncSuratTeguranOnAttendanceChange((int) $permit->user_id, $blS, $thS, $setTolak);
                } catch (\Throwable $ex2) {
                }
            }
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Kepsek reject permit gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak pengajuan — periksa log aplikasi.', null, null, 500);
        }

        // Kabari guru + grup. Best-effort, tidak boleh menggagalkan penolakan.
        try {
            $notif = new NotificationService;
            $permitUserId = (int) ($permit->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')
                ->where('id_user', $permitUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notif->notifyPermitRejected(
                $namaGuru,
                (string) ($permit->jenis ?? ''),
                $permitUserId,
                $catatan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi kepsek reject izin gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Pengajuan ditolak');
    }

    public function kepsekTeguranPage(): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $guard;
        }

        $bulan = (int) ($this->request->query('bulan') ?? date('n'));
        $tahun = (int) ($this->request->query('tahun') ?? date('Y'));

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        $letters = [];
        try {
            if ($db && Schema::hasTable('absensi_surat_teguran')) {
                $builder = $db->table('absensi_surat_teguran as a')
                    ->select('a.*')
                    ->orderBy('a.created_at', 'desc')
                    ->where('a.bulan', $bulan)
                    ->where('a.tahun', $tahun);

                if (Schema::hasTable('master_guru')) {
                    $builder->addSelect('g.nama_guru', 'g.nip', 'g.id_user', 'g.foto as guru_foto')->leftJoin('master_guru as g', 'g.id_guru', '=', 'a.id_guru');
                }

                $letters = $builder->get();
            }
        } catch (\Throwable $e) {
            $letters = [];
        }

        return view('members.guru.kepsek.surat_teguran', [
            'letters' => $letters,
            'bulan' => $bulan,
            'tahun' => $tahun,
        ]);
    }

    public function kepsekDownloadTeguran(int $id): mixed
    {
        $guard = $this->ensureKepsekAccess();
        if ($guard) {
            return $guard;
        }

        $db = DB::connection();
        $letter = $db->table('absensi_surat_teguran as a')
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'a.id_guru')
            ->where('a.id', $id)
            ->first();

        if (! $letter) {
            return redirect()->back()->with('error', 'Data surat tidak ditemukan');
        }

        if (($letter->status ?? 'aktif') === 'dibatalkan') {
            return redirect()->back()->with('error', 'Surat teguran ini telah dibatalkan karena izin/dispensasi resmi disetujui');
        }

        $baseSetting = $this->settingModel->first();
        if (! $baseSetting) {
            $baseSetting = (object) [];
        }
        $dashboardModel = new DashboardModel;
        $globalSetting = $this->getSettingRow();

        $setting = clone $baseSetting;
        if ($globalSetting) {
            foreach (get_object_vars($globalSetting) as $key => $val) {
                if (! isset($setting->$key)) {
                    $setting->$key = $val;
                }
            }
        }

        // Gunakan snapshot jumlah_alpha dari database agar dokumen arsip konsisten
        $jumlahAlpha = (int) ($letter->jumlah_alpha ?? 0);
        if ($jumlahAlpha <= 0) {
            try {
                $letterUserId = (int) ($letter->id_user ?? 0);
                if ($letterUserId <= 0 && ! empty($letter->id_guru) && Schema::hasTable('master_guru')) {
                    $grow = $db->table('master_guru')->where('id_guru', $letter->id_guru)->first();
                    if ($grow && ! empty($grow->id_user)) {
                        $letterUserId = (int) $grow->id_user;
                    }
                }
                if ($letterUserId > 0) {
                    $calcAlpha = $this->alphaForLetterPeriod(
                        $letterUserId, (int) ($letter->bulan ?? date('n')), (int) ($letter->tahun ?? date('Y')), $setting
                    );
                    $jumlahAlpha = max((int) ($letter->level ?? 0), $calcAlpha);
                } else {
                    $jumlahAlpha = (int) ($letter->level ?? 3);
                }
            } catch (\Throwable $e) {
                Log::error('kepsekDownloadTeguran alpha gagal: '.$e->getMessage());
                $jumlahAlpha = (int) ($letter->level ?? 3);
            }
        }

        $teguranText = SuratTeguranLevel::label((int) ($letter->level ?? 0));

        // Rincian tanggal alpha untuk kalimat rincian di badan surat.
        $alphaDates = [];
        try {
            $uidSurat = (int) ($letter->id_user ?? 0);
            if ($uidSurat <= 0 && ! empty($letter->id_guru) && Schema::hasTable('master_guru')) {
                $grow2 = $db->table('master_guru')->where('id_guru', $letter->id_guru)->first();
                if ($grow2 && ! empty($grow2->id_user)) {
                    $uidSurat = (int) $grow2->id_user;
                }
            }
            if ($uidSurat > 0) {
                $alphaDates = (new AttendancePenaltyService)->teacherMonthlyAlphaDates(
                    $uidSurat, (int) ($letter->bulan ?? date('n')), (int) ($letter->tahun ?? date('Y')), $setting
                );
            }
        } catch (\Throwable $e) {
            Log::error('kepsekDownloadTeguran alpha dates gagal: '.$e->getMessage());
        }

        $logoBase64 = CetakGambar::dataUri($setting->logo_kiri ?? null);
        $kopBase64 = CetakGambar::dataUri($setting->kopsekolah ?? null);

        $nomorSurat = SuratNomor::build(
            (int) ($letter->nomor_urut ?? 0),
            (int) ($letter->bulan ?? date('n')),
            (int) ($letter->tahun ?? date('Y')),
            $setting,
            (int) ($letter->level ?? 0),
            $letter->created_at ? date('d-m-Y', strtotime($letter->created_at)) : null
        );

        $viewData = [
            'setting' => $setting,
            'guru' => $letter,
            'jumlah_alpha' => $jumlahAlpha,
            'tingkat_teguran' => $teguranText,
            'kepsek_nama' => $setting->kepsek ?? ($setting->nama_kepsek ?? '..........................'),
            'kepsek_nip' => $setting->nip_kepsek ?? ($setting->nip ?? '..........................'),
            'nip' => $setting->nip_kepsek ?? ($setting->nip ?? '..........................'),
            'logo_base64' => $logoBase64,
            'kop_base64' => $kopBase64,
            'nomor_surat' => $nomorSurat,
            'periode_bulan' => (int) ($letter->bulan ?? date('n')),
            'periode_tahun' => (int) ($letter->tahun ?? date('Y')),
            // Tanggal surat = tanggal terbit arsip, bukan tanggal cetak.
            'tanggal_terbit' => ! empty($letter->created_at) ? (string) $letter->created_at : null,
            // Daftar tanggal alpha periode surat untuk rincian di badan surat.
            'alpha_dates' => $alphaDates,
        ];

        $html = view('members.guru.surat_teguran_pdf', $viewData);
        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->set_option('isRemoteEnabled', true);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = "Surat_Teguran_{$letter->level}_Hari_{$letter->nama_guru}.pdf";
        $dompdf->stream($filename, ['Attachment' => false]);
        exit;
    }
}

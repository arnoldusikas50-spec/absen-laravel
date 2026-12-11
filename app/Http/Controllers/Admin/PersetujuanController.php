<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\Admin\Concerns\PatchAbsensiHarianTable;
use App\Http\Controllers\Admin\Concerns\RecalculatePresensiHelpers;
use App\Http\Controllers\Admin\Concerns\RekapPeriodeHelpers;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\RejectIzinPulangRequest;
use App\Models\AttendanceCorrectionModel;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Models\LeaveModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\CutiKategoriService;
use App\Services\IzinKuotaService;
use App\Services\IzinPulangService;
use App\Services\NotificationService;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Admin Controller untuk persetujuan izin, dinas, koreksi, verifikasi, dan izin pulang awal.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class PersetujuanController extends BaseController
{
    use AttendancePenaltyHelpers;
    use PatchAbsensiHarianTable;
    use RecalculatePresensiHelpers;
    use RekapPeriodeHelpers;

    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * List pending Dinas requests.
     * LEFT JOIN + fallback nama agar baris tetap tampil walau data guru
     * terhapus sebagian (kasus tsb tetap bisa diproses/ditolak).
     */
    public function pendingDinas(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $bulanIni = date('m');
        $tahunIni = date('Y');
        [$awalBulanIni, $akhirBulanIni] = $this->rentangBulanTgl(static::intVal($bulanIni), static::intVal($tahunIni));

        $pending = $db->table('absensi_harian as a')
            ->select('a.*', 'u.username', 'u.foto', 'mg.nip')->selectRaw('COALESCE(mg.nama_guru, TRIM(CONCAT_WS(\' \', u.first_name, u.last_name)), u.username) as nama_guru')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->where('a.status_masuk', 'DINAS_PENDING')
            ->orderBy('a.created_at', 'desc')
            ->limit(200)
            ->get();

        // Riwayat dinas yang sudah diverifikasi pada bulan berjalan
        $history = $db->table('absensi_harian as a')
            ->select('a.*', 'u.username', 'u.foto', 'mg.nip')->selectRaw('COALESCE(mg.nama_guru, TRIM(CONCAT_WS(\' \', u.first_name, u.last_name)), u.username) as nama_guru')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->whereIn('a.status_masuk', ['DINAS_APPROVED', 'DINAS_REJECTED', 'DINAS'])
            ->where('a.tgl', '>=', $awalBulanIni)
            ->where('a.tgl', '<', $akhirBulanIni)
            ->orderBy('a.updated_at', 'desc')
            ->limit(100)
            ->get();

        // Hitung statistik dinas
        $countPending = count($pending);
        $countApproved = $db->table('absensi_harian')
            ->whereIn('status_masuk', ['DINAS_APPROVED', 'DINAS'])
            ->where('tgl', '>=', $awalBulanIni)
            ->where('tgl', '<', $akhirBulanIni)
            ->count();
        $countRejected = $db->table('absensi_harian')
            ->where('status_masuk', 'DINAS_REJECTED')
            ->where('tgl', '>=', $awalBulanIni)
            ->where('tgl', '<', $akhirBulanIni)
            ->count();

        $stats = [
            'pending' => $countPending,
            'approved' => $countApproved,
            'rejected' => $countRejected,
            // Total = seluruh antrean pending + yang sudah diproses bulan ini
            'total' => $countPending + $countApproved + $countRejected,
        ];

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_dinas', [
            'title' => 'Verifikasi Dinas Luar',
            'judul' => 'Verifikasi Dinas',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
            'history' => $history,
            'stats' => $stats,
        ]);
    }

    /**
     * List pending Permit (Izin/Sakit) requests
     */
    public function pendingPermits(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();

        // Use LeaveModel logic but with join
        $pending = $db->table('absensi_izin as a')
            ->select('a.*', 'mg.nama_guru', 'u.username', 'u.foto', 'mg.nip')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->where('a.status', 'pending') // fixed: was `0` (integer), now proper VARCHAR
            ->orderByDesc(DB::raw('COALESCE(a.created_at, a.updated_at, a.tgl_mulai)'))
            ->orderByDesc('a.id')
            ->get();

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_permits', [
            'title' => 'Verifikasi Izin/Sakit',
            'judul' => 'Verifikasi Izin/Sakit',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
        ]);
    }

    /**
     * Approve Permit (Izin/Sakit/Cuti/Dinas)
     */
    public function approvePermit(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiIzinTable();

        $db = DB::connection();
        $builder = $db->table('absensi_izin');
        $permit = $builder->where('id', $id)->first();

        if (! $permit) {
            return $this->respond(false, 'Data pengajuan tidak ditemukan');
        }

        $statusStr = strtolower(trim(static::strVal($permit->status)));
        if ($statusStr === 'approved' || $statusStr === '1') {
            return $this->respond(false, 'Pengajuan ini sudah disetujui sebelumnya');
        }

        // Approver tidak boleh menyetujui pengajuannya sendiri. Guru yang
        // rangkap jabatan (panitia/kepsek) sebelumnya bisa menyetujui izin
        // miliknya sendiri, dan approval itu menulis baris absensi atas nama
        // mereka — tanpa tinjauan siapa pun.
        if ($this->adalahPemohon($permit)) {
            return $this->respond(false, 'Anda tidak dapat menyetujui pengajuan Anda sendiri', null, null, 403);
        }

        // Transaksi: gagal di tengah jalan tidak menyisakan setengah hari terproses.
        DB::beginTransaction();
        try {
            // 1. Update Permit Status to 'approved' — atomik: hanya baris pending
            // yang bisa berpindah, cegah double-approve dua admin paralel.
            $updateData = [
                'status' => 'approved',
                'verified_by' => auth()->id(),
                'verified_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $affected = $db->table('absensi_izin')
                ->where('id', $id)->where('status', 'pending')
                ->update($updateData);

            if ($affected !== 1) {
                DB::rollBack();

                return $this->respond(false, 'Status sudah diproses admin lain. Muat ulang halaman.');
            }

            // 2. Get Settings for Points
            $settingModel = new AttendanceSettingModel;
            $setting = $settingModel->first();
            $pointIzin = $setting->point_izin ?? 0;
            $pointSakit = $setting->point_sakit ?? 0;

            $jenisUpper = strtoupper(static::strVal($permit->jenis));
            if ($jenisUpper === 'SAKIT') {
                $point = $pointSakit;
                $statusMasuk = 'SAKIT';
            } elseif ($jenisUpper === 'CUTI') {
                $point = (int) ($setting->point_cuti ?? 0);
                $statusMasuk = 'CUTI';
            } elseif ($jenisUpper === 'DINAS' || strpos($jenisUpper, 'DINAS') !== false) {
                $point = (int) ($setting->point_hadir ?? 10);
                $statusMasuk = 'DINAS_APPROVED';
            } else {
                $point = $pointIzin;
                $statusMasuk = 'IJIN';
            }

            // 3. Update Attendance for Date Range
            $start = (strtotime(static::strVal($permit->tgl_mulai)) ?: time());
            $end = (strtotime(static::strVal($permit->tgl_selesai)) ?: time());
            $attendanceModel = new AttendanceModel;

            // Konteks libur dari IzinKuotaService — definisi "libur" yang sama
            // dengan yang dipakai saat menghitung kuota guru. Sebelumnya approve
            // punya salinan sendiri (mingguan + jadwal kerja + nasional) yang
            // bisa berbeda dari IzinKuotaService, sehingga kuota yang dibaca
            // guru dan baris absensi yang ditulis approve bisa menghitung
            // jumlah hari yang tidak sama.
            $svcLibur = new IzinKuotaService;

            // Dipakai sync surat teguran setelah commit.
            $globalSetting = $this->getSettingRow();

            $punyaIzinId = Schema::hasColumn('absensi_harian', 'izin_id');

            // IJIN/SAKIT/CUTI adalah status absen netral: tidak punya jam
            // kehadiran. DINAS_APPROVED dihitung sebagai HADIR.
            $isAbsenNetral = in_array($statusMasuk, ['IJIN', 'IZIN', 'SAKIT', 'CUTI'], true);

            // Bulan-bulan yang benar-benar ditulis (untuk sync surat teguran).
            $bulanTersentuh = [];

            // Tanggal yang dilewati karena sudah ada scan asli guru.
            $dilewatiScanAsli = [];

            for ($i = $start; $i <= $end; $i = (strtotime('+1 day', $i) ?: time())) {
                $date = date('Y-m-d', $i);

                if ($svcLibur->isLibur($date)) {
                    continue;
                }

                $existing = $attendanceModel->where('user_id', $permit->user_id)->where('tgl', $date)->first();

                // Menimpanya ke baris yang SUDAH berisi scan asli menghapus
                // bukti kehadiran guru. Setelah itu deletePermit() melihat
                // "jam kosong + status izin" dan menganggap baris itu otomatis,
                // lalu MENGHAPUSNYA — scan asli lenyap tanpa jejak.
                //
                // Aturan: hari yang sudah ada scan asli dibiarkan utuh dan
                // dilaporkan balik ke admin, untuk SEMUA jenis pengajuan.
                // Termasuk dinas: status DINAS_APPROVED yang menimpa scan
                // ONTIME/LATE ikut menol-kan denda (kredit hantu bila bulan itu
                // sudah dibayar) dan menghapus telat_menit, lalu penolakan
                // pengajuan mengubah hari yang sebenarnya hadir itu menjadi ALPHA.
                if ($existing && ! empty($existing->jam_masuk)) {
                    $dilewatiScanAsli[] = $date;

                    continue;
                }

                $bulanTersentuh[date('Y-m', $i)] = true;

                $data = [
                    'user_id' => $permit->user_id,
                    'tgl' => $date,
                    'status_masuk' => $statusMasuk,
                    'status_pulang' => $statusMasuk,
                    'points' => $point,
                    'denda' => 0,
                    'keterangan_denda' => null,
                    'telat_menit' => 0,
                    'pulang_cepat_menit' => 0,
                    'keterangan' => $permit->keterangan ?? "Pengajuan {$permit->jenis}",
                ];

                // Penanda asal: tanpa ini revert tidak bisa membedakan baris
                // yang dibuat pengajuan ini dari baris milik guru/admin.
                if ($punyaIzinId) {
                    $data['izin_id'] = static::intVal($permit->id);
                }

                // Dinas (DINAS_APPROVED) mempertahankan jam_masuk/jam_pulang
                // karena dihitung sebagai HADIR (guru bertugas, bukan bolos).
                // IJIN/SAKIT/CUTI tetap mengosongkan jam — tapi baris seperti
                // itu hanya mungkin kosong di titik ini, karena hari yang punya
                // scan asli sudah dilewati di atas.
                if ($existing) {
                    if ($isAbsenNetral) {
                        $data['jam_masuk'] = null;
                        $data['jam_pulang'] = null;
                    }
                    $attendanceModel->where('id', $existing->id)->update($data);
                    $logAction = 'UPDATE';
                    $logId = $existing->id;
                } else {
                    $data['jam_masuk'] = null;
                    $data['jam_pulang'] = null;
                    $logId = $attendanceModel->newQuery()->insertGetId($data);
                    $logAction = 'INSERT';
                }

                (new PoinHistoryModel)->syncAttendancePoint($logId);
            }

            DB::commit();

            // Jejak keputusan penyetuju. Sebelum ini hanya absensi_izin.updated_at
            // yang tersisa — tidak ada yang mencatat siapa menyetujui, kapan, dan
            // hari mana yang sengaja tidak diubah.
            try {
                (new AuditLogModel)->log('absensi_izin', static::intVal($id), 'APPROVE', static::intVal($permit->user_id), $this->getUserId(),
                    ['status' => static::strVal($permit->status ?? '')],
                    [
                        'status' => 'approved',
                        'hari_dilewati' => $dilewatiScanAsli,
                        'bulan_tersentuh' => array_keys($bulanTersentuh),
                    ],
                    'Persetujuan '.$permit->jenis.' '.date('d/m/Y', $start).'–'.date('d/m/Y', $end));
            } catch (\Throwable $ex) {
                Log::error('Audit approvePermit gagal: '.$ex->getMessage());
            }

            // Evaluasi dan sinkronisasi pembatalan surat teguran untuk SEMUA bulan
            // yang tersentuh (izin lintas bulan sebelumnya hanya sync bulan awal).
            try {
                $penaltySvc = new AttendancePenaltyService;
                $periode = array_keys($bulanTersentuh);
                if (empty($periode)) {
                    $periode = [date('Y-m', $start)];
                }
                foreach ($periode as $ym) {
                    [$thnSync, $blnSync] = array_map('intval', explode('-', $ym));
                    $penaltySvc->syncSuratTeguranOnAttendanceChange(static::intVal($permit->user_id), $blnSync, $thnSync, $globalSetting);
                }
            } catch (\Throwable $ex) {
            }

            // Notifikasi izin disetujui (best-effort)
            try {
                $catatan = static::strVal($this->request->input('catatan') ?? $this->request->input('note'));

                // Admin wajib tahu hari mana yang TIDAK berubah dan kenapa —
                // tanpa iniapprove terlihat berhasil padahal absensi tidak
                // sama sekali bergerak untuk tanggal-tanggal itu.
                if (! empty($dilewatiScanAsli)) {
                    $catatan = trim(
                        ($catatan !== '' ? $catatan.' | ' : '')
                        .count($dilewatiScanAsli)
                        .' hari dilewati karena sudah ada scan kehadiran: '
                        .implode(', ', $dilewatiScanAsli)
                    );
                }

                $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $permit->user_id)->first();
                $namaGuru = $guruRow->nama_guru ?? 'Guru';
                (new NotificationService)->notifyPermitApproved(
                    $namaGuru,
                    static::strVal($permit->jenis ?? ''),
                    date('d/m/Y', $start),
                    date('d/m/Y', $end),
                    static::intVal($permit->user_id ?? 0),
                    $catatan
                );
            } catch (\Throwable $ex) {
                Log::error('Notifikasi izin disetujui gagal: '.$ex->getMessage());
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve permit gagal: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()."\n".$e->getTraceAsString());

            return $this->respond(false, 'Gagal menyetujui pengajuan — periksa log aplikasi.', null, null, 500);
        }

        $pesan = 'Pengajuan '.$permit->jenis.' berhasil disetujui dan absensi diperbarui';
        if (empty($bulanTersentuh)) {
            $pesan .= ' (catatan: tidak ada hari kerja yang perlu ditulis pada rentang ini)';
        }
        if (! empty($dilewatiScanAsli)) {
            $pesan .= ' (catatan: '.count($dilewatiScanAsli)
                .' hari tidak diubah karena sudah ada scan kehadiran: '
                .implode(', ', $dilewatiScanAsli).')';
        }

        return $this->respond(true, $pesan);
    }

    /**
     * Reject Permit (Izin/Sakit/Cuti)
     */
    public function rejectPermit(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiIzinTable();

        $db = DB::connection();
        $builder = $db->table('absensi_izin');
        $permit = $builder->where('id', $id)->first();

        if (! $permit) {
            return $this->respond(false, 'Data pengajuan tidak ditemukan');
        }

        $statusStr = strtolower(trim(static::strVal($permit->status)));
        if ($statusStr === 'rejected' || $statusStr === '2') {
            return $this->respond(false, 'Pengajuan ini sudah ditolak sebelumnya');
        }

        // Sama seperti approve: penolakan oleh pemohon sendiri tetap menulis
        // ALPHA + denda atas namanya tanpa tinjauan orang lain.
        if ($this->adalahPemohon($permit)) {
            return $this->respond(false, 'Anda tidak dapat memproses pengajuan Anda sendiri', null, null, 403);
        }

        $alasan = static::strVal($this->request->input('alasan')) ?: 'Ditolak oleh admin/panitia';

        // Update Permit Status to 'rejected'
        $updateData = [
            'status' => 'rejected',
            'verifikasi_catatan' => $alasan,
            'verified_by' => auth()->id(),
            'verified_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        DB::beginTransaction();
        try {
            // Atomik: hanya baris pending/approved yang bisa ditolak.
            // Cegah double-reject dua admin paralel (keduanya menulis ALPHA).
            $affected = $db->table('absensi_izin')
                ->where('id', $id)->whereIn('status', ['pending', 'approved'])
                ->update($updateData);
            if ($affected !== 1) {
                DB::rollBack();

                return $this->respond(false, 'Status sudah diproses admin lain. Muat ulang halaman.');
            }

            // Kembalikan absensi_harian pada periode izin yang ditolak:
            // catatan izin (IJIN/SAKIT/CUTI/DINAS_APPROVED) dibatalkan → baris
            // dikembalikan ke keadaan sebelumnya (tanpa status izin) agar guru
            // dihitung sebagai ALPHA/ALPA jika memang tidak hadir.
            // Nominal mengikuti cron: flat + poin alpa (dengan cap bulanan),
            // bukan 0 — agar tidak ada alpha gratis sebelum recalc berjalan.
            $absenSetReject = (new AttendanceSettingModel)->first() ?? (object) [];
            $baseAlphaReject = (float) ($absenSetReject->denda_alpha_per_hari ?? 5000);
            $pointAlphaReject = abs(static::intVal($absenSetReject->point_alpa ?? 5));
            $penaltyReject = new AttendancePenaltyService;
            $start = (strtotime(static::strVal($permit->tgl_mulai)) ?: time());
            $end = (strtotime(static::strVal($permit->tgl_selesai)) ?: time());
            $globalSetting = $this->getSettingRow();
            $bulanTersentuhReject = [];
            $jadiAlphaReject = 0;

            // Baris absensi hanya ditulis saat APPROVE. Menolak pengajuan
            // yang masih PENDING tidak menulis apa pun, jadi tidak ada yang
            // perlu dikembalikan.
            //
            // Tanpa gerbang ini, blok di bawah akan membaca baris IJIN/SAKIT/
            // CUTI yang berizin_id NULL — misalnya hasil input absen manual
            // admin pada tanggal yang sama — lalu mengubahnya jadi ALPHA dan
            // menagih denda ke guru yang justru sedang menyetujui izin.
            $pernahDisetujui = strtolower(trim(static::strVal($permit->status ?? ''))) === 'approved';
            $permitStatusReject = $penaltyReject->normalizeIzinStatus(static::strVal($permit->jenis ?? ''));
            $svcLiburReject = $pernahDisetujui ? new IzinKuotaService : null;

            for ($i = $start; $pernahDisetujui && $i <= $end; $i = (strtotime('+1 day', $i) ?: time())) {
                $date = date('Y-m-d', $i);

                if ($svcLiburReject->isLibur($date)) {
                    continue;
                }

                $existing = $db->table('absensi_harian')
                    ->where('user_id', $permit->user_id)
                    ->where('tgl', $date)
                    ->first();

                if (! $existing) {
                    continue;
                }

                $currentStatus = strtoupper(static::strVal($existing->status_masuk ?? ''));
                $isIzinStatus = in_array($currentStatus, ['IJIN', 'IZIN', 'SAKIT', 'CUTI', 'DINAS_APPROVED', 'DINAS'], true)
                                  || strpos($currentStatus, 'DINAS') === 0;

                if (! $isIzinStatus) {
                    continue;
                }

                // Hanya baris yang benar-benar ditulis pengajuan ini yang
                // boleh diubah jadi ALPHA. Tanpa penyaringan ini, hari yang
                // statusnya kebetulan IJIN/SAKIT/CUTI karena alasan lain
                // bisa ikut diganti ALPHA lalu didenda ke guru yang
                // sebenarnya hadir.
                if (! AttendanceModel::apakahMilikIzin($existing, static::intVal($id), $permitStatusReject)) {
                    continue;
                }

                // Hapus jejak izin: kembalikan ke ALPHA (tanpa catatan izin)
                // Cap dengan lock (dalam transaksi) seperti check-in/cron agar
                // dua writer paralel tidak sama-sama lolos batas bulanan.
                $ketAlphaReject = 'Alpa (Rp '.number_format($baseAlphaReject, 0, ',', '.').')';
                $cappedReject = $penaltyReject->applyMonthlyCap(static::intVal($permit->user_id), $date, $baseAlphaReject, $absenSetReject, static::intVal($existing->id), true);
                $dendaReject = static::floatVal($cappedReject['total']);
                if ($cappedReject['capped']) {
                    $ketAlphaReject .= ' (dibatasi cap bulanan Rp '.number_format($dendaReject, 0, ',', '.').')';
                }
                $bulanTersentuhReject[substr(static::strVal($date), 0, 7)] = true;
                $db->table('absensi_harian')->where('id', $existing->id)->update([
                    'status_masuk' => 'ALPHA',
                    'status_pulang' => 'ALPHA',
                    'points' => -$pointAlphaReject,
                    'denda' => $dendaReject,
                    'keterangan_denda' => $ketAlphaReject,
                    'keterangan' => 'Ditolak: '.$alasan,
                    'catatan' => $alasan,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                $jadiAlphaReject++;
            }

            DB::commit();

            // Jejak keputusan penolakan: penolakan mengubah hari izin menjadi
            // ALPHA + denda, jadi "siapa yang menolak dan berapa hari yang
            // ikut jadi alpa" harus tercatat, bukan cuma verifikasi_catatan.
            try {
                (new AuditLogModel)->log('absensi_izin', static::intVal($id), 'REJECT', static::intVal($permit->user_id), $this->getUserId(),
                    ['status' => static::strVal($permit->status ?? '')],
                    [
                        'status' => 'rejected',
                        'alasan' => $alasan,
                        'jadi_alpha' => $jadiAlphaReject,
                        'bulan_terpengaruh' => array_keys($bulanTersentuhReject),
                    ],
                    'Penolakan '.$permit->jenis.' '.date('d/m/Y', $start).'–'.date('d/m/Y', $end));
            } catch (\Throwable $ex) {
                Log::error('Audit rejectPermit gagal: '.$ex->getMessage());
            }

            // Surat yang seharusnya hidup lagi (revert ke ALPHA) disinkronkan
            // segera per bulan tersentuh — sebelumnya menunggu cron evaluasi
            // 7/14/21 sehingga surat tertunda berhari-hari.
            try {
                $periodeReject = array_keys($bulanTersentuhReject);
                if (empty($periodeReject)) {
                    $periodeReject = [date('Y-m', $start)];
                }
                foreach ($periodeReject as $ym) {
                    [$thnR, $blnR] = array_map('intval', explode('-', $ym));
                    $penaltyReject->syncSuratTeguranOnAttendanceChange(static::intVal($permit->user_id), $blnR, $thnR, $globalSetting);
                }
            } catch (\Throwable $ex2) {
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject permit gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak pengajuan — periksa log aplikasi.', null, null, 500);
        }

        // Send Notification
        try {
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $permit->user_id)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notifService = new NotificationService;
            // Pakai $alasan (sudah di-fallback 'Ditolak oleh admin/panitia') —
            // bukan getPost('catatan'/'note') yang tidak pernah dikirim form
            // ini (field-nya bernama 'alasan'), sehingga guru tidak tahu alasan.
            $notifService->notifyPermitRejected(
                $namaGuru,
                static::strVal($permit->jenis ?? ''),
                static::intVal($permit->user_id ?? 0),
                static::strVal($alasan)
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi izin ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Pengajuan ditolak');
    }

    /**
     * Approve Dinas Request.
     * Transisi atomik dalam transaksi: gagal di tengah tak menyisakan
     * absensi terupdate tanpa status, atau status tanpa ledger poin.
     */
    public function approveDinas(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID dinas tidak valid');
        }

        $db = DB::connection();
        $attendance = $this->attendanceModel->find($id);
        if (! $attendance) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($attendance->status_masuk !== 'DINAS_PENDING') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        if ($this->adalahPemohon($attendance)) {
            return $this->respond(false, 'Anda tidak dapat menyetujui pengajuan Anda sendiri', null, null, 403);
        }

        // Poin dinas konsisten dengan modul lain via service terpusat
        $absenSettingModel = new AttendanceSettingModel;
        $setting = $absenSettingModel->first();
        $pointHadir = $setting
            ? (new AttendancePenaltyService)->getStatusPoints('DINAS', $setting)
            : 10;
        if ($pointHadir <= 0) {
            $pointHadir = 10;
        }

        $updateData = [
            'status_masuk' => 'DINAS_APPROVED',
            'status_pulang' => 'DINAS_APPROVED',
            'points' => static::intVal($pointHadir),
            'denda' => 0,
            'keterangan_denda' => null,
            'telat_menit' => 0,
            'pulang_cepat_menit' => 0,
        ];

        DB::beginTransaction();
        try {
            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
                ->update($updateData);

            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            // Dinas retroaktif bisa menggugurkan alpha: sinkronkan surat teguran
            // seperti approve izin/koreksi agar surat usang otomatis dibatalkan.
            try {
                $tglDinas = substr((string) ($attendance->tgl ?? date('Y-m-d')), 0, 10);
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    static::intVal($attendance->user_id),
                    (int) date('m', (strtotime(static::strVal($tglDinas)) ?: time())),
                    (int) date('Y', (strtotime(static::strVal($tglDinas)) ?: time())),
                    $setting
                );
            } catch (\Throwable $e) {
            }

            // AUDIT LOG
            try {
                $auditModel = new AuditLogModel;
                $auditModel->log(
                    'absensi_harian',
                    $id,
                    'UPDATE',
                    $attendance->user_id,
                    $this->getUserId(),
                    (array) $attendance,
                    $updateData,
                    'Dinas Disetujui Admin'
                );
            } catch (\Throwable $ex) {
                Log::error('Failed to create audit log: '.$ex->getMessage());
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve dinas gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyetujui dinas — periksa log aplikasi.', null, null, 500);
        }

        // Send Notification (grup + guru). Best-effort, setelah transaksi.
        try {
            $dinasUserId = static::intVal($attendance->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $dinasUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notifService = new NotificationService;
            $notifService->notifyDinasApproved(
                $namaGuru,
                (string) ($attendance->tgl ?? date('Y-m-d')),
                $dinasUserId,
                static::strVal($this->request->input('catatan') ?? $this->request->input('note'))
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi dinas gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Dinas disetujui. Poin +'.static::intVal($pointHadir).' diberikan.');
    }

    /**
     * Reject Dinas Request.
     * Klaim palsu tidak boleh berbuah poin: ledger direset ke 0.
     * Alasan wajib agar guru tahu dasar penolakan.
     */
    public function rejectDinas(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID dinas tidak valid');
        }

        $db = DB::connection();
        $attendance = $this->attendanceModel->find($id);
        if (! $attendance) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($attendance->status_masuk !== 'DINAS_PENDING') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        if ($this->adalahPemohon($attendance)) {
            return $this->respond(false, 'Anda tidak dapat menolak pengajuan Anda sendiri', null, null, 403);
        }

        $alasan = trim(static::strVal($this->request->input('alasan') ?? ''));
        if (mb_strlen(static::strVal($alasan)) < 5 || mb_strlen(static::strVal($alasan)) > 500) {
            return $this->respond(false, 'Alasan penolakan wajib diisi (5–500 karakter)');
        }

        // Preservasi keterangan awal guru agar tidak hilang tertimpa
        $ketAwal = trim(static::strVal($attendance->keterangan ?? ''));
        $ketTolak = 'Dinas ditolak: '.$alasan.($ketAwal !== '' ? ' | Ket awal: '.mb_substr($ketAwal, 0, 200) : '');
        $updateData = [
            'status_masuk' => 'DINAS_REJECTED',
            'status_pulang' => 'DINAS_REJECTED',
            'points' => 0,
            'denda' => 0,
            'keterangan_denda' => null,
            'keterangan' => mb_substr($ketTolak, 0, 500),
        ];

        DB::beginTransaction();
        try {
            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
                ->update($updateData);

            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            // AUDIT LOG
            try {
                $auditModel = new AuditLogModel;
                $auditModel->log(
                    'absensi_harian',
                    $id,
                    'UPDATE',
                    $attendance->user_id,
                    $this->getUserId(),
                    (array) $attendance,
                    $updateData,
                    'Dinas Ditolak Admin: '.$alasan
                );
            } catch (\Throwable $ex) {
                Log::error('Failed to create audit log: '.$ex->getMessage());
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject dinas gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak dinas — periksa log aplikasi.', null, null, 500);
        }

        // Send Notification (grup + guru). Best-effort, setelah transaksi.
        try {
            $dinasUserId = static::intVal($attendance->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $dinasUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notifService = new NotificationService;
            // Alasan wajib diisi admin (min 5 karakter) — kirim ke guru agar
            // pengajuan yang ditolak tidak menggantung tanpa penjelasan.
            $notifService->notifyDinasRejected(
                $namaGuru,
                (string) ($attendance->tgl ?? date('Y-m-d')),
                $dinasUserId,
                $alasan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi dinas ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Dinas ditolak. Poin dikembalikan ke 0.');
    }

    /**
     * List pending correction requests
     */
    public function pendingKoreksi(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        // Ensure correction table schema
        $this->patchAbsensiKoreksiTable();

        $correctionModel = new AttendanceCorrectionModel;
        $pending = $correctionModel->getPendingWithDetails();
        $history = $correctionModel->getHistoryWithDetails(100);

        $oldestPending = null;
        foreach ($pending as $p) {
            if ($oldestPending === null || $p->created_at < $oldestPending) {
                $oldestPending = $p->created_at;
            }
        }
        $summaryKoreksi = [
            'pending' => count($pending),
            'oldest' => $oldestPending,
            'history' => count($history),
        ];

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_koreksi', [
            'title' => 'Koreksi Absensi Manual',
            'judul' => 'Koreksi Absensi',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
            'history' => $history,
            'summaryKoreksi' => $summaryKoreksi,
        ]);
    }

    /**
     * Approve Correction Request.
     * Seluruh penulisan (absensi + ledger poin + status koreksi) dalam satu
     * transaksi; transisi status memakai guard atomik agar dua admin yang
     * memproses bersamaan tidak menimbulkan hitungan ganda.
     */
    public function approveKoreksi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID koreksi tidak valid');
        }

        $correctionModel = new AttendanceCorrectionModel;
        $correction = $correctionModel->find($id);

        if (! $correction) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($correction->status !== 'pending') {
            return $this->respond(false, 'Sudah diproses sebelumnya');
        }

        $autoReject = function (string $note) use ($correctionModel, $id) {
            $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'rejected',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
                'admin_note' => $note,
            ]);
        };

        // Whitelist field: cegah mass-assignment kolom points/denda/status/user_id
        // lewat field_name koreksi.
        if (! in_array($correction->field_name, ['jam_masuk', 'jam_pulang'], true)) {
            $autoReject('Field koreksi tidak didukung (otomatis ditolak sistem)');

            return $this->respond(false, 'Field koreksi tidak didukung');
        }

        // Validasi nilai jam HH:MM[:SS] / datetime valid
        $timeOnly = $correction->new_value;
        $datePart = null;
        if (strlen(static::strVal($timeOnly)) > 8) {
            $parts = explode(' ', static::strVal($timeOnly));
            $datePart = $parts[0];
            $timeOnly = end($parts);
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', static::strVal($timeOnly))) {
            $autoReject('Nilai jam tidak valid (otomatis ditolak sistem)');

            return $this->respond(false, 'Nilai jam koreksi tidak valid');
        }

        // Apply the correction to attendance — data absen harus masih ada
        $att = $this->attendanceModel->find($correction->attendance_id);
        if (! $att) {
            $autoReject('Data absensi terkait tidak ditemukan (otomatis ditolak sistem)');

            return $this->respond(false, 'Data absensi terkait sudah tidak ditemukan');
        }

        // Baris proteksi (dinas/WFH/izin sah/alpha) tidak boleh diubah via koreksi jam —
        // koreksi jam pada baris tersebut akan menimpa status resmi menjadi ONTIME/LATE.

        $attStMasuk = strtoupper(static::strVal($att->status_masuk ?? ''));
        $attStPulang = strtoupper(static::strVal($att->status_pulang ?? ''));
        $attIsWfh = (! empty($att->is_wfh ?? 0)) || $attStMasuk === 'WFH' || $attStPulang === 'WFH';
        $attIsLeave = in_array($attStMasuk, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true)
            || in_array($attStPulang, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true);
        if ($attIsWfh || $attIsLeave || in_array($attStMasuk, ['ALPHA', 'ALPA'], true)) {
            $autoReject('Baris '.$attStMasuk.' tidak bisa dikoreksi jamnya (otomatis ditolak sistem)');

            return $this->respond(false, 'Baris '.$attStMasuk.' tidak bisa dikoreksi jamnya');
        }

        // --- Auto Recalculate Status and Points ---
        $updateData = [];

        // Get Settings
        $absenSettingModel = new AttendanceSettingModel;
        $absenSet = $absenSettingModel->first();

        $db = DB::connection();
        $tgl = $att->tgl;
        $dayOfWeek = date('N', (strtotime(static::strVal($tgl)) ?: time()));
        $attUserId = static::intVal($att->user_id ?? 0);

        // Koreksi hanya mengubah nilai waktu pada tanggal yang sama dengan data absen.
        // Nilai disimpan dinormalisasi mengikuti tanggal absen (hindari selisih hari).
        if ($datePart && $datePart !== substr(static::strVal($tgl), 0, 10)) {
            $autoReject('Tanggal koreksi tidak sama dengan tanggal absen (otomatis ditolak sistem)');

            return $this->respond(false, 'Tanggal koreksi harus sama dengan tanggal absen');
        }
        $updateData[$correction->field_name] = date('Y-m-d H:i:s', (strtotime($tgl.' '.$timeOnly) ?: time()));

        // Jadwal global opsional (tabel boleh belum ada) — fallback ke setting/shift
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            try {
                $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
            } catch (\Throwable $e) {
                Log::error('[approveKoreksi] jadwal: '.$e->getMessage());
                $jadwal = null;
            }
        }

        // Determine Limits: shift per guru (bila ditugaskan) → jadwal → setting
        $shiftModel = new ShiftModel;
        $workSchedule = $shiftModel->getScheduleForUser($attUserId, static::intVal($dayOfWeek), $jadwal, $absenSet);
        $jamMasukLimit = $workSchedule['jam_masuk'];
        $jamPulangLimit = $workSchedule['jam_pulang'];
        $shiftGrace = (int) ($workSchedule['grace_menit'] ?? ($absenSet->grace_period ?? 15));

        // --- 1. Handle Masuk Correction ---
        if ($correction->field_name === 'jam_masuk') {
            // Rumus baku AttendancePolicy — identik dengan check-in wajah,
            // scan QR, rekap, dan recalculasi bulanan.
            $hit = AttendancePolicy::telat($tgl, $timeOnly ?? '', [
                'jam_masuk' => $jamMasukLimit,
                'grace_menit' => $shiftGrace,
            ]);

            $masukDenda = 0;
            $masukKeteranganDenda = null;

            if ($hit['status'] === 'ONTIME') {
                $updateData['status_masuk'] = 'ONTIME';
                $updateData['telat_menit'] = 0;
                $masukPoints = ($hit['datang_awal_menit'] > 0)
                    ? $this->calculateProgressiveRewardPoints($hit['datang_awal_menit'], $absenSet)
                    : 0;
            } else {
                $updateData['status_masuk'] = 'LATE';
                $updateData['telat_menit'] = $hit['telat_menit'];
                $calc = $this->calculateProgressivePenalty($hit['telat_menit'], $absenSet, 'Telat Masuk');
                $masukPoints = -1 * $calc['points'];
                $masukDenda = $calc['denda'];
                $masukKeteranganDenda = $calc['keterangan'];
            }

            $updateData['datang_awal_menit'] = $hit['datang_awal_menit'];

            // Calculate Pulang Points (Keep existing status)
            $pulangPoints = 0;
            $pulangDenda = 0;
            $pulangKeteranganDenda = null;
            $statusPulang = $att->status_pulang;
            $pulangCepatMenit = $att->pulang_cepat_menit ?? 0;
            if ($statusPulang === 'EARLY' && ! $this->izinPulangMenahanPenalti($att)) {
                $calcOut = $this->calculateProgressivePenalty($pulangCepatMenit, $absenSet, 'Pulang Awal');
                $pulangPoints = -1 * $calcOut['points'];
                $pulangDenda = $calcOut['denda'];
                $pulangKeteranganDenda = $calcOut['keterangan'];
            } elseif ($statusPulang === 'ONTIME' && static::intVal($att->pulang_akhir_menit ?? 0) > 0) {
                // Porsi pulang akhir ikut dipertahankan: dulu koreksi jam
                // masuk menghapus reward pulang akhir karena $pulangPoints
                // hanya diisi untuk status EARLY.
                $pulangPoints = $this->calculateProgressiveRewardPoints(static::intVal($att->pulang_akhir_menit), $absenSet);
            }

            $updateData['points'] = $this->terapkanPenaltiLupaPulang(
                $masukPoints + $pulangPoints,
                $att,
                AttendancePolicy::pickTime($att->jam_pulang ?? null),
                Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat'),
                $updateData
            );
            $updateData['denda'] = $masukDenda + $pulangDenda;
            $kets = array_values(array_filter([$masukKeteranganDenda, $pulangKeteranganDenda]));
            $updateData['keterangan_denda'] = $kets ? implode('; ', $kets) : null;
        }

        // --- 2. Handle Pulang Correction ---
        elseif ($correction->field_name === 'jam_pulang') {
            $thresholdPulang = strtotime($tgl.' '.$jamPulangLimit);

            $correctionParamsTime = strtotime($tgl.' '.$timeOnly);

            $pulangAkhirMenit = 0;
            $pulangPoints = 0;
            $pulangDenda = 0;
            $pulangKeteranganDenda = null;

            if ($correctionParamsTime < $thresholdPulang) {
                $updateData['status_pulang'] = 'EARLY';
                $diff = $thresholdPulang - $correctionParamsTime;
                $updateData['pulang_cepat_menit'] = (int) ceil($diff / 60);
                $updateData['pulang_akhir_menit'] = 0;
                // Izin pulang awal pending/approved menahan penalti.
                if (! $this->izinPulangMenahanPenalti($att)) {
                    $calc = $this->calculateProgressivePenalty($updateData['pulang_cepat_menit'], $absenSet, 'Pulang Awal');
                    $pulangPoints = -1 * $calc['points'];
                    $pulangDenda = $calc['denda'];
                    $pulangKeteranganDenda = $calc['keterangan'];
                }
            } else {
                $updateData['status_pulang'] = 'ONTIME';
                $updateData['pulang_cepat_menit'] = 0;
                $pulangPoints = 0;
                if ($correctionParamsTime > $thresholdPulang) {
                    $diffMinutes = (int) floor(($correctionParamsTime - $thresholdPulang) / 60);
                    $pulangAkhirMenit = ($diffMinutes >= 60) ? ($diffMinutes - 60) : 0;
                    if ($pulangAkhirMenit > 0) {
                        $pulangPoints = $this->calculateProgressiveRewardPoints($pulangAkhirMenit, $absenSet);
                    }
                }
            }
            $updateData['pulang_akhir_menit'] = $pulangAkhirMenit;

            // Koreksi yang mengubah hasil menjadi bukan pulang awal membuat
            // klaim izin 'pending' tidak relevan — bersihkan agar tidak
            // menggantung di halaman verifikasi.
            $updateData = $this->clearIzinPulangPendingYatim($updateData, $att);

            // Calculate Masuk Points (Keep existing status)
            $masukPoints = 0;
            $masukDenda = 0;
            $masukKeteranganDenda = null;
            $statusMasuk = $att->status_masuk;
            $telatMenit = $att->telat_menit ?? 0;
            if ($statusMasuk === 'LATE'
                || ($statusMasuk === 'PENDING_VERIFICATION' && static::intVal($telatMenit) > 0)) {
                // Baris PENDING_VERIFICATION yang punya telat_menit tetap
                // berdenda telat: sebelumnya hanya status 'LATE' yang
                // dihitung, jadi mengoreksi jam PULANG saja menghapus denda
                // masuknya tanpa pernah memulihkan status masuknya.
                $calcIn = $this->calculateProgressivePenalty($telatMenit, $absenSet, 'Telat Masuk');
                $masukPoints = -1 * $calcIn['points'];
                $masukDenda = $calcIn['denda'];
                $masukKeteranganDenda = $calcIn['keterangan'];
            } elseif ($statusMasuk === 'ONTIME' && static::intVal($att->datang_awal_menit ?? 0) > 0) {
                // Porsi datang awal ikut dipertahankan: dulu koreksi jam
                // pulang menghapus reward datang awal guru.
                $masukPoints = $this->calculateProgressiveRewardPoints(static::intVal($att->datang_awal_menit), $absenSet);
            }

            $updateData['points'] = $this->terapkanPenaltiLupaPulang(
                $masukPoints + $pulangPoints,
                $att,
                AttendancePolicy::pickTime($updateData['jam_pulang'] ?? ($att->jam_pulang ?? null)),
                Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat'),
                $updateData
            );
            $updateData['denda'] = $masukDenda + $pulangDenda;
            $kets = array_values(array_filter([$masukKeteranganDenda, $pulangKeteranganDenda]));
            $updateData['keterangan_denda'] = $kets ? implode('; ', $kets) : null;
        }
        // ----------------------------------------------

        // Koreksi biasanya menurunkan denda hari itu. Kalau bulan itu sudah
        // dibayar bendahara, memangkas denda membuat sisa menjadi negatif —
        // kredit hantu yang bisa dipakai melunasi bulan lain. Status, jam, dan
        // poin tetap dikoreksi; hanya angkanya yang dipertahankan.
        if (array_key_exists('denda', $updateData)) {
            $dibayarCache = [];
            $dibayarBulan = $this->totalDibayarBulan(
                $attUserId,
                (int) date('n', (strtotime(static::strVal($tgl)) ?: time())),
                (int) date('Y', (strtotime(static::strVal($tgl)) ?: time())),
                $dibayarCache
            );
            $dendaLama = static::floatVal($att->denda ?? 0);
            if ($dibayarBulan > 0 && static::floatVal($updateData['denda']) < $dendaLama) {
                unset($updateData['denda'], $updateData['keterangan_denda']);
            }
        }

        DB::beginTransaction();

        try {
            // Tegakkan cap denda bulanan DI DALAM transaksi dengan lock agar
            // dua approval paralel tidak sama-sama lolos batas (sebelumnya
            // dihitung sebelum transBegin sehingga FOR UPDATE tak berpengaruh).
            if (isset($updateData['denda']) && static::floatVal($updateData['denda']) > 0 && isset($absenSet)) {
                $capService = new AttendancePenaltyService;
                $capped = $capService->applyMonthlyCap(
                    static::intVal($correction->user_id ?? 0),
                    substr(static::strVal($tgl), 0, 10),
                    static::floatVal($updateData['denda']),
                    $absenSet,
                    static::intVal($correction->attendance_id),
                    true
                );
                if ($capped['capped']) {
                    $updateData['denda'] = $capped['total'];
                    $updateData['keterangan_denda'] = trim((static::strVal($updateData['keterangan_denda'] ?? null)).' (dibatasi cap bulanan Rp '.number_format(static::floatVal($capped['total']), 0, ',', '.').')');
                }
            }
            $this->attendanceModel->where('id', $correction->attendance_id)->update($updateData);
            // Sync poin sekali setelah update selesai
            (new PoinHistoryModel)->syncAttendancePoint($correction->attendance_id);

            // Transisi status atomik: gagal bila admin lain sudah memproses duluan
            $affected = $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'approved',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
            ]);

            if ($affected !== 1) {
                throw new \RuntimeException('Koreksi sudah diproses admin lain. Muat ulang halaman.');
            }

            // Koreksi pending lain untuk absensi+field yang sama kini basi
            // (old_value-nya tidak lagi cocok) → tolak otomatis agar tak menimpa.
            $staleCount = 0;
            try {
                $siblings = $db->table('absensi_koreksi')
                    ->select('id')
                    ->where('attendance_id', $correction->attendance_id)
                    ->where('field_name', $correction->field_name)
                    ->where('status', 'pending')
                    ->where('id', '!=', $id)
                    ->get();
                foreach ($siblings as $sib) {
                    $affected = $db->table('absensi_koreksi')->where('id', $sib->id)->where('status', 'pending')->update([
                        'status' => 'rejected',
                        'processed_by' => $this->getUserId(),
                        'processed_at' => date('Y-m-d H:i:s'),
                        'admin_note' => 'Otomatis ditolak: sudah digantikan koreksi lain yang disetujui',
                    ]);
                    if ($affected === 1) {
                        $staleCount++;
                    }
                }
            } catch (\Throwable $ex) {
                Log::error('Sibling koreksi cleanup: '.$ex->getMessage());
            }

            // AUDIT LOG di dalam transaksi yang sama: koreksi adalah aksi
            // finansial (mengubah denda), jadi kegagalan menulis audit
            // wajib membatalkan koreksi — bukan commit tanpa jejak.
            (new AuditLogModel)->log(
                'absensi_harian',
                $correction->attendance_id,
                'UPDATE',
                $correction->user_id,
                $this->getUserId(),
                [$correction->field_name => $correction->old_value],
                $updateData,
                'Koreksi Disetujui: '.$correction->field_name.' -> '.$correction->new_value
            );

            DB::commit();

            // Evaluasi dan sinkronisasi pembatalan surat teguran jika hari alpha gugur
            try {
                $penaltySvc = new AttendancePenaltyService;
                $tglCorr = $tgl;
                $blnCorr = (int) date('n', (strtotime(static::strVal($tglCorr)) ?: time()));
                $thnCorr = (int) date('Y', (strtotime(static::strVal($tglCorr)) ?: time()));
                $penaltySvc->syncSuratTeguranOnAttendanceChange(static::intVal($correction->user_id ?? 0), $blnCorr, $thnCorr, $absenSet ?? null);
            } catch (\Throwable $ex) {
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve Koreksi Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyetujui koreksi — periksa log aplikasi.', null, null, 500);
        }

        // Audit log koreksi sudah ditulis di dalam transaksi di atas.

        // Notifikasi ke guru + grup. Best-effort, setelah transaksi selesai.
        try {
            $notif = new NotificationService;
            $corrUserId = static::intVal($correction->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $corrUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $tglKoreksi = $tgl;
            $notif->notifyKoreksiApproved(
                $namaGuru,
                date('d/m/Y', (strtotime(static::strVal($tglKoreksi)) ?: time())),
                $notif->koreksiFieldLabel(static::strVal($correction->field_name ?? '')),
                $notif->normalizeKoreksiValue(static::strVal($correction->old_value ?? '')),
                $notif->normalizeKoreksiValue(static::strVal($correction->new_value ?? '')),
                $corrUserId,
                static::strVal($this->request->input('note') ?? '')
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi koreksi disetujui gagal: '.$ex->getMessage());
        }

        $msg = 'Koreksi disetujui dan status diperbarui otomatis';
        if ($staleCount > 0) {
            $msg .= " ({$staleCount} pengajuan basi lain ikut ditolak otomatis)";
        }

        return $this->respond(true, $msg);
    }

    /**
     * Reject Correction Request (transisi atomik + audit dalam transaksi).
     */
    public function rejectKoreksi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID koreksi tidak valid');
        }

        $correctionModel = new AttendanceCorrectionModel;
        $correction = $correctionModel->find($id);

        if (! $correction) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($correction->status !== 'pending') {
            return $this->respond(false, 'Sudah diproses sebelumnya');
        }

        $note = trim(static::strVal($this->request->input('note') ?? ''));
        if (mb_strlen(static::strVal($note)) > 500) {
            $note = mb_substr($note, 0, 500);
        }

        $db = DB::connection();
        DB::beginTransaction();

        try {
            $affected = $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'rejected',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
                'admin_note' => $note,
            ]);

            if ($affected !== 1) {
                throw new \RuntimeException('Koreksi sudah diproses admin lain. Muat ulang halaman.');
            }

            // AUDIT LOG
            try {
                $auditModel = new AuditLogModel;
                $auditModel->log(
                    'absensi_koreksi',
                    $id,
                    'UPDATE',
                    $correction->user_id,
                    $this->getUserId(),
                    ['status' => 'pending'],
                    ['status' => 'rejected', 'admin_note' => $note],
                    'Koreksi Ditolak Admin'
                );
            } catch (\Throwable $ex) {
                Log::error('Failed to create audit log: '.$ex->getMessage());
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject koreksi gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak koreksi — periksa log aplikasi.', null, null, 500);
        }

        // Notifikasi ke guru + grup. Best-effort, setelah transaksi selesai.
        try {
            $notif = new NotificationService;
            $corrUserId = static::intVal($correction->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $corrUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $tglKoreksi = $correction->old_value
                && preg_match('/(\d{4}-\d{2}-\d{2})/', static::strVal($correction->old_value), $m) === 1
                ? date('d/m/Y', (strtotime(static::strVal($m[1])) ?: time()))
                : date('d/m/Y');
            $notif->notifyKoreksiRejected(
                $namaGuru,
                $tglKoreksi,
                $notif->koreksiFieldLabel(static::strVal($correction->field_name ?? '')),
                $corrUserId,
                $note
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi koreksi ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Koreksi ditolak');
    }

    /**
     * Antrean verifikasi kehadiran (status PENDING_VERIFICATION).
     * Baris ini dibuat saat guru dengan alpha >= 10 check-in: kehadirannya
     * ditahan sampai admin/panitia memverifikasi (terima → hitung ulang
     * ONTIME/LATE, tolak → ALPHA). Tanpa halaman ini antrean mengendap
     * permanen dan ambang surat teguran macet.
     */
    public function pendingVerifikasi(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $pending = [];
        try {
            $pending = $db->table('absensi_harian as ah')
                ->select('ah.*', 'mg.nama_guru', 'mg.nip')
                ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'ah.user_id')
                ->where('ah.status_masuk', 'PENDING_VERIFICATION')
                ->orderBy('ah.tgl', 'asc')
                ->get();
        } catch (\Throwable $e) {
            Log::error('pendingVerifikasi gagal: '.$e->getMessage());
        }

        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_verifikasi', [
            'title' => 'Verifikasi Kehadiran',
            'judul' => 'Verifikasi Kehadiran',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
        ]);
    }

    /**
     * Terima verifikasi: hitung ulang status dari jam tersimpan
     * (ONTIME/LATE + EARLY bila sudah pulang), cap lock dalam transaksi,
     * transisi atomik, sync poin + surat + notifikasi.
     */
    public function verifyVerifikasi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')->where('id', $id)->first();
        if (! $row) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (strtoupper(static::strVal($row->status_masuk ?? '')) !== 'PENDING_VERIFICATION') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }
        if (empty($row->jam_masuk)) {
            return $this->respond(false, 'Baris tanpa jam masuk tidak bisa diverifikasi terima; tolak saja menjadi ALPHA.');
        }

        $this->patchAbsensiHarianVerifColumns();
        $db = DB::connection();

        $catatan = mb_substr(trim(static::strVal($this->request->input('note') ?? '')), 0, 500);
        $settingModel = new AttendanceSettingModel;
        $setting = $settingModel->first();
        $tanggal = substr(static::strVal($row->tgl), 0, 10);
        $userId = static::intVal($row->user_id);

        DB::beginTransaction();
        try {
            $update = [];
            // pickTime(): zero-date ('0000-00-00 00:00:00') lolos empty() tetapi
            // membuat strtotime gagal, lalu date() atas false mengembalikan
            // epoch — jam masuk terbaca jadi 08:00:00 dan dendanya salah.
            $jamMasukTs = AttendancePolicy::pickTime($row->jam_masuk ?? null);
            $jamPulangTs = AttendancePolicy::pickTime($row->jam_pulang ?? null);
            if ($jamMasukTs === null) {
                throw new \RuntimeException('Jam masuk pada baris ini tidak terbaca; tidak bisa diverifikasi.');
            }
            $this->recalculateCheckin($db, $setting, $tanggal, $jamMasukTs, $userId, $update);
            if ($jamPulangTs !== null) {
                $this->recalculateCheckout($db, $setting, $tanggal, $jamPulangTs, $userId, $update, $row);
            }
            // Cap dengan lock (dalam transaksi).
            if (($update['denda'] ?? 0) > 0) {
                $capped = (new AttendancePenaltyService)->applyMonthlyCap(
                    $userId, $tanggal, static::floatVal($update['denda']), $setting, $id, true
                );
                if ($capped['capped']) {
                    $update['denda'] = $capped['total'];
                    $update['keterangan_denda'] = trim((static::strVal($update['keterangan_denda'] ?? null)).' (dibatasi cap bulanan Rp '.number_format(static::floatVal($capped['total']), 0, ',', '.').')');
                }
            }
            // Sama seperti jalur hitung ulang harian: sisa denda dihitung live
            // dari absensi_harian.denda dikurangi pembayaran, jadi menurunkan
            // denda di bulan yang sudah dibayar bikin saldo negatif.
            $dibayarCache = [];
            $dibayarBulan = $this->totalDibayarBulan(
                $userId,
                (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())),
                (int) date('Y', (strtotime(static::strVal($tanggal)) ?: time())),
                $dibayarCache
            );
            if ($dibayarBulan > 0 && array_key_exists('denda', $update)
                && static::floatVal($update['denda']) < static::floatVal($row->denda ?? 0)) {
                unset($update['denda'], $update['keterangan_denda']);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $update['verified_by'] = auth()->id();
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $update['verified_at'] = date('Y-m-d H:i:s');
            }
            $update['updated_at'] = date('Y-m-d H:i:s');

            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'PENDING_VERIFICATION')
                ->update($update);
            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            try {
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    $userId, (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())), (int) date('Y', ((strtotime(static::strVal($tanggal)) ?: time()) ?: time())), $setting
                );
            } catch (\Throwable $ex) {
            }

            try {
                (new AuditLogModel)->log('absensi_harian', $id, 'UPDATE', $userId, $this->getUserId(),
                    ['status_masuk' => 'PENDING_VERIFICATION'], $update, 'Verifikasi Kehadiran Diterima'.($catatan !== '' ? ': '.$catatan : ''));
            } catch (\Throwable $ex) {
            }

            DB::commit();
            $statusBaru = static::strVal($update['status_masuk'] ?? 'ONTIME');
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Verify verifikasi gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal memverifikasi — periksa log aplikasi.', null, null, 500);
        }

        try {
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $userId)->first();
            (new NotificationService)->notifyVerifikasiDiterima(
                $guruRow->nama_guru ?? 'Guru', $tanggal, $statusBaru, $userId, $catatan !== '' ? $catatan : null
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi verifikasi diterima gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Kehadiran diverifikasi menjadi '.$statusBaru);
    }

    /**
     * Tolak verifikasi: baris menjadi ALPHA + denda flat + cap lock,
     * transisi atomik, sync poin + surat + notifikasi.
     */
    public function rejectVerifikasi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')->where('id', $id)->first();
        if (! $row) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (strtoupper(static::strVal($row->status_masuk ?? '')) !== 'PENDING_VERIFICATION') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        $alasan = mb_substr(trim(static::strVal($this->request->input('note') ?? 'Ditolak oleh admin/panitia')), 0, 500);
        $this->patchAbsensiHarianVerifColumns();
        $db = DB::connection();
        $setting = (new AttendanceSettingModel)->first() ?? (object) [];
        $baseAlpha = (float) ($setting->denda_alpha_per_hari ?? 5000);
        $pointAlpha = abs(static::intVal($setting->point_alpa ?? 5));
        $tanggal = substr(static::strVal($row->tgl), 0, 10);
        $userId = static::intVal($row->user_id);

        DB::beginTransaction();
        try {
            $capped = (new AttendancePenaltyService)->applyMonthlyCap(
                $userId, $tanggal, $baseAlpha, $setting, $id, true
            );
            $denda = static::floatVal($capped['total']);
            $ket = 'Alpa (Rp '.number_format($baseAlpha, 0, ',', '.').')'
                .($capped['capped'] ? ' (dibatasi cap bulanan Rp '.number_format($denda, 0, ',', '.').')' : '');

            $updateTolak = [
                'status_masuk' => 'ALPHA',
                'status_pulang' => 'ALPHA',
                'points' => -$pointAlpha,
                'denda' => $denda,
                'keterangan_denda' => $ket,
                'keterangan' => 'Verifikasi ditolak: '.$alasan,
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            // Denda tidak boleh turun di bawah yang sudah terbayar: bulan yang
            // sudah dibayar tetap tercatat di ledger, jadi menol-kan tagihan
            // hari ini membuka kredit hantu (pola sama di approveKoreksi).
            $cacheTolak = [];
            $dibayarTolak = $this->totalDibayarBulan(
                $userId,
                (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())),
                (int) date('Y', (strtotime(static::strVal($tanggal)) ?: time())),
                $cacheTolak
            );
            if ($dibayarTolak > 0 && $denda < static::floatVal($row->denda ?? 0)) {
                unset($updateTolak['denda'], $updateTolak['keterangan_denda']);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $updateTolak['verified_by'] = auth()->id();
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $updateTolak['verified_at'] = date('Y-m-d H:i:s');
            }

            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'PENDING_VERIFICATION')
                ->update($updateTolak);
            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            try {
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    $userId, (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())), (int) date('Y', ((strtotime(static::strVal($tanggal)) ?: time()) ?: time())), $setting
                );
            } catch (\Throwable $ex) {
            }

            try {
                (new AuditLogModel)->log('absensi_harian', $id, 'UPDATE', $userId, $this->getUserId(),
                    ['status_masuk' => 'PENDING_VERIFICATION'], ['status_masuk' => 'ALPHA'], 'Verifikasi Kehadiran Ditolak: '.$alasan);
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Reject verifikasi gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak verifikasi — periksa log aplikasi.', null, null, 500);
        }

        try {
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $userId)->first();
            (new NotificationService)->notifyVerifikasiDitolak(
                $guruRow->nama_guru ?? 'Guru', $tanggal, $userId, $alasan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi verifikasi ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Verifikasi ditolak, baris menjadi ALPHA');
    }

    /**
     * Total yang sudah dibayarkan (status aktif) untuk satu user satu bulan.
     * Dipakai hitung ulang agar denda tidak pernah turun di bawah uang yang
     * sudah diterima. $cache dipakai bersama sepanjang satu tanggal karena
     * bulan/tahun-nya tetap dan user-nya berulang.
     */
    /**
     * Pengajuan ini milik admin/panitia yang sedang login? Approver tidak boleh
     * memproses permintaannya sendiri: keputusan itulah yang menulis baris
     * absensi atas namanya (IJIN/SAKIT/CUTI/DINAS, atau ALPHA + denda saat
     * ditolak) tanpa tinjauan orang lain.
     */
    private function adalahPemohon(mixed $row): bool
    {
        $approver = (int) (auth()->id() ?? 0);

        return $approver > 0 && is_object($row) && static::intVal($row->user_id ?? 0) === $approver;
    }

    /**
     * List Pending Leave/Permit Requests (Izin/Cuti/Sakit/Dinas)
     */
    public function permits(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiIzinTable();

        $bulan = $this->request->query('bulan') ?? date('m');
        $tahun = $this->request->query('tahun') ?? date('Y');
        $filterStatus = $this->request->query('status') ?? 'all';
        $filterJenis = $this->request->query('jenis') ?? 'all';

        $db = DB::connection();

        $builder = $db->table('absensi_izin as i')
            ->select('i.*', 'u.first_name', 'u.last_name', 'u.username', 'u.foto', 'g.nama_guru', 'g.nip',
                'adm.first_name as verifier_first', 'adm.last_name as verifier_last')
            ->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->leftJoin('users as adm', 'adm.id', '=', 'i.verified_by');

        $bulanTerisi = $bulan !== 'all' && is_numeric($bulan);
        $tahunTerisi = $tahun !== 'all' && is_numeric($tahun);
        if ($bulanTerisi && $tahunTerisi) {
            // Izin yang rentangnya beririsan dengan bulan terfilter
            // (rentang tanggal sargable, bukan MONTH()/YEAR()).
            [$awalFilter, $akhirFilter] = $this->rentangBulanTgl(static::intVal($bulan), static::intVal($tahun));
            $builder->where('i.tgl_mulai', '<', $akhirFilter)
                ->where('i.tgl_selesai', '>=', $awalFilter);
        } else {
            if ($bulanTerisi) {
                // Hanya bulan tanpa tahun memang tidak bisa menjadi satu
                // rentang — pertahankan pencocokan bulan lintas tahun.
                $builder->whereRaw('(MONTH(i.tgl_mulai) = ? OR MONTH(i.tgl_selesai) = ?)', [static::intVal($bulan), static::intVal($bulan)]);
            }
            if ($tahunTerisi) {
                $awalTahun = sprintf('%04d-01-01', static::intVal($tahun));
                $akhirTahun = sprintf('%04d-01-01', static::intVal($tahun) + 1);
                $builder->where(function ($q) use ($awalTahun, $akhirTahun): void {
                    $q->where('i.tgl_mulai', '>=', $awalTahun)->where('i.tgl_mulai', '<', $akhirTahun)
                        ->orWhere('i.tgl_selesai', '>=', $awalTahun)->where('i.tgl_selesai', '<', $akhirTahun);
                });
            }
        }
        if ($filterStatus !== 'all') {
            $builder->where('i.status', strtolower(static::strVal($filterStatus)));
        }
        if ($filterJenis !== 'all') {
            $builder->where('i.jenis', strtolower(static::strVal($filterJenis)));
        }

        // Statistik atas SELURUH hasil terfilter (agregat SQL), bukan
        // hanya halaman yang sedang ditampilkan.
        $totalAll = (clone $builder)->count();
        $approvedCount = (clone $builder)
            ->where(function ($q): void {
                $q->where('i.status', 'approved')->orWhere('i.status', '1');
            })->count();
        $rejectedCount = (clone $builder)
            ->where(function ($q): void {
                $q->where('i.status', 'rejected')->orWhere('i.status', '2');
            })->count();
        $pendingCount = max(0, $totalAll - $approvedCount - $rejectedCount);

        // selectRaw() hanya MENAMBAH kolom ke select bawaan builder
        // (i.*, u.*, ...). Agregat SUM di samping kolom non-agregat tanpa
        // GROUP BY ditolak MySQL (error 1140) — kosongkan kolom bawaan
        // khusus query statistik ini. SQLite menoleransinya sehingga test
        // berbasis sqlite tidak menangkap regresi ini.
        $jenisRow = (clone $builder)->select([])->selectRaw(
            "SUM(CASE WHEN LOWER(COALESCE(i.jenis, '')) = 'sakit' THEN 1 ELSE 0 END) as sakit,"
            ." SUM(CASE WHEN LOWER(COALESCE(i.jenis, '')) = 'cuti' THEN 1 ELSE 0 END) as cuti,"
            ." SUM(CASE WHEN LOWER(COALESCE(i.jenis, '')) = 'dinas' THEN 1 ELSE 0 END) as dinas,"
            ." SUM(CASE WHEN COALESCE(LOWER(i.jenis), '') NOT IN ('sakit', 'cuti', 'dinas') THEN 1 ELSE 0 END) as izin"
        )->first();
        $sakitCount = static::intVal($jenisRow->sakit ?? 0);
        $izinCount = static::intVal($jenisRow->izin ?? 0);
        $cutiCount = static::intVal($jenisRow->cuti ?? 0);
        $dinasCount = static::intVal($jenisRow->dinas ?? 0);

        // Baris lama bisa punya created_at NULL (insert guru sebelum ada
        // timestamp manual). Urutan memakai COALESCE supaya baris seperti
        // itu tidak tenggelam di bawah, lalu id DESC sebagai tie-break.
        // Daftar dipaginasi server-side (25/baris) agar tidak memuat
        // seluruh riwayat izin ke memori dan ke JS Alpine sekaligus.
        $permits = $builder
            ->orderByDesc(DB::raw('COALESCE(i.created_at, i.updated_at, i.tgl_mulai)'))
            ->orderByDesc('i.id')
            ->paginate(25);

        // Get all active teachers for manual input modal
        $teachers = $db->table('users as u')
            ->select('u.id as user_id', 'u.first_name', 'u.last_name', 'g.nama_guru', 'g.nip')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->orderBy('g.nama_guru', 'asc')
            ->get();

        $stats = [
            'total' => $totalAll,
            'pending' => $pendingCount,
            'approved' => $approvedCount,
            'rejected' => $rejectedCount,
            'sakit' => $sakitCount,
            'izin' => $izinCount,
            'cuti' => $cutiCount,
            'dinas' => $dinasCount,
        ];

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.permits', [
            'title' => 'Data & Pengajuan Izin / Cuti Guru',
            'judul' => 'Kelola Izin & Cuti',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'permits' => $permits,
            'teachers' => $teachers,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'filterStatus' => $filterStatus,
            'filterJenis' => $filterJenis,
            'stats' => $stats,
        ]);
    }

    /**
     * Sajikan berkas bukti izin dari disk privat (atau warisan uploads publik).
     * Rute khusus admin: bukti izin memuat dokumen pribadi (surat dokter,
     * tangkapan layar percakapan) dan tidak boleh bisa diunduh publik
     * hanya dengan mengetahui URL-nya.
     */
    public function showBukti(string $filename): mixed
    {
        if (! $this->isAdmin()) {
            return response()->json(['status' => false, 'message' => 'Akses ditolak'], 403);
        }

        $aman = basename($filename);
        if ($aman === '' || preg_match('/[^A-Za-z0-9._-]/', $aman) === 1) {
            abort(404);
        }

        $disk = Storage::disk('private');
        $privatPath = 'izin/'.$aman;
        if ($disk->exists($privatPath)) {
            return response()->file($disk->path($privatPath), [
                'Content-Type' => $disk->mimeType($privatPath) ?: 'application/octet-stream',
                'Content-Disposition' => 'inline; filename="'.$aman.'"',
            ]);
        }

        // Warisan lama sebelum migrasi ke disk privat.
        $legacy = public_path('uploads/izin/'.$aman);
        if (is_file($legacy)) {
            return response()->file($legacy, [
                'Content-Disposition' => 'inline; filename="'.$aman.'"',
            ]);
        }

        abort(404);
    }

    /**
     * Hapus berkas bukti izin dari disk privat dan salinan warisan publik.
     * Menerima nama file saja atau path tersimpan di DB (izin/… atau uploads/izin/…).
     */
    private function hapusBerkasBukti(string $stored): void
    {
        $aman = basename(trim($stored));
        if ($aman === '') {
            return;
        }

        try {
            Storage::disk('private')->delete('izin/'.$aman);
        } catch (\Throwable $e) {
            Log::error('[Persetujuan] hapus bukti privat gagal: '.$e->getMessage());
        }

        $legacy = public_path('uploads/izin/'.$aman);
        if (is_file($legacy)) {
            @unlink($legacy);
        }

        $rel = ltrim(trim($stored), '/');
        if (str_starts_with($rel, 'uploads/') && ! str_contains($rel, '..')) {
            $target = public_path($rel);
            if (is_file($target)) {
                @unlink($target);
            }
        }
    }

    /**
     * Admin Manual Leave Input
     */
    public function saveManualPermit(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiIzinTable();

        $userId = static::intVal($this->request->input('user_id'));
        $jenis = strtolower(trim(static::strVal($this->request->input('jenis') ?? 'izin')));
        $tglMulai = $this->request->input('tgl_mulai');
        $tglSelesai = $this->request->input('tgl_selesai') ?: $tglMulai;
        $keterangan = trim(static::strVal($this->request->input('keterangan') ?? ''));
        $langsungApprove = $this->request->input('langsung_approve') == '1';

        if (! $userId || empty($tglMulai)) {
            return $this->respond(false, 'Guru dan tanggal mulai izin harus diisi');
        }

        // Validasi tanggal & jenis (samakan dengan leaveRequest guru)
        $allowedJenis = ['ijin', 'izin', 'sakit', 'cuti', 'dinas'];
        if (! in_array($jenis, $allowedJenis, true)) {
            return $this->respond(false, 'Jenis pengajuan tidak valid.');
        }
        if ($jenis === 'izin') {
            $jenis = 'ijin';
        }
        try {
            $startObj = new \DateTime(static::strVal($tglMulai));
            $endObj = new \DateTime(static::strVal($tglSelesai));
        } catch (\Throwable $e) {
            return $this->respond(false, 'Format tanggal tidak valid (YYYY-MM-DD).');
        }
        if ($startObj->format('Y-m-d') !== substr(static::strVal($tglMulai), 0, 10)
            || $endObj->format('Y-m-d') !== substr(static::strVal($tglSelesai), 0, 10)) {
            return $this->respond(false, 'Format tanggal tidak valid (YYYY-MM-DD).');
        }
        if ($startObj > $endObj) {
            return $this->respond(false, 'Tanggal mulai tidak boleh setelah tanggal selesai.');
        }
        $tglMulai = $startObj->format('Y-m-d');
        $tglSelesai = $endObj->format('Y-m-d');

        // Guard + insert memakai force di banyak tempat (kategori cuti di
        // bawah, lalu overlap & kuota). Dulu variabelnya baru di-assign SETELAH
        // blok cuti, jadi `!$force` di baris 6104/6109 membaca variabel yang
        // belum ada: peringatan "Undefined variable" (→ 500 saat debug) dan
        // force=1 diabaikan untuk cuti berkategori.
        $force = $this->request->input('force') == '1';

        // ── Kategori cuti (Cuti Tahunan/Besar/Melahirkan/Alasan Penting) ──
        $kategoriCuti = null;
        if ($jenis === 'cuti') {
            $kategoriCuti = strtolower(trim(static::strVal($this->request->input('kategori_cuti'))));
            if ($kategoriCuti !== '') {
                if (! CutiKategoriService::valid($kategoriCuti)) {
                    return $this->respond(false, 'Kategori cuti tidak valid.');
                }

                // Eligibilitas mengikuti aturan pengajuan guru (PNS vs
                // PPPK berbeda hak); force=1 mem-bypass dengan sadar.
                $profilCuti = CutiKategoriService::profil($userId);
                $cekElig = CutiKategoriService::cekEligibilitas($kategoriCuti, $profilCuti, $tglMulai);
                if (! $cekElig['ok'] && ! $force) {
                    return $this->respond(false, $cekElig['pesan'].' Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
                }

                $batasKat = CutiKategoriService::batasHariKategori($kategoriCuti);
                if ($batasKat > 0 && ! $force) {
                    $hariKal = CutiKategoriService::hariKalender($tglMulai, $tglSelesai);
                    if ($hariKal > $batasKat) {
                        return $this->respond(false, 'Maksimal durasi '.CutiKategoriService::label($kategoriCuti).' adalah '.$batasKat.' hari. Pengajuan: '.$hariKal.' hari. Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
                    }
                }
            } else {
                $kategoriCuti = null;
            }
        }

        // Guard overlap + kuota (samakan leaveRequest guru). Admin boleh
        // override sadar dengan force=1 (mis. backfill arsip).
        //
        // Perhitungan kuota memanggil IzinKuotaService — sama persis dengan
        // yang dipakai guru, sehingga angka yang dibaca admin saat mengisi
        // form manual dan angka yang ditegakkan server tidak bisa berbeda.
        if (! $force) {
            $dbCek = DB::connection();
            $tabrakan = $dbCek->table('absensi_izin')
                ->where('user_id', $userId)
                ->whereIn('status', ['pending', 'approved'])
                ->where('tgl_mulai', '<=', $tglSelesai)
                ->where('tgl_selesai', '>=', $tglMulai)
                ->count();
            if ($tabrakan > 0) {
                return $this->respond(false, 'Rentang tanggal bertabrakan dengan pengajuan lain yang masih aktif. Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
            }

            $cekKuota = (new IzinKuotaService)->cek($userId, $jenis, $tglMulai, $tglSelesai, 0, $kategoriCuti);
            if (! $cekKuota['ok']) {
                return $this->respond(
                    false,
                    $cekKuota['pesan'].' Ulangi dengan force=1 bila memang disengaja.',
                    null,
                    null,
                    409
                );
            }
        }

        $db = DB::connection();

        // Guard + insert diulang DI BAWAH lock. Pengecekan pertama di atas
        // tetap berguna karena ia memberi pesan 409 yang cepat tanpa
        // menahan lock, tapi ia dilakukan di luar transaksi sehingga TOCTOU:
        // dua admin yang menyimpan input manual untuk guru yang sama pada
        // saat berdekatan bisa sama-sama membaca kuota yang sama lalu
        // sama-sama lolos. Yang menentukan adalah yang kedua ini.
        //
        // Cakupannya sengaja hanya guard + insert baris izin. Penulisan
        // absensi tetap di bloknya sendiri yang sudah punya roll-back dan
        // kompensasi (hapus baris izin + berkas bukti), supaya tidak ada
        // dua transaksi yang saling menimpa.
        $dbLock = DB::connection();
        DB::beginTransaction();
        try {
            if (Schema::hasTable('users')) {
                try {
                    $dbLock->select(
                        'SELECT id FROM '.'users'.' WHERE id = ? FOR UPDATE',
                        [$userId]
                    );
                } catch (\Throwable $e) {
                    // SQLite tidak mendukung FOR UPDATE.
                }
            }

            if (! $force) {
                $tabrakan = $dbLock->table('absensi_izin')
                    ->where('user_id', $userId)
                    ->whereIn('status', LeaveModel::STATUS_MAKAN_KUOTA)
                    ->where('tgl_mulai', '<=', $tglSelesai)
                    ->where('tgl_selesai', '>=', $tglMulai)
                    ->count();
                if ($tabrakan > 0) {
                    DB::rollBack();

                    return $this->respond(false, 'Rentang tanggal bertabrakan dengan pengajuan lain yang masih aktif. Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
                }

                $cekKuota = (new IzinKuotaService)->cek($userId, $jenis, $tglMulai, $tglSelesai, 0, $kategoriCuti);
                if (! $cekKuota['ok']) {
                    DB::rollBack();

                    return $this->respond(
                        false,
                        $cekKuota['pesan'].' Ulangi dengan force=1 bila memang disengaja.',
                        null,
                        null,
                        409
                    );
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Simpan izin manual gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyimpan izin manual.', null, null, 500);
        }

        // Get Guru ID
        $guru = $db->table('master_guru')->where('id_user', $userId)->first();
        $idGuru = $guru ? $guru->id_guru : null;

        // Handle File Upload if provided (validasi mime + ukuran)
        $fileBukti = $this->request->file('bukti');
        $buktiName = null;
        if ($fileBukti && $fileBukti->isValid()) {
            // Tipe dari ISI file (guessExtension), bukan header Content-Type
            // kiriman browser — dulu berkas skrip yang mengaku image/jpeg lolos,
            // lalu getRandomName() memakai MIME asli sehingga unggahannya bisa
            // berekstensi php di uploads/izin.
            if (! in_array(strtolower($fileBukti->guessExtension() ?? ''), ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                return $this->respond(false, 'Bukti harus berupa PDF/JPG/PNG.');
            }
            if ($fileBukti->getSize() > 2 * 1024 * 1024) {
                return $this->respond(false, 'Ukuran bukti maksimal 2 MB.');
            }
            // Disk privat (bukan uploads publik): lihat showBukti().
            $buktiName = $fileBukti->hashName();
            if (Storage::disk('private')->putFileAs('izin', $fileBukti, $buktiName) === false) {
                return $this->respond(false, 'Bukti gagal disimpan. Silakan coba lagi.');
            }
        }

        $status = $langsungApprove ? 'approved' : 'pending';

        $insertData = [
            'user_id' => $userId,
            'id_guru' => $idGuru,
            'tgl_mulai' => $tglMulai,
            'tgl_selesai' => $tglSelesai,
            'jenis' => $jenis,
            'kategori_cuti' => $kategoriCuti,
            'keterangan' => $keterangan,
            'status' => $status,
            'bukti' => ! empty($buktiName) ? 'izin/'.$buktiName : null,
            'verified_by' => $langsungApprove ? auth()->id() : null,
            'verified_at' => $langsungApprove ? date('Y-m-d H:i:s') : null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        $dbLock->table('absensi_izin')->insert($insertData);
        $permitId = DB::getPdo()->lastInsertId();
        DB::commit();

        // If approved directly, update attendance records
        $dilewatiManual = [];
        if ($langsungApprove) {
            $settingModel = new AttendanceSettingModel;
            $setting = $settingModel->first();
            $pointIzin = $setting->point_izin ?? 0;
            $pointSakit = $setting->point_sakit ?? 0;

            $jenisUpper = strtoupper(static::strVal($jenis));
            if ($jenisUpper === 'SAKIT') {
                $point = $pointSakit;
                $statusMasuk = 'SAKIT';
            } elseif ($jenisUpper === 'CUTI') {
                $point = (int) ($setting->point_cuti ?? 0);
                $statusMasuk = 'CUTI';
            } elseif ($jenisUpper === 'DINAS' || strpos($jenisUpper, 'DINAS') !== false) {
                $point = (int) ($setting->point_hadir ?? 10);
                // Samakan enum dengan approvePermit ('DINAS_APPROVED', bukan 'DINAS')
                $statusMasuk = 'DINAS_APPROVED';
            } else {
                $point = $pointIzin;
                $statusMasuk = 'IJIN';
            }

            $start = (strtotime(static::strVal($tglMulai)) ?: time());
            $end = (strtotime(static::strVal($tglSelesai)) ?: time());
            $attendanceModel = new AttendanceModel;

            // Definisi libur yang sama dengan approvePermit dan dengan
            // perhitungan kuota (IzinKuotaService). Salinan lokal di sini
            // bisa berbeda darinya sehingga input manual menulis baris
            // absensi pada hari yang guru tidak anggap hari kerja.
            $globalSetting = $this->getSettingRow();
            $svcLiburManual = new IzinKuotaService;
            $punyaIzinIdManual = Schema::hasColumn('absensi_harian', 'izin_id');
            $isNetralManual = in_array($statusMasuk, ['IJIN', 'IZIN', 'SAKIT', 'CUTI'], true);
            $dilewatiManual = [];
            $bulanTersentuhManual = [];

            DB::beginTransaction();
            try {
                for ($i = $start; $i <= $end; $i = (strtotime('+1 day', $i) ?: time())) {
                    $date = date('Y-m-d', $i);

                    if ($svcLiburManual->isLibur($date)) {
                        continue;
                    }

                    $existing = $attendanceModel->where('user_id', $userId)->where('tgl', $date)->first();

                    // Jangan timpa hari yang sudah ada scan asli guru — sama
                    // seperti approvePermit, alasannya ada di sana.
                    if ($isNetralManual && $existing && ! empty($existing->jam_masuk)) {
                        $dilewatiManual[] = $date;

                        continue;
                    }

                    $bulanTersentuhManual[date('Y-m', $i)] = true;

                    $attData = [
                        'user_id' => $userId,
                        'tgl' => $date,
                        'status_masuk' => $statusMasuk,
                        'status_pulang' => $statusMasuk,
                        'points' => $point,
                        'denda' => 0,
                        'keterangan' => $keterangan ?: "Input Manual Admin: {$jenis}",
                    ];

                    // Penanda asal supaya delete izin manual bisa mengembalikan
                    // baris yang tepat, bukan menebak dari status saja.
                    if ($punyaIzinIdManual) {
                        $attData['izin_id'] = static::intVal($permitId);
                    }

                    if ($existing) {
                        if ($isNetralManual) {
                            $attData['jam_masuk'] = null;
                            $attData['jam_pulang'] = null;
                        }
                        $attendanceModel->where('id', $existing->id)->update($attData);
                        $logId = $existing->id;
                    } else {
                        $attData['jam_masuk'] = null;
                        $attData['jam_pulang'] = null;
                        $logId = $attendanceModel->newQuery()->insertGetId($attData);
                    }
                    (new PoinHistoryModel)->syncAttendancePoint($logId);
                }
                DB::commit();

                // Evaluasi dan sinkronisasi pembatalan surat teguran untuk SEMUA
                // bulan yang tersentuh (sebelumnya hanya bulan tgl_mulai).
                try {
                    $penaltySvc = new AttendancePenaltyService;
                    $periodeManual = array_keys($bulanTersentuhManual);
                    if (empty($periodeManual)) {
                        $periodeManual = [date('Y-m', $start)];
                    }
                    foreach ($periodeManual as $ym) {
                        [$thM, $blM] = array_map('intval', explode('-', $ym));
                        $penaltySvc->syncSuratTeguranOnAttendanceChange($userId, $blM, $thM, $globalSetting);
                    }
                } catch (\Throwable $ex) {
                }
            } catch (\Throwable $e) {
                DB::rollBack();
                // Rollback baris izin yang sudah ter-insert agar tidak yatim
                $db->table('absensi_izin')->where('id', $permitId)->delete();
                if (! empty($buktiName)) {
                    $this->hapusBerkasBukti($buktiName);
                }
                Log::error('Save manual permit gagal: '.$e->getMessage());

                return $this->respond(false, 'Gagal menyimpan izin manual.', null, null, 500);
            }
        }

        $pesan = 'Data izin/cuti berhasil disimpan'.($langsungApprove ? ' dan absensi telah diperbarui' : '');
        if ($langsungApprove && ! empty($dilewatiManual)) {
            $pesan .= ' (catatan: '.count($dilewatiManual)
                .' hari tidak diubah karena sudah ada scan kehadiran: '
                .implode(', ', $dilewatiManual).')';
        }

        // Absen manual atas nama guru = keputusan, bukan isian formulir: tanpa
        // jejak ini tidak tercatat admin mana yang membuatnya, dan apakah ia
        // sekaligus menyetujuinya (langsung_approve).
        try {
            (new AuditLogModel)->log('absensi_izin', static::intVal($permitId), $langsungApprove ? 'CREATE_APPROVE' : 'CREATE',
                static::intVal($userId), $this->getUserId(),
                null,
                [
                    'status' => $status,
                    'jenis' => $jenis,
                    'tgl_mulai' => $tglMulai,
                    'tgl_selesai' => $tglSelesai,
                    'hari_dilewati' => $dilewatiManual,
                ],
                'Izin dibuat manual oleh admin'.($langsungApprove ? ' + langsung disetujui' : ''));
        } catch (\Throwable $ex) {
            Log::error('Audit saveManualPermit gagal: '.$ex->getMessage());
        }

        return $this->respond(true, $pesan);
    }

    /**
     * Delete Permit
     */
    public function deletePermit(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $db = DB::connection();
        $permit = $db->table('absensi_izin')->where('id', $id)->first();
        if (! $permit) {
            return $this->respond(false, 'Data izin tidak ditemukan');
        }

        // Izin yang sudah approved menulis baris absensi_harian. Menghapus izin
        // tanpa rollback menyisakan status IJIN/SAKIT/CUTI yatim. Revert hanya
        // baris yang benar-benar ditulis pengajuan ini.
        $reverted = 0;
        $kept = 0;
        $poinYatimDihapus = 0;
        $permitStatus = (new AttendancePenaltyService)->normalizeIzinStatus(static::strVal($permit->jenis ?? ''));
        $wasApproved = strtolower(trim(static::strVal($permit->status ?? ''))) === 'approved';

        if ($wasApproved && $this->request->input('force') != '1') {
            return $this->respond(false, 'Izin ini sudah approved dan menulis absensi. Ulangi dengan konfirmasi (force=1) untuk menghapus + revert otomatis.', null, null, 409);
        }

        DB::beginTransaction();
        try {
            if ($wasApproved) {
                $start = (strtotime(static::strVal($permit->tgl_mulai)) ?: time());
                $end = (strtotime(static::strVal($permit->tgl_selesai)) ?: time());
                for ($i = $start; $i <= $end; $i = (strtotime('+1 day', $i) ?: time())) {
                    $date = date('Y-m-d', $i);
                    $row = $db->table('absensi_harian')
                        ->where('user_id', $permit->user_id)
                        ->where('tgl', $date)
                        ->first();
                    if (! $row) {
                        continue;
                    }

                    // Penentuan "baris ini milik pengajuan ini".
                    //
                    // Hanya baris BERTANDA yang boleh dihapus begitu saja.
                    // Baris LAMA (izin_id NULL, ditulis sebelum migrasi)
                    // boleh ikut karena tidak punya penanda sama sekali —
                    // kalau tidak, menghapus izin yang sudah disetujui
                    // SEBELUM upgrade akan meninggalkan baris IJIN/SAKIT/
                    // CUTI yatim, yaitu justru bug yang revert ini awalnya
                    // dibuat untuk perbaiki.
                    if (! AttendanceModel::apakahMilikIzin($row, static::intVal($id), $permitStatus)) {
                        $kept++;

                        continue;
                    }

                    $db->table('absensi_harian')->where('id', $row->id)->delete();
                    if (Schema::hasTable('absensi_poin_history')) {
                        $db->table('absensi_poin_history')->where('absensi_id', $row->id)->delete();
                    }
                    // Poin yang menempel pada baris yang baru dihapus ikut
                    // hilang. Tanpa ini poin_history menyimpan baris 'att-{id}'
                    // yatim: skor bulanan & leaderboard tetap memberi poin untuk
                    // absensi yang sudah tidak ada.
                    $db->table('poin_history')
                        ->where('user_id', static::intVal($permit->user_id))
                        ->whereIn('ref_id', [
                            'att-'.$row->id,
                            'att-'.$row->id.'-out',
                            'att-'.$row->id.'-daily',
                        ])->delete();
                    $poinYatimDihapus += 1;
                    $reverted++;
                }

                if ($poinYatimDihapus > 0) {
                    (new PoinHistoryModel)->updateTotalPoin(static::intVal($permit->user_id));
                }
            }

            // Hapus berkas bukti (disk privat + warisan publik bila ada)
            if (! empty($permit->bukti)) {
                $this->hapusBerkasBukti(static::strVal($permit->bukti));
            }

            $db->table('absensi_izin')->where('id', $id)->delete();
            DB::commit();

            // Hapus HADIR bisa melahirkan alpha (atau hapus ALPHA bisa
            // menggugurkan surat): sinkronkan surat per bulan tersentuh.
            if ($wasApproved && $reverted > 0) {
                try {
                    $blnDel = (int) date('n', $start);
                    $thnDel = (int) date('Y', $start);
                    $blnDel2 = (int) date('n', $end);
                    $thnDel2 = (int) date('Y', $end);
                    $svcDel = new AttendancePenaltyService;
                    $setDel = $this->getSettingRow();
                    $svcDel->syncSuratTeguranOnAttendanceChange(static::intVal($permit->user_id), $blnDel, $thnDel, $setDel);
                    if ($blnDel !== $blnDel2 || $thnDel !== $thnDel2) {
                        $svcDel->syncSuratTeguranOnAttendanceChange(static::intVal($permit->user_id), $blnDel2, $thnDel2, $setDel);
                    }
                } catch (\Throwable $exSync) {
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Delete permit gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menghapus izin.', null, null, 500);
        }

        // AUDIT LOG
        try {
            (new AuditLogModel)->log(
                'absensi_izin',
                $id,
                'DELETE',
                $permit->user_id,
                $this->getUserId(),
                $permit,
                ['reverted_attendance' => $reverted, 'kept_attendance' => $kept],
                'Izin Dihapus Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        $msg = 'Data pengajuan izin berhasil dihapus';
        if ($wasApproved) {
            $msg .= " ({$reverted} baris absensi otomatis direvert".($kept ? ", {$kept} baris berisi check-in nyata dibiarkan" : '').')';
        }

        return $this->respond(true, $msg);
    }

    /**
     * Daftar klaim izin pulang awal (sakit/berhalangan) yang menunggu
     * keputusan admin, plus riwayat keputusan terbaru.
     *
     * Guru mengajukan lewat flag izin_pulang_awal saat absen pulang; status
     * pulang tetap 'EARLY' sebagai fakta dan penalti ditahan selama
     * 'pending'. Halaman ini tempat admin memutuskan.
     */
    public function izinPulangPending(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiHarianTable();

        $izinData = (new IzinPulangService)->listData();

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.izin_pulang', [
            'title' => 'Verifikasi Izin Pulang Awal',
            'judul' => 'Izin Pulang Awal',
            'setting' => $setting,
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'pending' => $izinData['pending'],
            'history' => $izinData['history'],
        ]);
    }

    /**
     * Setujui klaim izin pulang awal: penalti pulang awal yang ditahan
     * selama 'pending' menjadi batal secara permanen.
     */
    public function approveIzinPulang(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiHarianTable();
        $result = (new IzinPulangService)->approve(static::intVal($id), (int) $this->getUserId(), true);

        return $this->respond($result['status'], $result['message'], null, null, $result['code']);
    }

    /**
     * Tolak klaim izin pulang awal: penalti pulang awal yang ditahan selama
     * 'pending' langsung diterapkan (denda + poin negatif, cap bulanan).
     */
    public function rejectIzinPulang(RejectIzinPulangRequest $request, int $id): mixed
    {
        // Otorisasi admin + validasi alasan ditangani RejectIzinPulangRequest
        // sebelum method ini dipanggil (lihat app/Http/Requests/Admin).
        $this->patchAbsensiHarianTable();
        $alasan = static::strVal($request->validated()['alasan'] ?? null);
        $result = (new IzinPulangService)->reject(static::intVal($id), (int) $this->getUserId(), $alasan, true);

        return $this->respond($result['status'], $result['message'], null, null, $result['code']);
    }

    /**
     * Helper to patch absensi_koreksi table if columns are missing
     */
    private function patchAbsensiKoreksiTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        // If table doesn't exist, create it
        if (! Schema::hasTable('absensi_koreksi')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'attendance_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'field_name' => ['type' => 'VARCHAR', 'constraint' => 50],
                'old_value' => ['type' => 'TEXT', 'null' => true],
                'new_value' => ['type' => 'TEXT'],
                'reason' => ['type' => 'TEXT'],
                'status' => ['type' => 'ENUM', 'constraint' => ['pending', 'approved', 'rejected'], 'default' => 'pending'],
                'processed_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'processed_at' => ['type' => 'DATETIME', 'null' => true],
                'admin_note' => ['type' => 'TEXT', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->addKey('attendance_id');
            $forge->addKey('user_id');
            $forge->createTable('absensi_koreksi', true);

            return;
        }

        // Check columns
        $cols = [
            'attendance_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'field_name' => ['type' => 'VARCHAR', 'constraint' => 50],
            'old_value' => ['type' => 'TEXT', 'null' => true],
            'new_value' => ['type' => 'TEXT'],
            'reason' => ['type' => 'TEXT'],
            'status' => ['type' => 'ENUM', 'constraint' => ['pending', 'approved', 'rejected'], 'default' => 'pending'],
            'processed_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'processed_at' => ['type' => 'DATETIME', 'null' => true],
            'admin_note' => ['type' => 'TEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ];

        foreach ($cols as $field => $def) {
            if (! Schema::hasColumn('absensi_koreksi', $field)) {
                $forge->addColumn('absensi_koreksi', [$field => $def]);
            }
        }
    }

    private function patchAbsensiIzinTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_izin')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'id_guru' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'tgl_mulai' => ['type' => 'DATE'],
                'tgl_selesai' => ['type' => 'DATE'],
                'jenis' => ['type' => 'VARCHAR', 'constraint' => 20],
                'keterangan' => ['type' => 'TEXT', 'null' => true],
                'status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pending'],
                'bukti' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                // Legacy: dulu NOT NULL tanpa DEFAULT di skema CI lama.
                'verifikasi' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'verifikasi_catatan' => ['type' => 'TEXT', 'null' => true],
                'verified_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'verified_at' => ['type' => 'DATETIME', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_izin', true);
        } else {
            if (! Schema::hasColumn('absensi_izin', 'verifikasi_catatan')) {
                $forge->addColumn('absensi_izin', [
                    'verifikasi_catatan' => ['type' => 'TEXT', 'null' => true, 'after' => 'bukti'],
                ]);
            }
            if (! Schema::hasColumn('absensi_izin', 'verified_by')) {
                $forge->addColumn('absensi_izin', [
                    'verified_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true, 'after' => 'verifikasi_catatan'],
                ]);
            }
            if (! Schema::hasColumn('absensi_izin', 'verified_at')) {
                $forge->addColumn('absensi_izin', [
                    'verified_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'verified_by'],
                ]);
            }
            // Normalize legacy integer status values.
            // Dulu blok ini jalan buta setiap kali dipanggil: ALTER TABLE + 3
            // UPDATE penuh di tengah request admin, padahal di server sekarang
            // kolomnya sudah VARCHAR(20) dan tidak ada lagi nilai 0/1/2/''.
            $perluNormalisasi = false;
            $verifikasiPerluNullable = false;
            try {
                $sisaLama = count($db->select("SELECT 1 FROM absensi_izin
                    WHERE status IS NULL OR status = '' OR status IN ('0', '1', '2') LIMIT 1"));
                foreach (Schema::getColumns('absensi_izin') as $f) {
                    if ($f['name'] === 'status') {
                        $perluNormalisasi = $sisaLama > 0
                            || strtolower(static::strVal($f['type_name'])) !== 'varchar';
                    }
                    if ($f['name'] === 'verifikasi' && ! $f['nullable']) {
                        $verifikasiPerluNullable = true;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Pemeriksaan status absensi_izin gagal: '.$e->getMessage());
            }
            if ($perluNormalisasi) {
                try {
                    $db->statement("ALTER TABLE absensi_izin MODIFY status VARCHAR(20) DEFAULT 'pending'");
                    $db->statement("UPDATE absensi_izin SET status = 'pending' WHERE status = '0' OR status IS NULL OR status = ''");
                    $db->statement("UPDATE absensi_izin SET status = 'approved' WHERE status = '1'");
                    $db->statement("UPDATE absensi_izin SET status = 'rejected' WHERE status = '2'");
                } catch (\Throwable $e) {
                    Log::error('Normalisasi status absensi_izin gagal: '.$e->getMessage());
                }
            }
            // Kolom legacy `verifikasi` (NOT NULL tanpa DEFAULT di skema lama)
            // membuat insert izin manual & pengajuan guru ditolak MySQL strict
            // mode. ALTER hanya sekali, saat kolomnya masih NOT NULL.
            if ($verifikasiPerluNullable) {
                try {
                    $db->statement('ALTER TABLE absensi_izin MODIFY verifikasi VARCHAR(255) NULL DEFAULT NULL');
                } catch (\Throwable $e) {
                    Log::error('Normalisasi verifikasi absensi_izin gagal: '.$e->getMessage());
                }
            }
        }
    }

    /**
     * Self-healing: pastikan kolom audit verifikasi ada di absensi_harian.
     *
     * verifyVerifikasi()/rejectVerifikasi() mencatat verified_by/verified_at,
     * tapi instalasi lama tidak punya kolomnya sehingga UPDATE gagal dengan
     * "Unknown column 'verified_by' in 'SET'". Patch ini dipanggil di awal
     * kedua method tersebut; guard fieldExists di payload tetap dipasang
     * supaya tidak pernah fatal bila ALTER ditolak (hak DB terbatas).
     */
    private function patchAbsensiHarianVerifColumns(): void
    {
        try {
            $db = DB::connection();
            $forge = (new SchemaForge);

            if (! Schema::hasTable('absensi_harian')) {
                return;
            }
            if (! Schema::hasColumn('absensi_harian', 'verified_by')) {
                $forge->addColumn('absensi_harian', [
                    'verified_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true, 'after' => 'keterangan_denda'],
                ]);
            }
            if (! Schema::hasColumn('absensi_harian', 'verified_at')) {
                $forge->addColumn('absensi_harian', [
                    'verified_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'verified_by'],
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin] patchAbsensiHarianVerifColumns gagal: '.$e->getMessage());
        }
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\Admin\Concerns\PatchAbsensiHarianTable;
use App\Http\Controllers\Admin\Concerns\RecalculatePresensiHelpers;
use App\Http\Controllers\BaseController;
use App\Models\AttendanceLocationModel;
use App\Models\AttendanceModel;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\GuruTerawalService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk input presensi manual dan kalkulasi ulang harian.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class ManualController extends BaseController
{
    use AttendancePenaltyHelpers;
    use PatchAbsensiHarianTable;
    use RecalculatePresensiHelpers;

    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Hitung ulang status presensi harian (ONTIME / LATE, keterlambatan, denda, poin)
     * berdasarkan konfigurasi jam masuk, toleransi (grace_period), dan jadwal kerja aktif.
     */
    public function recalculateDayAttendance(?string $targetDate = null): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $date = trim(static::strVal($this->request->input('date') ?? ''));
        if ($date === '') {
            $date = $targetDate ?: date('Y-m-d');
        }

        // Tanggal masuk lewat POST dan dipakai apa adanya: '2026-11-31' membuat
        // strtotime meloloskan tanggal yang tidak ada (jadi 1 Desember), dan
        // string bebas membuat where('tgl', $date) tidak cocok dengan apa pun
        // sementara pesan sukses tetap menyebut tanggal itu.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) === 1
            && checkdate(static::intVal($m[2]), static::intVal($m[3]), static::intVal($m[1]))) {
            $date = $m[0];
        } else {
            return $this->respond(false, 'Format tanggal tidak valid (pakai YYYY-MM-DD).', null, null, 400);
        }

        $res = $this->doRecalculateDate($date);

        $pesan = "Berhasil menghitung ulang status presensi untuk tanggal {$date} ({$res['updated']} data dievaluasi)";
        if (! empty($res['denda_dipertahankan'])) {
            $pesan .= ', denda '.$res['denda_dipertahankan'].' baris dipertahankan karena bulan ini sudah ada pembayaran';
        }
        if (! empty($res['lewati_rusak'])) {
            $pesan .= ', '.$res['lewati_rusak'].' baris dilewati karena jam tersimpan tidak terbaca (perlu dikoreksi manual)';
        }

        return $this->respond(true, $pesan, $res);
    }

    /**
     * Logika inti rekalkulasi presensi untuk tanggal tertentu
     */
    public function manualAbsen(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();

        // Get all teachers with group guru (group_id = 2)
        $guruBuilder = $db->table('users as u')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.username', 'g.nama_guru', 'g.nip')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1);
        if (Schema::hasColumn('master_guru', 'status_aktif')) {
            $guruBuilder->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            });
        }
        $guru = $guruBuilder
            ->orderBy('g.nama_guru', 'asc')
            ->get();

        // Get holidays & jadwal for frontend validation (tanggal => keterangan)
        $holidays = AttendancePolicy::liburNasional();
        $jadwalKerja = AttendancePolicy::jadwalKerja();

        // Get today's attendance for all teachers (pre-fill)
        $todayAtt = [];
        if (Schema::hasTable('absensi_harian')) {
            $attRows = $db->table('absensi_harian')
                ->where('tgl', date('Y-m-d'))
                ->get();
            foreach ($attRows as $a) {
                $todayAtt[$a->user_id] = $a;
            }
        }

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.manual_absen', [
            'title' => 'Absen Manual',
            'judul' => 'Absen Manual',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'guru' => $guru,
            'todayAtt' => $todayAtt,
            'holidays' => $holidays,
            'jadwalKerja' => $jadwalKerja,
            'hariLiburMingguan' => AttendancePolicy::hariLiburMingguan(),
        ]);
    }

    /**
     * Batch Manual Absen — process all rows at once
     */
    public function batchManualAbsen(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        $this->patchAbsensiHarianTable();

        $tanggal = static::strVal($this->request->input('tanggal'));
        $entriesRaw = $this->request->input('entries'); // array of {user_id, jam_masuk, jam_pulang, keterangan, status}
        $entries = is_array($entriesRaw) ? $entriesRaw : [];

        if (empty($tanggal) || empty($entries)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }

        // Validasi tanggal & siapkan transaksi (dulu: tanpa validasi, tanpa transaksi)
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid (YYYY-MM-DD)']);
        }
        if ($tanggal > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengisi presensi tanggal masa depan']);
        }

        $db = DB::connection();
        // Whitelist user guru aktif — tolak user_id ngawur
        $validUserIds = [];
        try {
            $rows = $db->table('users as u')
                ->select('u.id')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)
                ->where('u.active', 1)
                ->get();
            foreach ($rows as $r) {
                $validUserIds[static::intVal($r->id)] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[batchManualAbsen] whitelist: '.$e->getMessage());
        }
        $setting = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
        $saved = 0;
        $errors = [];
        $touchedUserIds = [];
        $allowedStatus = ['HADIR', 'IJIN', 'SAKIT', 'CUTI', 'DINAS'];
        $timeRe = '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/';

        // Hari libur: menolak di server, bukan hanya lewat JavaScript.
        // Status DINAS (kegiatan luar) dan IJIN/SAKIT/CUTI tetap boleh
        // dicatat; hanya HADIR yang dihitung sebagai hari kerja.
        $libur = $this->cekHariLiburAbsenManual($tanggal);

        DB::beginTransaction();
        try {
            foreach ($entries as $idx => $e) {
                if (! is_array($e)) {
                    $errors[] = "Baris {$idx}: format baris tidak valid";

                    continue;
                }
                $userId = static::intVal($e['user_id'] ?? 0);
                $jamMasuk = trim(static::strVal($e['jam_masuk'] ?? ''));
                $jamPulang = trim(static::strVal($e['jam_pulang'] ?? ''));
                $keterangan = mb_substr(trim(static::strVal($e['keterangan'] ?? '')), 0, 500);
                $status = strtoupper(trim(static::strVal($e['status'] ?? 'HADIR'))); // HADIR, IJIN, SAKIT, CUTI, DINAS

                if (! $userId) {
                    continue;
                }
                if (! isset($validUserIds[$userId])) {
                    $errors[] = "Baris {$idx}: user tidak dikenal / non-aktif";

                    continue;
                }
                if (! in_array($status, $allowedStatus, true)) {
                    $errors[] = "Baris {$idx}: status tidak valid";

                    continue;
                }
                if ($jamMasuk !== '' && ! preg_match($timeRe, $jamMasuk)) {
                    $errors[] = "Baris {$idx}: jam masuk tidak valid";

                    continue;
                }
                if ($jamPulang !== '' && ! preg_match($timeRe, $jamPulang)) {
                    $errors[] = "Baris {$idx}: jam pulang tidak valid";

                    continue;
                }
                if ($status === 'HADIR' && $jamMasuk !== '' && $jamPulang !== '' && substr(static::strVal($jamPulang), 0, 5) < substr(static::strVal($jamMasuk), 0, 5)) {
                    $errors[] = "Baris {$idx}: jam pulang lebih awal dari jam masuk";

                    continue;
                }

                // Aturan hari aktif: pada tanggal berjalan (hari ini) hanya boleh
                // absen datang SAJA atau pulang SAJA — tidak boleh keduanya sekaligus.
                // Datang + pulang sekaligus hanya boleh untuk tanggal lampau (H-1 ke belakang).
                if ($status === 'HADIR' && $jamMasuk !== '' && $jamPulang !== '' && $tanggal === date('Y-m-d')) {
                    $errors[] = "Baris {$idx}: pada hari aktif hanya boleh absen datang saja atau pulang saja (datang + pulang sekaligus hanya untuk tanggal kemarin atau sebelumnya)";

                    continue;
                }

                // HADIR butuh minimal salah satu jam: kosong dua-duanya = baris tidak diisi → lewati.
                // (Dulu: HADIR tanpa jam masuk selalu dilewati sehingga "pulang saja" mustahil.)
                if ($status === 'HADIR' && $jamMasuk === '' && $jamPulang === '') {
                    continue;
                }
                if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
                    $jamMasuk = '';
                }

                // Hari libur → HADIR ditolak. Ein-entry, bukan satu-request,
                // supaya sisa baris (DINAS, izin, sakit) tetap bisa tersimpan.
                if ($libur['libur'] && $status === 'HADIR') {
                    $errors[] = "Baris {$idx}: {$tanggal} adalah hari libur ({$libur['alasan']}) — presensi HADIR tidak dapat diisi. Gunakan status DINAS bila memang ada kegiatan luar.";

                    continue;
                }

                $existing = $db->table('absensi_harian')
                    ->where('user_id', $userId)
                    ->where('tgl', $tanggal)
                    ->first();

                if ($existing) {
                    // 1) Status izin/sakit/cuti/dinas → tulis ulang record.
                    // 2) Absen pulang-saja (jam masuk kosong, jam pulang diisi) → lengkapi checkout.
                    // 3) Record belum punya jam masuk → tulis jam masuk (+ pulang bila diisi).
                    // Selain itu (sudah ada jam masuk + kirim jam masuk lagi) → lewati agar data asli terjaga.
                    if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
                        // Menimpa presensi yang sudah tercatat (punya jam scan
                        // atau denda) lewat batch massal wajib beralasan dan
                        // diaudit per baris di bawah — jalur ini tidak boleh
                        // menghapus jejak check-in sah secara senyap.
                        $menimpaScanSah = ! empty($existing->jam_masuk) || ! empty($existing->jam_pulang) || (float) ($existing->denda ?? 0) > 0;
                        if ($menimpaScanSah && trim((string) $keterangan) === '') {
                            $errors[] = "Baris {$idx}: menimpa presensi yang sudah tercatat ({$tanggal}) wajib mengisi keterangan/alasan.";

                            continue;
                        }
                        $sebelumTimpa = [
                            'status_masuk' => $existing->status_masuk ?? null,
                            'status_pulang' => $existing->status_pulang ?? null,
                            'jam_masuk' => $existing->jam_masuk ?? null,
                            'jam_pulang' => $existing->jam_pulang ?? null,
                            'denda' => $existing->denda ?? null,
                            'telat_menit' => $existing->telat_menit ?? null,
                            'keterangan' => $existing->keterangan ?? null,
                        ];
                        $update = ['updated_at' => date('Y-m-d H:i:s')];
                        $update['jam_masuk'] = null;
                        $update['jam_pulang'] = null;
                        $update['status_masuk'] = ($status === 'DINAS') ? 'DINAS_APPROVED' : $status;
                        $update['status_pulang'] = ($status === 'DINAS') ? 'DINAS_APPROVED' : null;
                        $update['telat_menit'] = 0;
                        $update['datang_awal_menit'] = 0;
                        $update['pulang_cepat_menit'] = 0;
                        $update['pulang_akhir_menit'] = 0;
                        $update['points'] = $this->getStatusPoints($status, $setting);
                        $update['denda'] = 0;
                        $update['keterangan_denda'] = null;
                        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                            $update['keterangan'] = $keterangan;
                        }
                        $db->table('absensi_harian')->where('id', $existing->id)->update($update);
                        (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                        if ($menimpaScanSah) {
                            try {
                                (new AuditLogModel)->log('absensi_harian', $existing->id, 'BATCH_MANUAL_OVERWRITE', $userId, $this->getUserId(), $sebelumTimpa,
                                    [
                                        'status_masuk' => $update['status_masuk'],
                                        'status_pulang' => $update['status_pulang'],
                                        'jam_masuk' => null,
                                        'jam_pulang' => null,
                                        'denda' => 0,
                                        'keterangan' => $keterangan,
                                    ],
                                    'Absen manual massal menimpa presensi tercatat '.$tanggal);
                            } catch (\Throwable $ex) {
                                Log::error('[Manual::batch] audit per-baris gagal: '.$ex->getMessage());
                            }
                        }
                    } elseif ($jamMasuk === '' && $jamPulang !== '') {
                        // Pulang saja: lengkapi checkout pada record yang sudah punya jam masuk.
                        if (empty($existing->jam_masuk)) {
                            $errors[] = "Baris {$idx}: pulang saja membutuhkan data jam masuk terlebih dahulu";

                            continue;
                        }
                        if (preg_match('/([01]\d|2[0-3]):[0-5]\d/', static::strVal($existing->jam_masuk), $mm)
                            && substr(static::strVal($jamPulang), 0, 5) < $mm[0]) {
                            $errors[] = "Baris {$idx}: jam pulang lebih awal dari jam masuk ({$mm[0]})";

                            continue;
                        }
                        // Idempoten: jam pulang sama → lewati agar penalti tidak terakumulasi ganda
                        $existingPulang = '';
                        if (! empty($existing->jam_pulang) && preg_match('/([01]\d|2[0-3]):[0-5]\d/', static::strVal($existing->jam_pulang), $m)) {
                            $existingPulang = $m[0];
                        }
                        if ($existingPulang !== '' && substr(static::strVal($jamPulang), 0, 5) === $existingPulang) {
                            if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                                $db->table('absensi_harian')->where('id', $existing->id)->update([
                                    'keterangan' => $keterangan,
                                    'updated_at' => date('Y-m-d H:i:s'),
                                ]);
                            }
                            $saved++;

                            continue;
                        }
                        $update = ['updated_at' => date('Y-m-d H:i:s')];
                        $update['jam_pulang'] = $tanggal.' '.$jamPulang;
                        $this->recalculateCheckout($db, $setting, $tanggal, $jamPulang, $userId, $update, $existing);
                        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                            $update['keterangan'] = $keterangan;
                        }
                        $this->applyCapToUpdate($setting, static::intVal($userId), $tanggal, $update, static::intVal($existing->id));
                        $db->table('absensi_harian')->where('id', $existing->id)->update($update);
                        (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                    } elseif (empty($existing->jam_masuk)) {
                        // Datang saja / keduanya pada record yang belum punya jam masuk
                        $update = ['updated_at' => date('Y-m-d H:i:s')];
                        if (! empty($jamMasuk)) {
                            $update['jam_masuk'] = $tanggal.' '.$jamMasuk;
                            $this->recalculateCheckin($db, $setting, $tanggal, $jamMasuk, $userId, $update);
                        }
                        if (! empty($jamPulang) && ! in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
                            $update['jam_pulang'] = $tanggal.' '.$jamPulang;
                            $this->recalculateCheckout($db, $setting, $tanggal, $jamPulang, $userId, $update, $existing);
                        }
                        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                            $update['keterangan'] = $keterangan;
                        }
                        $this->applyCapToUpdate($setting, static::intVal($userId), $tanggal, $update, static::intVal($existing->id));
                        $db->table('absensi_harian')->where('id', $existing->id)->update($update);
                        (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                    }
                    // else: already has jam_masuk and status is HADIR → skip to preserve existing data
                } else {
                    $data = $this->buildCheckinData($db, $setting, $userId, $tanggal, $jamMasuk, $keterangan, $status);
                    if (! empty($jamPulang) && $status === 'HADIR') {
                        $data['jam_pulang'] = $tanggal.' '.$jamPulang;
                        $updatePulang = [];
                        $this->recalculateCheckout($db, $setting, $tanggal, $jamPulang, $userId, $updatePulang, (object) $data);
                        foreach ($updatePulang as $k => $v) {
                            $data[$k] = $v;
                        }
                    }
                    $this->applyCapToUpdate($setting, static::intVal($userId), $tanggal, $data, null);
                    $db->table('absensi_harian')->insert($data);
                    $newId = DB::getPdo()->lastInsertId();
                    (new PoinHistoryModel)->syncAttendancePoint(static::intVal($newId));
                }
                $saved++;
                $touchedUserIds[$userId] = true;
            }
            DB::commit();

            // Admin mengisi/menimpa absensi banyak guru sekaligus dari satu layar.
            // Jejaknya: siapa, tanggal berapa, berapa baris yang benar-benar tulis.
            try {
                (new AuditLogModel)->log('absensi_harian', null, 'BATCH_MANUAL_ABSEN', null, $this->getUserId(),
                    null,
                    [
                        'tanggal' => $tanggal,
                        'disimpan' => $saved,
                        'dilewati' => count($errors),
                        'user_ids' => array_map('intval', array_keys($touchedUserIds)),
                    ],
                    'Absen Manual Massal '.$tanggal);
            } catch (\Throwable $ex) {
            }
        } catch (\Throwable $ex) {
            DB::rollBack();
            Log::error('Batch manual absen gagal: '.$ex->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan batch — periksa log aplikasi.']);
        }

        // Batch absen manual juga dapat relieving hari alpha -> surat teguran
        // yang ambangnya sudah tak terpenuhi harus ikut gugur.
        $canceledTotal = 0;
        foreach (array_keys($touchedUserIds) as $uid) {
            $note = $this->syncTeguranAfterManualAbsen(static::intVal($uid), $tanggal, $setting, 'Absen manual oleh admin');
            if ($note !== '' && preg_match('/\((\d+) surat/', $note, $m)) {
                $canceledTotal += static::intVal($m[1]);
            }
        }

        // Pengumuman guru paling awal hanya relevan untuk hari yang sedang
        // berjalan. Batch manual untuk tanggal lampau tidak boleh memicu
        // notifikasi "guru tercepat hari ini" karena jamnya diisi ulang admin.
        if ($tanggal === date('Y-m-d')) {
            try {
                GuruTerawalService::afterCheckIn($tanggal, 0);
            } catch (\Throwable $e) {
                Log::error('Pengumuman guru terawal gagal: '.$e->getMessage());
            }
        }

        return $this->response->json([
            'status' => true,
            'message' => "Berhasil menyimpan {$saved} data absensi".($errors ? ' ('.count($errors).' baris dilewati)' : '')
                .($libur['libur'] ? " — {$tanggal} berstatus LIBUR, hanya DINAS/izin/sakit yang dicatat" : '')
                .($canceledTotal > 0 ? " ({$canceledTotal} surat teguran otomatis dibatalkan karena hari alpha sudah dilengkapi)" : ''),
            'errors' => $errors,
        ]);
    }

    /**
     * Validasi hari libur untuk absen manual — sisi server.
     *
     * Sebelumnyaiatricheck hanya ada di JavaScript, jadi POST langsung
     * (curl, integrasi lain, atau browser dengan JS cacat) tetap bisa mengisi
     * presensi pada hari libur. Absensi seperti itu tidak hanya bikin rekap
     * salah, tapi juga menggeser perhitungan nilai alpha, poin, dan denda.
     *
     * Status yang tetap boleh pada hari libur: DINAS (kegiatan luar) dan
     * IJIN/SAKIT/CUTI (keterangan keadaan, bukan kehadiran). Yang diblokir
     * hanya HADIR, karena itu yangARDS Hold dihitung sebagai hari kerja.
     *
     * @return array{libur:bool, alasan:string, label:string}
     */
    private function cekHariLiburAbsenManual(string $tanggal): array
    {
        $label = AttendancePolicy::namaHariId($tanggal);
        $alasan = AttendancePolicy::alasanLibur($tanggal);

        if ($alasan === null) {
            return ['libur' => false, 'alasan' => '', 'label' => $label];
        }

        return ['libur' => true, 'alasan' => $alasan, 'label' => $label];
    }

    /**
     * Tegakkan cap denda bulanan pada $update/$data sebelum tulis (batch manual).
     * No-op bila tidak ada denda atau tidak ada cap; baris sendiri dikecualikan.
     *
     * @param  array<string, mixed>  $row
     */
    private function applyCapToUpdate(?object $setting, int $userId, string $tanggal, array &$row, ?int $excludeId = null): void
    {
        if (! isset($row['denda']) || static::floatVal($row['denda']) <= 0) {
            return;
        }
        try {
            $svc = new AttendancePenaltyService;
            // Lock: pemanggil (batch/manual) berjalan dalam transaksi.
            $capped = $svc->applyMonthlyCap($userId, $tanggal, static::floatVal($row['denda']), $setting, $excludeId, true);
            if ($capped['capped']) {
                $row['denda'] = $capped['total'];
                $row['keterangan_denda'] = trim((static::strVal($row['keterangan_denda'] ?? null)).' (dibatasi cap bulanan Rp '.number_format(static::floatVal($capped['total']), 0, ',', '.').')');
            }
        } catch (\Throwable $e) {
        }
    }

    /** @return array<string, mixed> */
    private function buildCheckinData(Connection $db, ?object $setting, int $userId, string $tanggal, string $jamMasuk, ?string $keterangan, string $status = 'HADIR'): array
    {
        $statusMasuk = 'ONTIME';
        $telatMenit = 0;
        $points = 0;
        $denda = 0;
        $keteranganDenda = null;
        $datangAwalMenit = 0;

        if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
            $statusMasuk = ($status === 'DINAS') ? 'DINAS_APPROVED' : $status;
            $points = $this->getStatusPoints($status, $setting);
            $denda = 0;
            $keteranganDenda = null;
            $jamMasuk = ''; // no time needed
        } else {
            $dayOfWeek = date('N', (strtotime(static::strVal($tanggal)) ?: time()));
            $jadwal = null;
            if (Schema::hasTable('absensi_jadwal_kerja')) {
                $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
            }
            // Jadwal efektif: shift per guru → jadwal harian → setting
            $shiftModel = new ShiftModel;
            $sched = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
            $jamMasukBatas = $sched['jam_masuk'];
            $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

            $hit = AttendancePolicy::telat($tanggal, static::strVal($jamMasuk), [
                'jam_masuk' => $jamMasukBatas,
                'grace_menit' => $graceMins,
            ]);
            $statusMasuk = $hit['status'];
            $telatMenit = $hit['telat_menit'];
            $datangAwalMenit = $hit['datang_awal_menit'];

            if ($statusMasuk === 'LATE') {
                $calc = $this->calculateProgressivePenalty($telatMenit, $setting, 'Telat Masuk');
                $points = -1 * $calc['points'];
                $denda = $calc['denda'];
                $keteranganDenda = $calc['keterangan'];
            } elseif ($datangAwalMenit > 0) {
                $points = $this->calculateProgressiveRewardPoints($datangAwalMenit, $setting);
            }
        }

        $guru = $db->table('master_guru')->where('id_user', $userId)->first();
        $idGuru = $guru->id_guru ?? null;

        $data = [
            'user_id' => $userId,
            'id_guru' => $idGuru,
            'tgl' => $tanggal,
            'jam_masuk' => ! empty($jamMasuk) ? $tanggal.' '.$jamMasuk : null,
            'status_masuk' => $statusMasuk,
            'telat_menit' => $telatMenit,
            'datang_awal_menit' => $datangAwalMenit,
            'points' => $points,
            'denda' => $denda,
            'keterangan_denda' => $keteranganDenda,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if (Schema::hasColumn('absensi_harian', 'device_info')) {
            $data['device_info'] = 'Manual by Admin';
        }
        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
            $data['keterangan'] = $keterangan;
        }

        $this->applyLokasiUtama($db, $data, 'masuk');

        return $data;
    }

    /**
     * Absen manual tidak punya koordinat GPS. Agar rekap tetap menampilkan
     * nama lokasi yang benar, isi lokasi_masuk_id / lat / lng / jarak dengan
     * titik "Lokasi Utama" yang ditandai admin di /admin/presensi/lokasi.
     *
     * Hanya berlaku bila jam_masuk terisi — izin, sakit, cuti, dan dinas
     * jelas bukan kehadiran di kantor sehingga tidak boleh dikaitkan ke lokasi
     * sekolah. Jarak diisi 0 karena titik acuan adalah lokasi itu sendiri.
     *
     * @param  array<string, mixed>  $data
     * @param  string  $sisi  'masuk' atau 'pulang'
     */
    private function applyLokasiUtama(Connection $db, array &$data, string $sisi = 'masuk'): void
    {
        try {
            $sisi = ($sisi === 'pulang') ? 'pulang' : 'masuk';
            $jamKey = $sisi === 'pulang' ? 'jam_pulang' : 'jam_masuk';

            // Tidak hadir / belum absen -> jangan dikaitkan ke lokasi kantor.
            if (empty($data[$jamKey] ?? null)) {
                return;
            }

            $utama = (new AttendanceLocationModel)->getUtama();
            if (! $utama) {
                return;
            }

            $col = [
                'lokasi_'.$sisi.'_id' => static::intVal($utama->id),
                'lat_'.$sisi => static::floatVal($utama->lat),
                'lng_'.$sisi => static::floatVal($utama->lng),
                'jarak_'.$sisi => 0,
            ];
            foreach ($col as $k => $v) {
                if (Schema::hasColumn('absensi_harian', $k)) {
                    $data[$k] = $v;
                }
            }
        } catch (\Throwable $e) {
            Log::error('applyLokasiUtama gagal: '.$e->getMessage());
        }
    }

    private function getStatusPoints(string $status, ?object $setting): int
    {
        // Satu sumber kebenaran via service (dulu: -abs() di sini vs mentah di
        // approvePermit → tanda poin izin/sakit/cuti inkonsisten).
        return (new AttendancePenaltyService)->getStatusPoints($status, $setting);
    }

    /**
     * Process Manual Check-In
     */
    public function processManualCheckin(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->patchAbsensiHarianTable();

        $userId = static::intVal($this->request->input('user_id'));
        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $jamMasuk = trim(static::strVal($this->request->input('jam_masuk')));
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 500);
        $status = strtoupper(trim(static::strVal($this->request->input('status') ?? 'HADIR'))); // HADIR, IJIN, SAKIT, CUTI

        if (empty($userId) || empty($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid (YYYY-MM-DD)']);
        }
        if ($tanggal > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengisi presensi tanggal masa depan']);
        }
        if (! in_array($status, ['HADIR', 'IJIN', 'SAKIT', 'CUTI', 'DINAS'], true)) {
            return $this->response->json(['status' => false, 'message' => 'Status tidak valid']);
        }
        if ($status === 'HADIR') {
            if (empty($jamMasuk)) {
                return $this->response->json(['status' => false, 'message' => 'Jam masuk harus diisi untuk status Hadir']);
            }
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $jamMasuk)) {
                return $this->response->json(['status' => false, 'message' => 'Format jam masuk tidak valid (HH:MM)']);
            }
        }

        $db = DB::connection();

        // Pastikan user guru aktif yang valid
        $userExists = $db->table('users as u')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('u.id', $userId)
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->count() > 0;
        if (! $userExists) {
            return $this->response->json(['status' => false, 'message' => 'User guru tidak ditemukan / non-aktif']);
        }

        // Check if already exists
        $existing = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        // Allow updating existing records directly
        // Status list: HADIR, IJIN, SAKIT, CUTI, DINAS

        // Check if date is valid work day
        $dayOfWeek = date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Gerbang libur: AttendancePolicy sudah menggabungkan libur mingguan,
        // jadwal per hari (is_libur), dan kalender nasional.
        $alasanLibur = AttendancePolicy::alasanLibur($tanggal);
        if ($alasanLibur !== null) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa absen di hari libur: '.$alasanLibur]);
        }

        // Get setting for late calculation
        $setting = $db->table('absensi_setting')->orderBy('id', 'asc')->first();

        // Calculate late with grace period
        $telatMenit = 0;
        $points = 0;
        $denda = 0;
        $keteranganDenda = null;
        $datangAwalMenit = 0;

        if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
            $statusMasuk = ($status === 'DINAS') ? 'DINAS_APPROVED' : $status;
            $jamMasuk = ''; // force clear so jam_masuk stays null
            // Poin via service (satu sumber; dulu -abs() padahal approve pakai mentah)
            $points = $this->getStatusPoints($status, $setting);
            if ($status === 'DINAS') {
                $denda = 0;
                $keteranganDenda = null;
            }
        } else {
            $statusMasuk = 'ONTIME';
            // Jadwal efektif: shift per guru → jadwal harian → setting
            $shiftModel = new ShiftModel;
            $sched = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
            $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

            $hit = AttendancePolicy::telat($tanggal, static::strVal($jamMasuk), [
                'jam_masuk' => $sched['jam_masuk'],
                'grace_menit' => $graceMins,
            ]);
            $statusMasuk = $hit['status'];
            $telatMenit = $hit['telat_menit'];
            $datangAwalMenit = $hit['datang_awal_menit'];

            if ($statusMasuk === 'LATE') {
                $calc = $this->calculateProgressivePenalty($telatMenit, $setting, 'Telat Masuk');
                $points = -1 * $calc['points'];
                $denda = $calc['denda'];
                $keteranganDenda = $calc['keterangan'];
            } elseif ($datangAwalMenit > 0) {
                $points = $this->calculateProgressiveRewardPoints($datangAwalMenit, $setting);
            }

            // Bila record sudah punya jam_pulang, denda/points hari ini adalah
            // gabungan porsi masuk + pulang. Tanpa blok ini, check-in manual
            // menimpa denda dengan porsi masuk saja sehingga denda "pulang
            // cepat" (EARLY) hilang senyap. Selaras prosesManualCheckout.
            if ($existing && ! empty($existing->jam_pulang) && ! empty($setting)) {
                $schedP = (new ShiftModel)->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
                $thPulang = strtotime($tanggal.' '.$schedP['jam_pulang']);
                $pulangTs = strtotime(static::strVal($existing->jam_pulang));
                $earlyKet = null;
                if ($pulangTs < $thPulang) {
                    $pulangCepat = (int) ceil(($thPulang - $pulangTs) / 60);
                    // Izin pulang awal pending/approved menahan penalti.
                    if (! $this->izinPulangMenahanPenalti($existing)) {
                        $calcP = $this->calculateProgressivePenalty($pulangCepat, $setting, 'Pulang Awal');
                        $points += -1 * $calcP['points'];
                        $denda += static::floatVal($calcP['denda']);
                        $earlyKet = $calcP['keterangan'];
                    }
                } elseif ($pulangTs > $thPulang) {
                    $akhirMenit = (int) floor(($pulangTs - $thPulang) / 60);
                    if ($akhirMenit >= 60) {
                        $points += $this->calculateProgressiveRewardPoints($akhirMenit - 60, $setting);
                    }
                }
                $kets = array_values(array_filter([static::strVal($keteranganDenda ?? ''), static::strVal($earlyKet ?? '')]));
                $keteranganDenda = $kets ? implode('; ', $kets) : null;
            }
        }

        // Get id_guru
        $guru = $db->table('master_guru')->where('id_user', $userId)->first();
        $idGuru = $guru->id_guru ?? null;

        $data = [
            'user_id' => $userId,
            'id_guru' => $idGuru,
            'tgl' => $tanggal,
            'jam_masuk' => ! empty($jamMasuk) ? $tanggal.' '.$jamMasuk : null,
            'status_masuk' => $statusMasuk,
            'telat_menit' => $telatMenit,
            'datang_awal_menit' => $datangAwalMenit,
            'points' => $points,
            'denda' => $denda,
            'keterangan_denda' => $keteranganDenda,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if (Schema::hasColumn('absensi_harian', 'device_info')) {
            $data['device_info'] = 'Manual by Admin';
        }

        if (Schema::hasColumn('absensi_harian', 'keterangan')) {
            $data['keterangan'] = $keterangan;
        }

        $this->applyLokasiUtama($db, $data, 'masuk');

        // Tulis + cap dalam satu transaksi agar cap lock (FOR UPDATE) berlaku
        // dan insert/update + sync poin atomik.
        DB::beginTransaction();
        try {
            // Tegakkan cap denda bulanan (baris sendiri dikecualikan bila update)
            if (($data['denda'] ?? 0) > 0) {
                $capService = new AttendancePenaltyService;
                $capped = $capService->applyMonthlyCap(static::intVal($userId), $tanggal, static::floatVal($data['denda']), $setting, $existing ? static::intVal($existing->id) : null, true);
                if ($capped['capped']) {
                    $data['denda'] = $capped['total'];
                    $data['keterangan_denda'] = trim((static::strVal($data['keterangan_denda'] ?? null)).' (dibatasi cap bulanan Rp '.number_format(static::floatVal($capped['total']), 0, ',', '.').')');
                }
            }

            // Insert or Update
            if ($existing) {
                $data['updated_at'] = date('Y-m-d H:i:s');
                // Remove unupdatable fields
                unset($data['user_id'], $data['id_guru'], $data['tgl'], $data['created_at']);

                // Clear checkout info when changing to IJIN/SAKIT/CUTI/DINAS
                if (in_array($statusMasuk, ['IJIN', 'SAKIT', 'CUTI', 'DINAS', 'DINAS_APPROVED'])) {
                    $data['jam_pulang'] = null;
                    $data['status_pulang'] = ($statusMasuk === 'DINAS' || $statusMasuk === 'DINAS_APPROVED') ? 'DINAS_APPROVED' : null;
                    $data['pulang_cepat_menit'] = 0;
                    $data['pulang_akhir_menit'] = 0;

                    // Denda hanya dinolkan bila bulan itu belum ada pembayaran.
                    // Menolkan denda yang sudah terbayar membuka kredit hantu:
                    // ledger tetap mencatat pembayaran padahal tagihannya hilang
                    // (sama seperti proteksi di doRecalculateDate()).
                    $cacheDibayar = [];
                    $dibayar = $this->totalDibayarBulan(
                        static::intVal($userId),
                        (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())),
                        (int) date('Y', (strtotime(static::strVal($tanggal)) ?: time())),
                        $cacheDibayar
                    );
                    if ($dibayar > 0 && static::floatVal($existing->denda ?? 0) > 0) {
                        $data['denda'] = static::floatVal($existing->denda);
                        $data['keterangan_denda'] = $existing->keterangan_denda;
                        $dendaDipertahankan = true;
                    } else {
                        $data['denda'] = 0;
                        $data['keterangan_denda'] = null;
                    }
                }

                $db->table('absensi_harian')->where('id', $existing->id)->update($data);
                // Sync poin sekali setelah update
                (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                $insertedId = $existing->id;
                $action = 'UPDATE';
                $msg = 'Berhasil memperbarui data absensi menjadi '.$statusMasuk;
                if (! empty($dendaDipertahankan)) {
                    $msg .= ' — denda Rp '.number_format(static::floatVal($existing->denda), 0, ',', '.')
                        .' dipertahankan karena bulan ini sudah ada pembayaran';
                }
            } else {
                $db->table('absensi_harian')->insert($data);
                $insertedId = DB::getPdo()->lastInsertId();
                // Sync poin setelah insert
                (new PoinHistoryModel)->syncAttendancePoint(static::intVal($insertedId));
                $action = 'CREATE';
                $msg = 'Absen masuk berhasil dicatat'.($statusMasuk === 'LATE' ? " (Terlambat {$telatMenit} menit)" : '');
            }
            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Manual checkin gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mencatat absen masuk — periksa log aplikasi.']);
        }

        // AUDIT LOG
        try {
            $auditModel = new AuditLogModel;
            $auditModel->log(
                'absensi_harian',
                $insertedId,
                $action,
                $userId,
                $this->getUserId(),
                $existing ? json_encode($existing) : null,
                $data,
                'Absen Manual Masuk oleh Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        // Absen manual dapat menghilangkan hari alpha. Bila itu membuat alpha
        // bulan ini turun di bawah ambang surat teguran, surat otomatis gugur.
        $msg .= $this->syncTeguranAfterManualAbsen(static::intVal($userId), $tanggal, $setting, 'Absen manual oleh admin');

        // Pengumuman guru paling awal hanya relevan untuk hari yang sedang
        // berjalan dan hanya bila guru benar-benar hadir (bukan izin/sakit/
        // cuti/dinas). Absen manual untuk tanggal lampau tidak boleh memicu
        // pengumuman "guru tercepat hari ini" karena jam-nya diisi ulang oleh
        // admin — bukan rekaman scan/kedatangan nyata.
        if ($tanggal === date('Y-m-d') && $status === 'HADIR') {
            try {
                GuruTerawalService::afterCheckIn($tanggal, static::intVal($userId));
            } catch (\Throwable $e) {
                Log::error('Pengumuman guru terawal gagal: '.$e->getMessage());
            }
        }

        return $this->response->json([
            'status' => true,
            'message' => $msg,
        ]);
    }

    /**
     * Batalkan surat teguran yang tidak lagi sah setelah admin mengisi absen
     * manual untuk hari-hari alpha. Mengembalikan teks tambahan untuk
     * ditambahkan ke pesan respons, atau string kosong bila tidak ada yg gugur.
     */
    private function syncTeguranAfterManualAbsen(int $userId, string $tanggal, ?object $setting, string $reason): string
    {
        if ($userId <= 0 || $tanggal === '') {
            return '';
        }

        try {
            $ts = strtotime(static::strVal($tanggal));
            if (! $ts) {
                return '';
            }

            $svc = new AttendancePenaltyService;
            $canceled = $svc->syncSuratTeguranOnAttendanceChange(
                $userId,
                (int) date('n', $ts),
                (int) date('Y', $ts),
                $setting,
                $reason
            );

            if ($canceled > 0) {
                return ' ('.$canceled.' surat teguran otomatis dibatalkan karena hari alpha sudah dilengkapi)';
            }
        } catch (\Throwable $ex) {
            Log::error('Sync surat teguran setelah absen manual gagal: '.$ex->getMessage());
        }

        return '';
    }

    public function processManualCheckout(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $userId = static::intVal($this->request->input('user_id'));
        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $jamPulang = trim(static::strVal($this->request->input('jam_pulang')));

        if (empty($userId) || empty($tanggal) || empty($jamPulang)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid (YYYY-MM-DD)']);
        }
        if ($tanggal > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengisi presensi tanggal masa depan']);
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $jamPulang)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam pulang tidak valid (HH:MM)']);
        }

        $db = DB::connection();

        // Check if attendance exists
        $existing = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        if (! $existing) {
            return $this->response->json(['status' => false, 'message' => 'Data absen masuk tidak ditemukan untuk tanggal tersebut']);
        }

        // Absen pulang WAJIB punya absen masuk lebih dulu. Baris bisa sudah ada
        // tanpa jam_masuk (alpha dari cron, izin/sakit/cuti/dinas yang
        // disetujui admin), dan itu bukan bukti guru hadir. Tanpa guard ini
        // admin bisa mengisi jam pulang pada baris yang tak pernah dimasuki —
        // bug yang dulu membangkitkan baris "pulang tanpa masuk".
        // Setara dengan guard yang sama di Guru\Attendance::checkOut().
        if (empty($existing->jam_masuk)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Absen masuk belum tercatat pada tanggal '.$tanggal
                    .'. Isi absen masuk terlebih dahulu sebelum mengisi absen pulang.',
            ]);
        }

        // Jam pulang tak boleh lebih awal dari jam masuk (format DB bisa datetime/time)
        if (preg_match('/([01]\d|2[0-3]):[0-5]\d/', static::strVal($existing->jam_masuk), $m)) {
            $jamMasukEff = $m[0];
            if (substr(static::strVal($jamPulang), 0, 5) < $jamMasukEff) {
                return $this->response->json(['status' => false, 'message' => 'Jam pulang tidak boleh lebih awal dari jam masuk ('.$jamMasukEff.')']);
            }
        }

        // Idempoten: jam pulang yang sama dikirim ulang → anggap sukses tanpa
        // menghitung ulang (mencegah penalti pulang-awal terakumulasi ganda)
        if (! empty($existing->jam_pulang) && preg_match('/([01]\d|2[0-3]):[0-5]\d/', static::strVal($existing->jam_pulang), $mp)) {
            if (substr(static::strVal($jamPulang), 0, 5) === $mp[0]) {
                return $this->response->json(['status' => true, 'message' => 'Jam pulang sudah tercatat ('.$mp[0].')']);
            }
        }

        // Check if date is valid work day
        $dayOfWeek = date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Gerbang libur: AttendancePolicy menggabungkan libur mingguan,
        // jadwal per hari (is_libur), dan kalender nasional.
        $alasanLibur = AttendancePolicy::alasanLibur($tanggal);
        if ($alasanLibur !== null) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa absen di hari libur: '.$alasanLibur]);
        }

        // Get setting for checkout calculation
        $setting = $db->table('absensi_setting')->orderBy('id', 'asc')->first();

        // Jadwal efektif: shift per guru → jadwal harian → setting
        $shiftModel = new ShiftModel;
        $sched = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
        $jamPulangLimit = $sched['jam_pulang'];

        // Baris proteksi (WFH/izin/sakit/cuti/alpha) tidak boleh di-checkout-kan manual.
        $exStatusMasuk = strtoupper(static::strVal($existing->status_masuk ?? ''));
        $exStatusPulang = strtoupper(static::strVal($existing->status_pulang ?? ''));
        $exIsWfh = (! empty($existing->is_wfh) && static::intVal($existing->is_wfh) === 1) || $exStatusMasuk === 'WFH' || $exStatusPulang === 'WFH';
        $exIsLeave = in_array($exStatusMasuk, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true)
            || in_array($exStatusPulang, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true);
        if ($exIsWfh || $exIsLeave || in_array($exStatusMasuk, ['ALPHA', 'ALPA'], true)) {
            return $this->response->json(['status' => false, 'message' => 'Baris '.$exStatusMasuk.' tidak bisa di-checkout manual']);
        }

        // Calculate Early
        $isDinas = in_array($existing->status_masuk ?? '', ['DINAS', 'DINAS_APPROVED', 'DINAS_PENDING']) || (strpos($existing->status_masuk ?? '', 'DINAS') === 0);
        $statusPulang = 'ONTIME';
        $pulangCepatMenit = 0;
        $threshold = strtotime($tanggal.' '.$jamPulangLimit);
        $pulangTime = strtotime($tanggal.' '.$jamPulang);

        $pulangAkhirMenit = 0;
        $earlyPoints = 0;
        $earlyDenda = 0;
        $keteranganDendaUpdate = null;

        if ($isDinas) {
            $statusPulang = ($existing->status_masuk === 'DINAS_APPROVED') ? 'DINAS_APPROVED' : 'DINAS_OUT';
            $pulangCepatMenit = 0;
            $pulangAkhirMenit = 0;
            $earlyPoints = 0;
            $earlyDenda = 0;
            $keteranganDendaUpdate = null;
        } elseif ($pulangTime < $threshold) {
            $statusPulang = 'EARLY';
            $diff = $threshold - $pulangTime;
            $pulangCepatMenit = (int) ceil($diff / 60);
            // Izin pulang awal pending/approved menahan penalti.
            if (! $this->izinPulangMenahanPenalti($existing)) {
                $calc = $this->calculateProgressivePenalty($pulangCepatMenit, $setting, 'Pulang Awal');
                $earlyPoints = -1 * $calc['points'];
                $earlyDenda = $calc['denda'];
                $keteranganDendaUpdate = $calc['keterangan'];
            }
        } elseif ($pulangTime > $threshold) {
            // Kanonik: reward lembur hanya untuk kelebihan >= 60 menit, dikurangi 60.
            $diffMenit = (int) floor(($pulangTime - $threshold) / 60);
            $pulangAkhirMenit = ($diffMenit >= 60) ? ($diffMenit - 60) : 0;
            $earlyPoints = $this->calculateProgressiveRewardPoints($pulangAkhirMenit, $setting);
        }

        // Hitung ulang dari NOL (bukan existing + delta) agar koreksi jam pulang
        // tidak menumpuk denda/poin lama. Porsi masuk dihitung ulang dari jam_masuk tersimpan.
        $masukPoints = 0;
        $masukDenda = 0;
        $masukKetDenda = null;
        if (! empty($existing->jam_masuk)) {
            $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

            $hitMasuk = AttendancePolicy::telat($tanggal, static::strVal($existing->jam_masuk), [
                'jam_masuk' => $sched['jam_masuk'],
                'grace_menit' => $graceMins,
            ]);

            if ($hitMasuk['status'] === 'LATE') {
                $calcMasuk = $this->calculateProgressivePenalty($hitMasuk['telat_menit'], $setting, 'Telat Masuk');
                $masukPoints = -1 * $calcMasuk['points'];
                $masukDenda = $calcMasuk['denda'];
                $masukKetDenda = $calcMasuk['keterangan'];
            } elseif ($hitMasuk['datang_awal_menit'] > 0) {
                $masukPoints = $this->calculateProgressiveRewardPoints($hitMasuk['datang_awal_menit'], $setting);
            }
        }

        $totalPoints = $isDinas ? static::intVal($existing->points ?? 0) : ($masukPoints + $earlyPoints);
        $totalDenda = $isDinas ? 0 : (static::floatVal($masukDenda) + static::floatVal($earlyDenda));

        // Gabungkan keterangan porsi masuk + pulang yang baru dihitung.
        $ketsBaru = array_values(array_filter([$masukKetDenda, $keteranganDendaUpdate]));
        $keteranganDendaUpdate = $isDinas ? null : ($ketsBaru ? implode('; ', $ketsBaru) : null);

        // Cap + tulis dalam satu transaksi agar lock (FOR UPDATE) berlaku.
        DB::beginTransaction();
        try {
            // Tegakkan cap denda bulanan (baris sendiri dikecualikan)
            if (! $isDinas && $totalDenda > 0) {
                $capService = new AttendancePenaltyService;
                $capped = $capService->applyMonthlyCap(static::intVal($userId), $tanggal, static::floatVal($totalDenda), $setting, static::intVal($existing->id), true);
                if ($capped['capped']) {
                    $totalDenda = $capped['total'];
                    $keteranganDendaUpdate = ($keteranganDendaUpdate ? $keteranganDendaUpdate.' ' : '').'(dibatasi cap bulanan Rp '.number_format($totalDenda, 0, ',', '.').')';
                }
            }

            // Update
            $updateData = [
                'jam_pulang' => $tanggal.' '.$jamPulang,
                'status_pulang' => $statusPulang,
                'pulang_cepat_menit' => $pulangCepatMenit,
                'pulang_akhir_menit' => $pulangAkhirMenit,
                'points' => $totalPoints,
                'denda' => $totalDenda,
                'keterangan_denda' => $keteranganDendaUpdate,
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            $this->applyLokasiUtama($db, $updateData, 'pulang');

            // Admin mencatat absen pulang untuk hari yang sudah dipotong penalti
            // "tidak absen pulang": faktanya berubah (guru memang pulang, hanya
            // lupa absen), jadi penalti itu tidak boleh tinggal. Poin di atas sudah
            // dihitung ulang dari jam/status sehingga pengembaliannya otomatis — yang
            // dibersihkan di sini penandanya, supaya cron tidak menganggap hari itu
            // masih menunggu penalti dan supaya angka tidak terlihat dipotong dua kali.
            if (static::intVal($existing->pulang_tidak_tercatat ?? 0) === 1) {
                $updateData['pulang_tidak_tercatat'] = 0;
                $updateData['poin_penalti_pulang'] = 0;
            }

            // Pulang manual menghitung ULANG denda masuk + pulang. Bila bulan itu
            // sudah ada pembayaran, hasil hitung yang lebih kecil tidak boleh
            // menimpa tagihan: ledger tetap mencatat bayarannya (kredit hantu).
            $cachePulang = [];
            $dibayarPulang = $this->totalDibayarBulan(
                static::intVal($existing->user_id),
                (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())),
                (int) date('Y', (strtotime(static::strVal($tanggal)) ?: time())),
                $cachePulang
            );
            if ($dibayarPulang > 0 && static::floatVal($totalDenda) < static::floatVal($existing->denda ?? 0)) {
                unset($updateData['denda'], $updateData['keterangan_denda']);
            }

            $updateData = $this->clearIzinPulangPendingYatim($updateData, $existing);
            $db->table('absensi_harian')
                ->where('id', $existing->id)
                ->update($updateData);
            (new PoinHistoryModel)->syncAttendancePoint($existing->id);
            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Manual checkout gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mencatat absen pulang — periksa log aplikasi.']);
        }

        // AUDIT LOG
        try {
            $auditModel = new AuditLogModel;
            $auditModel->log(
                'absensi_harian',
                $existing->id,
                'UPDATE',
                $userId,
                $this->getUserId(),
                $existing,
                $updateData,
                'Absen Manual Pulang oleh Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        return $this->response->json([
            'status' => true,
            'message' => 'Absen pulang berhasil dicatat'.($statusPulang === 'EARLY' ? " (Pulang Cepat {$pulangCepatMenit} menit)" : ''),
        ]);
    }

    /**
     * Get attendance status for a teacher on specific date
     */
    public function getAttendanceStatus(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $userId = (int) $this->request->query('user_id');
        $tanggal = trim((string) $this->request->query('tanggal'));

        if (empty($userId) || empty($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid']);
        }

        $db = DB::connection();
        $att = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        // Sertakan jadwal efektif (shift → global) untuk user+tanggal ini
        $sched = null;
        try {
            $setting = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
            $dayOfWeek = date('N', (strtotime(static::strVal($tanggal)) ?: time()));
            $jadwalGlobal = Schema::hasTable('absensi_jadwal_kerja')
                ? $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first()
                : null;
            $sched = (new ShiftModel)->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwalGlobal, $setting ?: (object) []);
        } catch (\Throwable $e) {
            $sched = null;
        }

        return $this->response->json([
            'status' => true,
            'data' => $att,
            'jadwal' => $sched,
        ]);
    }

    /**
     * Delete / Reset attendance record for a specific teacher on a date
     */
    public function deleteAttendance(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $userId = static::intVal($this->request->input('user_id'));
        $tanggal = trim(static::strVal($this->request->input('tanggal')));

        if (empty($userId) || empty($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid']);
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data presensi tidak ditemukan']);
        }

        DB::beginTransaction();
        try {
            // Clean point history
            if (Schema::hasTable('absensi_poin_history')) {
                $db->table('absensi_poin_history')->where('absensi_id', $row->id)->delete();
            }
            $db->table('absensi_harian')->where('id', $row->id)->delete();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Delete attendance gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus data']);
        }

        // AUDIT LOG (dulu: hapus tanpa jejak + total poin tidak direcompute)
        try {
            (new AuditLogModel)->log(
                'absensi_harian',
                $row->id,
                'DELETE',
                $row->user_id,
                $this->getUserId(),
                $row,
                null,
                'Absensi Dihapus/Reset oleh Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        return $this->response->json([
            'status' => true,
            'message' => 'Data presensi berhasil direset / dihapus',
        ]);
    }

    /**
     * Get attendance status for ALL teachers on a given date (for batch refresh)
     */
    public function batchAttendanceStatus(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tanggal = trim((string) ($this->request->query('tanggal') ?? date('Y-m-d')));
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            $tanggal = date('Y-m-d');
        }

        $db = DB::connection();
        $rows = $db->table('absensi_harian')
            ->where('tgl', $tanggal)
            ->get();

        // Jadwal efektif per user (shift → global) agar halaman manual menampilkan
        // batas jam yang benar untuk tiap guru.
        $setting = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
        $dayOfWeek = date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $jadwalGlobal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwalGlobal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        $shiftModel = new ShiftModel;

        $data = [];
        foreach ($rows as $r) {
            $sched = $shiftModel->getScheduleForUser(static::intVal($r->user_id), static::intVal($dayOfWeek), $jadwalGlobal, $setting ?: (object) []);
            $data[$r->user_id] = [
                'jam_masuk' => $r->jam_masuk ? date('H:i', (strtotime(static::strVal($r->jam_masuk)) ?: time())) : null,
                'jam_pulang' => $r->jam_pulang ? date('H:i', (strtotime(static::strVal($r->jam_pulang)) ?: time())) : null,
                'keterangan' => $r->keterangan ?? '',
                'status_masuk' => $r->status_masuk ?? null,
                'jam_masuk_raw' => $r->jam_masuk,
                'jam_pulang_raw' => $r->jam_pulang,
                'batas_masuk' => substr(static::strVal($sched['jam_masuk']), 0, 5),
                'batas_pulang' => substr(static::strVal($sched['jam_pulang']), 0, 5),
                'jadwal_sumber' => $sched['sumber'],
            ];
        }

        return $this->response->json(['status' => true, 'data' => $data]);
    }
}

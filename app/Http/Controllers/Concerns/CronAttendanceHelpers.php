<?php

namespace App\Http\Controllers\Concerns;

use App\Models\JurnalGuruModel;
use App\Models\PiketJadwalModel;
use App\Models\PiketModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\PresensiBdrService;
use App\Services\SiswaDendaService;
use App\Services\SuratPanggilanService;
use App\Services\SuratTeguranService;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper CronJobController untuk proses presensi harian: alpha guru/siswa,
 * surat teguran/panggilan, rekap piket, lupa check-out, dan rekap semester.
 */
trait CronAttendanceHelpers
{
    /**
     * Lepas tautan jurnal ke slot jadwal yang sudah tidak cocok (hari, kelas,
     * mapel, atau periode diganti admin).
     *
     * Selama ini pembersihannya hanya jalan saat admin menyimpan jadwal dari
     * menu jadwal; jadwal yang berubah lewat impor/salin-periode atau langsung
     * di basis data tidak pernah tersentuh, dan tautan basi membuat satu jurnal
     * dianggap memenuhi sesi mapel lain. Jalan harian supaya angka "sudah
     * dijurnal" di monitoring, laporan piket, dan gerbang absen pulang guru
     * memakai tautan yang masih benar.
     */
    private function selarasJurnalJadwal(Connection $db): string
    {
        try {
            $tpRow = Schema::hasTable('master_tp') ? $db->table('master_tp')->where('active', 1)->first() : null;
            $smtRow = Schema::hasTable('master_smt') ? $db->table('master_smt')->where('active', 1)->first() : null;
            $idTp = static::intVal($tpRow->id_tp ?? 0);
            $idSmt = static::intVal($smtRow->id_smt ?? 0);
            if ($idTp <= 0 || $idSmt <= 0 || ! Schema::hasTable('guru_jurnal')) {
                return '';
            }

            $lepas = (new JurnalGuruModel)->detachStaleJadwalLinks($idTp, $idSmt);
            if ($lepas <= 0) {
                return '';
            }

            return 'Tautan jurnal: '.$lepas.' tautan ke slot jadwal lama dilepas.';
        } catch (\Throwable $e) {
            // Sengaja tanpa kata 'GAGAL': langkah ini merapikan data, dan
            // kegagalannya tidak boleh membuat seluruh cron harian dianggap
            // tidak sehat oleh pemantau.
            $this->logCronFailure('selaras-jurnal-jadwal', $e->getMessage());

            return 'Lewati perapian tautan jurnal: '.$e->getMessage();
        }
    }

    /**
     * Tandai guru yang tidak absen hari ini sebagai ALPHA.
     * Hanya berjalan pada hari kerja dan setelah jam cutoff (jam masuk + 2 jam).
     */
    private function markAbsentTeachers(Connection $db, ?object $setting): string
    {
        $today = date('Y-m-d');

        // Libur (mingguan ternormalisasi + kalender + jadwal sekolah) — satu
        // sumber dengan modul absensi lain.
        if ($libur = AttendancePolicy::alasanLibur($today)) {
            return 'Skip: '.$libur;
        }

        // Nomor hari ISO untuk cutoff per jadwal/shift di bawah (1=Sen..7=Min).
        $dayNumISO = (int) date('N');

        // Ambil semua guru aktif
        $guruList = $db->table('users as u')
            ->select('u.id', 'g.id_guru', 'g.nama_guru')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->get();

        // Ambil yang sudah absen hari ini
        $existing = $db->table('absensi_harian')
            ->select('user_id')
            ->where('tgl', $today)
            ->get();

        $existingIds = [];
        foreach ($existing as $e) {
            $existingIds[$e->user_id] = true;
        }

        // Cutoff per user: jam masuk efektif (shift → jadwal → setting) + 2 jam.
        // Guru shift sore tidak ditandai alpha saat cron pagi berjalan.
        $globalJadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $globalJadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayNumISO)->first();
        }
        $shiftModel = new ShiftModel;

        $dendaAlpha = (int) ($setting->denda_alpha_per_hari ?? 5000);
        // abs(): setting point_alpa negatif (kolom integer bebas) tidak boleh
        // membuat poin alpha cron ini positif — jalur lain sudah memakai abs().
        $pointAlpha = abs((int) ($setting->point_alpa ?? 5));
        $alphaCount = 0;
        $gagalAlpha = 0;
        $skipCutoff = 0;

        // Izin approved yang mencakup hari ini (tanpa baris harian) bukan alpha.
        $leaveIds = [];
        if (Schema::hasTable('absensi_izin')) {
            try {
                $leaveRows = $db->table('absensi_izin')
                    ->select('user_id')
                    ->where('status', 'approved')
                    ->where('tgl_mulai', '<=', $today)
                    ->where('tgl_selesai', '>=', $today)
                    ->get();
                foreach ($leaveRows as $lr) {
                    $leaveIds[static::intVal($lr->user_id)] = true;
                }
            } catch (\Throwable $e) {
                // Izin yang tidak terbaca berarti guru yang sedang cuti
                // bisa salah dihitung ALPHA. Itu konsekuensi serius, jadi
                // dicatat — meski prosesnya tetap lanjut supaya satu tabel
                // bermasalah tidak membekukan seluruh penilaian.
                Log::error('[Cron] gagal membaca absensi_izin saat menandai alpha: '
                    .$e->getMessage().' — guru yang sedang izin berisiko salah dihitung alpha.');
            }
        }

        foreach ($guruList as $guru) {
            if (isset($existingIds[$guru->id])) {
                continue;
            }
            if (isset($leaveIds[static::intVal($guru->id)])) {
                continue;
            }

            $sched = $shiftModel->getScheduleForUser(static::intVal($guru->id), $dayNumISO, $globalJadwal, $setting);
            $cutoffTime = date('H:i:s', strtotime('+2 hours', (strtotime(static::strVal($sched['jam_masuk'])) ?: time())));
            if (date('H:i:s') < $cutoffTime) {
                $skipCutoff++;

                continue;
            }

            // Denda alpa flat per hari (progresif dihapus)
            $penaltyService = new AttendancePenaltyService;

            $dendaHariIni = static::floatVal($dendaAlpha);
            $ketDendaAlpha = 'Alpa (Rp '.number_format($dendaAlpha, 0, ',', '.').')';

            // Tegakkan cap denda bulanan: alpha tidak menambah denda bila cap tercapai.
            // Baca-cap + tulis dibungkus transaksi agar konsisten dengan koreksi
            // manual yang berjalan bersamaan.
            DB::beginTransaction();
            try {
                $capped = $penaltyService->applyMonthlyCap(static::intVal($guru->id), $today, $dendaHariIni, $setting, null, true);
                if ($capped['capped']) {
                    $dendaHariIni = $capped['total'];
                    $ketDendaAlpha .= ' (dibatasi cap bulanan Rp '.number_format($dendaHariIni, 0, ',', '.').')';
                }

                $insertId = $this->attendanceModel->newQuery()->insertGetId([
                    'user_id' => $guru->id,
                    'id_guru' => $guru->id_guru ?? null,
                    'tgl' => $today,
                    'status_masuk' => 'ALPHA',
                    'status_pulang' => 'ALPHA',
                    'points' => -$pointAlpha,
                    'denda' => $dendaHariIni,
                    'keterangan' => 'Otomatis: Tidak melakukan presensi',
                    'keterangan_denda' => $ketDendaAlpha,
                ]);
                DB::commit();
            } catch (\Throwable $e) {
                try {
                    DB::rollBack();
                } catch (\Throwable $e2) {
                }
                Log::error('Cron alpha gagal untuk user '.$guru->id.': '.$e->getMessage());
                $gagalAlpha++;

                continue;
            }

            // Sync poin history
            try {
                (new PoinHistoryModel)->syncAttendancePoint($insertId);
            } catch (\Throwable $e) {
                Log::error('Cron alpha sync poin: '.$e->getMessage());
            }

            // Surat teguran + notifikasi, lewat service yang sama dengan
            // jalur generateWarningLetters() dan check-in guru.
            //
            // Versi sebelumnya menghitung alpha dari absensi_harian dan
            // menerbitkan SETIAP level yang ambangnya terlampaui — jadi satu
            // guru bisa menerima tingkat I, II, dan III sekaligus pada hari
            // yang sama. Aturan itu berbeda dari generateWarningLetters(),
            // sehingga dua jalur cron bisa menerbitkan surat bertentangan
            // untuk guru yang sama.
            try {
                $alphaThisMonth = $this->penaltyService->calculateTeacherMonthlyAlpha(
                    static::intVal($guru->id),
                    (int) date('m'),
                    (int) date('Y'),
                    $setting
                );

                $idGuru = static::intVal($guru->id_guru ?? 0);
                $svcTeguran = new SuratTeguranService;

                $sinkron = $svcTeguran->sinkronkan($idGuru, $alphaThisMonth, (string) date('m'), (string) date('Y'));
                if (count($sinkron['batal']) > 0 || count($sinkron['hidup']) > 0) {
                    Log::info(sprintf(
                        '[Cron] Surat teguran guru %d sinkron: %d dibatalkan, %d dihidupkan kembali.',
                        $idGuru,
                        count($sinkron['batal']),
                        count($sinkron['hidup'])
                    ));
                }

                // Satu surat per evaluation, pada level terberat — service
                // yang memutuskan, bukan loop di sini.
                $terbit = $svcTeguran->terbitkan($idGuru, $alphaThisMonth, (string) date('m'), (string) date('Y'));

                if ($terbit !== null) {
                    try {
                        $this->notification->notifyWarningLetter(
                            $guru->nama_guru,
                            $terbit['level'],
                            (string) date('m'),
                            (string) date('Y'),
                            static::intVal($guru->id)
                        );
                    } catch (\Throwable $e) {
                        // Surat sudah terbit; kegagalannya hanya
                        // memberitahu guru. Dicatat supaya terlihat, bukan
                        // hilang tanpa jejak.
                        $this->logCronFailure(
                            'Notifikasi surat teguran '.$guru->nama_guru,
                            $e->getMessage()
                        );
                    }
                }
            } catch (\Throwable $e) {
                // Jangan gagalkan proses utama karena notifikasi / surat teguran
            }

            $alphaCount++;
        }

        // Audit log. Panggilannya sebelumnya `saveLog()`, dan method itu
        // tidak pernah ada di AuditLogModel — pemanggilan itu melempar
        // BadMethodCallException yang ditelan catch kosong di bawahnya.
        // Akibatnya tiap penandaan alpha diam-diam TIDAK tercatat, dan
        // tidak ada admin yang bisa melihat cron ini pernah berjalan.
        //
        // Dipakai AuditLogModel::log() yang memang ada, dan dicek dulu
        // method-nya supaya instalasi tanpa tabel audit_logs (atau tanpa
        // class) tidak ikut gagal.
        $this->catatAudit(
            'Cron: Menandai '.$alphaCount.' guru ALPA pada '.$today,
            $alphaCount
        );

        return "Alpha marked: {$alphaCount} guru"
            .($skipCutoff > 0 ? " ({$skipCutoff} belum lewat cutoff shift)" : '')
            .($gagalAlpha > 0 ? " — GAGAL: {$gagalAlpha} baris tidak tertulis, periksa log" : '');
    }

    /**
     * Tutup antrean verifikasi yang mangkrak: baris PENDING_VERIFICATION yang
     * tanggalnya sudah lewat jendela tinjau menjadi ALPHA.
     *
     * Kenapa perlu: sebelumnya rekap & surat teguran memperlakukan baris
     * pending sebagai alpha (agar ambang surat tidak macet), tapi status di
     * tabel tetap pending selama admin tidak menekan tombol. Jadi dashboard
     * menyebut guru itu "hadir", surat menagih alphanya, dan tidak ada yang
     * pernah menyelesaikan barisnya. Sekarang: masa tenggang
     * AttendancePolicy::PENDING_REVIEW_HARI hari, dihitung dari tanggal
     * kehadiran (bukan dari kapan baris dibuat), lalu cron yang menutupnya.
     *
     * Batas dihitung dari AttendancePolicy supaya angka ini sama dengan yang
     * dibaca AttendancePenaltyService saat menghitung alpha bulanan — kalau
     * dua-duanya tidak sepakat, jumlah alpha di surat tidak cocok dengan
     * jumlah alpha di tabel.
     *
     * Field yang ditulis sengaja identik dengan jalur "tolak" di
     * PresensiAdmin::rejectVerification() (denda + cap bulanan, poin,
     * keterangan) supaya tidak ada dua versi kebenaran soal alpha.
     */
    private function finalisasiPendingVerifikasi(Connection $db, ?object $setting): string
    {
        if (! Schema::hasTable('absensi_harian')) {
            return 'Skip: tabel absensi_harian tidak ada';
        }

        $hariTinjau = AttendancePolicy::PENDING_REVIEW_HARI;
        $batas = date('Y-m-d', strtotime('-'.$hariTinjau.' day'));

        // Jendela bawah: tanpa batas ini, satu kali jalan menyapu SEMUA riwayat
        // PENDING_VERIFICATION dan men-AlPHA-kannya sekaligus — berbulan-bulan
        // denda dan surat teguran muncul dalam satu request. Cron alpha harian
        // memakai rentang yang sama (lihat scanStartAlpha di recalc bulanan).
        $awal = date('Y-m-d', strtotime('-'.($hariTinjau + 62).' day'));

        // Nilai status dipakai apa adanya (bukan UPPER()) pada UPDATE di bawah
        // sebagai penjaga idempoten: kalau admin memproses baris yang sama
        // bersamaan, affectedRows() bukan 1 dan barisnya dilewati.
        try {
            $rows = $db->select(
                "SELECT id, user_id, tgl, status_masuk
                 FROM absensi_harian
                 WHERE UPPER(TRIM(status_masuk)) = 'PENDING_VERIFICATION' AND tgl >= ? AND tgl < ?
                 ORDER BY tgl ASC, id ASC",
                [$awal, $batas]
            );
        } catch (\Throwable $e) {
            Log::error('[Cron] gagal membaca antrean verifikasi: '.$e->getMessage());

            return 'Pending verifikasi: GAGAL membaca antrean ('.$e->getMessage().')';
        }

        if (empty($rows)) {
            return 'Pending verifikasi: 0 baris kedaluwarsa (batas '.$awal.' .. '.$batas.')';
        }

        // Hari libur dan izin approved bukan alpha, sama seperti cron alpha
        // harian. Tanpa checks ini, baris pending yang tertinggal di hari libur
        // atau di tengah cuti otomatis berubah menjadi alpa berdenda.
        $izinMap = [];
        if (Schema::hasTable('absensi_izin')) {
            try {
                $coverRows = $db->table('absensi_izin')
                    ->select('user_id', 'tgl_mulai', 'tgl_selesai')
                    ->where('status', 'approved')
                    ->where('tgl_mulai', '<=', $batas)
                    ->where('tgl_selesai', '>=', $awal)
                    ->get();
                foreach ($coverRows as $cv) {
                    $d = (strtotime(max($awal, static::strVal($cv->tgl_mulai))) ?: time());
                    $e2 = strtotime(min($batas, static::strVal($cv->tgl_selesai)));
                    while ($d <= $e2) {
                        $izinMap[static::intVal($cv->user_id)][date('Y-m-d', $d)] = true;
                        $d = (strtotime('+1 day', $d) ?: time());
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[Cron] gagal membaca absensi_izin saat finalisasi pending: '
                    .$e->getMessage().' — guru yang sedang izin berisiko salah dihitung alpha.');
            }
        }

        // Nama guru untuk notifikasi, sekali jalan.
        $namaGuru = [];
        try {
            $ids = array_unique(array_map(static fn ($r) => static::intVal($r['user_id']), $rows));
            foreach ($db->table('master_guru')->select('id_user', 'nama_guru')->whereIn('id_user', $ids)->get() as $g) {
                $namaGuru[static::intVal($g->id_user)] = static::strVal($g->nama_guru);
            }
        } catch (\Throwable $e) {
            // Notifikasi tanpa nama tidak mengubah penilaian; biarkan kosong.
        }

        $baseAlpha = (float) ($setting->denda_alpha_per_hari ?? 5000);
        $pointAlpha = abs((int) ($setting->point_alpa ?? 5));
        $perubahan = 0;
        $gagal = 0;
        $skipLibur = 0;
        $skipIzin = 0;

        foreach ($rows as $row) {
            $id = static::intVal($row['id']);
            $userId = static::intVal($row['user_id']);
            $tanggal = substr(static::strVal($row['tgl']), 0, 10);

            if (AttendancePolicy::isLibur($tanggal)) {
                $skipLibur++;

                continue;
            }
            if (isset($izinMap[$userId][$tanggal])) {
                $skipIzin++;

                continue;
            }

            DB::beginTransaction();
            try {
                $capped = $this->penaltyService->applyMonthlyCap($userId, $tanggal, $baseAlpha, $setting, $id, true);
                $denda = static::floatVal($capped['total']);
                $ketDenda = 'Alpa (Rp '.number_format($baseAlpha, 0, ',', '.').')'
                    .($capped['capped'] ? ' (dibatasi cap bulanan Rp '.number_format($denda, 0, ',', '.').')' : '');

                $update = [
                    'status_masuk' => 'ALPHA',
                    'status_pulang' => 'ALPHA',
                    'points' => -$pointAlpha,
                    'denda' => $denda,
                    'keterangan_denda' => $ketDenda,
                    'keterangan' => "Alpha otomatis: verifikasi tidak ditindak dalam {$hariTinjau} hari",
                    'updated_at' => date('Y-m-d H:i:s'),
                ];

                $affected = $db->table('absensi_harian')
                    ->where('id', $id)
                    ->where('status_masuk', $row['status_masuk'])
                    ->update($update);
                if ($affected !== 1) {
                    throw new \RuntimeException('baris sudah diproses jalur lain');
                }

                try {
                    (new PoinHistoryModel)->syncAttendancePoint($id);
                } catch (\Throwable $e) {
                    Log::error('[Cron] pending→alpha sync poin baris '.$id.': '.$e->getMessage());
                }

                try {
                    $this->penaltyService->syncSuratTeguranOnAttendanceChange(
                        $userId,
                        (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())),
                        (int) date('Y', (strtotime(static::strVal($tanggal)) ?: time())),
                        $setting
                    );
                } catch (\Throwable $e) {
                    Log::error('[Cron] pending→alpha sinkron surat baris '.$id.': '.$e->getMessage());
                }

                DB::commit();
                $perubahan++;
            } catch (\Throwable $e) {
                try {
                    DB::rollBack();
                } catch (\Throwable $e2) {
                }
                $gagal++;
                Log::error('[Cron] konversi pending→alpha gagal untuk baris '.$id.': '.$e->getMessage());

                continue;
            }

            $this->catatAudit(
                'Cron: Verifikasi kehadiran lewat batas ('.$hariTinjau.' hari) pada '.$tanggal.' dijadikan ALPHA',
                $id
            );

            try {
                $this->notification->notifyVerifikasiKedaluwarsa(
                    $namaGuru[$userId] ?? 'Guru',
                    $tanggal,
                    $hariTinjau,
                    $userId
                );
            } catch (\Throwable $e) {
                $this->logCronFailure('Notifikasi verifikasi kedaluwarsa user '.$userId, $e->getMessage());
            }
        }

        $pesan = "Pending verifikasi: {$perubahan} baris kedaluwarsa → ALPHA (jendela {$awal} .. {$batas})";
        if ($skipLibur > 0 || $skipIzin > 0) {
            $pesan .= " — dilewati: {$skipLibur} hari libur, {$skipIzin} hari berizin";
        }
        if ($gagal > 0) {
            // Kata 'GAGAL' membuat isSendFailure() mengubah balasan cron
            // menjadi 500, supaya pemantau cron tahu ada baris yang mandek.
            $pesan .= ' — GAGAL: '.$gagal.' baris tidak bisa dikonversi';
        }

        return $pesan;
    }

    /**
     * Tutup-buku harian siswa: yang belum scan otomatis ALPHA.
     *
     * Dijalankan dalam /cron/daily (18:00, setelah sekolah selesai).
     * Mendelegasikan aturan layak/libur ke PiketModel::syncAlphaOtomatis
     * (tanggal lampau selalu layak; hari libur dilewati), lalu meneruskan
     * baris baru ke presensi formal (ALPA + poin) via syncPiketKeFormal.
     * Isian manual piket tak pernah ditimpa.
     */
    private function markAbsentStudents(Connection $db, ?object $setting): string
    {
        try {
            $today = date('Y-m-d');
            $tpId = 0;
            $smtId = 0;
            try {
                if (Schema::hasTable('master_tp')) {
                    $tp = $db->table('master_tp')->where('active', 1)->first();
                    $tpId = static::intVal($tp->id_tp ?? 0);
                }
                if (Schema::hasTable('master_smt')) {
                    $smt = $db->table('master_smt')->where('active', 1)->first();
                    $smtId = static::intVal($smt->id_smt ?? 0);
                }
            } catch (\Throwable $e) {
            }

            $piket = new PiketModel;
            $sync = $piket->syncAlphaOtomatis($today, null, [], $tpId, $smtId);
            if (! $sync['layak']) {
                return 'Skip: alpha siswa ('.($sync['alasan'] ?: 'belum layak').')';
            }
            if (! empty($sync['batch'])) {
                try {
                    $piket->syncPiketKeFormal($sync['batch'], $today);
                } catch (\Throwable $e) {
                    Log::error('[Cron] alpha siswa sync formal: '.$e->getMessage());
                }
            }
            $this->catatAudit('Cron: Menandai '.$sync['ditandai'].' siswa ALPHA/BDR pada '.$today, $sync['ditandai']);

            return 'Alpha siswa: '.($sync['ditandai'] - static::intVal($sync['bdr'])).' siswa, BDR: '.static::intVal($sync['bdr']).' siswa';
        } catch (\Throwable $e) {
            Log::error('[Cron] markAbsentStudents: '.$e->getMessage());

            return 'GAGAL: alpha siswa ('.$e->getMessage().')';
        }
    }

    /**
     * Tutup buku pulang siswa: tandai baris yang punya jam masuk tetapi sampai
     * hari berikutnya tetap tanpa jam keluar.
     *
     * Hanya menandai (pulang_tidak_tercatat = 1); jam_keluar tetap NULL.
     * Mengisinya dengan jam_pulang berarti mengarang jam yang tidak bisa
     * dibatalkan, dan rekap akan memperlakukannya sebagai data nyata.
     *
     * Forward-only: hanya tanggal sejak watermark `pulang_close_dari_tgl`,
     * sehingga belasan ribu baris yang sudah terbuka sebelum fitur ini ada
     * tidak berubah menjadi "tidak tercatat" oleh cron pertama. Batas
     * tunggu-tutup dibatasi 60 hari supaya cron yang mati lama tidak
     * memindai tahun-tahun lama; hari yang cronenya mati di luar itu tetap
     * terbuka dan masih terlihat di daftar tanpa-pulang piket.
     */
    private function markSiswaBelumPulang(Connection $db, ?object $setting): string
    {
        $today = date('Y-m-d');

        try {
            if (! Schema::hasTable('presensi_siswa')) {
                return 'Skip: tabel presensi_siswa tidak ada';
            }
            if (! $this->pastikanKolom($db, 'presensi_siswa', 'pulang_tidak_tercatat', [
                'type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => false,
            ])) {
                return 'GAGAL: kolom pulang_tidak_tercatat tidak ada dan tidak bisa dibuat '
                    .'— jalankan migration AddPulangTidakTercatatToPresensiSiswa';
            }
            if (! $this->pastikanKolom($db, 'absensi_setting', 'pulang_close_dari_tgl', [
                'type' => 'DATE', 'null' => true, 'default' => null,
            ])) {
                return 'GAGAL: kolom pulang_close_dari_tgl tidak ada dan tidak bisa dibuat '
                    .'— jalankan migration AddPulangCloseWatermark';
            }

            $dari = trim(static::strVal($setting->pulang_close_dari_tgl ?? ''));
            if ($dari === '' || strtotime(static::strVal($dari)) === false || $dari > $today) {
                $db->table('absensi_setting')->where('id', static::intVal($setting->id ?? 0))
                    ->update(['pulang_close_dari_tgl' => $today]);

                return 'Tanda pulang siswa: mulai dihitung dari '.$today.' (baris sebelumnya tidak disentuh)';
            }

            $kemarin = date('Y-m-d', strtotime('-1 day'));
            $batas = max($dari, date('Y-m-d', strtotime('-60 day')));

            $ditandai = 0;
            $hariDitut = 0;
            $denda = new SiswaDendaService;
            $dendaTertulis = 0;
            for ($ts = (strtotime(static::strVal($batas)) ?: time()); $ts <= strtotime(static::strVal($kemarin)); $ts = (strtotime('+1 day', $ts) ?: time())) {
                $tgl = date('Y-m-d', $ts);
                if (AttendancePolicy::isLibur($tgl)) {
                    continue;
                }
                $hariDitut++;

                $sblm = static::intVal($ditandai);

                // updated_at sengaja tidak disentuh: kolom itu menandai
                // perubahan presensi oleh manusia/alat, bukan penanda administratif.
                $db->table('presensi_siswa')
                    ->where('tgl', $tgl)
                    ->whereNotNull('jam_masuk')
                    ->where(function ($q) {
                        $q->whereNull('jam_keluar')
                            ->orWhere('jam_keluar', '00:00:00');
                    })
                    ->whereRaw("UPPER(TRIM(status)) IN ('HADIR','HADIR TELAT','TERLAMBAT')")
                    ->where('pulang_tidak_tercatat', 0)
                    ->update(['pulang_tidak_tercatat' => 1]);

                $ditandai += (int) 1;

                // Hari yang baru saja ditutup adalah saat "belum pulang" berubah
                // menjadi bolos: barisnya sendiri tidak pernah ditulis lagi
                // setelah check-in, jadi tanpa langkah ini dendanya tidak akan
                // pernah muncul. Hanya hari yang baru tertutup yang diproses,
                // supaya 60 hari tinjauan tidak dipindai sia-sia setiap sore.
                if ($ditandai > $sblm) {
                    $tertanda = $db->table('presensi_siswa')->select('id')
                        ->where('tgl', $tgl)
                        ->where('pulang_tidak_tercatat', 1)
                        ->get();
                    foreach ($tertanda as $b) {
                        if ($denda->recalc(static::intVal($b->id))['diubah']) {
                            $dendaTertulis++;
                        }
                    }
                }
            }

            if ($ditandai > 0) {
                $this->catatAudit('Cron: Menandai '.$ditandai.' siswa tanpa absen pulang ('
                    .$batas.'…'.$kemarin.')'
                    .($dendaTertulis ? ' dengan '.$dendaTertulis.' denda tercatat' : ''), $ditandai);
            }

            return 'Pulang tidak tercatat: '.$ditandai.' siswa, '.$hariDitut.' hari ditutup ('
                .$batas.'…'.$kemarin.')'
                .($dendaTertulis ? ', denda: '.$dendaTertulis.' baris' : '');
        } catch (\Throwable $e) {
            Log::error('[Cron] markSiswaBelumPulang: '.$e->getMessage());

            return 'GAGAL: tanda pulang siswa ('.$e->getMessage().')';
        }
    }

    /**
     * Kolom yang dicek di sini sudah dibuat oleh migrasi. Method ini hanya
     * membaca keberadaan kolom lewat SHOW COLUMNS (tanpa DDL runtime).
     *
     * @param  array<string, mixed>  $definisi
     */
    private function pastikanKolom(Connection $db, string $tabel, string $kolom, array $definisi): bool
    {
        return $this->kolomAda($db, $tabel, $kolom);
    }

    private function kolomAda(Connection $db, string $tabel, string $kolom): bool
    {
        try {
            foreach ($db->select('SHOW COLUMNS FROM `'.str_replace('`', '``', $tabel).'`') as $c) {
                if ($c->Field === $kolom) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            Log::error("[Cron] baca kolom {$tabel}.{$kolom}: ".$e->getMessage());
        }

        return false;
    }

    /**
     * Generate surat teguran otomatis pada tanggal 7, 14, 21, dan akhir bulan.
     * Menggunakan perhitungan kanonik terstandarisasi yang tidak menghitung jam berjalan.
     */
    private function generateWarningLetters(Connection $db, ?object $setting): string
    {
        $dayOfMonth = (int) date('j');
        $lastDayOfMonth = (int) date('t');
        if (! in_array($dayOfMonth, [7, 14, 21, $lastDayOfMonth], true)) {
            return 'Skip: bukan tanggal evaluasi surat teguran';
        }

        if (! Schema::hasTable('absensi_surat_teguran')) {
            return 'GAGAL: tabel absensi_surat_teguran tidak ada — jalankan php artisan migrate.';
        }

        $bulan = (int) date('m');
        $tahun = (int) date('Y');

        $guruList = $db->table('users as u')
            ->select('u.id', 'g.id_guru', 'g.nama_guru')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->groupBy('u.id')
            ->get();

        $svc = new SuratTeguranService;
        $generated = 0;
        $revived = 0;
        $canceled = 0;

        foreach ($guruList as $guru) {
            $idGuru = static::intVal($guru->id_guru ?? 0);
            if ($idGuru <= 0) {
                // Guru tanpa master_guru: surat tidak bisa diatribusikan,
                // jadi tidak diterbitkan. Menulis dengan id_guru = 0 akan
                // menghasilkan surat yang tidak terlihat, tidak bisa
                // diunduh, dan memblokir slot guru lain.
                continue;
            }

            if ($svc->adalahKepalaSekolah($idGuru)) {
                // Kepala sekolah adalah TTE surat teguran — tidak jadi
                // kandidat di jalur cron. Gerbang yang sama juga hidup di
                // SuratTeguranService; ini menghemat perhitungan alpha dan
                // membuat keputusannya terlihat di satu tempat.
                continue;
            }

            // Hitung alpha akurat dengan standardisasi kanonik (single source of truth)
            $alpha = $this->penaltyService->calculateTeacherMonthlyAlpha(static::intVal($guru->id), $bulan, $tahun, $setting);

            // Selaraskan dulu: surat yang gugur dibatalkan, surat yang
            // kembali sah dihidupkan — baru terbitkan yang baru.
            $sinkron = $svc->sinkronkan($idGuru, $alpha, static::strVal($bulan), static::strVal($tahun));
            $canceled += count($sinkron['batal']);
            $revived += count($sinkron['hidup']);

            $terbit = $svc->terbitkan($idGuru, $alpha, static::strVal($bulan), static::strVal($tahun));
            if ($terbit === null) {
                continue;
            }

            try {
                $this->notification->notifyWarningLetter(
                    $guru->nama_guru,
                    $terbit['level'],
                    static::strVal($bulan),
                    static::strVal($tahun),
                    static::intVal($guru->id)
                );
            } catch (\Throwable $e) {
                // Surat sudah tercatat di database; yang gagal hanya
                // memberitahu guru. Dicatat supaya ketahuan, bukan
                // hilang tanpa jejak.
                $this->logCronFailure('Notifikasi surat teguran '.$guru->nama_guru, $e->getMessage());
            }

            $generated++;
        }

        $baris = "Warning letters generated: {$generated}";
        if ($canceled > 0 || $revived > 0) {
            $baris .= sprintf(
                ' (sinkron: %d dibatalkan, %d dihidupkan kembali)',
                $canceled,
                $revived
            );
        }

        return $baris;
    }

    /**
     * Terbitkan surat panggilan orang tua/wali siswa otomatis.
     *
     * Dievaluasi pada tanggal yang sama seperti surat teguran guru
     * (7, 14, 21, akhir bulan) supaya kedua jenis surat terbit di hari
     * yang sama dan tidak saling mengejutkan sekolah.
     *
     * Satu siswa hanya mendapat SATU surat per evaluasi — yang terberat
     * dari ambang yang sudah dilampaui. Kalau alpha 7 hari dan surat
     * tingkat III terbit, tidak perlu juga surat tingkat I dan II: keduanya
     * sudah terlewati dan hanya menambah surat sia-sia ke orang tua.
     */
    private function generateSuratPanggilan(Connection $db, ?object $setting): string
    {
        $dayOfMonth = (int) date('j');
        $lastDayOfMonth = (int) date('t');
        if (! in_array($dayOfMonth, [7, 14, 21, $lastDayOfMonth], true)) {
            return 'Skip: bukan tanggal evaluasi surat panggilan';
        }

        if (! Schema::hasTable('absensi_surat_panggilan')) {
            return 'GAGAL: tabel absensi_surat_panggilan tidak ada — jalankan php artisan migrate.';
        }

        $bulan = (int) date('m');
        $tahun = (int) date('Y');

        try {
            $absenSetting = $this->settingModel->first();
            $ctx = SuratPanggilanService::buildContext($bulan, $tahun);
            $hasil = SuratPanggilanService::generate($bulan, $tahun, $ctx);

            // Notifikasi WA/Telegram ke wali kelas untuk surat yang baru terbit
            if (! empty($hasil['detail'])) {
                try {
                    $daftar = $this->buildDaftarPanggilanDenganWaliKelas($db, $bulan, $tahun, $hasil['detail']);
                    $terkirim = $this->notification->notifySuratPanggilan($daftar, static::strVal($bulan), static::strVal($tahun));
                    Log::info('[Cron] Notifikasi surat panggilan: '.$terkirim.' wali kelas terkirim, WA orang tua: '.$this->notification->lastPanggilanOrtuTerkirim.' pesan.');
                } catch (\Throwable $e) {
                    // Surat sudah tercetak di DB; notifikasi gagal tidak boleh
                    // membatalkan cron. Catat saja ke log.
                    Log::error('[Cron] Gagal notifikasi surat panggilan ke wali: '.$e->getMessage());
                }
            }

            $baris = "Surat panggilan: {$hasil['diterbitkan']} terbit dari {$hasil['dicek']} siswa";
            if ($hasil['gagal'] > 0) {
                return 'GAGAL: '.$baris.", {$hasil['gagal']} gagal";
            }

            return $baris;
        } catch (\Throwable $e) {
            $this->logCronFailure('Surat panggilan siswa', $e->getMessage());

            return 'GAGAL: surat panggilan error — '.$e->getMessage();
        }
    }

    /**
     * Bangun daftar surat panggilan lengkap dengan id_user wali kelas per
     * siswa, untuk notifikasi personal WA/Telegram.
     *
     * Alur: siswa → kelas_siswa.id_kelas → master_kelas.guru_id →
     * master_guru.id_user → user_id (tujuan notifikasi personal).
     *
     * @param  array<int,array{id_siswa:int,level:int,alpha:int,terlambat:int}>  $detail
     * @return array<int,array{id_siswa:int,level:int,alpha:int,terlambat:int,id_user_wali:int}>
     */
    private function buildDaftarPanggilanDenganWaliKelas(Connection $db, int $bulan, int $tahun, array $detail): array
    {
        if (empty($detail)) {
            return [];
        }

        $idSiswaList = [];
        foreach ($detail as $d) {
            $idSiswaList[] = static::intVal($d['id_siswa']);
        }
        $idSiswaList = array_unique($idSiswaList);

        // ── siswa → kelas ─────────────────────────────────
        $kelasSiswa = [];
        try {
            $rows = $db->table('kelas_siswa')
                ->select('id_siswa', 'id_kelas')
                ->whereIn('id_siswa', $idSiswaList)
                ->get();
            foreach ($rows as $r) {
                $kelasSiswa[static::intVal($r->id_siswa)] = static::intVal($r->id_kelas);
            }
        } catch (\Throwable $e) {
            Log::error('[Cron] Gagal baca kelas_siswa untuk notif panggilan: '.$e->getMessage());
        }

        // Ambil semua id_kelas yang terlibat
        $idKelasList = array_values(array_unique(array_filter($kelasSiswa)));

        // ── kelas → wali guru (guru_id) ───────────────────
        $kelasWaliGuru = [];
        if (! empty($idKelasList)) {
            try {
                $rows = $db->table('master_kelas')
                    ->select('id_kelas', 'guru_id')
                    ->whereIn('id_kelas', $idKelasList)
                    ->whereRaw('guru_id IS NOT NULL')
                    ->where('guru_id', '!=', 0)
                    ->get();
                foreach ($rows as $r) {
                    $kelasWaliGuru[static::intVal($r->id_kelas)] = static::intVal($r->guru_id);
                }
            } catch (\Throwable $e) {
                Log::error('[Cron] Gagal baca master_kelas wali untuk notif panggilan: '.$e->getMessage());
            }
        }

        // ── guru_id → user_id ─────────────────────────────
        $guruIds = array_values(array_unique(array_filter($kelasWaliGuru)));
        $guruUser = [];
        if (! empty($guruIds)) {
            try {
                $rows = $db->table('master_guru')
                    ->select('id_guru', 'id_user')
                    ->whereIn('id_guru', $guruIds)
                    ->get();
                foreach ($rows as $r) {
                    $guruUser[static::intVal($r->id_guru)] = static::intVal($r->id_user);
                }
            } catch (\Throwable $e) {
                Log::error('[Cron] Gagal baca master_guru user_id untuk notif panggilan: '.$e->getMessage());
            }
        }

        // Susun daftar akhir
        $daftar = [];
        foreach ($detail as $d) {
            $idSiswa = static::intVal($d['id_siswa']);
            $idKelas = $kelasSiswa[$idSiswa] ?? 0;
            $idGuru = $kelasWaliGuru[$idKelas] ?? 0;
            $idUser = $guruUser[$idGuru] ?? 0;

            $daftar[] = [
                'id_siswa' => $idSiswa,
                'level' => static::intVal($d['level']),
                'alpha' => static::intVal($d['alpha']),
                'terlambat' => static::intVal($d['terlambat']),
                'id_user_wali' => $idUser,
            ];
        }

        return $daftar;
    }

    /**
     * Cek persentase kehadiran bulan ini, kirim notifikasi jika ada di bawah threshold.
     */
    private function checkKehadiranThreshold(Connection $db, ?object $setting): string
    {
        if ((int) ($setting->notif_kehadiran_rendah ?? 1) !== 1) {
            return 'Skip: notif kehadiran rendah dinonaktifkan di Pengaturan > Presensi';
        }

        if ($skip = $this->grupDinonaktifkan('kehadiran_rendah', 'Kehadiran rendah')) {
            return $skip;
        }

        $minPersen = (float) ($setting->min_kehadiran_persen ?? 90.0);

        $guruList = $db->table('users as u')
            ->select('u.id', 'g.nama_guru')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->get();

        $rendahList = [];

        foreach ($guruList as $guru) {
            $result = $this->penaltyService->hitungPersentaseKehadiran(
                $guru->id, (int) date('m'), (int) date('Y'), $minPersen
            );
            if ($result['status'] !== 'aman') {
                $rendahList[] = sprintf('%s (%.1f%%)', $guru->nama_guru, $result['persen']);
            }
        }

        if (empty($rendahList)) {
            return 'Kehadiran check: semua guru di atas '.$minPersen.'%';
        }

        // Penjaga idempotensi SEBELUM kirim: tanpa ini, pemanggilan kedua
        // /cron/daily di hari yang sama tetap menembak gateway dulu lalu
        // baru bilang "sudah terkirim, dilewati" — pesan dobel.
        $kunciBulan = 'rendah_'.date('Y-m');

        if (! $this->dimintaForce() && $this->notifikasiCronTerkirim('kehadiran_rendah', $kunciBulan)) {
            return sprintf(
                'Kehadiran check: %d guru di bawah %s%% — notifikasi bulan ini sudah terkirim, dilewati',
                count($rendahList),
                $minPersen
            );
        }

        // Kegagalan DIWAKTUKAN, bukan ditelan. Sebelumnya catch-nya kosong
        // dan method-nya void, sehingga notifikasi gagal sama sekali tidak
        // meninggalkan jejak — cron.log tetap menulis "N guru" seolah-olah
        // berhasil. String "GAGAL" di sini yang dibaca isSendFailure()
        // supaya dailyProcess() bisa mengembalikan HTTP 500.
        try {
            $sent = $this->notification->notifyKehadiranRendah($rendahList, $minPersen, date('m/Y'));
        } catch (\Throwable $e) {
            $this->logCronFailure('Kehadiran rendah', $e->getMessage());

            return 'Kehadiran check GAGAL: '.$e->getMessage()
                .' ('.count($rendahList).' guru di bawah '.$minPersen.'%)';
        }

        $ringkas = sprintf('Kehadiran check: %d guru di bawah %s%%', count($rendahList), $minPersen);

        if ($sent !== true) {
            $alasan = $this->notification->lastError !== ''
                ? $this->notification->lastError
                : 'tidak ada keterangan';
            $this->logCronFailure('Kehadiran rendah', $alasan);
            $this->catatNotifikasiCron('kehadiran_rendah', $kunciBulan, false, $alasan);

            return 'Kehadiran check GAGAL: '.$alasan
                .' ('.count($rendahList).' guru di bawah '.$minPersen.'%)';
        }

        $this->catatNotifikasiCron('kehadiran_rendah', $kunciBulan, true);

        return $ringkas;
    }

    /**
     * Kirim rekap piket (notifikasi). Payload identik dengan
     * Guru\Piket::kirimRekap supaya pesan dari cron dan dari tombol manual
     * petugas tidak bisa dibedakan bentuknya.
     *
     * Sumber data selaras manual path:
     *   - petugas      : PiketJadwalModel::getPiketHariIni (roster aktif)
     *   - siswa/kelas  : PiketModel::getRekapSiswaLaporan
     *   - guru hadir/absen : getAllGuruWithAbsensi + getAlasanGuruMap
     *   - bolos        : sudahLewatJamPulang + getSiswaTanpaPulang
     *
     * Tanggal lampau ($tanggal != hari ini) memakai tp/smt = 0 seperti
     * manual path; baris historis dibaca dari piket_absensi saja.
     */
    private function sendPiketRecap(?string $tanggal, bool $force = false): string
    {
        $today = date('Y-m-d');
        $tanggal = $tanggal !== null && $tanggal !== '' ? $tanggal : $today;
        $isToday = ($tanggal === $today);

        if ($skip = $this->grupDinonaktifkan('rekap_piket', 'Rekap piket')) {
            return $skip;
        }

        // Hari Minggu/libur/cuti: rekap kosong tidak berguna untuk grup.
        // Gate yang sama dengan rekap harian (AttendancePolicy).
        if ($libur = AttendancePolicy::alasanLibur($tanggal)) {
            return 'Skip: '.$libur;
        }

        // Seluruh sekolah BDR (jadwal /admin/bdr): tidak ada siswa KBM di
        // sekolah, jadi rekap piket tidak perlu dikirim ke grup WA/Telegram.
        try {
            $bdrSeluruh = (new PresensiBdrService)->seluruhSekolahBdr($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Cron] rekap piket BDR: '.$e->getMessage());
            $bdrSeluruh = null;
        }
        if ($bdrSeluruh !== null) {
            return 'Skip: seluruh sekolah BDR ('.$bdrSeluruh.') pada '.$tanggal
                .' — rekap piket tidak dikirim.';
        }

        // Idempotensi: satu pengiriman per tanggal, dibagi dengan kirim
        // manual petugas (keduanya menulis jenis 'rekap_piket'). Kirim
        // manual pagi membuat cron sore selewati, bukan dobel.
        if (! $force && $this->notifikasiCronTerkirim('rekap_piket', $tanggal)) {
            return 'Rekap piket '.$tanggal.' sudah terkirim sebelumnya, dilewati. '
                .'Gunakan &force=1 untuk mengirim ulang.';
        }

        $db = DB::connection();

        // TP/SMT aktif — gate yang sama seperti markAbsentStudents().
        $tpId = 0;
        $smtId = 0;
        try {
            if (Schema::hasTable('master_tp')) {
                $tp = $db->table('master_tp')->where('active', 1)->first();
                $tpId = static::intVal($tp->id_tp ?? 0);
            }
            if (Schema::hasTable('master_smt')) {
                $smt = $db->table('master_smt')->where('active', 1)->first();
                $smtId = static::intVal($smt->id_smt ?? 0);
            }
        } catch (\Throwable $e) {
        }

        if ($tpId === 0 || $smtId === 0) {
            return 'Rekap piket GAGAL: tahun pelajaran/semester aktif belum diset';
        }

        // Tanggal lampau: ikuti manual path — 0/0 supaya agregasi tidak
        // menyeleksi baris piket_absensi berdasarkan tp/smt yang tak pasti.
        if (! $isToday) {
            $tpId = 0;
            $smtId = 0;
        }

        $piket = new PiketModel;
        $piketJadwal = new PiketJadwalModel;

        $hariIndo = $this->hariIndo(date('l', (strtotime(static::strVal($tanggal)) ?: time())));
        $bulanList = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $ts = (strtotime(static::strVal($tanggal)) ?: time());
        $labelTgl = $this->hariIndo(date('l', $ts)).', '.date('j', $ts).' '
            .$bulanList[(int) date('n', $ts)].' '.date('Y', $ts);

        // Petugas piket tanggal tersebut (roster hari, TP/SMT aktif).
        $petugas = [];
        try {
            foreach ($piketJadwal->getPiketHariIni($hariIndo, $tpId, $smtId) as $c) {
                if (! empty($c->nama_guru)) {
                    $petugas[] = static::strVal($c->nama_guru);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Cron] rekap piket petugas: '.$e->getMessage());
        }

        // Siswa per kelas + subtotal — format baris identik manual.
        $siswaRekap = ['kelas' => [], 'total' => []];
        try {
            $siswaRekap = $piket->getRekapSiswaLaporan($tanggal, $tpId, $smtId, 0);
        } catch (\Throwable $e) {
            Log::error('[Cron] rekap piket siswa: '.$e->getMessage());
        }
        $siswaRows = [];
        foreach ($siswaRekap['kelas'] as $rk) {
            $siswaRows[] = [
                'nama_kelas' => static::strVal($rk->nama_kelas ?? '-'),
                'total' => static::intVal($rk->total ?? 0),
                'H' => static::intVal($rk->r_hadir ?? 0),
                'S' => static::intVal($rk->r_sakit ?? 0),
                'I' => static::intVal($rk->r_izin ?? 0),
                'A' => static::intVal($rk->r_alpha ?? 0),
                'B' => static::intVal($rk->r_bdr ?? 0),
                'T' => static::intVal($rk->r_telat ?? 0),
                'masuk' => static::intVal($rk->masuk ?? 0),
                'pulang' => static::intVal($rk->pulang ?? 0),
                'tanpa_pulang' => static::intVal($rk->r_tanpa_pulang ?? 0),
                'belum' => static::intVal($rk->r_belum ?? 0),
            ];
        }
        $siswaTotal = [];
        $siswaMap = [
            'total' => 'total', 'H' => 'r_hadir', 'S' => 'r_sakit', 'I' => 'r_izin',
            'A' => 'r_alpha', 'B' => 'r_bdr', 'T' => 'r_telat', 'masuk' => 'masuk',
            'pulang' => 'pulang', 'tanpa_pulang' => 'r_tanpa_pulang', 'belum' => 'r_belum',
        ];
        foreach ($siswaMap as $keluar => $asal) {
            $siswaTotal[$keluar] = static::intVal($siswaRekap['total'][$asal] ?? 0);
        }

        // Guru hadir + tidak hadir (+alasan).
        $guruHadirTotal = 0;
        $guruHadirTepat = 0;
        $guruHadirTelat = 0;
        $guruList = [];
        try {
            $guruList = $piket->getAllGuruWithAbsensi($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Cron] rekap piket guru: '.$e->getMessage());
        }
        $alasanMap = [];
        try {
            $alasanMap = $piket->getAlasanGuruMap($tanggal);
        } catch (\Throwable $e) {
            Log::error('[Cron] rekap piket alasan guru: '.$e->getMessage());
        }
        $guruAbsen = [];
        foreach ($guruList as $g) {
            if (! empty($g->jam_masuk)) {
                $guruHadirTotal++;
                strtolower(static::strVal($g->status_masuk ?? '')) === 'late'
                    ? $guruHadirTelat++
                    : $guruHadirTepat++;

                continue;
            }
            $als = static::strVal($alasanMap[(int) ($g->id_guru ?? 0)] ?? 'Tanpa keterangan');
            $guruAbsen[] = [
                'nama' => static::strVal($g->nama_guru ?? 'Guru'),
                'alasan' => $als,
                'alpha' => strncasecmp(trim(static::strVal($als)), 'alpha', 5) === 0,
            ];
        }

        // Bolos: masuk tanpa absen pulang, hanya nampak setelah lewat jam pulang.
        $bolosRows = [];
        $bolosResmi = false;
        try {
            $bolosResmi = $piket->sudahLewatJamPulang($tanggal);
            if ($bolosResmi) {
                foreach ($piket->getSiswaTanpaPulang($tanggal, null, $tpId, $smtId) as $b) {
                    $bolosRows[] = [
                        'nama' => static::strVal($b->nama ?? 'Siswa'),
                        'kelas' => static::strVal($b->nama_kelas ?? ''),
                        'jam' => substr(static::strVal($b->jam_masuk ?? ''), 0, 5),
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Cron] rekap piket bolos: '.$e->getMessage());
        }

        try {
            $ok = $this->notification->notifyRekapPiket([
                'tanggal' => $labelTgl,
                'petugas' => $petugas,
                'siswa' => $siswaRows,
                'siswa_total' => $siswaTotal,
                'siswa_bolos' => $bolosRows,
                'bolos_resmi' => $bolosResmi,
                'guru_absen' => $guruAbsen,
                'guru_hadir_total' => $guruHadirTotal,
                'guru_hadir_tepat' => $guruHadirTepat,
                'guru_hadir_telat' => $guruHadirTelat,
                'pengirim' => 'Cron otomatis',
            ]);
        } catch (\Throwable $e) {
            $this->logCronFailure('Rekap piket', $e->getMessage());
            $this->catatNotifikasiCron('rekap_piket', $tanggal, false, $e->getMessage());

            return 'Rekap piket GAGAL: '.$e->getMessage();
        }

        if ($ok !== true) {
            $alasan = $this->notification->lastError !== ''
                ? $this->notification->lastError
                : 'gateway notifikasi tidak menerangkan alasannya';
            $this->logCronFailure('Rekap piket', $alasan);
            $this->catatNotifikasiCron('rekap_piket', $tanggal, false, $alasan);

            return 'Rekap piket GAGAL: '.$alasan
                .' ('.count($guruAbsen).' guru tidak hadir)';
        }

        $this->catatNotifikasiCron('rekap_piket', $tanggal, true, 'Otomatis via /cron/rekap-piket');

        return 'Rekap piket terkirim ('.count($guruAbsen).' guru tidak hadir, '
            .count($bolosRows).' siswa bolos)';
    }

    /**
     * Tandai guru yang lupa checkout (sudah masuk, belum pulang, hari sudah lewat).
     */
    private function markForgotCheckout(Connection $db, ?object $setting): string
    {
        $today = date('Y-m-d');

        if ($skip = $this->grupDinonaktifkan('lupa_checkout', 'Lupa check-out')) {
            return $skip;
        }

        // Daftar bebas-nyaring diambil dari AttendancePolicy supaya sama dengan
        // penalti poin (sqlTermBelumPulang). Daftar lokal sebelumnya
        // ['IJIN','SAKIT','ALPHA','CUTI'] lupa ejaan lama (IZIN/ALPA) dan
        // PENDING_VERIFICATION — guru yang barisnya masih antre verifikasi
        // admin tetap dikirim pengingat "lupa pulang", padahal sistem sudah
        // mengecualikannya dari penalti.
        // WFH/DINAS* juga dibebaskan (keputusan 2026-11-02): guru yang bekerja
        // dari rumah atau sedang dinas tidak punya check-out kantor untuk diingatkan.
        // status_pulang ikut diperiksa karena dinas/WFH bisa tercatat di kolom
        // itu sementara status_masuk masih ONTIME/LATE.
        $forgotList = $db->table('absensi_harian as a')
            ->select('a.id', 'a.user_id', 'mg.nama_guru')
            ->join('master_guru as mg', 'mg.id_user', '=', 'a.user_id')
            ->where('a.tgl', $today)
            ->whereRaw('a.jam_masuk IS NOT NULL')
            ->whereRaw('a.jam_pulang IS NULL')
            ->whereRaw(AttendancePolicy::sqlBebasPulangStatus('a.status_masuk'))
            ->whereRaw(AttendancePolicy::sqlBebasPulangStatus('a.status_pulang'))
            ->get();

        $count = 0;
        $berhasil = 0;
        $gagalNames = [];

        foreach ($forgotList as $rec) {
            $count++;

            // Idempotensi per guru per hari. Query di atas memilih guru yang
            // sama lagi di setiap pemanggilan /cron/daily, jadi tanpa penjaga
            // ini setiap eksekusi ulang mengirim ulang pengingat yang sama.
            // Kunci memakai tanggal ringkas (Ymd) supaya muat di kolom
            // periode VARCHAR(20): 'lupa_' + 8 digit + '_' + user_id.
            // Kunci lama ('lupa_<id>' tanpa tanggal) selamanya mengunci
            // guru itu — pengingat besok tidak akan pernah terkirim lagi.
            $kunciLupa = 'lupa_'.date('Ymd').'_'.static::intVal($rec->user_id);
            if (! $this->dimintaForce() && $this->notifikasiCronTerkirim('lupa_checkout', $kunciLupa)) {
                continue;
            }

            try {
                if ($this->notification->notifyForgotCheckout($rec->nama_guru, $today)) {
                    $berhasil++;
                    $this->catatNotifikasiCron('lupa_checkout', $kunciLupa, true);
                } else {
                    $gagalNames[] = $rec->nama_guru;
                    $this->catatNotifikasiCron('lupa_checkout', $kunciLupa, false, 'ditolak gateway');
                }
            } catch (\Throwable $e) {
                $gagalNames[] = $rec->nama_guru;
                $this->catatNotifikasiCron('lupa_checkout', $kunciLupa, false, $e->getMessage());
                $this->logCronFailure('Lupa check-out '.$rec->nama_guru, $e->getMessage());
            }
        }

        // $count dulu selalu bertambah tanpa syarat, jadi baris log ini pernah
        // mengklaim "5 guru" walau kelima kiriman ditolak gateway.
        if ($gagalNames !== []) {
            $this->logCronFailure(
                'Lupa check-out',
                count($gagalNames).' dari '.$count.' kiriman gagal: '.implode(', ', array_slice($gagalNames, 0, 5))
            );

            return sprintf(
                'Forgot checkout reminder GAGAL: %d/%d terkirim, gagal: %s',
                $berhasil,
                $count,
                implode(', ', array_slice($gagalNames, 0, 5))
            );
        }

        return "Forgot checkout reminder: {$berhasil} guru";
    }

    /**
     * Potong poin guru yang masuk tapi sampai hari itu berakhir tidak pernah
     * absen pulang.
     *
     * Bedanya dengan markForgotCheckout(): pengingat itu untuk HARI INI
     * (guru masih bisa menyelamatkan kepulangannya), sedangkan penalti hanya
     * boleh jatuh pada hari yang sudah lewat — jam pulang yang diinput pukul
     * 19.00 tetap dihitung pulang. Aturan hari lewat + daftar status bebas
     * diambil dari AttendancePolicy supaya sama dengan angka yang selama ini
     * terlihat di skor (sqlTermBelumPulang).
     *
     * Forward-only lewat watermark lupa_pulang_dari_tgl: sama seperti tanda
     * pulang siswa (markSiswaBelumPulang), cron pertama tidak boleh memotong
     * hari-hari historis yang terbuka sebelum fitur ini ada. Jendela mundur
     * dibatasi 60 hari supaya cron yang lama mati tidak memindai tahun-tahun
     * lama sekaligus.
     *
     * point_lupa_pulang = 0 berarti sekolah tidak menerapkan aturan ini: tidak
     * ada baris yang ditandai, supaya mengaktifkannya kembali nanti tetap
     * menghitung dari tanggal aktivasi, bukan dari hari-hari yang terlewat.
     */
    private function penaltiGuruLupaPulang(Connection $db, ?object $setting): string
    {
        $today = date('Y-m-d');
        $poin = max(0, (int) ($setting->point_lupa_pulang ?? 5));

        if ($poin === 0) {
            return 'Penalti tidak absen pulang guru: dilewati (point_lupa_pulang = 0)';
        }

        try {
            if (! Schema::hasTable('absensi_harian')) {
                return 'Skip: tabel absensi_harian tidak ada';
            }
            if (! $this->pastikanKolom($db, 'absensi_harian', 'pulang_tidak_tercatat', [
                'type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => false,
            ]) || ! $this->pastikanKolom($db, 'absensi_harian', 'poin_penalti_pulang', [
                'type' => 'INT', 'constraint' => 11, 'default' => 0, 'null' => false,
            ])) {
                return 'GAGAL: kolom penalti tidak absen pulang tidak ada dan tidak bisa dibuat '
                    .'— jalankan migration AddPenaltiLupaPulangGuru';
            }
            if (! $this->pastikanKolom($db, 'absensi_setting', 'lupa_pulang_dari_tgl', [
                'type' => 'DATE', 'null' => true, 'default' => null,
            ])) {
                return 'GAGAL: kolom lupa_pulang_dari_tgl tidak ada dan tidak bisa dibuat '
                    .'— jalankan migration AddPenaltiLupaPulangGuru';
            }

            $dari = trim(static::strVal($setting->lupa_pulang_dari_tgl ?? ''));
            if ($dari === '' || strtotime(static::strVal($dari)) === false || $dari > $today) {
                $db->table('absensi_setting')->where('id', static::intVal($setting->id ?? 0))
                    ->update(['lupa_pulang_dari_tgl' => $today]);

                return 'Penalti tidak absen pulang guru: mulai dihitung dari '.$today
                    .' ('.$poin.' poin/hari; baris sebelumnya tidak dipotong)';
            }

            $kemarin = date('Y-m-d', strtotime('-1 day'));
            $batas = max($dari, date('Y-m-d', strtotime('-60 day')));

            $kandidat = $db->table('absensi_harian')
                ->select('id', 'user_id', 'tgl')
                ->where('tgl', '>=', $batas)
                ->where('tgl', '<=', $kemarin)
                ->whereRaw("(jam_masuk IS NOT NULL AND jam_masuk <> '0000-00-00 00:00:00')")
                ->whereRaw("(jam_pulang IS NULL OR jam_pulang = '0000-00-00 00:00:00')")
                ->where('pulang_tidak_tercatat', 0)
                ->whereRaw(AttendancePolicy::sqlBebasPulangStatus('status_masuk'))
                ->whereRaw(AttendancePolicy::sqlBebasPulangStatus('status_pulang'))
                ->orderBy('tgl', 'asc')
                ->get();

            $dipotong = 0;
            $syncGagal = 0;
            $gagalTulis = 0;

            foreach ($kandidat as $r) {
                DB::beginTransaction();
                try {
                    // points = points - N dikerjakan di sisi database, bukan
                    // baca-ubah-tulis: absen pulang yang tercatat di detik yang
                    // sama tidak boleh tertimpa nilai lama. Penjaga WHERE membuat
                    // baris yang sudah kebagian penalti, atau yang lebih dulu
                    // punya jam pulang, tidak tersentuh (affectedRows = 0).
                    $terupdate = $db->update(
                        "UPDATE absensi_harian
                            SET points = COALESCE(points, 0) - ?,
                                pulang_tidak_tercatat = 1,
                                poin_penalti_pulang = ?
                          WHERE id = ?
                            AND pulang_tidak_tercatat = 0
                            AND (jam_pulang IS NULL OR jam_pulang = '0000-00-00 00:00:00')",
                        [$poin, $poin, static::intVal($r->id)]
                    );

                    if ($terupdate === 0) {
                        DB::commit();

                        continue;
                    }

                    $poinModel = new PoinHistoryModel;
                    if (! $poinModel->syncAttendancePoint($r->id)) {
                        $syncGagal++;
                    }

                    DB::commit();
                    $dipotong++;
                } catch (\Throwable $e) {
                    try {
                        DB::rollBack();
                    } catch (\Throwable $e2) {
                    }
                    $gagalTulis++;
                    Log::error('[Cron] penalti lupa pulang guru user '
                        .$r->user_id.' tgl '.$r->tgl.': '.$e->getMessage());
                }
            }

            if ($dipotong > 0) {
                $this->catatAudit(
                    'Cron: Memotong '.$poin.' poin untuk '.$dipotong
                    .' hari guru tanpa absen pulang ('.$batas.'…'.$kemarin.')',
                    $dipotong
                );
            }

            return 'Penalti tidak absen pulang guru: '.$dipotong.' baris (-'.$poin
                .' poin) ('.$batas.'…'.$kemarin.')'
                .($syncGagal > 0 ? " — {$syncGagal} sinkronisasi poin_history gagal, periksa log" : '')
                .($gagalTulis > 0 ? " — GAGAL: {$gagalTulis} baris tidak tertulis" : '');
        } catch (\Throwable $e) {
            Log::error('[Cron] penaltiGuruLupaPulang: '.$e->getMessage());

            return 'GAGAL: penalti tidak absen pulang guru ('.$e->getMessage().')';
        }
    }

    /**
     * Generate / update rekap kehadiran per semester ke tabel absensi_rekap_semester.
     * Standar SMA: diperlukan untuk laporan Dinas Pendidikan dan penilaian kinerja.
     *
     * Konvensi status (diselaraskan dengan Dashboard & Guru\Absensi):
     * - HADIR  = ONTIME, LATE, WFH + dinas disetujui (DINAS, DINAS_APPROVED, DINAS_OUT,
     *            atau status berawalan DINAS selain DINAS_REJECTED / DINAS_PENDING).
     *            Dinas resmi dihitung HADIR agar guru yang ditugaskan tidak dirugikan.
     * - NETRAL (tidak alfa, tapi menurunkan %) = IJIN/IZIN, SAKIT, CUTI, DINAS_PENDING.
     * - ALPHA  = sisa hari efektif tanpa catatan (mencakup ALPHA/ALPA & DINAS_REJECTED).
     * - Persentase = HADIR / hari_efektif * 100.
     */
    private function generateSemesterRekap(Connection $db, ?object $setting, int $tahun = 0, int $semester = 0): string
    {
        if (! Schema::hasTable('absensi_rekap_semester')) {
            return 'GAGAL: tabel absensi_rekap_semester tidak ada — jalankan php artisan migrate.';
        }

        if ($tahun < 2000 || $tahun > 2100) {
            $tahun = (int) date('Y');
        }
        if (! in_array($semester, [1, 2], true)) {
            $semester = ((int) date('m') >= 7) ? 1 : 2;
        }

        // Semester: 1 = Juli-Des (ganjil), 2 = Jan-Jun (genap)
        $startBulan = ($semester === 1) ? 7 : 1;
        $endBulan = ($semester === 1) ? 12 : 6;
        $startDate = sprintf('%04d-%02d-01', $tahun, $startBulan);
        $endDate = date('Y-m-t', (mktime(0, 0, 0, $endBulan, 1, $tahun) ?: time()));
        $today = date('Y-m-d');
        $isPartial = false;
        if ($endDate > $today) {
            $endDate = $today;
            $isPartial = true;
        }

        $guruList = $db->table('users as u')
            ->select('u.id', 'g.id_guru', 'g.nama_guru')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->get();

        $minPersen = (float) ($setting->min_kehadiran_persen ?? 90.0);

        // Hitung hari efektif semester (libur: mingguan ternormalisasi +
        // kalender + jadwal sekolah — sumber tunggal AttendancePolicy).
        $effDays = 0;
        $cur = (strtotime(static::strVal($startDate)) ?: time());
        $endTs = strtotime(static::strVal($endDate));
        while ($cur <= $endTs) {
            if (! AttendancePolicy::isLibur(date('Y-m-d', $cur))) {
                $effDays++;
            }
            $cur = (strtotime('+1 day', $cur) ?: time());
        }

        $count = 0;
        $statsByUser = [];
        if (Schema::hasTable('absensi_harian')) {
            $statsByUser = $db->table('absensi_harian')
                ->select('user_id')
                ->selectRaw("
                    SUM(CASE WHEN status_masuk IN ('ONTIME','LATE','WFH') THEN 1 ELSE 0 END) as hadir_biasa,
                    SUM(CASE WHEN status_masuk = 'LATE' THEN 1 ELSE 0 END) as telat,
                    SUM(CASE WHEN status_masuk IN ('IJIN','IZIN') THEN 1 ELSE 0 END) as izin,
                    SUM(CASE WHEN status_masuk = 'SAKIT' THEN 1 ELSE 0 END) as sakit,
                    SUM(CASE WHEN status_masuk = 'CUTI' THEN 1 ELSE 0 END) as cuti,
                    SUM(CASE WHEN status_masuk IN ('ALPHA','ALPA') THEN 1 ELSE 0 END) as alpha_rows,
                    SUM(CASE WHEN status_masuk = 'DINAS_PENDING' THEN 1 ELSE 0 END) as dinas_pending,
                    SUM(CASE WHEN status_masuk = 'PENDING_VERIFICATION' THEN 1 ELSE 0 END) as pending_verifikasi,
                    SUM(CASE WHEN (status_masuk = 'DINAS' OR status_masuk = 'DINAS_APPROVED' OR status_masuk = 'DINAS_OUT' OR (status_masuk LIKE 'DINAS%' AND status_masuk NOT IN ('DINAS_REJECTED','DINAS_PENDING'))) THEN 1 ELSE 0 END) as dinas,
                    SUM(CASE WHEN status_masuk = 'DINAS_REJECTED' THEN 1 ELSE 0 END) as dinas_rejected,
                    COALESCE(SUM(points), 0) as total_poin,
                    COALESCE(SUM(denda), 0) as total_denda
                ")
                ->where('tgl', '>=', $startDate)
                ->where('tgl', '<=', $endDate)
                ->groupBy('user_id')
                ->get();
        }

        $stats = [];
        foreach ($statsByUser as $row) {
            $stats[$row->user_id] = $row;
        }

        $now = date('Y-m-d H:i:s');
        DB::beginTransaction();

        foreach ($guruList as $guru) {
            $recs = $stats[$guru->id] ?? (object) [
                'hadir_biasa' => 0, 'telat' => 0, 'izin' => 0, 'sakit' => 0, 'cuti' => 0,
                'alpha_rows' => 0, 'dinas_pending' => 0, 'dinas' => 0, 'dinas_rejected' => 0,
                'pending_verifikasi' => 0,
                'total_poin' => 0, 'total_denda' => 0,
            ];

            // Dinas resmi = HADIR (guru bertugas, bukan bolos)
            $hadir = static::intVal($recs->hadir_biasa ?? 0) + static::intVal($recs->dinas ?? 0);
            // Batas atas: satu baris per hari, hadir tak boleh melebihi hari efektif
            if ($hadir > $effDays) {
                $hadir = $effDays;
            }

            $izin = static::intVal($recs->izin ?? 0);
            $sakit = static::intVal($recs->sakit ?? 0);
            $cuti = static::intVal($recs->cuti ?? 0);
            $dinasPending = static::intVal($recs->dinas_pending ?? 0);
            $dinasOk = static::intVal($recs->dinas ?? 0);
            // Antrean verifikasi masih terbuka: bukan hadir, bukan alpha
            // (kebijakan yang sama dipakai Dashboard dan AttendancePenaltyService).
            $pendingVerif = static::intVal($recs->pending_verifikasi ?? 0);

            // Alpha = hari efektif tanpa catatan hadir maupun izin resmi.
            // DINAS_REJECTED ikut menjadi alpha (penolakan = wajib hadir).
            // Tanpa $pendingVerif di sisi kanan, hari yang menunggu verifikasi
            // diam-diam dihitung alpha di sini — beda dari halaman rekap harian
            // dan beda dari surat teguran.
            $alpha = $effDays - $hadir - $izin - $sakit - $cuti - $dinasPending - $pendingVerif;
            $alpha = max(0, $alpha);
            $persen = $effDays > 0 ? round(($hadir / $effDays) * 100, 2) : 100.0;

            $kelayakan = 'layak';
            if ($persen < $minPersen - 10) {
                $kelayakan = 'tidak_layak';
            } elseif ($persen < $minPersen) {
                $kelayakan = 'perhatian';
            }

            $data = [
                'user_id' => $guru->id,
                'tahun' => $tahun,
                'semester' => $semester,
                'total_hari_efektif' => $effDays,
                'total_hadir' => $hadir,
                'total_telat' => static::intVal($recs->telat ?? 0),
                'total_izin' => $izin,
                'total_sakit' => $sakit,
                'total_alpha' => $alpha,
                'total_dinas' => $dinasOk,
                'persentase_kehadiran' => $persen,
                'total_poin' => static::intVal($recs->total_poin ?? 0),
                'total_denda' => static::floatVal($recs->total_denda ?? 0),
                'status_kelayakan' => $kelayakan,
                'generated_at' => $now,
                'updated_at' => $now,
            ];

            // Upsert
            $existing = $db->table('absensi_rekap_semester')
                ->where('user_id', $guru->id)
                ->where('tahun', $tahun)
                ->where('semester', $semester)
                ->first();

            if ($existing) {
                $db->table('absensi_rekap_semester')
                    ->where('id', $existing->id)
                    ->update($data);
            } else {
                $data['created_at'] = $now;
                $db->table('absensi_rekap_semester')->insert($data);
            }

            $count++;
        }

        DB::commit();

        $suffix = $isPartial ? ' (parsial s/d hari ini)' : '';

        return "Semester rekap generated: {$count} guru (Semester {$semester}/{$tahun}, {$effDays} hari efektif{$suffix})";
    }
}

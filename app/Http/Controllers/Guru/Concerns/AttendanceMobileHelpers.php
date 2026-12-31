<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Libraries\RouterosAPI;
use App\Models\AttendanceLocationModel;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JurnalGuruModel;
use App\Models\LeaveModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\AvatarService;
use App\Services\WajibJurnalPulangService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper halaman mobile guru, simpan foto absen, dan aktifkan hotspot.
 */
trait AttendanceMobileHelpers
{
    /**
     * Full-screen mobile page
     */
    public function mobile(): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $db = null;
        try {
            $db = DB::connection();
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
}

<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\JurnalGuruModel;
use App\Models\PiketModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Helper PiketController untuk menyusun laporan dan monitoring piket:
 * peta guru/jurnal/absensi, laporan ringkas, dan label validasi.
 */
trait PiketReportHelpers
{
    /**
     * Validasi tanggal YYYY-MM-DD (tolak format ngawur & tanggal masa depan).
     */
    private function validTanggalLaporan(?string $tgl): bool
    {
        if (! is_string($tgl) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $tgl));
        if (! checkdate($m, $d, $y)) {
            return false;
        }

        return $tgl <= date('Y-m-d');
    }

    private function tanggalLaporanAktif(?string $tgl): string
    {
        $tgl = trim(static::strVal($tgl));
        if (! $this->validTanggalLaporan($tgl)) {
            return date('Y-m-d');
        }

        return $tgl;
    }

    /**
     * Peta guru pengampu: [id_kelas][id_mapel] => id_guru (+ nama guru).
     * Diekstrak agar laporan / PDF / input / save memakai satu sumber.
     *
     * @return array{0: array<int, array<int, mixed>>, 1: array<int, mixed>}
     */
    private function resolveTeacherMap(): array
    {
        $db = DB::connection();
        $assignments = $db->table('jabatan_guru')
            ->select('id_guru', 'mapel_kelas')
            ->where('id_tp', ($this->tp->id_tp ?? 0))
            ->where('id_smt', ($this->smt->id_smt ?? 0))
            ->get();

        $teacherMap = [];
        $guruNames = [];
        foreach ($this->elearningModel->getAllGuru() as $g) {
            $guruNames[static::intVal($g->id_guru)] = $g->nama_guru;
        }

        foreach ($assignments as $a) {
            $raw = static::strVal($a->mapel_kelas ?? '');
            $mapels = null;
            if ($raw !== '' && $raw !== 'b:0;') {
                // JSON dulu (format baru), lalu serialize (format lama) tanpa @
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $mapels = $decoded;
                } else {
                    try {
                        $tmp = unserialize($raw, ['allowed_classes' => false]);
                        if (is_array($tmp)) {
                            $mapels = $tmp;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('[Piket::resolveTeacherMap] mapel_kelas rusak id_guru={g}', ['g' => $a->id_guru ?? 0]);

                        continue;
                    }
                    if (! is_array($mapels)) {
                        continue;
                    }
                }
            } elseif ($raw === 'b:0;') {
                continue;
            } else {
                continue;
            }
            if ($mapels) {
                foreach ($mapels as $m) {
                    if (! is_array($m) || ! isset($m['kelas_mapel']) || ! is_array($m['kelas_mapel'])) {
                        continue;
                    }
                    foreach ($m['kelas_mapel'] as $km) {
                        if (is_array($km) && isset($km['kelas'])) {
                            $teacherMap[static::intVal($km['kelas'])][static::intVal($m['id_mapel'] ?? 0)] = $a->id_guru;
                        }
                    }
                }
            }
        }

        return [$teacherMap, $guruNames];
    }

    /**
     * Peta jurnal mengajar satu tanggal.
     *
     * - [id_kelas][id_mapel][jam_ke] => id_jurnal: fallback data lama.
     * - [id_jadwal] => id_jurnal: jurnal yang sudah di-set ke slot jadwal.
     *
     * Halaman input piket memakai peta id_jadwal agar jurnal hanya menempel
     * pada slot yang benar-benar di-set, bukan slot lain yang kebetulan sama
     * kelas/mapel/jam-nya. Slot ganda dihitung; id_jurnal terbesar dianggap
     * entri terbaru.
     *
     * @return array{0: array<array-key, array<array-key, array<array-key, int>>>, 1: array<int, object>, 2: int, 3: array<int, int>}
     */
    private function loadJurnalMap(string $tanggal): array
    {
        // Filter TP/SMT hanya untuk hari ini; tanggal lama tampil apa adanya.
        $isToday = ($tanggal === date('Y-m-d'));
        $journals = $this->piketModel->getJurnalHarian($tanggal, [
            'id_tp' => $isToday ? static::intVal($this->tp->id_tp ?? 0) : 0,
            'id_smt' => $isToday ? static::intVal($this->smt->id_smt ?? 0) : 0,
        ]);

        $journalMap = [];
        $journalByJadwal = [];
        $jurnalInfo = [];
        $duplikatJurnal = 0;
        foreach ($journals as $j) {
            $id = static::intVal($j->id_jurnal);

            // Jurnal baru selalu membawa id_jadwal. Peta ini yang dipakai
            // halaman input agar hanya jurnal hasil "set" slot yang muncul.
            $idJadwal = static::intVal($j->id_jadwal ?? 0);
            if ($idJadwal > 0) {
                $existingJadwal = static::intVal($journalByJadwal[$idJadwal] ?? 0);
                if ($existingJadwal > 0) {
                    $duplikatJurnal++;
                    if ($id < $existingJadwal) {
                        continue;
                    }
                }
                $journalByJadwal[$idJadwal] = $id;
            }

            // Fallback lama tetap dipertahankan untuk laporan/monitoring
            // historis yang belum punya tautan jadwal.
            $existing = static::intVal($journalMap[$j->id_kelas][$j->id_mapel][$j->jam_ke] ?? 0);
            if ($existing > 0 && $idJadwal <= 0) {
                $duplikatJurnal++;
                if ($id < $existing) {
                    continue;
                }
            }
            $journalMap[$j->id_kelas][$j->id_mapel][$j->jam_ke] = $id;
            $jurnalInfo[$id] = $j;
        }

        return [$journalMap, $jurnalInfo, $duplikatJurnal, $journalByJadwal];
    }

    /**
     * Nama penanda tangan validasi dari baris jurnal: [users.id] => nama.
     * Satu query untuk seluruh jurnal tanggal terpilih.
     *
     * @param  array<int, object>  $jurnalInfo
     * @return array<int, string>
     */
    private function loadValidatorNames(array $jurnalInfo): array
    {
        $ids = [];
        foreach ($jurnalInfo as $j) {
            $oleh = static::intVal($j->validasi_oleh ?? 0);
            if ($oleh > 0 && static::strVal($j->validasi_status ?? '') !== JurnalGuruModel::VALIDASI_PENDING) {
                $ids[$oleh] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        $nama = [];
        try {
            // users tidak punya kolom `name` — nama tampil dari first/last name.
            $rows = DB::connection()->table('users')
                ->select('id')
                ->selectRaw('TRIM(CONCAT_WS(" ", first_name, last_name)) AS nama')
                ->whereIn('id', array_keys($ids))
                ->get();
            foreach ($rows as $r) {
                $nama[static::intVal($r->id)] = trim(static::strVal($r->nama ?? ''));
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::loadValidatorNames] '.$e->getMessage());
        }

        return $nama;
    }

    /**
     * Peta check-in/out guru harian: [id_guru] => baris absensi_harian.
     * Baris lama ber-id_guru=0 dipetakan via master_guru.id_user.
     *
     * @return array<int, object>
     */
    private function loadAbsensiMap(string $tanggal): array
    {
        $rows = $this->piketModel->getAbsensiGuruHarian($tanggal);
        $userToGuru = [];
        try {
            foreach (DB::connection()->table('master_guru')->select('id_guru', 'id_user')->get() as $gr) {
                if (! empty($gr->id_user)) {
                    $userToGuru[static::intVal($gr->id_user)] = static::intVal($gr->id_guru);
                }
            }
        } catch (\Throwable $e) {
        }

        $absensiMap = [];
        foreach ($rows as $a) {
            $gid = static::intVal($a->id_guru ?? 0);
            if ($gid <= 0 && ! empty($a->user_id) && isset($userToGuru[static::intVal($a->user_id)])) {
                $gid = $userToGuru[static::intVal($a->user_id)];
            }
            if ($gid > 0 && ! isset($absensiMap[$gid])) {
                $absensiMap[$gid] = $a;
            }
        }

        return $absensiMap;
    }

    /**
     * Ringkasan monitoring KBM satu tanggal untuk dashboard piket.
     * Definisi angka (jurnal, tanpa scan, pengganti, absen siswa) sengaja
     * disamakan dengan inputLaporan() supaya kedua halaman tidak berbeda.
     *
     * @return array<string,int>
     */
    private function buildMonitoringRingkas(string $tanggal): array
    {
        $ringkas = [
            'total_slot' => 0,
            'jurnal_isi' => 0,
            'jurnal_kosong' => 0,
            'belum_dicek' => 0,
            'pengganti' => 0,
            'tanpa_scan' => 0,
            'siswa_absen' => 0,
            'persen_jurnal' => 0,
            'perlu_validasi' => 0,
        ];
        if (empty($this->tp) || empty($this->smt)) {
            return $ringkas;
        }

        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);
        if (empty($schedules)) {
            return $ringkas;
        }

        [$teacherMap] = $this->resolveTeacherMap();
        [$journalMap, $jurnalInfo, , $journalByJadwal] = $this->loadJurnalMap($tanggal);
        $absensiMap = $this->loadAbsensiMap($tanggal);

        $sudahDicek = [];
        try {
            foreach ($this->piketModel->getPresensiGuru($tanggal) as $m) {
                $sudahDicek[static::intVal($m->id_kelas)][static::intVal($m->jam_ke)] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::buildMonitoringRingkas] presensi: '.$e->getMessage());
        }

        foreach ($schedules as $idKls => $slots) {
            foreach ($slots as $s) {
                // Slot tanpa guru pengampu belum di-set; tidak dihitung
                // sebagai jurnal yang seharusnya ada.
                $guruId = $teacherMap[$idKls][static::intVal($s->id_mapel)] ?? null;
                if (empty($guruId)) {
                    continue;
                }

                $ringkas['total_slot']++;
                if (empty($sudahDicek[$idKls][$s->jam_ke])) {
                    $ringkas['belum_dicek']++;
                }

                // Samakan dengan halaman input: hanya jurnal yang sudah
                // di-set ke slot jadwal ini yang dihitung terisi.
                $idJadwalSlot = static::intVal($s->id_jadwal ?? 0);
                $jurnalId = $idJadwalSlot > 0 ? static::intVal($journalByJadwal[$idJadwalSlot] ?? 0) : 0;
                $jurnalRow = $jurnalId > 0 ? ($jurnalInfo[$jurnalId] ?? null) : null;
                if (! $jurnalRow) {
                    $ringkas['jurnal_kosong']++;

                    continue;
                }
                $ringkas['jurnal_isi']++;

                // Jurnal warisan (kolom validasi belum terisi) dihitung sebagai
                // antrean, sama seperti normalisasi di inputLaporan().
                $statusVal = static::strVal($jurnalRow->validasi_status ?? '');
                if (! in_array($statusVal, JurnalGuruModel::validasiStatusList(), true) || $statusVal === JurnalGuruModel::VALIDASI_PENDING) {
                    $ringkas['perlu_validasi']++;
                }

                // Pelaksana = guru pengampu slot, kecuali jurnal ditulis guru
                // lain (pengganti). Scan yang dinilai adalah scan pelaksana.
                $guruId = static::intVal($teacherMap[$idKls][static::intVal($s->id_mapel)] ?? 0);
                $pelaksanaId = static::intVal($jurnalRow->id_guru ?? 0);
                $pengganti = $guruId > 0 && $pelaksanaId > 0 && $pelaksanaId !== $guruId;
                if ($pengganti) {
                    $ringkas['pengganti']++;
                }
                $scanId = $pengganti ? $pelaksanaId : $guruId;
                if ($scanId <= 0 || empty($absensiMap[$scanId]->jam_masuk)) {
                    $ringkas['tanpa_scan']++;
                }

                $absen = PiketModel::parseSiswaAbsent($jurnalRow->siswa_absent ?? null);
                $ringkas['siswa_absen'] += ! empty($absen['ids']) ? count($absen['ids']) : count($absen['nama']);
            }
        }

        if ($ringkas['total_slot'] > 0) {
            $ringkas['persen_jurnal'] = (int) round($ringkas['jurnal_isi'] / $ringkas['total_slot'] * 100);
        }

        return $ringkas;
    }

    /**
     * Bangun data laporan harian (dipakai laporan() & laporanPdf() agar tak duplikasi).
     *
     * @return array{0: array<array-key, mixed>, 1: array<string, mixed>, 2: array<array-key, mixed>, 3: array<int, array<int, mixed>>, 4: array<int, mixed>, 5: array{siswa: array{kelas: array<int, \stdClass>, total: array<string, int>}, guru: array{total: int, tepat: int, telat: int, belum: int, list: array<int, \stdClass>}, belajar: array{kelas: array<int, \stdClass>, total_slot: int, terisi: int, persen: int, materi_count: int}}}
     */
    private function buildLaporanReport(string $tanggal, int $filterKelas, int $filterMapel): array
    {
        [$teacherMap, $guruNames] = $this->resolveTeacherMap();

        // Jadwal hari berjalan apa adanya (Minggu = hari 7; kosong bila tak ada jadwal)
        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);

        // Journals (Auto) — slot ganda terdeteksi, entri terbaru menang.
        [$journalMap, $jurnalInfo, $duplikatJurnal, $journalByJadwal] = $this->loadJurnalMap($tanggal);

        // Piket Manual Input (Manual Cross-check) — kunci per (kelas, jam, mapel)
        $manuals = $this->piketModel->getPresensiGuru($tanggal);
        $manualMap = [];
        foreach ($manuals as $m) {
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)][is_numeric($m->id_mapel ?? null) ? (int) $m->id_mapel : '*'] = $m;
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)]['*'] ??= $m;
        }

        // Absensi Harian Guru (Check-in/out) — baris lama bisa ber-id_guru=0
        // (hanya user_id), petakan ulang via master_guru.id_user.
        $absensiMap = $this->loadAbsensiMap($tanggal);

        // Build Report
        $report = [];
        $classList = $this->elearningModel->getAllKelasSort(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));

        foreach ($classList as $idKls => $namaKls) {
            if ($filterKelas > 0 && static::intVal($idKls) !== $filterKelas) {
                continue;
            }
            if (! isset($schedules[$idKls])) {
                continue;
            }
            $report[$idKls] = ['nama_kelas' => $namaKls, 'slots' => []];
            foreach ($schedules[$idKls] as $s) {
                if ($filterMapel > 0 && static::intVal($s->id_mapel) !== $filterMapel) {
                    continue;
                }
                $guruId = $teacherMap[$idKls][static::intVal($s->id_mapel)] ?? null;
                // Slot tanpa guru pengampu belum di-set; lewati agar rekap
                // tidak menghitung "tanpa jurnal" untuk slot yang mustahil diisi.
                if (empty($guruId)) {
                    continue;
                }
                // Jurnal hanya dihitung bila sudah di-set ke slot jadwal ini.
                $idJadwalSlot = static::intVal($s->id_jadwal ?? 0);
                $jurnalId = $idJadwalSlot > 0 ? static::intVal($journalByJadwal[$idJadwalSlot] ?? 0) : 0;
                $jurnalRow = $jurnalId ? ($jurnalInfo[$jurnalId] ?? null) : null;
                $manualRow = $manualMap[$idKls][static::strVal($s->jam_ke)][static::intVal($s->id_mapel)]
                    ?? $manualMap[$idKls][static::strVal($s->jam_ke)]['*']
                    ?? null;

                // Monitoring: pengganti = jurnal ditulis guru lain; scan yang
                // dinilai adalah scan pelaksana (sama seperti inputLaporan).
                $jurnalGuruId = static::intVal($jurnalRow->id_guru ?? 0);
                $pengganti = false;
                if ($jurnalRow) {
                    $pengganti = $jurnalGuruId !== static::intVal($guruId);
                }
                $absensiGuru = $absensiMap[static::intVal($guruId)] ?? null;
                $absensiJurnal = $pengganti ? ($absensiMap[$jurnalGuruId] ?? null) : null;
                $scanMasuk = ! empty($absensiGuru->jam_masuk);
                $penggantiScanMasuk = $pengganti && ! empty($absensiJurnal->jam_masuk);
                $siswaAbsen = $jurnalRow
                    ? $this->piketModel->infoAbsenJurnal($jurnalRow)
                    : ['jumlah' => 0, 'nama' => []];

                $report[$idKls]['slots'][] = [
                    'jam_ke' => $s->jam_ke,
                    'id_mapel' => $s->id_mapel,
                    'nama_mapel' => $s->nama_mapel,
                    'id_guru' => $guruId,
                    'nama_guru' => $guruNames[static::intVal($guruId)] ?? 'Guru Tidak Ditemukan',
                    'jurnal' => $jurnalId ? true : false,
                    'jurnal_id' => $jurnalId,
                    'materi' => ($jurnalId && isset($jurnalInfo[$jurnalId]))
                        ? trim(static::strVal($jurnalInfo[$jurnalId]->materi_pokok ?? ''))
                        : '',
                    'piket' => $manualRow,
                    // Alias untuk view lama yang membaca kunci 'manual'.
                    'manual' => $manualRow,
                    'absensi' => $absensiGuru,
                    'jurnal_guru_id' => $jurnalGuruId,
                    'jurnal_guru_nama' => $jurnalRow ? trim(static::strVal($jurnalRow->nama_guru ?? '')) : '',
                    'pengganti' => $pengganti,
                    'scan_masuk' => $scanMasuk,
                    'scan_jam' => $scanMasuk ? substr(static::strVal($absensiGuru->jam_masuk), 0, 5) : '',
                    'pengganti_scan_masuk' => $penggantiScanMasuk,
                    'pengganti_scan_jam' => $penggantiScanMasuk ? substr(static::strVal($absensiJurnal->jam_masuk), 0, 5) : '',
                    'tanpa_scan' => $jurnalRow && ! ($pengganti ? $penggantiScanMasuk : $scanMasuk),
                    'validasi_status' => $jurnalRow ? static::strVal($jurnalRow->validasi_status ?? '') : '',
                    'siswa_absen_jumlah' => static::intVal($siswaAbsen['jumlah']),
                    'siswa_absen_nama' => $siswaAbsen['nama'],
                ];
            }
            if (empty($report[$idKls]['slots'])) {
                unset($report[$idKls]);
            }
        }

        $summary = [
            'total_slot' => 0,
            'jurnal_isi' => 0,
            'jurnal_kosong' => 0,
            'piket_isi' => 0,
            'belum_dicek' => 0,
            'pengganti' => 0,
            'tanpa_scan' => 0,
            'siswa_absen' => 0,
            'perlu_validasi' => 0,
            'absen_masuk' => 0,
            'mismatch' => 0,
            'kejadian' => 0,
            'duplikat_jurnal' => $duplikatJurnal,
        ];
        try {
            $stats = $this->piketModel->getStats($tanggal);
            $summary['kejadian'] = static::intVal($stats['kejadian']);
        } catch (\Throwable $e) {
            Log::error('[Piket::buildLaporanReport] getStats: '.$e->getMessage());
        }
        $uniqueGuruAbsen = [];
        foreach ($report as $kls) {
            foreach ($kls['slots'] as $s) {
                $summary['total_slot']++;
                if (! empty($s['jurnal'])) {
                    $summary['jurnal_isi']++;
                } else {
                    $summary['jurnal_kosong']++;
                }
                if (! empty($s['jurnal'])) {
                    $st = static::strVal($s['validasi_status']);
                    if ($st !== JurnalGuruModel::VALIDASI_APPROVED && $st !== JurnalGuruModel::VALIDASI_REJECTED) {
                        $summary['perlu_validasi']++;
                    }
                }
                if (! empty($s['piket'])) {
                    $summary['piket_isi']++;
                } else {
                    $summary['belum_dicek']++;
                }
                if (! empty($s['pengganti'])) {
                    $summary['pengganti']++;
                }
                if (! empty($s['tanpa_scan'])) {
                    $summary['tanpa_scan']++;
                }
                $summary['siswa_absen'] += static::intVal($s['siswa_absen_jumlah']);
                if (! empty($s['absensi']) && ! empty($s['absensi']->jam_masuk) && ! empty($s['absensi']->id_guru)) {
                    $uniqueGuruAbsen[static::intVal($s['absensi']->id_guru)] = true;
                }
                $piket = $s['piket'];
                if ($piket) {
                    $isFilled = (bool) $s['jurnal'];
                    $isPiketHadir = ($piket->status == 'H');
                    if ($isFilled !== $isPiketHadir) {
                        $summary['mismatch']++;
                    }
                }
            }
        }
        $summary['absen_masuk'] = count($uniqueGuruAbsen);

        // ── Seksi tambahan laporan piket (siswa + guru + pembelajaran) ──
        // 1. Rekap kehadiran SISWA per kelas (status piket + scan real).
        $siswaRekap = ['kelas' => [], 'total' => []];
        try {
            $siswaRekap = $this->piketModel->getRekapSiswaLaporan(
                $tanggal, static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0), $filterKelas
            );
        } catch (\Throwable $e) {
            Log::error('[Piket::buildLaporanReport] siswa: '.$e->getMessage());
        }

        // 2. Rekap kehadiran GURU (check-in/out real).
        $guruRekap = ['total' => 0, 'tepat' => 0, 'telat' => 0, 'belum' => 0, 'list' => []];
        try {
            foreach ($this->piketModel->getAllGuruWithAbsensi($tanggal) as $g) {
                $masuk = ! empty($g->jam_masuk);
                $telat = $masuk && strtolower(static::strVal($g->status_masuk ?? '')) === 'late';
                $guruRekap['total']++;
                if (! $masuk) {
                    $guruRekap['belum']++;
                    $g->hadir_kat = 'Belum';
                } elseif ($telat) {
                    $guruRekap['telat']++;
                    $g->hadir_kat = 'Telat';
                } else {
                    $guruRekap['tepat']++;
                    $g->hadir_kat = 'Tepat';
                }
                $guruRekap['list'][] = $g;
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::buildLaporanReport] guru: '.$e->getMessage());
        }

        // 3. Rekap PEMBELAJARAN per kelas (slot KBM vs jurnal + materi).
        $belajarKelas = [];
        $belajarTerisi = 0;
        $belajarSlot = 0;
        $belajarMateri = 0;
        foreach ($report as $idKls => $kls) {
            $isi = 0;
            $materi = [];
            foreach ($kls['slots'] as $s) {
                if (! empty($s['jurnal'])) {
                    $isi++;
                    if (trim(static::strVal($s['materi'])) !== '') {
                        $materi[] = 'Jam '.$s['jam_ke'].' '.$s['nama_mapel'].': '.$s['materi'];
                    }
                }
            }
            $nSlot = count($kls['slots']);
            $belajarSlot += $nSlot;
            $belajarTerisi += $isi;
            $belajarMateri += count($materi);
            $belajarKelas[] = (object) [
                'id_kelas' => static::intVal($idKls),
                'nama_kelas' => $kls['nama_kelas'],
                'total_slot' => $nSlot,
                'jurnal_isi' => $isi,
                'materi' => $materi,
            ];
        }
        $belajarRekap = [
            'kelas' => $belajarKelas,
            'total_slot' => $belajarSlot,
            'terisi' => $belajarTerisi,
            'persen' => $belajarSlot > 0 ? (int) round($belajarTerisi / $belajarSlot * 100) : 0,
            'materi_count' => $belajarMateri,
        ];

        $plus = ['siswa' => $siswaRekap, 'guru' => $guruRekap, 'belajar' => $belajarRekap];

        return [$report, $summary, $classList, $teacherMap, $guruNames, $plus];
    }

    private function gagalValidasi(string $pesan, array $extra = []): mixed
    {
        return $this->response->json(array_merge(['status' => false, 'message' => $pesan], $extra));
    }

    private function labelValidasi(string $status): string
    {
        return match ($status) {
            JurnalGuruModel::VALIDASI_APPROVED => 'Jurnal tervalidasi',
            JurnalGuruModel::VALIDASI_REJECTED => 'Jurnal perlu perbaikan',
            default => 'Validasi dibatalkan',
        };
    }

    /**
     * Nama orang yang mengesahkan validasi, untuk pesan notifikasi jurnal.
     * Urutan: nama guru dari data guru (`master_guru`) bila akun ini guru,
     * lalu nama akun (`namaAktor()`), lalu peran saja bila keduanya kosong
     * — supaya pesan tidak pernah berbunyi "oleh ." .
     */
    private function pengesahValidasi(): string
    {
        $namaGuru = trim(static::strVal($this->guru->nama_guru ?? ''));
        $nama = $namaGuru !== '' ? $namaGuru : $this->namaAktor();
        $peran = $this->isKepsek() ? 'Kepala Sekolah' : 'Guru Piket';

        return $nama !== '' ? $nama.' ('.$peran.')' : $peran;
    }

    private function namaAktor(): string
    {
        $namaRaw = $this->authUserModel()?->nama;
        $nama = trim(static::strVal($namaRaw));
        if ($nama !== '') {
            return $nama;
        }

        return trim(static::strVal($this->user->first_name ?? '').' '.static::strVal($this->user->last_name ?? ''));
    }

    private function idUserGuru(int $idGuru): int
    {
        if ($idGuru <= 0) {
            return 0;
        }
        try {
            $row = DB::connection()->table('master_guru')
                ->select('id_user')->where('id_guru', $idGuru)->first();

            return static::intVal($row->id_user ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }
}

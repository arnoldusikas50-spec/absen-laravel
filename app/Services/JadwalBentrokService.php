<?php

namespace App\Services;

use App\Models\ElearningModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Layanan anti-bentrok jadwal pelajaran (`kelas_jadwal_mapel`).
 *
 * Memeriksa tiga jenis konflik utama pada periode TP/SMT aktif:
 *  1. Bentrok guru: satu guru dijadwalkan mengajar di dua kelas berbeda pada jam yang beririsan.
 *  2. Bentrok kelas: satu kelas memiliki dua sesi mapel/istirahat/upacara yang beririsan.
 *  3. Anomali jam: jam mulai >= jam selesai atau melewati jam pulang KBM kelas.
 */
final class JadwalBentrokService
{
    private const NAMA_HARI = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    /**
     * Audit seluruh jadwal aktif TP/SMT untuk menemukan bentrok dan anomali.
     *
     * @return array{
     *   clean: bool,
     *   total: int,
     *   bentrok_guru: list<array<string, mixed>>,
     *   bentrok_kelas: list<array<string, mixed>>,
     *   melebihi_jam_pulang: list<array<string, mixed>>,
     *   jam_tidak_valid: list<array<string, mixed>>
     * }
     */
    public function audit(int $tpId, int $smtId): array
    {
        $result = [
            'clean' => true,
            'total' => 0,
            'bentrok_guru' => [],
            'bentrok_kelas' => [],
            'melebihi_jam_pulang' => [],
            'jam_tidak_valid' => [],
        ];

        if ($tpId <= 0 || $smtId <= 0 || ! Schema::hasTable('kelas_jadwal_mapel')) {
            return $result;
        }

        $elearning = new ElearningModel;
        $assignmentMap = $elearning->getGuruAssignmentMap($tpId, $smtId);
        $kbmMap = $elearning->getJadwalKbm($tpId, $smtId);

        $rows = DB::table('kelas_jadwal_mapel as jm')
            ->select(
                'jm.id_jadwal',
                'jm.id_kelas',
                'jm.id_hari',
                'jm.jam_ke',
                'jm.id_mapel',
                'jm.dari',
                'jm.sampai',
                'k.nama_kelas',
                'm.nama_mapel'
            )
            ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'jm.id_kelas')
            ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'jm.id_mapel')
            ->where('jm.id_tp', $tpId)
            ->where('jm.id_smt', $smtId)
            ->where('jm.id_mapel', '!=', 0)
            ->orderBy('jm.id_hari')
            ->orderBy('jm.dari')
            ->orderBy('jm.id_jadwal')
            ->get()
            ->all();

        $byKelasHari = [];
        $byGuruHari = [];

        foreach ($rows as $row) {
            $idJadwal = (int) $row->id_jadwal;
            $idKelas = (int) $row->id_kelas;
            $idHari = (int) $row->id_hari;
            $idMapel = (int) $row->id_mapel;
            $dari = self::normJam((string) ($row->dari ?? ''));
            $sampai = self::normJam((string) ($row->sampai ?? ''));
            $hariLabel = self::NAMA_HARI[$idHari] ?? ('Hari #'.$idHari);
            $kelasLabel = (string) ($row->nama_kelas ?: ('Kelas #'.$idKelas));
            $mapelLabel = self::labelMapel($idMapel, (string) ($row->nama_mapel ?? ''));

            if ($dari === null || $sampai === null || $dari >= $sampai) {
                $result['jam_tidak_valid'][] = [
                    'id_jadwal' => $idJadwal,
                    'hari' => $hariLabel,
                    'kelas' => $kelasLabel,
                    'mapel' => $mapelLabel,
                    'waktu' => ($row->dari ?? '-').' - '.($row->sampai ?? '-'),
                    'pesan' => 'Jam mulai harus lebih awal dari jam selesai.',
                ];

                continue;
            }

            // Cek melebihi jam pulang KBM kelas
            $kbm = $kbmMap[$idKelas] ?? null;
            $jamPulang = $kbm ? self::normJam((string) ($kbm->kbm_jam_selesai ?? '')) : null;
            if ($jamPulang !== null && $sampai > $jamPulang) {
                $result['melebihi_jam_pulang'][] = [
                    'id_jadwal' => $idJadwal,
                    'hari' => $hariLabel,
                    'kelas' => $kelasLabel,
                    'mapel' => $mapelLabel,
                    'waktu' => "{$dari} - {$sampai}",
                    'jam_pulang' => $jamPulang,
                    'pesan' => "Melebihi jam pulang KBM ({$jamPulang}).",
                ];
            }

            $entry = [
                'id_jadwal' => $idJadwal,
                'id_kelas' => $idKelas,
                'id_mapel' => $idMapel,
                'hari' => $hariLabel,
                'kelas' => $kelasLabel,
                'mapel' => $mapelLabel,
                'dari' => $dari,
                'sampai' => $sampai,
            ];

            $byKelasHari[$idKelas][$idHari][] = $entry;

            if ($idMapel > 0) {
                $teachers = $assignmentMap[$idKelas.':'.$idMapel] ?? [];
                foreach ($teachers as $idGuru => $namaGuru) {
                    $gid = (int) $idGuru;
                    if ($gid <= 0) {
                        continue;
                    }
                    $byGuruHari[$gid][$idHari][] = array_merge($entry, [
                        'id_guru' => $gid,
                        'nama_guru' => (string) $namaGuru,
                    ]);
                }
            }
        }

        // Deteksi bentrok kelas
        foreach ($byKelasHari as $hariGroups) {
            foreach ($hariGroups as $entries) {
                $count = count($entries);
                for ($i = 0; $i < $count; $i++) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        $a = $entries[$i];
                        $b = $entries[$j];
                        if ($a['dari'] < $b['sampai'] && $a['sampai'] > $b['dari']) {
                            $result['bentrok_kelas'][] = [
                                'hari' => $a['hari'],
                                'kelas' => $a['kelas'],
                                'slot_a' => "{$a['mapel']} ({$a['dari']}-{$a['sampai']})",
                                'slot_b' => "{$b['mapel']} ({$b['dari']}-{$b['sampai']})",
                                'id_jadwal_a' => $a['id_jadwal'],
                                'id_jadwal_b' => $b['id_jadwal'],
                            ];
                        }
                    }
                }
            }
        }

        // Deteksi bentrok guru
        foreach ($byGuruHari as $hariGroups) {
            foreach ($hariGroups as $entries) {
                $count = count($entries);
                for ($i = 0; $i < $count; $i++) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        $a = $entries[$i];
                        $b = $entries[$j];
                        if ($a['id_kelas'] === $b['id_kelas'] && $a['id_jadwal'] === $b['id_jadwal']) {
                            continue;
                        }
                        if ($a['dari'] < $b['sampai'] && $a['sampai'] > $b['dari']) {
                            $result['bentrok_guru'][] = [
                                'hari' => $a['hari'],
                                'id_guru' => $a['id_guru'],
                                'nama_guru' => $a['nama_guru'],
                                'slot_a' => "{$a['kelas']} · {$a['mapel']} ({$a['dari']}-{$a['sampai']})",
                                'slot_b' => "{$b['kelas']} · {$b['mapel']} ({$b['dari']}-{$b['sampai']})",
                                'id_jadwal_a' => $a['id_jadwal'],
                                'id_jadwal_b' => $b['id_jadwal'],
                            ];
                        }
                    }
                }
            }
        }

        $result['total'] = count($result['bentrok_guru'])
            + count($result['bentrok_kelas'])
            + count($result['melebihi_jam_pulang'])
            + count($result['jam_tidak_valid']);
        $result['clean'] = $result['total'] === 0;

        return $result;
    }

    /**
     * Cek apakah rentang waktu [$dari, $sampai) beririsan dengan slot lain di array kandidat.
     *
     * @param  list<array{id_kelas:int,id_hari:int,dari:string,sampai:string,id_guru?:int}>  $queued
     */
    public static function adaBentrokDiBatch(
        array $queued,
        int $idHari,
        int $idKelas,
        int $idGuru,
        string $dari,
        string $sampai
    ): ?string {
        foreach ($queued as $q) {
            if ((int) $q['id_hari'] !== $idHari) {
                continue;
            }
            if (! ($dari < $q['sampai'] && $sampai > $q['dari'])) {
                continue;
            }
            if ((int) $q['id_kelas'] === $idKelas) {
                return "Bentrok jadwal kelas di file impor ({$q['dari']}-{$q['sampai']})";
            }
            if ($idGuru > 0 && (int) ($q['id_guru'] ?? 0) === $idGuru) {
                return "Bentrok guru di file impor ({$q['dari']}-{$q['sampai']})";
            }
        }

        return null;
    }

    private static function normJam(string $jam): ?string
    {
        $jam = trim($jam);
        if (! preg_match('/^(\d{1,2}):(\d{2})/', $jam, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h > 23 || $min > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $h, $min);
    }

    private static function labelMapel(int $idMapel, string $namaMapel): string
    {
        if ($idMapel === -1) {
            return 'Istirahat';
        }
        if ($idMapel === -2) {
            return 'Upacara';
        }

        return $namaMapel !== '' ? $namaMapel : ('Mapel #'.$idMapel);
    }
}

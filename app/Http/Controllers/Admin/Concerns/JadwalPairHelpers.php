<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Support\Facades\DB;

trait JadwalPairHelpers
{
    /** Tambahkan pasangan kelas:mapel ke penugasan guru pada jabatan_guru. */
    private function assignTeacherPair(int $tp, int $smt, int $idGuru, int $idKelas, int $idMapel): void
    {
        if ($idGuru <= 0 || $idKelas <= 0 || $idMapel <= 0) {
            return;
        }

        $db = DB::connection();
        $row = $this->jabatanModel->findForGuru($idGuru, $tp, $smt);

        $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $row ? $this->elearningModel->decodeMapelKelasAssignments($row->mapel_kelas) : []);
        $namaMapel = (string) ($db->table('master_mapel')->select('nama_mapel')
            ->where('id_mapel', $idMapel)->first()->nama_mapel ?? ('Mapel #'.$idMapel));

        $found = false;
        foreach ($mapels as $i => $item) {
            if (static::intVal($item['id_mapel'] ?? 0) !== $idMapel) {
                continue;
            }

            $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
            $hasKelas = false;
            foreach ($kelasList as $km) {
                if (static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0) === $idKelas) {
                    $hasKelas = true;
                    break;
                }
            }
            if (! $hasKelas) {
                $kelasList[] = ['kelas' => $idKelas];
            }

            $mapels[$i]['kelas_mapel'] = array_values($kelasList);
            $mapels[$i]['nama_mapel'] = $mapels[$i]['nama_mapel'] ?? $namaMapel;
            $found = true;
            break;
        }

        if (! $found) {
            $mapels[] = [
                'id_mapel' => $idMapel,
                'nama_mapel' => $namaMapel,
                'kelas_mapel' => [['kelas' => $idKelas]],
            ];
        }

        $payload = ['mapel_kelas' => json_encode(array_values($mapels))];
        $this->jabatanModel->upsert($idGuru, $tp, $smt, $payload);
    }

    /** Lepas pasangan kelas:mapel dari guru lain selain guru terpilih. */
    private function removePairFromOtherTeachers(int $tp, int $smt, int $idKelas, int $idMapel, int $keepGuru): void
    {
        if ($idKelas <= 0 || $idMapel <= 0) {
            return;
        }

        $db = DB::connection();
        $rows = $db->table('jabatan_guru')
            ->select('id_jabatan_guru', 'id_guru', 'mapel_kelas')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_guru', '!=', $keepGuru)
            ->get();

        foreach ($rows as $row) {
            $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $this->elearningModel->decodeMapelKelasAssignments($row->mapel_kelas));
            $changed = false;

            foreach ($mapels as $i => $item) {
                if (static::intVal($item['id_mapel'] ?? 0) !== $idMapel) {
                    continue;
                }

                $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
                $sisa = [];
                foreach ($kelasList as $km) {
                    $kls = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($kls === $idKelas) {
                        $changed = true;

                        continue;
                    }
                    $sisa[] = $km;
                }

                if (empty($sisa)) {
                    unset($mapels[$i]);
                } else {
                    $mapels[$i]['kelas_mapel'] = $sisa;
                }
            }

            if ($changed) {
                $db->table('jabatan_guru')
                    ->where('id_jabatan_guru', $row->id_jabatan_guru)
                    ->update(['mapel_kelas' => json_encode(array_values($mapels))]);
            }
        }
    }

    /**
     * Hapus pasangan kelas:mapel dari semua guru pada periode, tetapi hanya
     * untuk pasangan yang sudah tidak memiliki slot jadwal.
     *
     * @param  array<string, mixed>  $pairs
     */
    private function cleanupPairAssignments(int $tp, int $smt, array $pairs): void
    {
        if (empty($pairs)) {
            return;
        }

        $db = DB::connection();
        $unused = [];
        foreach ($pairs as $key => $_) {
            [$idKelas, $idMapel] = array_map('intval', explode(':', $key));
            if ($idKelas <= 0 || $idMapel <= 0) {
                continue;
            }

            $masihAda = $db->table('kelas_jadwal_mapel')
                ->where('id_tp', $tp)
                ->where('id_smt', $smt)
                ->where('id_kelas', $idKelas)
                ->where('id_mapel', $idMapel)
                ->count();

            if ($masihAda === 0) {
                $unused[$idKelas.':'.$idMapel] = true;
            }
        }

        if (empty($unused)) {
            return;
        }

        $rows = $db->table('jabatan_guru')
            ->select('id_jabatan_guru', 'mapel_kelas')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->get();

        foreach ($rows as $row) {
            $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $this->elearningModel->decodeMapelKelasAssignments($row->mapel_kelas));
            $changed = false;

            foreach ($mapels as $i => $item) {
                $idMapel = static::intVal($item['id_mapel'] ?? 0);
                $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
                $sisa = [];

                foreach ($kelasList as $km) {
                    $idKelas = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($idKelas > 0 && isset($unused[$idKelas.':'.$idMapel])) {
                        $changed = true;

                        continue;
                    }
                    $sisa[] = $km;
                }

                if (empty($sisa)) {
                    unset($mapels[$i]);
                } else {
                    $mapels[$i]['kelas_mapel'] = $sisa;
                }
            }

            if ($changed) {
                $db->table('jabatan_guru')
                    ->where('id_jabatan_guru', $row->id_jabatan_guru)
                    ->update(['mapel_kelas' => json_encode(array_values($mapels))]);
            }
        }
    }

    /** Buang penugasan guru yang pasangannya tidak lagi ada di jadwal periode. */
    private function pruneAllUnusedPairAssignments(int $tp, int $smt): void
    {
        $db = DB::connection();
        $rows = $db->table('kelas_jadwal_mapel')
            ->select('id_kelas', 'id_mapel')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_mapel', '>', 0)
            ->get();

        $used = [];
        foreach ($rows as $row) {
            $used[static::intVal($row->id_kelas).':'.static::intVal($row->id_mapel)] = true;
        }

        $unused = [];
        foreach ($this->elearningModel->getGuruAssignmentMap($tp, $smt) as $key => $_) {
            if (! isset($used[$key])) {
                $unused[$key] = true;
            }
        }

        $this->cleanupPairAssignments($tp, $smt, $unused);
    }
}

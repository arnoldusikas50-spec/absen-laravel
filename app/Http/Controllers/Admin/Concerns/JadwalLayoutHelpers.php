<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

trait JadwalLayoutHelpers
{
    /**
     * Sinkronkan baris istirahat & upacara seluruh kelas dengan pengaturan KBM.
     * Slot mapel yang sudah terisi tidak diubah. Bila $withEmptySlots benar,
     * slot kosong (id_mapel = 0) untuk setiap jam pelajaran juga dibuat.
     */
    private function syncKbmLayout(int $tp, int $smt, bool $withEmptySlots): bool
    {
        $kbmByKelas = $this->elearningModel->getJadwalKbm($tp, $smt);
        if (empty($kbmByKelas)) {
            return true;
        }

        $db = DB::connection();
        $beres = true;

        foreach ($this->elearningModel->getAllKelasSort($tp, $smt) as $idKelas => $namaKelas) {
            $kbm = $kbmByKelas[$idKelas] ?? null;
            if (! $kbm) {
                continue;
            }

            $mulai = $this->timeToMinutes($kbm->kbm_jam_mulai ?? '') ?? (7 * 60);
            $selesai = $this->timeToMinutes($kbm->kbm_jam_selesai ?? '') ?? (15 * 60);
            if ($selesai <= $mulai) {
                continue;
            }

            $jamMapel = max(1, (int) ($kbm->kbm_jam_pel ?: 45));
            $jmlMapel = max(1, (int) ($kbm->kbm_jml_mapel_hari ?: 10));
            $libur = static::strVal($kbm->libur ?? '7');

            $istirahat = json_decode(static::strVal($kbm->istirahat ?? ''), true);
            if (! is_array($istirahat)) {
                $istirahat = [];
            }
            $istirahat = array_values(array_filter($istirahat, static fn ($v): bool => is_array($v)));

            $upacara = json_decode(static::strVal($kbm->upacara ?? ''), true);
            if (! is_array($upacara)) {
                $upacara = [];
            }

            for ($hari = 1; $hari <= 7; $hari++) {
                if ($libur !== '0' && $libur === static::strVal($hari)) {
                    continue;
                }

                $beres = $this->syncDayLayout(
                    $db,
                    $tp,
                    $smt,
                    static::intVal($idKelas),
                    $hari,
                    $mulai,
                    $selesai,
                    $jamMapel,
                    $jmlMapel,
                    $istirahat,
                    $upacara,
                    $withEmptySlots
                ) && $beres;
            }
        }

        return $beres;
    }

    /**
     * @param  array<array-key, array<array-key, mixed>>  $istirahat
     * @param  array<string, mixed>  $upacara
     */
    private function syncDayLayout(Connection $db, int $tp, int $smt, int $idKelas, int $hari, int $mulai, int $selesai, int $jamMapel, int $jmlMapel, array $istirahat, array $upacara, bool $withEmptySlots): bool
    {
        $rows = $db->table('kelas_jadwal_mapel')
            ->where(['id_tp' => $tp, 'id_smt' => $smt, 'id_kelas' => $idKelas, 'id_hari' => $hari])
            ->orderBy('dari', 'asc')
            ->get();

        // Hari tanpa jadwal dibiarkan apa adanya kecuali sedang membuat format penuh.
        if ($rows->isEmpty() && ! $withEmptySlots) {
            return true;
        }

        $lessons = [];
        foreach ($rows as $row) {
            if (static::intVal($row->id_mapel) <= 0) {
                continue;
            }

            $from = $this->timeToMinutes($row->dari ?? '');
            $to = $this->timeToMinutes($row->sampai ?? '');
            if ($from !== null && $to !== null && $to > $from) {
                $lessons[] = [$from, $to];
            }
        }

        $breaks = [];
        $lastBreak = 0;
        foreach ($istirahat as $item) {
            $ke = static::intVal($item['ist'] ?? 0);
            $dur = static::intVal($item['dur'] ?? 0);
            if ($ke < 1 || $dur < 1) {
                continue;
            }

            $breaks[$ke] = ($breaks[$ke] ?? 0) + $dur;
            $lastBreak = max($lastBreak, $ke);
        }

        $upacaraHari = static::intVal($upacara['id_hari'] ?? 0);
        $upacaraJamKe = max(1, static::intVal($upacara['jam_ke'] ?? 1));
        $upacaraDur = static::intVal($upacara['durasi'] ?? 0);
        $hasUpacara = $upacaraHari === $hari && $upacaraDur > 0;

        // Istirahat tetap dibuat walaupun jumlahnya melebihi jml mapel/hari.
        $slotCount = max($jmlMapel, $lastBreak);

        $placeholders = [];
        $emptySlots = [];
        $cursor = $mulai;

        $add = function (int $from, int $to, int $idMapel, int $jamKe, bool $placeholder) use (&$placeholders, &$emptySlots, $selesai): void {
            if ($from >= $selesai) {
                return;
            }
            $to = min($to, $selesai);
            if ($to <= $from) {
                return;
            }

            $range = ['start' => $from, 'end' => $to, 'id_mapel' => $idMapel, 'jam_ke' => $jamKe];
            if ($placeholder) {
                $placeholders[] = $range;
            } else {
                $emptySlots[] = $range;
            }
        };

        if ($hasUpacara && $upacaraJamKe === 1) {
            $add($cursor, $cursor + $upacaraDur, -2, 0, true);
            $cursor += $upacaraDur;
        }

        for ($i = 1; $i <= $slotCount; $i++) {
            $add($cursor, $cursor + $jamMapel, 0, $i, false);
            $cursor += $jamMapel;

            if ($hasUpacara && $upacaraJamKe === $i + 1) {
                $add($cursor, $cursor + $upacaraDur, -2, 0, true);
                $cursor += $upacaraDur;
            }

            if (isset($breaks[$i])) {
                $add($cursor, $cursor + $breaks[$i], -1, 0, true);
                $cursor += $breaks[$i];
            }

            if ($cursor >= $selesai) {
                break;
            }
        }

        $overlapsLesson = function (int $from, int $to) use ($lessons): bool {
            foreach ($lessons as $lesson) {
                if ($from < $lesson[1] && $to > $lesson[0]) {
                    return true;
                }
            }

            return false;
        };

        $insert = [];
        foreach ($placeholders as $range) {
            if ($overlapsLesson($range['start'], $range['end'])) {
                continue;
            }

            $insert[] = [
                'id_tp' => $tp,
                'id_smt' => $smt,
                'id_kelas' => $idKelas,
                'id_hari' => $hari,
                'jam_ke' => $range['jam_ke'],
                'id_mapel' => $range['id_mapel'],
                'dari' => $this->minutesToTime($range['start']),
                'sampai' => $this->minutesToTime($range['end']),
            ];
        }

        if ($withEmptySlots) {
            foreach ($emptySlots as $range) {
                if ($overlapsLesson($range['start'], $range['end'])) {
                    continue;
                }

                $insert[] = [
                    'id_tp' => $tp,
                    'id_smt' => $smt,
                    'id_kelas' => $idKelas,
                    'id_hari' => $hari,
                    'jam_ke' => $range['jam_ke'],
                    'id_mapel' => 0,
                    'dari' => $this->minutesToTime($range['start']),
                    'sampai' => $this->minutesToTime($range['end']),
                ];
            }
        }

        DB::beginTransaction();
        try {
            $placeholderIds = $withEmptySlots ? [-2, -1, 0] : [-2, -1];

            $db->table('kelas_jadwal_mapel')
                ->where(['id_tp' => $tp, 'id_smt' => $smt, 'id_kelas' => $idKelas, 'id_hari' => $hari])
                ->whereIn('id_mapel', $placeholderIds)
                ->delete();

            if (! empty($insert)) {
                $db->table('kelas_jadwal_mapel')->insert($insert);
            }

            $this->reindexJamKe($tp, $smt, $idKelas, $hari);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[syncKbmLayout] '.$e->getMessage());

            return false;
        }

        return true;
    }

    /** Konversi jam "HH:MM[:SS]" ke menit sejak tengah malam. */
    private function timeToMinutes(?string $time): ?int
    {
        if ($time === null || trim(static::strVal($time)) === '') {
            return null;
        }
        if (! preg_match('/^(\d{1,2}):(\d{2})/', trim(static::strVal($time)), $m)) {
            return null;
        }

        $hour = static::intVal($m[1]);
        $minute = static::intVal($m[2]);
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return ($hour * 60) + $minute;
    }

    private function minutesToTime(int $minutes): string
    {
        $minutes = max(0, min((24 * 60) - 1, $minutes));

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Normalisasi waktu ke HH:MM, atau null bila tidak valid. */
    private function normalizeTime(string $value): ?string
    {
        $value = trim(static::strVal($value));
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m)) {
            return null;
        }

        $hour = static::intVal($m[1]);
        $minute = static::intVal($m[2]);
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /** Urutkan ulang jam_ke berdasarkan waktu mulai slot pada satu kelas/hari. */
    private function reindexJamKe(int $tp, int $smt, int $idKelas, int $idHari): void
    {
        $db = DB::connection();
        $rows = $db->table('kelas_jadwal_mapel')
            ->select('id_jadwal', 'jam_ke')
            ->where('id_tp', $tp)
            ->where('id_smt', $smt)
            ->where('id_kelas', $idKelas)
            ->where('id_hari', $idHari)
            ->orderBy('dari', 'asc')
            ->orderBy('id_jadwal', 'asc')
            ->get();

        $jamKe = 1;
        foreach ($rows as $row) {
            if (static::intVal($row->jam_ke) !== $jamKe) {
                $db->table('kelas_jadwal_mapel')->where('id_jadwal', $row->id_jadwal)->update(['jam_ke' => $jamKe]);
            }
            $jamKe++;
        }
    }
}

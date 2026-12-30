<?php

namespace App\Services;

use App\Models\BelSekolahModel;
use App\Models\ElearningModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Web push saat bel sekolah jenis `ganti_jam` berbunyi:
 *   1. guru yang punya jadwal mengajar pada jam tersebut,
 *   2. guru piket hari itu,
 *   3. pengumuman bel pergantian jam ke guru berlangganan yang belum
 *      menerima push lain pada bel yang sama.
 *
 * Setiap guru menerima maksimal satu push per bel. Pengiriman berjalan
 * best-effort: kegagalan satu penerima tidak menghentikan penerima lain.
 */
class BelGantiJamPushService
{
    private NotificationService $notification;

    public function __construct(?NotificationService $notification = null)
    {
        $this->notification = $notification ?? new NotificationService;
    }

    /**
     * @return array{bells:int,jadwal:int,piket:int,pengumuman:int,terkirim:int}
     */
    public function proses(string $tanggal, string $jam, bool $force = false): array
    {
        $hasil = ['bells' => 0, 'jadwal' => 0, 'piket' => 0, 'pengumuman' => 0, 'terkirim' => 0];

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return $hasil;
        }
        $jam = substr(trim($jam), 0, 5);
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jam)) {
            return $hasil;
        }
        if (! BelSekolahModel::tableReady() || ! Schema::hasTable('web_push_subscriptions')) {
            return $hasil;
        }
        if (AttendancePolicy::isLibur($tanggal)) {
            return $hasil;
        }

        foreach ($this->bellsDue($tanggal, $jam) as $bell) {
            $hasil['bells']++;

            $kunci = 'bel_ganti_jam:'.$tanggal.':'.(int) $bell->id;
            if (! $force && ! Cache::add($kunci, 1, 86400)) {
                continue;
            }

            $kirim = $this->kirimUntukBel($bell, $tanggal, $jam);
            foreach (['jadwal', 'piket', 'pengumuman', 'terkirim'] as $k) {
                $hasil[$k] += $kirim[$k];
            }
        }

        return $hasil;
    }

    /**
     * Bel aktif jenis ganti_jam yang jatuh tempo pada menit ini (toleransi
     * 5 menit, sama dengan display bel). Sengaja tidak memakai
     * BelSekolahModel::getDueNow() karena method itu menyaring
     * last_rung_date yang diisi oleh display admin — cron bisa kehilangan
     * bel yang sudah ditandai display sebelum cron sempat berjalan.
     *
     * @return array<int, \stdClass>
     */
    private function bellsDue(string $tanggal, string $jam): array
    {
        $hariIso = AttendancePolicy::isoHari($tanggal);
        $menit = ((int) substr($jam, 0, 2)) * 60 + (int) substr($jam, 3, 2) - 5;
        $menit = max(0, $menit);
        $mulai = sprintf('%02d:%02d', intdiv($menit, 60), $menit % 60);

        return DB::table('bel_sekolah')
            ->where('aktif', 1)
            ->where('jenis', 'ganti_jam')
            ->whereBetween('jam', [$mulai, $jam])
            ->where(function ($q) use ($hariIso) {
                $q->where('hari', 0)->orWhere('hari', $hariIso);
            })
            ->orderBy('jam')
            ->orderBy('id')
            ->get()->all();
    }

    /**
     * @return array{jadwal:int,piket:int,pengumuman:int,terkirim:int}
     */
    private function kirimUntukBel(object $bell, string $tanggal, string $jam): array
    {
        $hasil = ['jadwal' => 0, 'piket' => 0, 'pengumuman' => 0, 'terkirim' => 0];
        $sudah = [];

        [$tpId, $smtId] = $this->tpSmtAktif();
        $sudah = $this->kirimJadwalMengajar($bell, $tanggal, $jam, $tpId, $smtId, $sudah, $hasil);
        $sudah = $this->kirimGuruPiket($bell, $tanggal, $jam, $tpId, $smtId, $sudah, $hasil);
        $this->kirimPengumuman($bell, $jam, $sudah, $hasil);

        return $hasil;
    }

    /** @return array{0:int,1:int} */
    private function tpSmtAktif(): array
    {
        try {
            $tpId = Schema::hasTable('master_tp')
                ? (int) DB::table('master_tp')->where('active', 1)->value('id_tp')
                : 0;
            $smtId = Schema::hasTable('master_smt')
                ? (int) DB::table('master_smt')->where('active', 1)->value('id_smt')
                : 0;

            return [$tpId, $smtId];
        } catch (\Throwable $e) {
            return [0, 0];
        }
    }

    /**
     * @param  array<int, bool>  $sudah
     * @param  array{jadwal:int,piket:int,pengumuman:int,terkirim:int}  $hasil
     * @return array<int, bool>
     */
    private function kirimJadwalMengajar(
        object $bell,
        string $tanggal,
        string $jam,
        int $tpId,
        int $smtId,
        array $sudah,
        array &$hasil
    ): array {
        if ($tpId <= 0 || $smtId <= 0) {
            return $sudah;
        }

        try {
            $jamBel = substr(trim((string) ($bell->jam ?? $jam)), 0, 5);

            // id_guru => [title, body]
            $target = [];

            if (Schema::hasTable('kelas_jadwal_mapel') && Schema::hasTable('jabatan_guru')) {
                $slots = DB::table('kelas_jadwal_mapel as jm')
                    ->select('jm.id_kelas', 'jm.id_mapel', 'jm.jam_ke', 'jm.dari', 'jm.sampai', 'k.nama_kelas', 'm.nama_mapel')
                    ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'jm.id_kelas')
                    ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'jm.id_mapel')
                    ->where('jm.id_tp', $tpId)
                    ->where('jm.id_smt', $smtId)
                    ->where('jm.id_hari', AttendancePolicy::isoHari($tanggal))
                    ->where('jm.id_mapel', '>', 0)
                    ->orderBy('jm.id_kelas')
                    ->get()->all();

                $penugasan = (new ElearningModel)->getGuruAssignmentMap($tpId, $smtId);

                foreach ($slots as $slot) {
                    if (substr(trim((string) ($slot->dari ?? '')), 0, 5) !== $jamBel) {
                        continue;
                    }
                    $pasangan = ((int) $slot->id_kelas).':'.((int) $slot->id_mapel);
                    $guruList = $penugasan[$pasangan] ?? [];
                    if ($guruList === []) {
                        continue;
                    }

                    $labelJam = (int) $slot->jam_ke > 0 ? 'Jam ke-'.$slot->jam_ke : 'Jam berikutnya';
                    $body = $labelJam.': '.trim((string) ($slot->nama_mapel ?? 'Pelajaran'));
                    if (trim((string) ($slot->nama_kelas ?? '')) !== '') {
                        $body .= ' di '.trim((string) $slot->nama_kelas);
                    }
                    $body .= ' ('.substr((string) $slot->dari, 0, 5).'-'.substr((string) $slot->sampai, 0, 5).').';

                    foreach (array_keys($guruList) as $idGuru) {
                        $target[(int) $idGuru] = $body;
                    }
                }
            }

            // Jadwal pribadi guru (guru_jadwal_pribadi) pada jam yang sama.
            if (Schema::hasTable('guru_jadwal_pribadi')) {
                $pribadi = DB::table('guru_jadwal_pribadi as jp')
                    ->select('jp.id_guru', 'jp.jam_mulai', 'jp.jam_selesai', 'jp.ruangan', 'k.nama_kelas', 'm.nama_mapel')
                    ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'jp.id_kelas')
                    ->leftJoin('master_mapel as m', 'm.id_mapel', '=', 'jp.id_mapel')
                    ->where('jp.id_tp', $tpId)
                    ->where('jp.id_smt', $smtId)
                    ->where('jp.hari', AttendancePolicy::isoHari($tanggal))
                    ->where('jp.id_guru', '>', 0)
                    ->get()->all();

                foreach ($pribadi as $jp) {
                    if (substr(trim((string) ($jp->jam_mulai ?? '')), 0, 5) !== $jamBel) {
                        continue;
                    }
                    $idGuru = (int) $jp->id_guru;
                    if ($idGuru <= 0) {
                        continue;
                    }

                    $body = 'Jadwal Pribadi: '.trim((string) ($jp->nama_mapel ?? 'Pelajaran'));
                    if (trim((string) ($jp->nama_kelas ?? '')) !== '') {
                        $body .= ' di '.trim((string) $jp->nama_kelas);
                    }
                    if (trim((string) ($jp->ruangan ?? '')) !== '') {
                        $body .= ' ('.trim((string) $jp->ruangan).')';
                    }
                    $body .= ' ('.substr((string) $jp->jam_mulai, 0, 5).'-'.substr((string) $jp->jam_selesai, 0, 5).').';
                    $target[$idGuru] = $body;
                }
            }

            if ($target === []) {
                return $sudah;
            }

            $idUserByGuru = DB::table('master_guru')
                ->whereIn('id_guru', array_keys($target))
                ->pluck('id_user', 'id_guru')
                ->all();

            foreach ($target as $idGuru => $body) {
                $userId = (int) ($idUserByGuru[$idGuru] ?? 0);
                if ($userId <= 0 || isset($sudah[$userId])) {
                    continue;
                }
                $sudah[$userId] = true;

                $terkirim = $this->kirim($userId, 'Jadwal Mengajar', $body, 'guru/jadwal');
                if ($terkirim > 0) {
                    $hasil['jadwal']++;
                    $hasil['terkirim'] += $terkirim;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[BelGantiJamPush] push jadwal mengajar gagal: '.$e->getMessage());
        }

        return $sudah;
    }

    /**
     * @param  array<int, bool>  $sudah
     * @param  array{jadwal:int,piket:int,pengumuman:int,terkirim:int}  $hasil
     * @return array<int, bool>
     */
    private function kirimGuruPiket(
        object $bell,
        string $tanggal,
        string $jam,
        int $tpId,
        int $smtId,
        array $sudah,
        array &$hasil
    ): array {
        if ($tpId <= 0 || $smtId <= 0 || ! Schema::hasTable('piket_jadwal')) {
            return $sudah;
        }

        try {
            $rows = DB::table('piket_jadwal as pj')
                ->join('master_guru as g', 'g.id_guru', '=', 'pj.id_guru')
                ->where('pj.id_tp', $tpId)
                ->where('pj.id_smt', $smtId)
                ->where('pj.hari', AttendancePolicy::namaHariId($tanggal))
                ->select('g.id_user')
                ->get()->all();

            $jamBel = substr(trim((string) ($bell->jam ?? $jam)), 0, 5);
            $body = "Bel pergantian jam pukul {$jamBel} berbunyi. Mohon siap menjalankan tugas piket.";

            foreach ($rows as $row) {
                $userId = (int) ($row->id_user ?? 0);
                if ($userId <= 0 || isset($sudah[$userId])) {
                    continue;
                }
                $sudah[$userId] = true;

                $terkirim = $this->kirim($userId, 'Pergantian Jam — Guru Piket', $body, 'presensi/piket');
                if ($terkirim > 0) {
                    $hasil['piket']++;
                    $hasil['terkirim'] += $terkirim;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[BelGantiJamPush] push guru piket gagal: '.$e->getMessage());
        }

        return $sudah;
    }

    /**
     * @param  array<int, bool>  $sudah
     * @param  array{jadwal:int,piket:int,pengumuman:int,terkirim:int}  $hasil
     */
    private function kirimPengumuman(object $bell, string $jam, array $sudah, array &$hasil): void
    {
        try {
            $userIds = DB::table('web_push_subscriptions as s')
                ->join('users_groups as ug', 'ug.user_id', '=', 's.user_id')
                ->join('groups as g', 'g.id', '=', 'ug.group_id')
                ->where('g.name', 'guru')
                ->distinct()
                ->pluck('s.user_id')
                ->all();

            $jamBel = substr(trim((string) ($bell->jam ?? $jam)), 0, 5);
            $namaBel = trim((string) ($bell->nama ?? ''));
            $body = ($namaBel !== '' ? $namaBel.' ' : 'Bel pergantian jam ')."pukul {$jamBel} telah berbunyi.";

            foreach ($userIds as $userId) {
                $userId = (int) $userId;
                if ($userId <= 0 || isset($sudah[$userId])) {
                    continue;
                }
                $sudah[$userId] = true;

                $terkirim = $this->kirim($userId, 'Bel Pergantian Jam', $body, 'presensi');
                if ($terkirim > 0) {
                    $hasil['pengumuman']++;
                    $hasil['terkirim'] += $terkirim;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[BelGantiJamPush] pengumuman bel gagal: '.$e->getMessage());
        }
    }

    private function kirim(int $userId, string $title, string $body, string $url): int
    {
        try {
            return $this->notification->sendWebPushToUser($userId, $title, $body, ['url' => $url]);
        } catch (\Throwable $e) {
            Log::error('[BelGantiJamPush] push user '.$userId.' gagal: '.$e->getMessage());

            return 0;
        }
    }
}

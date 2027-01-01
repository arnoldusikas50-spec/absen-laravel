<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper jurnal untuk JurnalController (JurnalRekapKelasHelpers).
 */
trait JurnalRekapKelasHelpers
{
    // ── Rekap jurnal per kelas (format jurnal Kurikulum Merdeka) ──────

    /**
     * Rekap jurnal satu kelas pada satu bulan: ringkasan per guru + rincian
     * pertemuan. Filter guru/mapel opsional dipakai untuk mencetak rekap
     * per guru-kelas.
     *
     * GET /admin/jurnal/rekap-kelas?bulan=MM&tahun=YYYY&id_kelas=&id_guru=&id_mapel=
     */
    public function rekapKelas(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $r = $this->rekapKelasData();

        return view('admin.jurnal.rekap_kelas', [
            'title' => 'Rekap Jurnal per Kelas',
            'judul' => 'Rekap Jurnal per Kelas',
            'subjudul' => 'Jurnal mengajar format Kurikulum Merdeka',
            'user' => $user,
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'kelases' => $r['kelases'],
            'kelas' => $r['kelas'],
            'gurus' => $r['gurus'],
            'mapels' => $r['mapels'],
            'id_kelas_pilih' => $r['id_kelas'],
            'id_guru_pilih' => $r['id_guru'],
            'id_mapel_pilih' => $r['id_mapel'],
            'jurnals' => $r['jurnals'],
            'per_guru' => $r['per_guru'],
            'total_pertemuan' => $r['total_pertemuan'],
            'total_guru' => $r['total_guru'],
            'total_mapel' => $r['total_mapel'],
        ]);
    }

    /**
     * Versi cetak/simpan-PDF rekap jurnal per kelas (A4 landscape).
     *
     * GET /admin/jurnal/rekap-kelas/cetak?bulan=MM&tahun=YYYY&id_kelas=&id_guru=&id_mapel=
     */
    public function rekapKelasCetak(): mixed
    {
        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }
        if (! $this->canMonitor()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $r = $this->rekapKelasData();

        return view('admin.jurnal.rekap_kelas_cetak', [
            'setting' => $this->getSettingRow(),
            'tp_active' => $r['tp'],
            'smt_active' => $r['smt'],
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'kelas' => $r['kelas'],
            'gurus' => $r['gurus'],
            'mapels' => $r['mapels'],
            'id_guru_pilih' => $r['id_guru'],
            'id_mapel_pilih' => $r['id_mapel'],
            'jurnals' => $r['jurnals'],
            'per_guru' => $r['per_guru'],
            'total_pertemuan' => $r['total_pertemuan'],
            'total_guru' => $r['total_guru'],
            'total_mapel' => $r['total_mapel'],
            'fase' => $r['fase'],
            'absen_map' => $r['absenMap'],
        ]);
    }

    /**
     * Data rekap jurnal per kelas untuk layar dan cetak.
     *
     * Query jurnal memakai monitoringBuilder() supaya periode TP/semester,
     * filter guru/kelas/mapel, dan aturan tampilan sama dengan halaman
     * monitoring — rekap tidak boleh memuat jurnal periode lain.
     *
     * @return array{
     *   tp:?object, smt:?object, bulan:int, tahun:int, kelases:array<int,object>,
     *   kelas:?object, gurus:array<int,object>, mapels:array<int,object>,
     *   id_kelas:int, id_guru:int, id_mapel:int, jurnals:array<int,object>,
     *   per_guru:array<int,array<string,mixed>>, total_pertemuan:int,
     *   total_guru:int, total_mapel:int, fase:string, absenMap:array<int,string>
     * }
     */
    private function rekapKelasData(): array
    {
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $idTp = (int) ($tp->id_tp ?? 1);
        $idSmt = (int) ($smt->id_smt ?? 1);

        $bulan = (int) ($this->request->query('bulan') ?: date('n'));
        if ($bulan < 1 || $bulan > 12) {
            $bulan = (int) date('n');
        }
        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));
        if ($tahun < 2000 || $tahun > 2100) {
            $tahun = (int) date('Y');
        }

        $idKelas = (int) ($this->request->query('id_kelas') ?: 0);
        $idGuru = (int) ($this->request->query('id_guru') ?: 0);
        $idMapel = (int) ($this->request->query('id_mapel') ?: 0);

        $db = DB::connection();

        $kelasQuery = function () use ($db): array {
            return $db->table('master_kelas as k')
                ->select('k.id_kelas', 'k.nama_kelas')
                ->addSelect($db->raw('COALESCE(g.nama_guru, \'\') AS nama_wali'))
                ->leftJoin('master_guru as g', 'g.id_guru', '=', 'k.guru_id')
                ->orderBy('k.nama_kelas', 'asc')
                ->get()->all();
        };

        $kelasBuilder = $db->table('master_kelas as k')
            ->select('k.id_kelas', 'k.nama_kelas')
            ->addSelect($db->raw('COALESCE(g.nama_guru, \'\') AS nama_wali'))
            ->leftJoin('master_guru as g', 'g.id_guru', '=', 'k.guru_id');
        if (Schema::hasColumn('master_kelas', 'id_tp')) {
            $kelasBuilder->where('k.id_tp', $idTp);
        }
        if (Schema::hasColumn('master_kelas', 'id_smt')) {
            $kelasBuilder->where('k.id_smt', $idSmt);
        }
        $kelases = $kelasBuilder->orderBy('k.nama_kelas', 'asc')->get()->all();
        if (empty($kelases)) {
            // Kelas bisa belum diberi id_tp/id_smt; rekap tetap harus bisa dicetak.
            $kelases = $kelasQuery();
        }

        $kelas = null;
        foreach ($kelases as $k) {
            if (static::intVal($k->id_kelas) === $idKelas) {
                $kelas = $k;

                break;
            }
        }
        if (! $kelas && ! empty($kelases)) {
            $kelas = $kelases[0];
            $idKelas = static::intVal($kelas->id_kelas);
        }

        $jurnals = [];
        if ($idKelas > 0) {
            $p = [
                'mode_bulanan' => true,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'tanggal' => '',
                'id_guru' => $idGuru,
                'id_kelas' => $idKelas,
                'id_mapel' => $idMapel,
                'validasi' => '',
            ];
            $jurnals = $this->monitoringBuilder($idTp, $idSmt, $p)
                ->orderBy('j.tanggal', 'asc')
                ->orderBy('j.jam_ke', 'asc')
                ->get()->all();
        }

        $gurus = $db->table('master_guru')->select('id_guru', 'nama_guru', 'nip')
            ->orderBy('nama_guru', 'asc')->get()->all();
        $mapels = $db->table('master_mapel')->select('id_mapel', 'nama_mapel')
            ->orderBy('nama_mapel', 'asc')->get()->all();

        // Ringkasan per guru di kelas ini — inti "rekap per guru/kelas".
        $perGuru = [];
        $mapelKelas = [];
        foreach ($jurnals as $j) {
            $gid = static::intVal($j->id_guru);
            if (! isset($perGuru[$gid])) {
                $perGuru[$gid] = [
                    'id_guru' => $gid,
                    'nama' => static::strVal($j->nama_guru ?? ''),
                    'nip' => static::strVal($j->nip ?? ''),
                    'mapel' => [],
                    'pertemuan' => 0,
                    'terakhir' => '',
                ];
            }
            $namaMapel = trim(static::strVal($j->nama_mapel ?? ''));
            if ($namaMapel !== '') {
                $perGuru[$gid]['mapel'][$namaMapel] = true;
                $mapelKelas[$namaMapel] = true;
            }
            $perGuru[$gid]['pertemuan']++;
            if (static::strVal($j->tanggal) > $perGuru[$gid]['terakhir']) {
                $perGuru[$gid]['terakhir'] = static::strVal($j->tanggal);
            }
        }
        foreach ($perGuru as $gid => $row) {
            $perGuru[$gid]['mapel'] = array_keys($row['mapel']);
        }

        return [
            'tp' => $tp,
            'smt' => $smt,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'kelases' => $kelases,
            'kelas' => $kelas,
            'gurus' => $gurus,
            'mapels' => $mapels,
            'id_kelas' => $idKelas,
            'id_guru' => $idGuru,
            'id_mapel' => $idMapel,
            'jurnals' => $jurnals,
            'per_guru' => array_values($perGuru),
            'total_pertemuan' => count($jurnals),
            'total_guru' => count($perGuru),
            'total_mapel' => count($mapelKelas),
            'fase' => $this->faseKelas(static::strVal($kelas->nama_kelas ?? '')),
            'absenMap' => $this->namaSiswaAbsen($jurnals),
        ];
    }

    /**
     * Fase Kurikulum Merdeka dari nama kelas: X = E, XI/XII = F, 7–9 = D.
     */
    private function faseKelas(string $namaKelas): string
    {
        $nama = strtoupper(trim(static::strVal($namaKelas)));
        if (preg_match('/^(XII|XI|X|12|11|10|9|8|7)\b/', $nama, $m) !== 1) {
            return '-';
        }

        return match ($m[1]) {
            'X', '10' => 'E',
            'XI', 'XII', '11', '12' => 'F',
            default => 'D',
        };
    }

    /**
     * Nama siswa untuk kolom "tidak hadir". siswa_absent menyimpan JSON id
     * siswa; mencetak id mentah tidak berguna di dokumen cetak.
     *
     * @param  array<int, \stdClass>  $jurnals
     * @return array<int, string>
     */
    private function namaSiswaAbsen(array $jurnals): array
    {
        $ids = [];
        foreach ($jurnals as $j) {
            $raw = trim(static::strVal($j->siswa_absent ?? ''));
            if ($raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $sid) {
                if (static::intVal($sid) > 0) {
                    $ids[static::intVal($sid)] = true;
                }
            }
        }
        if (empty($ids)) {
            return [];
        }

        $map = [];
        try {
            foreach (DB::connection()->table('master_siswa')
                ->select('id_siswa', 'nama')
                ->whereIn('id_siswa', array_keys($ids))
                ->get() as $s) {
                $map[static::intVal($s->id_siswa)] = static::strVal($s->nama);
            }
        } catch (\Throwable $e) {
            Log::error('[Admin\\Jurnal] gagal membaca nama siswa tidak hadir: '.$e->getMessage());
        }

        return $map;
    }
}

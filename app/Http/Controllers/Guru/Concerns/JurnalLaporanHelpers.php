<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\JurnalGuruModel;
use App\Models\PiketModel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Helper jurnal untuk JurnalController (JurnalLaporanHelpers).
 */
trait JurnalLaporanHelpers
{
    /**
     * Tampilkan Detail Jurnal (JSON untuk modal, view penuh saat buka langsung)
     */
    public function detail(int $id): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $jurnal = $this->jurnalModel->getJurnalDetail(static::intVal($id));
        if (! $jurnal) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Jurnal tidak ditemukan']);
            }

            return redirect()->to('guru/jurnal')->with('error', 'Jurnal tidak ditemukan.');
        }

        $isOwner = $tData['guru'] && static::intVal($jurnal->id_guru) === static::intVal($tData['guru']->id_guru);
        if (! $isOwner && ! $this->isAdmin()) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Anda tidak memiliki akses ke jurnal ini']);
            }

            return redirect()->to('guru/jurnal')->with('error', 'Anda tidak memiliki akses ke jurnal ini.');
        }

        // Ringkasan siswa absen memakai parser yang sama dengan halaman riwayat,
        // sehingga JSON ID dan teks mentah tidak tampil polos di detail/modal.
        $absenInfo = (new PiketModel)->infoAbsenJurnal($jurnal);
        $absenJumlah = static::intVal($absenInfo['jumlah']);
        $absenLabel = implode(', ', (array) $absenInfo['nama']);

        if ($this->request->ajax()) {
            return $this->response->json([
                'status' => true,
                'data' => $jurnal,
                'profil_list' => ! empty($jurnal->profil_pancasila) ? json_decode($jurnal->profil_pancasila, true) : [],
                'absen_jumlah' => $absenJumlah,
                'absen_label' => $absenLabel,
            ]);
        }

        $data = [
            'title' => 'Detail Jurnal Mengajar',
            'judul' => 'Detail Jurnal Mengajar',
            'subjudul' => 'Informasi Pelaksanaan KBM',
            'user' => $tData['user'],
            'guru' => $tData['guru'],
            'setting' => $this->getSettingRow(),
            'jurnal' => $jurnal,
            'profil_list' => ! empty($jurnal->profil_pancasila) ? json_decode($jurnal->profil_pancasila, true) : [],
            'absen_jumlah' => $absenJumlah,
            'absen_label' => $absenLabel,
        ];

        return view('guru.jurnal.detail', $data);
    }

    /**
     * Hapus Jurnal.
     *
     * Jurnal yang sudah disetujui validator tidak boleh hilang: persetujuan itu
     * adalah jejak bukti dan ikut menilai kepatuhan guru piket. Yang perlu
     * diperbaiki ya disunting — simpanan otomatis mengembalikan jurnal ke
     * antrean validasi, dan setelah itu jurnal bisa dihapus.
     */
    public function delete(int $id): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $jurnal = $this->jurnalModel->find(static::intVal($id));
        if (! $jurnal) {
            return redirect()->to($this->journalIndexUrl())->with('error', 'Jurnal tidak ditemukan.');
        }

        $idGuru = static::intVal($tData['guru']->id_guru ?? 0);
        if ($jurnal->id_guru != $idGuru && auth()->user()?->role != '1') {
            return redirect()->to($this->journalIndexUrl())->with('error', 'Anda tidak memiliki hak untuk menghapus jurnal ini.');
        }

        if (strtoupper(trim(static::strVal($jurnal->validasi_status ?? ''))) === JurnalGuruModel::VALIDASI_APPROVED) {
            return redirect()->to($this->journalIndexUrl())->with('error', 'Jurnal yang sudah divalidasi tidak bisa dihapus. '
                .'Sunting isinya bila ada yang perlu dikoreksi — jurnal akan masuk antrean validasi ulang dan setelah itu dapat dihapus.');
        }

        $this->jurnalModel->where('id_jurnal', static::intVal($id))->delete();

        return redirect()->to($this->journalIndexUrl())->with('success', 'Jurnal mengajar berhasil dihapus.');
    }

    /** Kembali ke riwayat pada periode/filter yang sedang dibuka (bila dikirim form). */
    private function journalIndexUrl(): string
    {
        $bulan = static::intVal($this->request->input('bulan'));
        $tahun = static::intVal($this->request->input('tahun'));

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > 2100) {
            return 'guru/jurnal';
        }

        $params = ['bulan' => sprintf('%02d', $bulan), 'tahun' => $tahun];
        $idKelas = static::intVal($this->request->input('id_kelas'));
        if ($idKelas > 0) {
            $params['id_kelas'] = $idKelas;
        }
        $q = trim(static::strVal($this->request->input('q')));
        if ($q !== '') {
            $params['q'] = $q;
        }

        return 'guru/jurnal?'.http_build_query($params);
    }

    /**
     * Rekap jurnal per kelas untuk guru yang sedang login.
     * Hanya memuat jurnal milik guru ini pada kelas/mapel yang diampu.
     * GET /guru/jurnal/rekap-kelas
     */
    public function rekapKelasGuru(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan. Harap hubungi admin.');
        }

        $r = $this->rekapKelasDataGuru($tData, $guru);

        $printParams = array_filter([
            'bulan' => $r['bulan'],
            'tahun' => $r['tahun'],
            'id_kelas' => $r['id_kelas'] ?: null,
            'id_mapel' => $r['id_mapel'] ?: null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        return view('guru.jurnal.rekap_kelas', [
            'title' => 'Rekap Jurnal per Kelas',
            'user' => $tData['user'],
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
            'fase' => $r['fase'],
            'absen_map' => $r['absenMap'],
            'print_url' => url('guru/jurnal/rekap-kelas/cetak').'?'.http_build_query($printParams),
        ]);
    }

    /**
     * Versi cetak/simpan-PDF rekap jurnal per kelas milik guru yang login.
     * GET /guru/jurnal/rekap-kelas/cetak
     */
    public function rekapKelasGuruCetak(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan.');
        }

        $r = $this->rekapKelasDataGuru($tData, $guru);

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
     * Data rekap jurnal per kelas milik guru yang login. Bentuknya sama dengan
     * rekapKelasData() admin, tetapi id_guru dan kelas selalu dibatasi pada
     * penugasan guru tersebut sehingga tidak bisa membaca kelas guru lain.
     *
     * @param  array{user: User, tp: ?\stdClass, smt: ?\stdClass, guru: ?\stdClass}  $tData
     * @return array<string,mixed>
     */
    private function rekapKelasDataGuru(array $tData, \stdClass $guru): array
    {
        $idGuru = static::intVal($guru->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);
        $db = DB::connection();

        $f = $this->filterPeriode();
        $bulan = static::intVal($f['bulan']);
        $tahun = static::intVal($f['tahun']);

        // Kelas & mapel yang diampu guru ini pada periode aktif.
        $kelasIds = [];
        $mapelPerKelas = [];
        foreach (array_keys($this->elearningModel->getGuruAssignedPairs($idGuru, $idTp, $idSmt)) as $pair) {
            $parts = explode(':', static::strVal($pair), 2);
            $kelasId = static::intVal($parts[0]);
            $mapelId = static::intVal($parts[1] ?? 0);
            if ($kelasId <= 0) {
                continue;
            }
            $kelasIds[$kelasId] = true;
            if ($mapelId > 0) {
                $mapelPerKelas[$kelasId][$mapelId] = true;
            }
        }

        // Fallback: kelas yang pernah dijurnal guru ini pada bulan terpilih,
        // agar penugasan yang belum diisi tidak membuat halaman kosong.
        if (empty($kelasIds)) {
            foreach ($this->jurnalModel->getRiwayatBulan($idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai']) as $row) {
                $kelasId = static::intVal($row->id_kelas ?? 0);
                if ($kelasId > 0) {
                    $kelasIds[$kelasId] = true;
                }
            }
        }

        $kelases = empty($kelasIds) ? [] : $db->table('master_kelas')
            ->select('id_kelas', 'nama_kelas')
            ->whereIn('id_kelas', array_keys($kelasIds))
            ->orderBy('nama_kelas', 'asc')
            ->get()->all();

        $idKelas = $f['id_kelas'] > 0 && isset($kelasIds[$f['id_kelas']])
            ? $f['id_kelas']
            : (int) (array_key_first($kelasIds) ?? 0);

        $mapelDiampu = $idKelas > 0 ? array_keys($mapelPerKelas[$idKelas] ?? []) : [];
        $idMapel = $f['id_mapel'] > 0 && in_array($f['id_mapel'], $mapelDiampu, true)
            ? $f['id_mapel']
            : 0;

        $kelas = $idKelas > 0
            ? $db->table('master_kelas')->where('id_kelas', $idKelas)->first()
            : null;

        $jurnals = $idKelas > 0
            ? $this->jurnalModel->getRiwayatBulan(
                $idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai'],
                ['id_kelas' => $idKelas, 'id_mapel' => $idMapel],
                true
            )
            : [];

        $mapels = empty($mapelDiampu) ? [] : $db->table('master_mapel')
            ->select('id_mapel', 'nama_mapel')
            ->whereIn('id_mapel', $mapelDiampu)
            ->orderBy('nama_mapel', 'asc')
            ->get()->all();

        $namaMapelTerpakai = [];
        foreach ($jurnals as $j) {
            $j->nama_guru = static::strVal($guru->nama_guru);
            $namaMapel = trim(static::strVal($j->nama_mapel ?? ''));
            if ($namaMapel !== '') {
                $namaMapelTerpakai[$namaMapel] = true;
            }
        }

        return [
            'tp' => $tData['tp'],
            'smt' => $tData['smt'],
            'bulan' => $bulan,
            'tahun' => $tahun,
            'kelases' => $kelases,
            'kelas' => $kelas,
            'gurus' => [$guru],
            'mapels' => $mapels,
            'id_kelas' => $idKelas,
            'id_guru' => $idGuru,
            'id_mapel' => $idMapel,
            'jurnals' => $jurnals,
            'per_guru' => empty($jurnals) ? [] : [[
                'id_guru' => $idGuru,
                'nama' => static::strVal($guru->nama_guru),
                'nip' => static::strVal($guru->nip ?? ''),
                'mapel' => array_keys($namaMapelTerpakai),
                'pertemuan' => count($jurnals),
                'terakhir' => static::strVal($jurnals[count($jurnals) - 1]->tanggal ?? ''),
            ]],
            'total_pertemuan' => count($jurnals),
            'total_guru' => empty($jurnals) ? 0 : 1,
            'total_mapel' => count($namaMapelTerpakai),
            'fase' => $this->faseKelas(static::strVal($kelas->nama_kelas ?? '')),
            'absenMap' => $this->namaSiswaAbsen($jurnals),
        ];
    }

    /**
     * Fase Kurikulum Merdeka dari nama kelas: X = E, XI/XII = F, 7-9 = D.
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
     * Nama siswa untuk kolom "tidak hadir" dari JSON id siswa pada jurnal.
     *
     * @param  array<int, \stdClass>  $jurnals
     * @return array<int, string>
     */
    private function namaSiswaAbsen(array $jurnals): array
    {
        $ids = [];
        foreach ($jurnals as $j) {
            $decoded = json_decode(trim(static::strVal($j->siswa_absent ?? '')), true);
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
            Log::error('[Guru\\Jurnal] gagal membaca nama siswa tidak hadir: '.$e->getMessage());
        }

        return $map;
    }

    /**
     * Cetak Jurnal Tunggal / Rekap Bulanan
     */
    public function cetak(?int $id = null): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan.');
        }

        $setting = $this->getSettingRow();

        if (static::intVal($id) > 0) {
            // ── Cetak 1 jurnal.
            $jurnal = $this->jurnalModel->getJurnalDetail(static::intVal($id));
            if (! $jurnal) {
                return redirect()->to('guru/jurnal')->with('error', 'Jurnal tidak ditemukan.');
            }

            $isOwner = static::intVal($jurnal->id_guru) === static::intVal($guru->id_guru);
            if (! $isOwner && ! $this->isAdmin() && ! $this->isKepsek()) {
                return redirect()->to('guru/jurnal')->with('error', 'Anda tidak memiliki akses ke jurnal ini.');
            }

            $data = [
                'setting' => $setting,
                'guru' => $guru,
                'jurnal' => $jurnal,
                'is_single' => true,
                'tp_active' => $tData['tp'],
                'smt_active' => $tData['smt'],
            ];
        } else {
            // ── Rekap bulanan (urutan kronologis, filter kelas/mapel dipertahankan).
            $f = $this->filterPeriode();

            $jurnals = $this->jurnalModel->getRiwayatBulan(
                static::intVal($guru->id_guru),
                static::intVal($tData['tp']->id_tp ?? 1),
                static::intVal($tData['smt']->id_smt ?? 1),
                $f['mulai'], $f['selesai'],
                ['id_kelas' => $f['id_kelas'], 'id_mapel' => $f['id_mapel']],
                true
            );

            $data = [
                'setting' => $setting,
                'guru' => $guru,
                'jurnals' => $jurnals,
                'bulan' => $f['bulan'],
                'tahun' => $f['tahun'],
                'is_single' => false,
                'tp_active' => $tData['tp'],
                'smt_active' => $tData['smt'],
            ];
        }

        return view('guru.jurnal.cetak', $data);
    }
}

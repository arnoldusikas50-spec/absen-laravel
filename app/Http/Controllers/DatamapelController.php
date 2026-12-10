<?php

namespace App\Http\Controllers;

use App\Models\DashboardModel;
use App\Models\DropdownModel;
use App\Models\MasterModel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class DatamapelController extends BaseController
{
    protected MasterModel $masterModel;

    protected DashboardModel $dashboardModel;

    protected DropdownModel $dropdownModel;

    /**
     * Kolom yang masih menunjuk id_mapel. Tidak ada foreign key di DB ini,
     * jadi referensi harus diperiksa sendiri sebelum menghapus master mapel —
     * kalau tidak, jurnal/materi milik kelas kehilangan mapelnya secara diam-diam.
     */
    private const REF_MAPEL = [
        'guru_jurnal' => 'id_mapel',
        'kelas_jadwal_mapel' => 'id_mapel',
        'kelas_jadwal_materi' => 'id_mapel',
        'kelas_materi' => 'id_mapel',
        'kelas_catatan_mapel' => 'id_mapel',
        'log_materi' => 'id_mapel',
        'e_tujuan_pembelajaran' => 'id_mapel',
        'guru_jadwal_pribadi' => 'id_mapel',
        'piket_presensi_guru' => 'id_mapel',
        'presensi_siswa' => 'id_mapel',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->masterModel = new MasterModel;
        $this->dashboardModel = new DashboardModel;
        $this->dropdownModel = new DropdownModel;
    }

    public function index(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $kelompok_utama = $this->masterModel->getDataKelompokMapel();
        $sub_kelompok = $this->masterModel->getDataSubKelompokMapel();

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Mata Pelajaran',
            'subjudul' => 'Daftar Mata Pelajaran',
            'setting' => $setting,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'tp_active' => $tp,
            'smt' => DB::table('master_smt')->get(),
            'smt_active' => $smt,
            'kategori' => ['WAJIB', 'AGAMA (Kemenag)', 'PEMINATAN AKADEMIK', 'AKADEMIK KEJURUAN', 'LINTAS MINAT', 'MULOK'],
            'kelompok_mapel' => $kelompok_utama + $sub_kelompok,
            'kelompok' => $this->dropdownModel->getDataKelompokMapel(),
            'status' => ['0' => 'Nonaktif', '1' => 'Aktif'],
            'total_mapel' => $this->dashboardModel->total('master_mapel'),
        ];

        return view('master.mapel.data', $data);
    }

    public function getdatakelompok(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $id_parent = 0;
        $db = DB::connection();
        $builder = $db->table('master_kelompok_mapel')
            ->where('id_parent', $id_parent)
            ->orderBy('kode_kel_mapel', 'asc');

        $data = $builder->get();

        return $this->response->json([
            'draw' => $this->request->input('draw'),
            'recordsTotal' => count($data),
            'recordsFiltered' => count($data),
            'data' => $data,
        ]);
    }

    public function getdatasubkelompok(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $db = DB::connection();
        $builder = $db->table('master_kelompok_mapel')
            ->where('id_parent', '<>', 0)
            ->orderBy('kode_kel_mapel', 'asc');

        $data = $builder->get();

        return $this->response->json([
            'draw' => $this->request->input('draw'),
            'recordsTotal' => count($data),
            'recordsFiltered' => count($data),
            'data' => $data,
        ]);
    }

    public function read(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $db = DB::connection();

        $recordsTotal = $db->table('master_mapel')->count();

        $builder = $db->table('master_mapel');

        $search = trim(static::strVal($this->request->input('search.value')));
        if ($search !== '') {
            $builder->where(function ($q) use ($search) {
                $q->where('nama_mapel', 'like', '%'.$search.'%')
                    ->orWhere('kode', 'like', '%'.$search.'%');
            });
        }

        $kolomOrder = ['id_mapel', 'urutan_tampil', 'nama_mapel', 'kode', 'status', null];
        $idxOrder = $this->request->input('order.0.column');
        $dirOrder = strtolower(static::strVal($this->request->input('order.0.dir', 'asc'))) === 'desc' ? 'desc' : 'asc';
        if (is_numeric($idxOrder) && isset($kolomOrder[static::intVal($idxOrder)])) {
            $builder->orderBy($kolomOrder[static::intVal($idxOrder)], $dirOrder);
        } else {
            $builder->orderBy('kelompok', 'asc')->orderBy('urutan_tampil', 'asc');
        }

        $recordsFiltered = $builder->count();

        $start = static::intVal($this->request->input('start', 0));
        $length = static::intVal($this->request->input('length', 10));
        if ($length > 0) {
            $builder->offset($start)->limit($length);
        }

        $data = $builder->get();

        // deletable adalah kolom asli master_mapel (data bawaan = 0). Dulu nilai ini
        // ditimpa '1' untuk semua baris, sehingga UI menawarkan hapus mapel wajib.
        foreach ($data as &$row) {
            $row->deletable = isset($row->deletable) && static::intVal($row->deletable) === 0 ? '0' : '1';
        }
        unset($row);

        return $this->response->json([
            'draw' => static::intVal($this->request->input('draw', 1)),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    /**
     * Kode kelompok yang sah (dipakai master_mapel.kelompok, varchar(5)).
     *
     * @return array<string, bool>
     */
    private function kodeKelompok(): array
    {
        $sah = [];
        $db = DB::connection();
        foreach ($db->table('master_kelompok_mapel')->select('kode_kel_mapel')->get()->map(fn ($r) => (array) $r)->all() as $k) {
            $v = trim(static::strVal($k['kode_kel_mapel']));
            if ($v !== '') {
                $sah[$v] = true;
            }
        }

        return $sah;
    }

    /**
     * Jumlah baris di tabel lain yang menunjuk masing-masing id_mapel.
     * Sekali query per tabel (GROUP BY), bukan per id — menghapus 200 mapel
     * tidak boleh berubah menjadi 2.000 query.
     */
    /**
     * @param  array<array-key, mixed>  $idMapel
     * @return array<array-key, int>
     */
    private function petaReferensi(Connection $db, array $idMapel): array
    {
        $idMapel = array_map(static fn ($v): int => static::intVal($v), $idMapel);
        $jumlah = array_fill_keys($idMapel, 0);
        if ($idMapel === []) {
            // whereIn dengan array kosong menghasilkan "IN ()" yang ditolak MySQL,
            // dan get() mengembalikan false -> fatal di jalur hapus massal.
            return $jumlah;
        }
        foreach (self::REF_MAPEL as $tabel => $kolom) {
            if (! Schema::hasTable($tabel)) {
                continue;
            }
            try {
                $hasil = $db->table($tabel)
                    ->select($kolom.' AS id_mapel_ref')
                    ->selectRaw('COUNT(*) AS n')
                    ->whereIn($kolom, $idMapel)
                    ->groupBy($kolom)
                    ->get();
            } catch (\Throwable $e) {
                Log::error('[Datamapel] gagal memeriksa referensi di '.$tabel.': '.$e->getMessage());

                continue;
            }
            $rows = array_map(fn ($r) => (array) $r, $hasil->all());
            foreach ($rows as $r) {
                $id = static::intVal($r['id_mapel_ref']);
                if (isset($jumlah[$id])) {
                    $jumlah[$id] += static::intVal($r['n']);
                }
            }
        }

        return $jumlah;
    }

    /**
     * Buang id mapel yang baru dihapus dari daftar mapel peminatan jurusan,
     * supaya UI jurusan tidak lagi menampilkan "Mapel #12" yang sudah tidak ada.
     */
    /** @param array<array-key, mixed> $idTerhapus */
    private function bersihkanPeminatan(Connection $db, array $idTerhapus): void
    {
        if (! Schema::hasTable('master_jurusan')) {
            return;
        }
        foreach ($db->table('master_jurusan')->select('id_jurusan', 'mapel_peminatan')->get()->map(fn ($r) => (array) $r)->all() as $j) {
            $csv = trim(static::strVal($j['mapel_peminatan'] ?? ''));
            if ($csv === '') {
                continue;
            }
            $tersisa = [];
            foreach (explode(',', $csv) as $bagian) {
                $id = (int) trim(static::strVal($bagian));
                if ($id > 0 && ! in_array($id, $idTerhapus, true)) {
                    $tersisa[] = $id;
                }
            }
            $baru = $tersisa === [] ? null : implode(',', $tersisa).',';
            if ($baru !== null && $baru === $csv) {
                continue;
            }
            try {
                $db->table('master_jurusan')->where('id_jurusan', static::intVal($j['id_jurusan']))
                    ->update(['mapel_peminatan' => $baru]);
            } catch (\Throwable $e) {
                Log::error('[Datamapel] gagal membersihkan mapel_peminatan jurusan '.$j['id_jurusan'].': '.$e->getMessage());
            }
        }
    }

    /**
     * Validasi payload master_mapel. Return [data, pesanError].
     *
     * @return array{0: array<string, mixed>, 1: null}|array{0: null, 1: string}
     */
    private function validasiMapelPayload(?int $idIgnore = null): array
    {
        $nama = trim(static::strVal($this->request->input('nama_mapel')));
        $kode = trim(static::strVal($this->request->input('kode_mapel')));
        $kelompok = trim(static::strVal($this->request->input('kelompok')));
        if ($kelompok === '') {
            $kelompok = 'A';
        }
        $urutanPost = $this->request->input('urutan_tampil');
        $statusPost = $this->request->input('status');

        if ($nama === '') {
            return [null, 'Nama mapel wajib diisi.'];
        }
        if (mb_strlen(static::strVal($nama)) > 50) {
            return [null, 'Nama mapel terlalu panjang ('.mb_strlen(static::strVal($nama)).' karakter, maksimal 50).'];
        }
        if (mb_strlen(static::strVal($kode)) > 20) {
            return [null, 'Kode mapel maksimal 20 karakter.'];
        }
        if (! preg_match('/^[A-Za-z0-9._-]*$/', $kode)) {
            return [null, 'Kode mapel hanya boleh huruf, angka, titik, garis bawah, atau tanda hubung.'];
        }
        if (! isset($this->kodeKelompok()[$kelompok])) {
            return [null, 'Kelompok "'.$kelompok.'" tidak terdaftar — pilih kelompok yang tersedia dulu.'];
        }
        if (mb_strlen(static::strVal($kelompok)) > 5) {
            // master_mapel.kelompok adalah varchar(5); kode kelompok yang lebih
            // panjang akan ditolak MySQL setelah validasi lolos — tolak di sini.
            return [null, 'Kode kelompok "'.$kelompok.'" terlalu panjang untuk kolom mapel (maks 5 karakter).'];
        }
        if (! is_numeric(static::strVal($urutanPost))) {
            return [null, 'Urutan tampil harus berupa angka.'];
        }
        $urutan = static::intVal($urutanPost);
        if ($urutan < 0 || $urutan > 9999) {
            return [null, 'Urutan tampil harus antara 0 dan 9999.'];
        }
        $status = ($statusPost === null || $statusPost === '') ? 1 : static::intVal($statusPost);
        if (! in_array($status, [0, 1], true)) {
            return [null, 'Status hanya boleh 0 (nonaktif) atau 1 (aktif).'];
        }

        $db = DB::connection();
        $cekNama = $db->table('master_mapel')->where('nama_mapel', $nama);
        if ($idIgnore) {
            $cekNama->where('id_mapel', '!=', $idIgnore);
        }
        if ($cekNama->count() > 0) {
            return [null, 'Mapel "'.$nama.'" sudah terdaftar.'];
        }
        if ($kode !== '') {
            $cekKode = $db->table('master_mapel')->where('kode', $kode);
            if ($idIgnore) {
                $cekKode->where('id_mapel', '!=', $idIgnore);
            }
            if ($cekKode->count() > 0) {
                return [null, 'Kode "'.$kode.'" sudah dipakai mapel lain.'];
            }
        }

        return [[
            'nama_mapel' => $nama,
            'kode' => $kode !== '' ? $kode : null,
            'kelompok' => $kelompok,
            'urutan_tampil' => $urutan,
            'status' => $status,
        ], null];
    }

    public function addkelompokmapel(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        $nama = trim(static::strVal($this->request->input('nama_kel_mapel')));
        $kode = trim(static::strVal($this->request->input('kode_kel_mapel')));
        $kategori = trim(static::strVal($this->request->input('kategori')));
        $idParent = static::intVal($this->request->input('id_parent') ?? 0);
        $id = static::intVal($this->request->input('id_kel_mapel') ?? 0);

        if ($nama === '' || mb_strlen(static::strVal($nama)) > 100) {
            return $this->response->json(['status' => false, 'message' => 'Nama kelompok wajib diisi (maks 100 karakter).']);
        }
        if ($kode === '' || mb_strlen(static::strVal($kode)) > 10 || ! preg_match('/^[A-Za-z0-9._-]+$/', $kode)) {
            return $this->response->json(['status' => false, 'message' => 'Kode kelompok wajib diisi, maks 10 karakter, tanpa spasi.']);
        }
        if ($kategori === '' || mb_strlen(static::strVal($kategori)) > 20) {
            return $this->response->json(['status' => false, 'message' => 'Kategori kelompok wajib diisi (maks 20 karakter).']);
        }

        $db = DB::connection();
        if ($idParent > 0) {
            $induk = $db->table('master_kelompok_mapel')->where('id_kel_mapel', $idParent)->get()->map(fn ($r) => (array) $r)->first();
            if (! $induk) {
                return $this->response->json(['status' => false, 'message' => 'Induk kelompok #'.$idParent.' tidak ditemukan.']);
            }
            if (static::intVal($induk['id_parent']) !== 0) {
                return $this->response->json(['status' => false, 'message' => 'Sub-kelompok hanya boleh punya satu level — pilih kelompok utama sebagai induk.']);
            }
            if ($id > 0 && $idParent === $id) {
                return $this->response->json(['status' => false, 'message' => 'Kelompok tidak bisa menjadi induk bagi dirinya sendiri.']);
            }
        }

        $cekKode = $db->table('master_kelompok_mapel')->where('kode_kel_mapel', $kode);
        if ($id > 0) {
            $cekKode->where('id_kel_mapel', '!=', $id);
        }
        if ($cekKode->count() > 0) {
            return $this->response->json(['status' => false, 'message' => 'Kode "'.$kode.'" sudah dipakai kelompok lain.']);
        }

        $data = [
            'nama_kel_mapel' => $nama,
            'kode_kel_mapel' => $kode,
            'kategori' => $kategori,
            'id_parent' => $idParent,
        ];

        if ($id > 0) {
            if (! $db->table('master_kelompok_mapel')->where('id_kel_mapel', $id)->count()) {
                return $this->response->json(['status' => false, 'message' => 'Kelompok #'.$id.' tidak ditemukan — tidak ada yang diubah.']);
            }
            try {
                $db->table('master_kelompok_mapel')->where('id_kel_mapel', $id)->update($data);
            } catch (\Throwable $e) {
                Log::error('[Datamapel::addkelompokmapel] update '.$id.' gagal: '.$e->getMessage());

                return $this->response->json(['status' => false, 'message' => 'Kelompok gagal diperbarui. Data belum berubah — coba lagi.']);
            }

            return $this->response->json(['status' => true, 'message' => 'Kelompok "'.$nama.'" berhasil diperbarui.']);
        }

        $tersimpan = $db->table('master_kelompok_mapel')->insert($data);
        if ($tersimpan === false) {
            Log::error('[Datamapel::addkelompokmapel] insert gagal: '.json_encode(['code' => 0, 'message' => '']));

            return $this->response->json(['status' => false, 'message' => 'Kelompok gagal disimpan. Data belum berubah — coba lagi.']);
        }

        return $this->response->json(['status' => true, 'message' => 'Kelompok "'.$nama.'" berhasil ditambahkan.']);
    }

    public function create(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        [$data, $error] = $this->validasiMapelPayload();
        if ($error) {
            return $this->response->json(['status' => false, 'message' => $error]);
        }

        $setting = $this->getSettingRow();
        $data['jenjang'] = static::intVal($setting->jenjang ?? 0);

        $db = DB::connection();
        $tersimpan = $db->table('master_mapel')->insert($data);
        if ($tersimpan === false) {
            Log::error('[Datamapel::create] insert gagal: '.json_encode(['code' => 0, 'message' => '']));

            return $this->response->json(['status' => false, 'message' => 'Mapel gagal disimpan. Data belum berubah — coba lagi, dan bila berulang lapor ke pengembang.']);
        }

        return $this->response->json(['status' => true, 'message' => 'Mata pelajaran "'.static::strVal($data['nama_mapel'] ?? null).'" berhasil ditambahkan.']);
    }

    public function save(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        return $this->create();
    }

    public function update(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        $id = static::intVal($this->request->input('id_mapel') ?? 0);
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID mapel tidak valid — tidak ada yang diubah.']);
        }

        $db = DB::connection();
        if (! $db->table('master_mapel')->where('id_mapel', $id)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Mapel #'.$id.' tidak ditemukan — tidak ada yang diubah.']);
        }

        [$data, $error] = $this->validasiMapelPayload($id);
        if ($error) {
            return $this->response->json(['status' => false, 'message' => $error]);
        }
        if ($data === null) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak valid']);
        }
        if ($this->request->input('status') === null) {
            // field tidak dikirim sama sekali: jangan paksa jadi aktif, kalau tidak
            // mapel nonaktif ikut menyala tiap kali barisnya disunting
            unset($data['status']);
        }

        try {
            $db->table('master_mapel')->where('id_mapel', $id)->update($data);
        } catch (\Throwable $e) {
            Log::error('[Datamapel::update] update '.$id.' gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Mapel gagal diperbarui. Data belum berubah — coba lagi, dan bila berulang lapor ke pengembang.']);
        }

        return $this->response->json(['status' => true, 'message' => 'Mata pelajaran "'.static::strVal($data['nama_mapel'] ?? null).'" berhasil diperbarui.']);
    }

    public function hapuskelompok(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        $id = static::intVal($this->request->input('id_kel') ?? 0);
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID kelompok tidak valid.']);
        }

        $db = DB::connection();
        $row = $db->table('master_kelompok_mapel')->where('id_kel_mapel', $id)->get()->map(fn ($r) => (array) $r)->first();
        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Kelompok tidak ditemukan — tidak ada yang dihapus.']);
        }

        $anak = $db->table('master_kelompok_mapel')->where('id_parent', $id)->count();
        if ($anak > 0) {
            return $this->response->json(['status' => false, 'message' => 'Kelompok "'.$row['nama_kel_mapel'].'" masih punya '.$anak.' sub-kelompok. Hapus sub-kelompoknya dulu.']);
        }

        $pakai = $db->table('master_mapel')->where('kelompok', static::strVal($row['kode_kel_mapel']))->count();
        if ($pakai > 0) {
            return $this->response->json(['status' => false, 'message' => 'Kelompok "'.$row['nama_kel_mapel'].'" masih dipakai '.$pakai.' mapel. Pindahkan mapel itu ke kelompok lain dulu.']);
        }

        try {
            $db->table('master_kelompok_mapel')->where('id_kel_mapel', $id)->delete();
        } catch (\Throwable $e) {
            Log::error('[Datamapel::hapuskelompok] '.$id.' gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Kelompok gagal dihapus. Data belum berubah — coba lagi.']);
        }

        return $this->response->json(['status' => true, 'message' => 'Kelompok "'.$row['nama_kel_mapel'].'" berhasil dihapus.']);
    }

    public function delete(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        $posted = $this->request->input('checked');
        if (! is_array($posted)) {
            $posted = ($posted === null || $posted === '') ? [] : explode(',', static::strVal($posted));
        }
        $ids = [];
        foreach ($posted as $v) {
            $id = static::intVal($v);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);

        if ($ids === []) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada mapel yang dipilih untuk dihapus.']);
        }
        if (count($ids) > 200) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 200 mapel sekaligus.']);
        }

        $db = DB::connection();
        $baris = $db->table('master_mapel')->select('id_mapel', 'nama_mapel', 'deletable')->whereIn('id_mapel', $ids)->get()->map(fn ($r) => (array) $r)->all();
        $referensi = $this->petaReferensi($db, array_map(static fn ($r) => static::intVal($r['id_mapel']), $baris));

        $kunci = [];
        $terpakai = [];
        $boleh = [];
        $dikenal = [];
        foreach ($baris as $r) {
            $idMapel = static::intVal($r['id_mapel']);
            $dikenal[$idMapel] = true;
            if (static::intVal($r['deletable']) === 0) {
                $kunci[] = $r['nama_mapel'];

                continue;
            }
            $ref = $referensi[$idMapel] ?? 0;
            if ($ref > 0) {
                $terpakai[] = $r['nama_mapel'].' ('.$ref.' data terkait)';

                continue;
            }
            $boleh[] = $idMapel;
        }
        $asing = count(array_diff($ids, array_keys($dikenal)));

        if ($boleh === []) {
            $alasan = [];
            if ($kunci) {
                $alasan[] = count($kunci).' mapel bawaan yang tidak boleh dihapus';
            }
            if ($terpakai) {
                $alasan[] = count($terpakai).' mapel masih dipakai jurnal/jadwal/materi';
            }
            if ($asing) {
                $alasan[] = $asing.' id tidak ditemukan';
            }

            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada mapel yang terhapus: '.implode('; ', $alasan).'. Hapus atau pindahkan data terkait lebih dulu.',
                'kunci' => $kunci,
                'terpakai' => $terpakai,
            ]);
        }

        DB::beginTransaction();
        try {
            $db->table('master_mapel')->whereIn('id_mapel', $boleh)->delete();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[Datamapel::delete] hapus massal gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Mapel gagal dihapus. Tidak ada data yang berubah — coba lagi, dan bila berulang lapor ke pengembang.']);
        }
        $this->bersihkanPeminatan($db, $boleh);
        DB::commit();

        $dilewati = count($kunci) + count($terpakai) + $asing;
        $pesan = count($boleh).' mapel berhasil dihapus';
        if ($dilewati > 0) {
            $pesan .= ' ('.$dilewati.' tidak dihapus: bawaan sistem / masih dipakai / tidak ditemukan)';
        }

        return $this->response->json([
            'status' => true,
            'message' => $pesan,
            'total' => count($boleh),
            'kunci' => $kunci,
            'terpakai' => $terpakai,
        ]);
    }

    public function aktifkan(int $id): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }

        $id = static::intVal($id);
        $db = DB::connection();
        if ($id <= 0 || ! $db->table('master_mapel')->where('id_mapel', $id)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Mapel tidak ditemukan — tidak ada yang diubah.']);
        }

        try {
            $db->table('master_mapel')->where('id_mapel', $id)->update(['status' => 1]);
        } catch (\Throwable $e) {
            Log::error('[Datamapel::aktifkan] '.$id.' gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Mapel gagal diaktifkan. Coba lagi.']);
        }

        return $this->response->json(['status' => true, 'message' => 'Mapel berhasil diaktifkan.']);
    }
}

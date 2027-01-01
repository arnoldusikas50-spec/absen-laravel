<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Helper data siswa: daftar, tambah, ubah, dan hapus.
 */
trait DatasiswaCrudHelpers
{
    /**
     * Index page
     */
    public function index(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        // Data siswa memuat PII: siswa tidak boleh dump data siswa lain.
        if ($this->isSiswa()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak.');
        }

        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $stats = $this->masterModel->getSiswaStats(
            $tp ? static::intVal($tp->id_tp) : 0,
            $smt ? static::intVal($smt->id_smt) : 0
        );

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Siswa',
            'subjudul' => 'Data Siswa',
            'setting' => $setting,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'has_periode' => (bool) ($tp && $smt),
            'is_admin' => $this->isAdmin(),
            'stats' => $stats,
            'kelass' => $tp && $smt ? $this->dropdownModel->getAllKelas($tp->id_tp, $smt->id_smt) : [],
        ];

        return view('master.siswa.data', $data);
    }

    public function list(): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Login required']);
        }
        if ($this->isSiswa()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak.']);
        }

        $page = max(1, static::intVal($this->request->input('page') ?? 1));
        $limit = static::intVal($this->request->input('limit') ?? 10);
        if (! in_array($limit, [10, 25, 50, 100], true)) {
            $limit = 10;
        }

        $search = trim(static::strVal($this->request->input('search') ?? ''));
        $search = $search !== '' ? mb_substr($search, 0, 100) : null;

        $status = static::strVal($this->request->input('status') ?? '0');
        if (! in_array($status, ['0', '1', '2', '3', '4', '5'], true)) {
            $status = '0';
        }

        $kelasRaw = trim(static::strVal($this->request->input('kelas') ?? ''));
        // 'tanpa' = filter siswa yang belum ditempatkan di kelas TP/SMT aktif.
        $tanpaKelas = ($kelasRaw === 'tanpa');
        $kelas = (! $tanpaKelas && ctype_digit($kelasRaw) && static::intVal($kelasRaw) > 0)
            ? static::intVal($kelasRaw)
            : null;
        if ($tanpaKelas) {
            $kelas = null;
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        if (! $tp || ! $smt) {
            return $this->response->json([
                'status' => true,
                'lists' => [],
                'total' => 0,
                'pages' => 0,
                'page' => 1,
                'perpage' => $limit,
                'status_filter' => $status,
                'kelas' => $kelas,
                'message' => 'Tahun Pelajaran / Semester aktif belum diset.',
            ]);
        }

        $offset = ($page - 1) * $limit;
        $count_siswa = $this->masterModel->getSiswaTotalPage(static::intVal($tp->id_tp), static::intVal($smt->id_smt), $status, $kelas, $search, $tanpaKelas);
        $lists = $this->masterModel->getSiswaPage(static::intVal($tp->id_tp), static::intVal($smt->id_smt), $offset, $limit, $status, $kelas, $search, $tanpaKelas);

        foreach ($lists as $list) {
            $list->foto = $list->foto != null && $list->foto != '' && file_exists(public_path().'/'.$list->foto)
                ? url($list->foto)
                : url('assets/img/siswa_sm.png');
        }

        $data = [
            'lists' => $lists,
            'total' => $count_siswa,
            'pages' => (int) ceil($count_siswa / $limit),
            'page' => $page,
            'perpage' => $limit,
            'status_filter' => $status,
            'kelas' => $kelas,
            'tanpa_kelas' => $tanpaKelas,
            'stats' => $this->masterModel->getSiswaStats(static::intVal($tp->id_tp), static::intVal($smt->id_smt)),
        ];

        return $this->response->json($data);
    }

    /**
     * Add/Import Siswa page
     */
    public function add(?int $id_kelas = null): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Siswa',
            'subjudul' => 'Import Siswa',
            'setting' => $this->getSettingRow(),
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
        ];

        if ($id_kelas) {
            $data['kelas'] = $this->masterModel->getKelasById($id_kelas);
        }

        return view('master.siswa.add', $data);
    }

    /**
     * Create single siswa
     */
    public function create(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['insert' => false, 'text' => 'Akses ditolak']);
        }

        // Tanggal diterima sudah dinormalisasi lebih dulu supaya yang
        // divalidasi bentuknya konsisten. Validasi Y-m-d murni akan menolak
        // tahun-saja & "5/10/2026" yang sengaja diterima untuk data
        // lama, jadi keduanya dikembalikan null dulu lalu dibaca dari hasil
        // normalisasi.
        $tanggalMasukRaw = trim(static::strVal($this->request->input('tahun_masuk') ?? ''));
        $tanggalMasuk = self::normalisasiTanggalTerima($tanggalMasukRaw);

        $rules = [
            'nama_siswa' => 'required|string|min:3|max:100',
            'nis' => 'required|numeric|min_digits:4|max_digits:20|unique:master_siswa,nis',
            'nisn' => 'required|numeric|min_digits:9|max_digits:20|unique:master_siswa,nisn',
            'username' => 'required|string|min:4|max:30|alpha_dash|unique:master_siswa,username|unique:users,username',
            'password' => 'required|string|min:8|max:72',
            'jenis_kelamin' => 'nullable|in:L,P',
        ];
        // Tanggal diterima dicek terpisah, bukan lewat aturan string.
        // Aturan `date` akan menolak tahun-saja dan "5/10/2026" yang sengaja
        // diterima normalisasiTanggalTerima(), sementara `max:10` tidak menolak
        // tanggal ngawur seperti dilakukan eksplisit di sini.
        $errorTanggal = ($tanggalMasukRaw !== '' && $tanggalMasuk === null)
            ? 'Tanggal diterima tidak valid. Gunakan format YYYY-MM-DD.'
            : null;

        if (! $this->validate($rules) || $errorTanggal !== null) {
            $errors = $this->validation()->getErrors();
            if ($errorTanggal !== null) {
                $errors['tahun_masuk'] = $errorTanggal;
            }

            // Rincian per-field ikut dikirim: pesan tunggal "Data Sudah
            // ada" menyesatkan kalau penyebabnya sebenarnya kolom lain
            // (mis. tanggal diterima yang formatnya salah).
            return $this->response->json([
                'insert' => false,
                'error' => $errors,
                'text' => $this->pesanValidasiSiswa($errors),
            ]);
        }

        $nama_siswa = trim(static::strVal($this->request->input('nama_siswa')));
        $namaArr = preg_split('/\s+/', $nama_siswa, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first_name = $namaArr[0] ?? $nama_siswa;
        $last_name = count($namaArr) > 1 ? implode(' ', array_slice($namaArr, 1)) : '';

        $nis = trim(static::strVal($this->request->input('nis')));
        $jk = strtoupper(trim(static::strVal($this->request->input('jenis_kelamin'))));
        $plainPassword = static::strVal($this->request->input('password'));
        $kelasAwalRaw = trim(static::strVal($this->request->input('kelas_awal')));
        $insert = [
            'nama' => strtoupper(static::strVal($nama_siswa)),
            'nis' => $nis,
            'nisn' => trim(static::strVal($this->request->input('nisn'))),
            'jenis_kelamin' => in_array($jk, ['L', 'P'], true) ? $jk : null,
            'agama' => mb_substr(trim(static::strVal($this->request->input('agama'))), 0, 30),
            // Kolom integer — nilai kosong / bukan angka harus jadi NULL,
            // bukan string, supaya MySQL strict tidak menolak insert.
            'kelas_awal' => ctype_digit($kelasAwalRaw) ? static::intVal($kelasAwalRaw) : null,
            'tahun_masuk' => $tanggalMasuk,
            'username' => trim(static::strVal($this->request->input('username'))),
            'foto' => null,
            // Kolom NOT NULL tanpa default di tabel produksi. Form tambah siswa
            // tidak memintanya, jadi diisi nilai netral seperti sync Dapodik.
            'nik' => '0',
            'warga_negara' => 'Indonesia',
        ];

        $insert['uid'] = bin2hex(random_bytes(16));

        $rfidInput = strtoupper(str_replace([':', ' ', '-'], '', trim(static::strVal($this->request->input('nomor_rfid')))));
        if ($rfidInput !== '') {
            $insert['nomor_rfid'] = $rfidInput;
        }

        $db = DB::connection();
        DB::beginTransaction();
        try {
            $this->masterModel->create('master_siswa', $insert);
            $id = DB::getPdo()->lastInsertId();
            if (! $id) {
                throw new \RuntimeException('Gagal menyimpan master siswa');
            }

            $induk = [
                'id_siswa' => $id,
                'uid' => $insert['uid'],
                'status' => 1,
            ];

            $this->masterModel->create('buku_induk', $induk);

            // Register user
            $userData = [
                'username' => $insert['username'],
                'password' => Hash::make($plainPassword),
                'first_name' => $first_name,
                'last_name' => $last_name,
                'active' => 1,
                // Not null tanpa default pada skema users hasil dump produksi.
                'ip_address' => (string) ($this->request->ip() ?? ''),
                'created_on' => time(),
            ];

            $db->table('users')->insert($this->flagWajibGanti($userData));
            $userId = DB::getPdo()->lastInsertId();
            $db->table('users_groups')->insert(['user_id' => $userId, 'group_id' => 3]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[Datasiswa::create] '.$e->getMessage());

            return $this->response->json(['insert' => false, 'text' => 'Gagal menyimpan siswa']);
        }

        $this->saveAuditLog(1, 'Menambahkan Siswa: '.$nama_siswa);

        return $this->response->json([
            'insert' => true,
            'text' => 'Siswa berhasil ditambahkan',
        ]);
    }

    /**
     * Edit Siswa page
     */
    public function edit(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $siswa = $this->masterModel->getSiswaById($id);
        if (! $siswa) {
            return redirect()->to('datasiswa');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $setting = $this->getSettingRow();

        // Kelas aktif siswa (TP/SMT aktif) + daftar kelas untuk dropdown edit
        $kelasSiswaId = null;
        $kelasSiswaNama = null;
        $kelasList = [];
        if ($tp && $smt) {
            $kelasList = $this->masterModel->getAllKelas(static::intVal($tp->id_tp), static::intVal($smt->id_smt));
            $db = DB::connection();
            try {
                $row = $db->table('kelas_siswa as ks')
                    ->select('ks.id_kelas', 'c.nama_kelas')
                    ->leftJoin('master_kelas as c', 'c.id_kelas', '=', 'ks.id_kelas')
                    ->where('ks.id_siswa', static::intVal($id))
                    ->where('ks.id_tp', static::intVal($tp->id_tp))
                    ->where('ks.id_smt', static::intVal($smt->id_smt))
                    ->first();
                if ($row) {
                    $kelasSiswaId = static::intVal($row->id_kelas) ?: null;
                    $kelasSiswaNama = $row->nama_kelas ?? null;
                }
            } catch (\Throwable $e) {
                Log::error('[Datasiswa::edit] kelas_siswa: '.$e->getMessage());
            }
        }

        $input_data = [
            (object) ['label' => 'Nama Lengkap', 'name' => 'nama', 'value' => $siswa->nama, 'icon' => 'bi bi-person', 'class' => '', 'type' => 'text'],
            (object) ['label' => 'NIS', 'name' => 'nis', 'value' => $siswa->nis, 'icon' => 'bi bi-person-badge', 'class' => '', 'type' => 'number'],
            (object) ['name' => 'nisn', 'label' => 'NISN', 'value' => $siswa->nisn, 'icon' => 'bi bi-person-badge', 'class' => '', 'type' => 'text'],
            (object) ['label' => 'Jenis Kelamin', 'name' => 'jenis_kelamin', 'value' => $siswa->jenis_kelamin, 'icon' => 'bi bi-gender-ambiguous', 'class' => '', 'type' => 'text'],
            (object) ['name' => 'kelas_awal', 'label' => 'Diterima di kelas', 'value' => $siswa->kelas_awal, 'icon' => 'bi bi-mortarboard', 'class' => '', 'type' => 'text'],
            (object) ['name' => 'tahun_masuk', 'label' => 'Tgl diterima', 'value' => $siswa->tahun_masuk, 'icon' => 'tahun bi bi-calendar-date', 'class' => 'tahun', 'type' => 'text'],
            (object) ['name' => 'sekolah_asal', 'label' => 'Sekolah Asal', 'value' => $siswa->sekolah_asal, 'icon' => 'bi bi-mortarboard', 'class' => '', 'type' => 'text'],
            (object) ['name' => 'status', 'label' => 'Status', 'value' => $siswa->status, 'icon' => 'bi bi-person-check', 'class' => 'status', 'type' => 'text'],
        ];

        $input_bio = [
            (object) ['name' => 'tempat_lahir', 'label' => 'Tempat Lahir', 'value' => $siswa->tempat_lahir, 'icon' => 'bi bi-geo-alt', 'class' => '', 'type' => 'text'],
            (object) ['name' => 'tanggal_lahir', 'label' => 'Tanggal Lahir', 'value' => $siswa->tanggal_lahir, 'icon' => 'bi bi-calendar-date', 'class' => 'tahun', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'agama', 'label' => 'Agama', 'value' => $siswa->agama, 'icon' => 'bi bi-star', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'alamat', 'label' => 'Alamat', 'value' => $siswa->alamat, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'rt', 'label' => 'Rt', 'value' => $siswa->rt, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'rw', 'label' => 'Rw', 'value' => $siswa->rw, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'kelurahan', 'label' => 'Kelurahan/Desa', 'value' => $siswa->kelurahan, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'kecamatan', 'label' => 'Kecamatan', 'value' => $siswa->kecamatan, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'kabupaten', 'label' => 'Kabupaten/Kota', 'value' => $siswa->kabupaten, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'kode_pos', 'label' => 'Kode Pos', 'value' => $siswa->kode_pos, 'icon' => 'bi bi-envelope', 'type' => 'text'],
            (object) ['class' => '', 'name' => 'hp', 'label' => 'Hp', 'value' => $siswa->hp, 'icon' => 'bi bi-telephone', 'type' => 'text'],
        ];

        $input_ortu = [
            (object) ['name' => 'status_keluarga', 'label' => 'Status Keluarga', 'value' => $siswa->status_keluarga, 'icon' => 'bi bi-people', 'type' => 'text'],
            (object) ['name' => 'anak_ke', 'label' => 'Anak ke', 'value' => $siswa->anak_ke, 'icon' => 'bi bi-sort-numeric-down', 'type' => 'number'],
            (object) ['name' => 'nama_ayah', 'label' => 'Nama Ayah', 'value' => $siswa->nama_ayah, 'icon' => 'bi bi-person', 'type' => 'text'],
            (object) ['name' => 'pekerjaan_ayah', 'label' => 'Pekerjaan Ayah', 'value' => $siswa->pekerjaan_ayah, 'icon' => 'bi bi-briefcase', 'type' => 'text'],
            (object) ['name' => 'alamat_ayah', 'label' => 'Alamat Ayah', 'value' => $siswa->alamat_ayah, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['name' => 'nohp_ayah', 'label' => 'No. HP Ayah', 'value' => $siswa->nohp_ayah, 'icon' => 'bi bi-telephone', 'type' => 'number'],
            (object) ['name' => 'nama_ibu', 'label' => 'Nama Ibu', 'value' => $siswa->nama_ibu, 'icon' => 'bi bi-person', 'type' => 'text'],
            (object) ['name' => 'pekerjaan_ibu', 'label' => 'Pekerjaan Ibu', 'value' => $siswa->pekerjaan_ibu, 'icon' => 'bi bi-briefcase', 'type' => 'text'],
            (object) ['name' => 'alamat_ibu', 'label' => 'Alamat Ibu', 'value' => $siswa->alamat_ibu, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['name' => 'nohp_ibu', 'label' => 'No. HP Ibu', 'value' => $siswa->nohp_ibu, 'icon' => 'bi bi-telephone', 'type' => 'number'],
        ];

        $input_wali = [
            (object) ['name' => 'nama_wali', 'label' => 'Nama Wali', 'value' => $siswa->nama_wali, 'icon' => 'bi bi-person', 'type' => 'text'],
            (object) ['name' => 'pekerjaan_wali', 'label' => 'Pekerjaan Wali', 'value' => $siswa->pekerjaan_wali, 'icon' => 'bi bi-briefcase', 'type' => 'text'],
            (object) ['name' => 'alamat_wali', 'label' => 'Alamat Wali', 'value' => $siswa->alamat_wali, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['name' => 'nohp_wali', 'label' => 'No. HP Wali', 'value' => $siswa->nohp_wali, 'icon' => 'bi bi-telephone', 'type' => 'number'],
        ];

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Siswa',
            'subjudul' => 'Edit Data Siswa',
            'siswa' => $siswa,
            'setting' => $setting,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'input_data' => $input_data,
            'input_bio' => $input_bio,
            'input_ortu' => $input_ortu,
            'input_wali' => $input_wali,
            'kelas_list' => $kelasList,
            'kelas_siswa_id' => $kelasSiswaId,
            'kelas_siswa_nama' => $kelasSiswaNama,
        ];

        return view('master.siswa.edit', $data);
    }

    public function updateData(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['insert' => false, 'text' => 'Akses ditolak']);
        }

        $id_siswa = static::intVal($this->request->input('id_siswa'));
        $nis = trim(static::strVal($this->request->input('nis')));
        $nisn = trim(static::strVal($this->request->input('nisn')));

        if ($id_siswa <= 0) {
            return $this->response->json(['insert' => false, 'text' => 'ID siswa tidak valid']);
        }

        $siswa = $this->masterModel->getSiswaById($id_siswa);
        if (! $siswa) {
            return $this->response->json(['insert' => false, 'text' => 'Siswa tidak ditemukan']);
        }
        $u_nis = $siswa->nis == $nis ? '' : '|unique:master_siswa,nis';
        $u_nisn = $siswa->nisn == $nisn ? '' : '|unique:master_siswa,nisn';

        $rules = [
            'nama' => 'required|string|min:3|max:100',
            'nis' => 'required|numeric|min_digits:4|max_digits:20'.$u_nis,
            'nisn' => 'required|numeric|min_digits:9|max_digits:20'.$u_nisn,
            'tanggal_lahir' => 'nullable|date',
            'tahun_masuk' => 'nullable|max:10',
        ];

        if (! $this->validate($rules)) {
            return $this->response->json([
                'insert' => false,
                'text' => implode('<br>', $this->validation()->getErrors()),
            ]);
        }

        // Whitelist + cap panjang (blokir timpa username/password/foto via POST)
        $raw = $this->request->all();
        $input = [];
        foreach (self::UPDATEABLE_SISWA_FIELDS as $field => $maxLen) {
            if (array_key_exists($field, $raw)) {
                $val = trim(static::strVal($raw[$field]));
                if ($field === 'nama') {
                    $val = strtoupper(static::strVal($val));
                }
                if (mb_strlen(static::strVal($val)) > $maxLen) {
                    return $this->response->json(['insert' => false, 'text' => "Field {$field} terlalu panjang (maks {$maxLen})"]);
                }
                $input[$field] = $val !== '' ? $val : null;
            }
        }
        $jk = strtoupper(static::strVal($input['jenis_kelamin'] ?? ''));
        if (isset($input['jenis_kelamin']) && ! in_array($jk, ['L', 'P', ''], true)) {
            return $this->response->json(['insert' => false, 'text' => 'Jenis kelamin tidak valid']);
        }

        // Tanggal diterima dinormalisasi di sini juga, bukan hanya di create().
        // Kalau tidak, edit bisa menyimpan "2026-1-5" atau "05/01/2026" apa
        // adanya, dan kolomnya jadi tidak seragam.
        if (array_key_exists('tahun_masuk', $input)) {
            $rawTanggal = static::strVal($input['tahun_masuk'] ?? '');
            $tanggal = self::normalisasiTanggalTerima($rawTanggal);

            // Kalau isiannya tidak kosong tapi tidak terbaca sebagai tanggal,
            // jangan diam-diam jadi NULL: admin mengira tanggalnya tersimpan
            // padahal kolomnya justru dikosongkan.
            if ($rawTanggal !== '' && $tanggal === null) {
                return $this->response->json([
                    'insert' => false,
                    'text' => 'Tanggal diterima tidak valid',
                ]);
            }

            $input['tahun_masuk'] = $tanggal;
        }

        $this->updateMasterData('master_siswa', $input, 'id_siswa', $id_siswa);

        // Update status di buku_induk (1=AKTIF, 2=LULUS, 3=PINDAH, 4=KELUAR — sesuai opsi form)
        $status = $this->request->input('status');
        if ($status !== null && $status !== '' && in_array(static::strVal($status), ['1', '2', '3', '4'], true)) {
            $db = DB::connection();
            $exists = $db->table('buku_induk')->where('id_siswa', $id_siswa)->count() > 0;
            if ($exists) {
                $this->updateMasterData('buku_induk', ['status' => static::strVal($status)], 'id_siswa', $id_siswa);
            } else {
                $this->masterModel->create('buku_induk', [
                    'id_siswa' => $id_siswa,
                    'uid' => bin2hex(random_bytes(16)),
                    'status' => static::strVal($status),
                ]);
            }
        }

        // Update kelas siswa pada TP/SMT aktif (kunci: id_tp + id_smt + id_siswa)
        // AND Update presensi_siswa.id_kelas to keep rekap accurate after class change
        $rawKelas = $this->request->input('id_kelas');
        if ($rawKelas !== null) {
            $tpAktif = DB::table('master_tp')->where('active', 1)->first();
            $smtAktif = DB::table('master_smt')->where('active', 1)->first();
            if (! $tpAktif || ! $smtAktif) {
                return $this->response->json(['insert' => false, 'text' => 'TP/SMT aktif belum diset, kelas tidak dapat diubah']);
            }
            $idTp = static::intVal($tpAktif->id_tp);
            $idSmt = static::intVal($smtAktif->id_smt);
            $db = DB::connection();

            $kelasStr = trim(static::strVal($rawKelas));
            if ($kelasStr === '' || $kelasStr === '0') {
                // Keluarkan siswa dari kelas pada TP/SMT aktif
                // When leaving a class, just delete the kelas_siswa record.
                // The presensi_siswa records will be excluded from rekap by filterSiswaAktif
                // (status '3' PINDAH / '4' KELUAR are excluded, and students without buku_induk are considered AKTIF).
                $db->table('kelas_siswa')
                    ->where('id_siswa', $id_siswa)
                    ->where('id_tp', $idTp)
                    ->where('id_smt', $idSmt)
                    ->delete();
            } else {
                if (! ctype_digit($kelasStr)) {
                    return $this->response->json(['insert' => false, 'text' => 'ID kelas tidak valid']);
                }
                $idKelas = static::intVal($kelasStr);
                $kelasOk = $db->table('master_kelas')
                    ->where('id_kelas', $idKelas)
                    ->where('id_tp', $idTp)
                    ->where('id_smt', $idSmt)
                    ->count() > 0;
                if (! $kelasOk) {
                    return $this->response->json(['insert' => false, 'text' => 'Kelas tidak valid untuk TP/Semester aktif']);
                }
                // Upsert eksplisit per kunci logis (tp,smt,siswa). replace()
                // mencocokkan PRIMARY KEY (id_kelas_siswa) sehingga baris
                // berkunci lama justru digandakan, bukan diganti.
                $ksAda = $db->table('kelas_siswa')
                    ->where('id_tp', $idTp)
                    ->where('id_smt', $idSmt)
                    ->where('id_siswa', $id_siswa)
                    ->first();
                if ($ksAda) {
                    $db->table('kelas_siswa')->where('id_kelas_siswa', $ksAda->id_kelas_siswa)
                        ->update(['id_kelas' => $idKelas]);
                } else {
                    $db->table('kelas_siswa')->insert([
                        'id_kelas_siswa' => $this->masterModel->generateKelasSiswaId(),
                        'id_tp' => $idTp,
                        'id_smt' => $idSmt,
                        'id_kelas' => $idKelas,
                        'id_siswa' => $id_siswa,
                    ]);
                }
                // Update presensi_siswa.id_kelas to match new class
                $ps = $db->table('presensi_siswa')->where('id_siswa', $id_siswa)->first();
                if ($ps) {
                    $db->table('presensi_siswa')->where('id', $ps->id)->update(['id_kelas' => $idKelas]);
                }
            }
        }

        return $this->response->json([
            'insert' => true,
            'text' => 'Siswa berhasil diperbaharui',
        ]);
    }

    /**
     * Bulk Delete/Actions
     */
    public function delete(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Authorized Access');
        }

        $chkRaw = $this->request->input('checked');
        $chk = is_array($chkRaw) ? $chkRaw : [];
        $aksi = $this->request->input('aksi');

        if (! $chk) {
            return $this->respond(false, 'No students selected');
        }

        $status = true;
        $messages = [];

        if ($aksi == 'pindah' || $aksi == 'keluar') {
            $valStatus = $aksi == 'pindah' ? '3' : '4';
            foreach ($chk as $id) {
                $id = static::intVal($id);
                // Get current class name for record
                $siswa = $this->masterModel->getSiswaById($id);
                // Here we might need a more complex query to get current class,
                // but let's simplify for now.

                $this->updateMasterData('buku_induk', [
                    'tgl_pindah' => date('Y-m-d'),
                    'status' => $valStatus,
                ], 'id_siswa', $id);

                // Update presensi_siswa.id_kelas when student transfers to keep rekap accurate
                $db = DB::connection();
                $ps = $db->table('presensi_siswa')->where('id_siswa', $id)->first();
                if ($ps) {
                    $tpAktif = DB::table('master_tp')->where('active', 1)->first();
                    $smtAktif = DB::table('master_smt')->where('active', 1)->first();
                    if ($tpAktif && $smtAktif) {
                        // Ambil kelas baru dari kelas_siswa (sudah diupdate)
                        $ks = $db->table('kelas_siswa')
                            ->where('id_siswa', $id)
                            ->where('id_tp', $tpAktif->id_tp)
                            ->where('id_smt', $smtAktif->id_smt)
                            ->first();
                        if ($ks && $ks->id_kelas) {
                            $db->table('presensi_siswa')->where('id', $ps->id)->update(['id_kelas' => $ks->id_kelas]);
                        }
                    }
                }
            }
        } elseif ($aksi == 'hapus') {
            $idSiswa = array_values(array_filter(array_map(static fn ($v): int => static::intVal($v), (array) $chk), static fn ($i) => $i > 0));
            if ($idSiswa === []) {
                return $this->respond(false, 'Siswa yang dipilih tidak valid — tidak ada yang dihapus.');
            }

            $db = DB::connection();

            // Presensi siswa menempel ke identitas lewat id_siswa. master_siswa +
            // buku_induk + kelas_siswa yang dihapus keras meninggalkan baris
            // absensi yatim: tetap utuh di database, tapi tidak lagi muncul di
            // rekap kelas/periode mana pun — persis kehilangan riwayat yang tidak
            // bisa dipulihkan. Siswa yang berhenti sekolah punya jalur sendiri di
            // atas (PINDAH/KELUAR) yang menyimpan seluruh riwayat absensinya.
            $q = $db->table('presensi_siswa as ps')
                ->select('ps.id_siswa', 'ms.nama', 'ms.nis')
                ->selectRaw('COUNT(ps.id) AS jml')
                ->join('master_siswa as ms', 'ms.id_siswa', '=', 'ps.id_siswa')
                ->whereIn('ps.id_siswa', $idSiswa)
                // nama & nis ikut di GROUP BY: tanpa itu query gagal di server
                // dengan ONLY_FULL_GROUP_BY aktif (default MySQL 5.7/8.0).
                ->groupBy('ps.id_siswa', 'ms.nama', 'ms.nis')
                ->get();
            $berpresensi = array_map(fn ($r) => (array) $r, $q->all());
            if ($berpresensi !== []) {
                $contoh = array_slice(array_map(
                    static fn ($b) => trim(($b['nama'] ?? '').' ('.($b['nis'] ?? '-').'): '.$b['jml'].' absen'),
                    $berpresensi
                ), 0, 3);
                if (count($berpresensi) > 3) {
                    $contoh[] = '+'.(count($berpresensi) - 3).' siswa lain';
                }
                Log::warning('[Datasiswa::delete] hapus '.count($berpresensi).' siswa dengan riwayat presensi ditolak: '.implode(', ', $contoh));

                return $this->respond(false, count($berpresensi).' dari '.count($idSiswa)
                    .' siswa yang dipilih sudah punya riwayat presensi ('.implode('; ', $contoh)
                    .'). Menghapusnya membuat riwayat absensi tahun-tahun sebelumnya tidak lagi muncul di rekap. '
                    .'Gunakan aksi Pindah/Keluar untuk menyimpan riwayatnya, atau hapus riwayat presensinya lebih dulu bila memang data salah input.');
            }

            // Tiga tabel harus hilang bersamaan: sebagian terhapus = baris kelas
            // yatim untuk siswa yang identitasnya sudah tidak ada.
            DB::beginTransaction();
            try {
                $this->masterModel->hapus('master_siswa', $idSiswa, 'id_siswa');
                $this->masterModel->hapus('buku_induk', $idSiswa, 'id_siswa');
                $this->masterModel->hapus('kelas_siswa', $idSiswa, 'id_siswa');

                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('[Datasiswa::delete] '.$e->getMessage());

                return $this->respond(false, 'Gagal menghapus siswa. Data belum berubah.');
            }

            $this->saveAuditLog(5, 'menghapus '.count($idSiswa).' siswa tanpa riwayat presensi');
        }

        return $this->response->json([
            'status' => $status,
            'message' => 'Siswa berhasil '.($aksi == 'hapus' ? 'dihapus' : 'diupdate'),
        ]);
    }

    /**
     * Bulk update page
     */
    public function update(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return redirect()->to('datasiswa')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Update Data Siswa',
            'subjudul' => 'Update Data Siswa',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'tipe' => 'update',
            'kelas' => $this->dropdownModel->getAllKelas($tp->id_tp, $smt->id_smt),
        ];

        return view('master.siswa.update', $data);
    }
}

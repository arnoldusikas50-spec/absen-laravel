<?php

namespace App\Http\Controllers\Concerns;

use App\Libraries\TelegramLink;
use App\Libraries\WhatsAppLink;
use App\Models\UserNotifikasiModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Helper data guru: daftar, detail, simpan, dan hapus.
 */
trait DataguruCrudHelpers
{
    /**
     * Index page
     */
    public function index(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        // Master guru memuat PII: siswa tidak boleh akses daftar guru.
        if ($this->isSiswa()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak.');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $mode = $this->request->query('mode') ?? '1';

        if (! $tp || ! $smt) {
            return redirect()->to('datatahun')->with('error', 'Tahun Pelajaran atau Semester aktif belum ditentukan. Silakan atur terlebih dahulu.');
        }

        // Prepare data kelas [id => nama]
        $rawKelass = $this->masterModel->getAllKelas(($tp->id_tp ?? 0), ($smt->id_smt ?? 0));
        $kelass = [];
        foreach ($rawKelass as $k) {
            $kelass[$k->id_kelas] = $k->nama_kelas;
        }

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Guru',
            'subjudul' => 'Data Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'mode' => $mode == '1' ? '1' : '2',
            'is_admin' => $this->isAdmin(),
            'extras' => $this->dropdownModel->getAllKodeEkskul(),
            'kelass' => $kelass,
        ];

        $mapels = $this->masterModel->getAllMapel();
        $retMapel = [];
        foreach ($mapels as $row) {
            $retMapel[$row->id_mapel] = $row;
        }
        $data['mapels'] = $retMapel;

        $gurus = $this->masterModel->getAllDataGuru(($tp->id_tp ?? 0), ($smt->id_smt ?? 0));
        foreach ($gurus as $guru) {
            $guru->mapel_kelas = $this->maybe_unserialize($guru->mapel_kelas ?? '[]');
            $guru->ekstra_kelas = $this->maybe_unserialize($guru->ekstra_kelas ?? '[]');
        }
        $data['gurus'] = $gurus;

        return view('master.guru.data', $data);
    }

    /**
     * Data for DataTable
     */
    public function data(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        $search = $this->request->query('search')['value'] ?? null;

        $gurus = $this->masterModel->getDataGuru(($tp->id_tp ?? 0), ($smt->id_smt ?? 0), $search);

        return $this->response->json([
            'draw' => $this->request->query('draw'),
            'recordsTotal' => count($gurus),
            'recordsFiltered' => count($gurus),
            'data' => $gurus,
        ]);
    }

    /**
     * Edit Guru Profile
     */
    public function edit(int $id): mixed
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
            return redirect()->to('dataguru')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }
        $guru = $this->masterModel->getGuruById($id, ($tp->id_tp ?? 0), ($smt->id_smt ?? 0));

        if (! $guru) {
            return redirect()->to('dataguru')->with('error', 'Guru tidak ditemukan');
        }

        // Nomor WA notifikasi dibaca dari user_notifikasi (sumber runtime),
        // bukan master_guru yang hanya catatannya.
        $waNumber = '';
        $waVerified = false;
        try {
            $idUser = static::intVal($guru->id_user ?? 0);
            if ($idUser > 0) {
                $waNumber = WhatsAppLink::numberForGuru(static::intVal($guru->id_guru), $idUser);
                $waVerified = $waNumber !== ''
                    && (new UserNotifikasiModel)->getVerifiedWaNumber($idUser) !== '';
            }
        } catch (\Throwable $e) {
            // Blok ini HANYA berjalan di edit() (method GET yang membaca
            // nomor, bukan menyimpannya). Pesannya karena itu soal
            // "membaca", dan variabel yang dirujuk adalah $id — parameter
            // method — bukan $idGuru yang hanya ada di save(). Memakai
            // $idGuru di sini memicu "Undefined variable" dan membuat
            // halaman Edit 500 saat pembacaan gagal.
            Log::error('[Dataguru::edit] gagal membaca nomor WA guru id='.static::intVal($id)
                .': '.$e->getMessage());
        }

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Edit Guru',
            'subjudul' => 'Edit Data Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'id_active' => $id,
            'guru' => $guru,
            'mapel' => $this->masterModel->getAllMapel(),
            'waNumber' => $waNumber,
            'waVerified' => $waVerified,
        ];

        $data['input_profile'] = [
            (object) ['label' => 'Nama Lengkap', 'name' => 'nama_guru', 'value' => $guru->nama_guru, 'icon' => 'bi bi-person', 'type' => 'text'],
            (object) ['label' => 'Email', 'name' => 'email', 'value' => $guru->email, 'icon' => 'bi bi-envelope', 'type' => 'text'],
            (object) ['label' => 'NIP / NUPTK', 'name' => 'nip', 'value' => $guru->nip, 'icon' => 'bi bi-person-badge', 'type' => 'text'],
            (object) ['label' => 'Jenis Kelamin', 'name' => 'jenis_kelamin', 'value' => $guru->jenis_kelamin, 'icon' => 'bi bi-gender-ambiguous', 'type' => 'text'],
            // Basis aturan eligibilitas cuti (PNS/PPPK berbeda hak, lihat
            // CutiKategoriService) dan masa kerja (TMT pengangkatan).
            (object) ['label' => 'Status Pegawai', 'name' => 'status_pegawai', 'value' => $guru->status_pegawai ?? '', 'icon' => 'bi bi-person-vcard', 'type' => 'text'],
            (object) ['label' => 'TMT Pengangkatan', 'name' => 'tmt', 'value' => $guru->tmt ?? '', 'icon' => 'bi bi-calendar-check', 'type' => 'date'],
            (object) ['label' => 'Agama', 'name' => 'agama', 'value' => $guru->agama, 'icon' => 'bi bi-person', 'type' => 'text'],
            (object) ['label' => 'Google API Key', 'name' => 'api_key', 'value' => $guru->api_key ?? '', 'icon' => 'bi bi-key', 'type' => 'text'],
            (object) ['label' => 'ID Telegram', 'name' => 'telegram_id', 'value' => $guru->telegram_id ?? '', 'icon' => 'bi bi-telegram', 'type' => 'text'],
            // Nomor WA notifikasi, bukan no_hp. Keduanya sengaja dipisah:
            // no_hp milik Dapodik dan ditimpa tiap sinkronisasi, sementara
            // ini tujuan kiriman yang tidak boleh berubah diam-diam.
            (object) ['label' => 'No. WhatsApp', 'name' => 'wa_number', 'value' => $waNumber, 'icon' => 'bi bi-whatsapp', 'type' => 'text'],
            // Kartu RFID dan mesin sidik jari — diisi admin, tidak dari Dapodik.
            (object) ['label' => 'Nomor Kartu RFID', 'name' => 'nomor_rfid', 'value' => $guru->nomor_rfid ?? '', 'icon' => 'bi bi-card-id', 'type' => 'text'],
            (object) ['label' => 'UserID Mesin Sidik Jari', 'name' => 'fingerprint_uid', 'value' => $guru->fingerprint_uid ?? '', 'icon' => 'bi bi-fingerprint', 'type' => 'text'],
        ];

        $data['input_alamat'] = [
            (object) ['label' => 'NIK', 'name' => 'no_ktp', 'value' => $guru->no_ktp, 'icon' => 'bi bi-person-badge', 'type' => 'number'],
            (object) ['label' => 'Tempat Lahir', 'name' => 'tempat_lahir', 'value' => $guru->tempat_lahir, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['label' => 'Tgl. Lahir', 'name' => 'tgl_lahir', 'value' => $guru->tgl_lahir, 'icon' => 'bi bi-calendar-date', 'type' => 'text'],
            (object) ['label' => 'Alamat', 'name' => 'alamat_jalan', 'value' => $guru->alamat_jalan, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['label' => 'Kecamatan', 'name' => 'kecamatan', 'value' => $guru->kecamatan, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['label' => 'Kota/Kab.', 'name' => 'kabupaten', 'value' => $guru->kabupaten, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['label' => 'Provinsi', 'name' => 'provinsi', 'value' => $guru->provinsi, 'icon' => 'bi bi-geo-alt', 'type' => 'text'],
            (object) ['label' => 'Kode Pos', 'name' => 'kode_pos', 'value' => $guru->kode_pos, 'icon' => 'bi bi-envelope', 'type' => 'number'],
        ];

        $data['input_dokumen'] = [
            (object) ['label' => 'KTP', 'id' => 'ktp_id', 'name' => 'ktp_id', 'type' => 'file'],
            (object) ['label' => 'KK', 'id' => 'kk_id', 'name' => 'kk_id', 'type' => 'file'],
            (object) ['label' => 'Sertifikat', 'id' => 'sertifikat', 'name' => 'serti[]', 'type' => 'file'],
        ];

        return view('master.guru.edit', $data);
    }

    /**
     * Create Guru
     */
    public function create(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        $nip = $this->request->input('nip');
        $nama_guru = static::strVal($this->request->input('nama_guru'));
        $username = trim(static::strVal($this->request->input('username')));
        $password = static::strVal($this->request->input('password'));

        $rules = [
            'nama_guru' => 'required|string|max:100',
            'username' => 'required|string|min:4|max:30|regex:/^[A-Za-z0-9_.-]+$/|unique:master_guru,username',
            'password' => 'required|string|min:8|max:72',
        ];

        if ($nip) {
            $rules['nip'] = 'numeric|unique:master_guru,nip';
        }

        if (! $this->validate($rules)) {
            return $this->response->json([
                'status' => false,
                'errors' => $this->validation()->getErrors(),
            ]);
        }

        // Username juga harus unik di tabel users (akun admin/guru/siswa lain)
        $dbDup = DB::connection();
        if ($dbDup->table('users')->where('username', $username)->count() > 0) {
            return $this->response->json([
                'status' => false,
                'errors' => ['username' => 'Username sudah dipakai akun lain'],
            ]);
        }

        try {
            $nama = explode(' ', $nama_guru);
            $user = [
                'username' => trim(static::strVal($username)),
                'password' => Hash::make(trim(static::strVal($password))),
                'first_name' => $nama[0],
                'last_name' => count($nama) > 1 ? end($nama) : '',
                'active' => 1,
                // NOT NULL tanpa default pada skema users hasil dump produksi.
                'ip_address' => (string) ($this->request->ip() ?? ''),
                'created_on' => time(),
            ];

            $db = DB::connection();
            $db->beginTransaction();

            $db->table('users')->insert($this->flagWajibGanti($user));
            $id_user = DB::getPdo()->lastInsertId();

            // FIX: Add user to 'guru' group (id=2)
            $db->table('users_groups')->insert([
                'user_id' => $id_user,
                'group_id' => 2, // 2 is typically for Guru
            ]);

            $input = [
                'id_user' => $id_user,
                'nip' => trim(static::strVal($nip ?? '')),
                'nama_guru' => strtoupper(trim(static::strVal($nama_guru))),
                'kode_guru' => mb_substr(trim(static::strVal($this->request->input('kode_guru'))), 0, 30),
                'username' => trim(static::strVal($username)),
                'foto' => null,
                // 'status' => 1 // Removed: column does not exist
            ];

            // ID Telegram opsional saat menambah guru baru.
            $telegramId = '';
            $rawTelegram = trim(static::strVal($this->request->input('telegram_id')));
            if ($rawTelegram !== '' && self::ensureTelegramColumn()) {
                try {
                    $telegramId = TelegramLink::normalizeChatId($rawTelegram);
                } catch (\InvalidArgumentException $e) {
                    DB::rollBack();

                    return $this->response->json(['status' => false, 'message' => $e->getMessage()]);
                }
                if ($telegramId !== '') {
                    $input['telegram_id'] = $telegramId;
                }
            }

            $this->masterModel->create('master_guru', $input);
            $this->saveAuditLog(1, 'Menambah guru: '.$nama_guru); // 1 = ADD

            // Ambil SEBELUM transComplete(): penutup transaksi bisa me-reset
            // insertID, sehingga attachToGuru() di bawah akan menulis ke
            // id_guru = 0 dan diam-diam tidak menempel ke guru mana pun.
            $idGuruBaru = (int) DB::getPdo()->lastInsertId();

            DB::commit();

            // Tautan kanal notifikasi ditulis SESUDAH transaksi selesai.
            //
            // Sebelumnya jalur ini hanya menulis ke master_guru. Padahal
            // NotificationService::notifyUser() membaca user_notifikasi —
            // jadi ID Telegram yang diisi saat menambah guru tidak pernah
            // dipakai untuk kirim apa pun, dan guru itu diam-diam tidak
            // menerima notifikasi personal sama sekali.
            $kanalNote = [];

            if ($telegramId !== '') {
                $r = TelegramLink::attachToGuru($idGuruBaru, static::intVal($id_user), $telegramId);
                if (! $r['ok']) {
                    $kanalNote[] = 'Telegram: '.$r['message'];
                }
            }

            $rawWa = trim(static::strVal($this->request->input('wa_number')));
            if ($rawWa !== '') {
                $dbWa = DB::connection();
                if (Schema::hasColumn('user_notifikasi', 'wa_number')) {
                    $rw = WhatsAppLink::attachToGuru($idGuruBaru, static::intVal($id_user), $rawWa);
                    if (! $rw['ok']) {
                        $kanalNote[] = 'WhatsApp: '.$rw['message'];
                    }
                } else {
                    $kanalNote[] = 'WhatsApp: kolom belum tersedia, jalankan php artisan migrate';
                }
            }

            return $this->response->json([
                'status' => true,
                'kanal' => $kanalNote,
            ]);

        } catch (\Throwable $e) {
            Log::error('[Dataguru::create] '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'message' => 'Gagal menyimpan data guru — periksa log aplikasi.',
            ]);
        }
    }

    public function save(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        if ($id_guru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID guru tidak valid']);
        }

        // Kolom MySQL yang menolak string kosong — harus dikonversi ke NULL.
        // DATE: tmt, tgl_lahir  |  INT: kode_pos
        $dateColumns = ['tmt', 'tgl_lahir'];
        $intColumns = ['kode_pos'];

        // Whitelist field (blokir timpa username/password/id_user/dokumen via POST)
        $raw = $this->request->all();
        $data = [];
        foreach (self::EDITABLE_GURU_FIELDS as $field => $maxLen) {
            if (array_key_exists($field, $raw)) {
                $val = trim(static::strVal($raw[$field]));
                if ($field === 'nama_guru') {
                    $val = strtoupper(static::strVal($val));
                }
                if (mb_strlen(static::strVal($val)) > $maxLen) {
                    return $this->response->json(['status' => false, 'message' => "Field {$field} terlalu panjang (maks {$maxLen} karakter)"]);
                }
                // Konversi string kosong → NULL untuk kolom DATE / INT
                if ($val === '' && (in_array($field, $dateColumns, true) || in_array($field, $intColumns, true))) {
                    $data[$field] = null;
                } else {
                    $data[$field] = $val;
                }
            }
        }
        if (empty($data['nama_guru'])) {
            return $this->response->json(['status' => false, 'message' => 'Nama guru wajib diisi']);
        }
        if (isset($data['email']) && $data['email'] !== '' && ! filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            return $this->response->json(['status' => false, 'message' => 'Format email tidak valid']);
        }

        // Status pegawai: hanya nilai resmi yang boleh (mempengaruhi
        // eligibilitas kategori cuti — CutiKategoriService), kosong = tidak terdata.
        // Pemeriksaan final dilakukan setelah data existing terbaca, agar
        // nilai legacy yang tidak diubah tidak ikut ditolak.
        if (array_key_exists('tmt', $data) && $data['tmt'] !== null) {
            [$thn, $bln, $hri] = array_pad(explode('-', $data['tmt']), 3, '0');
            if (! checkdate(static::intVal($bln), static::intVal($hri), static::intVal($thn))) {
                return $this->response->json(['status' => false, 'message' => 'TMT pengangkatan tidak valid (yyyy-mm-dd)']);
            }
        }
        if (array_key_exists('tgl_lahir', $data) && $data['tgl_lahir'] !== null) {
            [$thn, $bln, $hri] = array_pad(explode('-', $data['tgl_lahir']), 3, '0');
            if (! checkdate(static::intVal($bln), static::intVal($hri), static::intVal($thn))) {
                return $this->response->json(['status' => false, 'message' => 'Tanggal lahir tidak valid (yyyy-mm-dd)']);
            }
        }

        // ID Telegram: validasi format SEBELUM kolom dihapus dari whitelist,
        // supaya kolom yang tidak ada di master_guru tidak ikut ter-write.
        if (array_key_exists('telegram_id', $data)) {
            if (! self::ensureTelegramColumn()) {
                unset($data['telegram_id']);
            } else {
                try {
                    $data['telegram_id'] = TelegramLink::normalizeChatId($data['telegram_id']);
                } catch (\InvalidArgumentException $e) {
                    return $this->response->json(['status' => false, 'message' => $e->getMessage()]);
                }
            }
        }

        // Nomor WhatsApp notifikasi. Ditulis lewat WhatsAppLink supaya
        // normalisasi dan penanganan verifikasinya sama dengan jalur yang dipakai
        // guru sendiri — bukan UPDATE mentah yang bisa melewati validasi.
        $waRaw = null;
        $waSent = array_key_exists('wa_number', $raw);
        if ($waSent) {
            $waRaw = static::strVal($raw['wa_number'] ?? '');
        }

        // Get existing guru data to retrieve id_user and existing documents
        $existingGuru = $this->masterModel->getGuruById($id_guru);
        if (! $existingGuru) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }

        // Status pegawai nilainya divalidasi di sini (data existing sudah
        // terbaca): nilai di luar daftar resmi HANYA boleh bila NOMINALNYA
        // sama dengan yang lama — form edit tidak ditolak total dan tidak
        // ada data legacy yang diam-diam berubah.
        if (array_key_exists('status_pegawai', $data) && $data['status_pegawai'] !== '') {
            $lama = trim(static::strVal($existingGuru->status_pegawai ?? ''));
            $tetap = ($data['status_pegawai'] === $lama);
            if ($tetap || in_array($data['status_pegawai'], self::STATUS_PEGAWAI_OPSI, true)) {
                // ok
            } else {
                return $this->response->json(['status' => false, 'message' => 'Status pegawai tidak valid']);
            }
        }

        if ($existingGuru->id_user) {
            $id_user = $existingGuru->id_user;
            $dokumen = json_decode($existingGuru->dokumen ?? '{}', true);
            if (! is_array($dokumen)) {
                $dokumen = [];
            }
            $docPathRel = 'uploads/users/'.$id_user.'/documents/';
            // Fisik: disk private. Path logis di database tetap format lama
            // agar file lama (public) dan baru (private) sama-sama terbaca
            // lewat BaseController::resolveDokumenGuruPath().
            $docDirPrivate = 'documents/users/'.$id_user;

            // Validasi dokumen memakai MIME asli (finfo), bukan ekstensi dari
            // klien. Ekstensi file simpan juga diturunkan dari MIME: hashName()
            // mengikuti MIME sehingga file "ktp.jpg" berisi kode PHP bisa
            // tersimpan sebagai .php di webroot.
            $allowedDocMime = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'application/pdf' => 'pdf',
            ];
            $docExt = function ($file) use ($allowedDocMime): ?string {
                if (! $file || ! $file->isValid() || $file->getSize() > 2 * 1024 * 1024) {
                    return null;
                }

                return $allowedDocMime[(string) $file->getMimeType()] ?? null;
            };

            // Upload KTP
            $fileKtp = $this->request->file('ktp_id');
            $extKtp = $docExt($fileKtp);
            if ($extKtp !== null) {
                $newName = 'ktp_'.Str::random(40).'.'.$extKtp;
                if (Storage::disk('private')->putFileAs($docDirPrivate, $fileKtp, $newName) !== false) {
                    $dokumen['ktp'] = $docPathRel.$newName;
                }
            }

            // Upload KK
            $fileKk = $this->request->file('kk_id');
            $extKk = $docExt($fileKk);
            if ($extKk !== null) {
                $newName = 'kk_'.Str::random(40).'.'.$extKk;
                if (Storage::disk('private')->putFileAs($docDirPrivate, $fileKk, $newName) !== false) {
                    $dokumen['kk'] = $docPathRel.$newName;
                }
            }

            // Upload Sertifikat (Multiple)
            if ($filesSerti = $this->request->allFiles()) {
                if (isset($filesSerti['serti'])) {
                    $sertiFiles = $filesSerti['serti'];
                    if (! is_array($sertiFiles)) {
                        $sertiFiles = [$sertiFiles];
                    }
                    $sertiPaths = $dokumen['sertifikat'] ?? [];
                    if (! is_array($sertiPaths)) {
                        $sertiPaths = [];
                    } // Safety check

                    foreach ($sertiFiles as $file) {
                        $extSerti = $docExt($file);
                        if ($extSerti !== null) {
                            $newName = 'sert_'.Str::random(40).'.'.$extSerti;
                            if (Storage::disk('private')->putFileAs($docDirPrivate, $file, $newName) !== false) {
                                $sertiPaths[] = $docPathRel.$newName;
                            }
                        }
                    }
                    $dokumen['sertifikat'] = $sertiPaths;
                }
            }

            $data['dokumen'] = json_encode($dokumen);
        }

        $success = $this->updateMasterData('master_guru', $data, 'id_guru', $id_guru);
        if ($success) {
            // SYNC TO USERS TABLE
            if ($existingGuru->id_user) {
                $userUpdate = [];
                // Map fields from guru form to users table
                if (isset($data['email'])) {
                    $userUpdate['email'] = $data['email'];
                }

                $nama = trim(static::strVal($data['nama_guru']));
                $parts = explode(' ', $nama, 2);
                $userUpdate['first_name'] = $parts[0];
                $userUpdate['last_name'] = isset($parts[1]) ? $parts[1] : '';

                $db = DB::connection();
                $db->table('users')->where('id', $existingGuru->id_user)->update($userUpdate);
            }

            $this->saveAuditLog(2, 'Mengedit profile guru ID: '.$id_guru); // 2 = EDIT
        }

        // Kanal notifikasi hanya disentuh kalau BENAR-BENAR berubah.
        //
        // Form selalu mengirim telegram_id (kosong saat kolomnya
        // dikosongkan), jadi tanpa perbandingan di bawah, cabang "lepas"
        // berjalan di setiap penyimpanan — bahkan saat admin cuma mengubah
        // email. Akibatnya muncul pesan "Tautan Telegram dilepas" padahal
        // tidak ada yang dilepas.
        $notifChanged = [];

        if ($success && array_key_exists('telegram_id', $data)) {
            $idUser = static::intVal($existingGuru->id_user ?? 0);
            $chatId = static::strVal($data['telegram_id']);
            $lama = trim(static::strVal($existingGuru->telegram_id ?? ''));

            if ($chatId === $lama) {
                // Tidak berubah — diamkan, jangan laporkan apa pun.
                $notifChanged = [];
            } elseif ($chatId === '') {
                $ok = TelegramLink::detachFromGuru($id_guru, $idUser);
                $notifChanged[] = $ok
                    ? 'Tautan Telegram dilepas.'
                    : 'Gagal melepas tautan Telegram — coba simpan lagi.';
            } elseif ($idUser > 0) {
                $r = TelegramLink::attachToGuru($id_guru, $idUser, $chatId);
                $notifChanged[] = $r['ok'] ? $r['message'] : 'ID Telegram tersimpan, tetapi tautan personal gagal: '.$r['message'];
            } else {
                $notifChanged[] = 'ID Telegram tersimpan di profil guru, tetapi akun login belum tertaut sehingga notifikasi personal belum aktif.';
            }

            // Nomor WhatsApp notifikasi — hanya dilapor bila benar-benar berubah.
            if ($waSent) {
                $idUser = static::intVal($existingGuru->id_user ?? 0);
                $lama = WhatsAppLink::numberForGuru($id_guru, $idUser);
                $ditolak = false;

                try {
                    $baru = WhatsAppLink::normalizeNumber(static::strVal($waRaw));
                } catch (\InvalidArgumentException $e) {
                    $baru = null;
                    $ditolak = true;
                    $notifChanged[] = 'Nomor WhatsApp ditolak: '.$e->getMessage();
                }

                if (! $ditolak && $baru === $lama) {
                    // Tidak berubah — tidak ada yang perlu dilaporkan.
                } elseif (! $ditolak) {
                    $db = DB::connection();

                    if ($idUser <= 0) {
                        $notifChanged[] = 'Nomor WhatsApp tidak bisa ditautkan: akun login guru belum tertaut ke master_guru.';
                    } elseif (! Schema::hasColumn('user_notifikasi', 'wa_number')) {
                        $notifChanged[] = 'Kolom WhatsApp belum tersedia, jalankan: php artisan migrate';
                    } else {
                        $r = WhatsAppLink::attachToGuru($id_guru, $idUser, static::strVal($waRaw));
                        $notifChanged[] = $r['ok'] ? $r['message'] : 'Nomor WhatsApp gagal disimpan: '.$r['message'];
                    }
                }
            }
        }

        // method save() ditutup di bawah; blok di atas adalah_if ($success && $waSent)
        return $this->response->json([
            'status' => $success,
            // Daftar kanal yang benar-benar berubah. Kosong = tidak ada
            // yang perlu disebutkan, dan UI cukup menampilkan pesan umum.
            'notif' => $notifChanged,
        ]);
    }

    /**
     * Lazy migration kolom master_guru.telegram_id (idempotent).
     * Mengembalikan false bila tabel/Forge tidak tersedia.
     */
    private static function ensureTelegramColumn(): bool
    {
        // Skema (termasuk kolom telegram_id) dikelola migrasi.
        try {
            return Schema::hasTable('master_guru') && Schema::hasColumn('master_guru', 'telegram_id');
        } catch (\Throwable $e) {
            Log::error('[Dataguru::ensureTelegramColumn] '.$e->getMessage());

            return false;
        }
    }

    /**
     * Hapus guru biasa. Ditolak bila masih memiliki data terkait agar admin
     * memakai halaman detail (hapus permanen dengan konfirmasi).
     */
    public function delete(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->statusCode(403)
                ->json(['status' => false, 'message' => 'Akses ditolak.']);
        }

        $id = static::intVal($this->request->input('id_guru'));
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak dipilih.']);
        }

        $guru = $this->masterModel->getGuruById($id);
        if ($guru === null) {
            return $this->response->json(['status' => false, 'message' => 'Data guru tidak ditemukan.']);
        }

        if (static::intVal($guru->id_user ?? 0) > 0 && static::intVal($guru->id_user) === (int) $this->getUserId()) {
            return $this->response->json([
                'status' => false,
                'message' => 'Data guru ini tertaut dengan akun yang sedang Anda gunakan dan tidak dapat dihapus.',
            ]);
        }

        $linked = $this->guruLinkedCounts($id);
        $total = array_sum($linked);

        if ($total > 0) {
            return $this->response->json([
                'status' => false,
                'count' => $total,
                'breakdown' => $linked,
                'message' => 'Guru masih memiliki '.$total.' data terkait (jabatan, materi, jurnal, forum, atau penunjukan wali kelas). Buka halaman detail guru untuk menghapus permanen.',
            ]);
        }

        if (! $this->masterModel->deleteGuruLinked($id)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Gagal menghapus guru. Silakan coba lagi.',
            ]);
        }

        $this->saveAuditLog(3, 'Menghapus guru ID: '.$id);

        return $this->response->json([
            'status' => true,
            'message' => 'Data guru berhasil dihapus.',
        ]);
    }

    /**
     * Hapus permanen dari halaman detail (beserta seluruh relasinya).
     * Wajib konfirmasi nama guru di sisi UI; server tetap memvalidasi.
     */
    public function forcedelete(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->statusCode(403)
                ->json(['status' => false, 'message' => 'Akses ditolak.']);
        }

        $id = static::intVal($this->request->input('id_guru'));
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak dipilih.']);
        }

        $guru = $this->masterModel->getGuruById($id);
        if ($guru === null) {
            return $this->response->json(['status' => false, 'message' => 'Data guru tidak ditemukan.']);
        }

        if (static::intVal($guru->id_user ?? 0) > 0 && static::intVal($guru->id_user) === (int) $this->getUserId()) {
            return $this->response->json([
                'status' => false,
                'message' => 'Data guru ini tertaut dengan akun yang sedang Anda gunakan dan tidak dapat dihapus.',
            ]);
        }

        $konfirmasi = trim(static::strVal($this->request->input('confirm_nama')));
        if ($konfirmasi === '' || $konfirmasi !== trim(static::strVal($guru->nama_guru))) {
            return $this->response->json([
                'status' => false,
                'message' => 'Konfirmasi nama guru tidak cocok. Ketik nama guru dengan tepat untuk melanjutkan.',
            ]);
        }

        if (! $this->masterModel->deleteGuruLinked($id)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Gagal menghapus guru. Periksa log aplikasi lalu coba lagi.',
            ]);
        }

        $this->saveAuditLog(3, 'Menghapus permanen guru ID: '.$id.' ('.$guru->nama_guru.')');

        return $this->response->json([
            'status' => true,
            'message' => 'Data guru berhasil dihapus permanen.',
        ]);
    }

    /**
     * Rekap data yang akan ikut terhapus/dilepas saat guru dihapus.
     *
     * @return array<string,int>
     */
    private function guruLinkedCounts(int $idGuru): array
    {
        $db = DB::connection();

        $count = static function (string $table, string $field) use ($db, $idGuru): int {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $field)) {
                return 0;
            }

            return (int) $db->table($table)->where($field, $idGuru)->count();
        };

        return [
            'jabatan' => $count('jabatan_guru', 'id_guru'),
            'materi' => $count('kelas_materi', 'id_guru'),
            'catatan' => $count('kelas_catatan_mapel', 'id_guru'),
            'jurnal' => $count('guru_jurnal', 'id_guru'),
            'post' => $count('post', 'dari'),
            'komentar' => $count('post_comments', 'dari') + $count('post_reply', 'dari'),
            'wali_kelas' => $count('master_kelas', 'guru_id'),
        ];
    }

    /**
     * Teacher detail page (profil, riwayat penugasan, statistik, hapus).
     */
    public function detail(int $id_guru): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        // Sama seperti daftar guru: siswa tidak boleh melihat data guru.
        if ($this->isSiswa()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak.');
        }
        $canManage = $this->isAdmin();

        $id_guru = static::intVal($id_guru);
        if ($id_guru <= 0) {
            return redirect()->to('dataguru')->with('error', 'ID guru tidak valid');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return redirect()->to('dataguru')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $guru = $this->masterModel->getGuruById($id_guru);
        if ($guru === null) {
            return redirect()->to('dataguru')->with('error', 'Data guru tidak ditemukan');
        }

        $db = DB::connection();

        $akun = null;
        if (! empty($guru->id_user)) {
            $akun = $db->table('users')
                ->select('id', 'username', 'email', 'active', 'last_login')
                ->where('id', static::intVal($guru->id_user))
                ->first();
        }

        $normalizeList = static function ($value): array {
            if ($value instanceof \stdClass) {
                $value = [$value];
            }
            if (! is_array($value)) {
                return [];
            }

            return array_values(array_map(static function ($item): \stdClass {
                if (is_array($item)) {
                    return (object) $item;
                }

                return $item instanceof \stdClass ? $item : (object) [];
            }, $value));
        };

        $mapelNames = [];
        foreach ($this->masterModel->getAllMapel() as $mapel) {
            $mapelNames[static::intVal($mapel->id_mapel)] = $mapel->nama_mapel;
        }
        $ekstraNames = $this->dropdownModel->getAllEkskul();

        $jabatan = [];
        $kelasIds = [];
        $jabatanAktif = null;

        foreach ($this->masterModel->getDetailJabatanGuru($id_guru) as $row) {
            $row->mapel_kelas = $normalizeList($this->maybe_unserialize($row->mapel_kelas ?? '[]'));
            $row->ekstra_kelas = $normalizeList($this->maybe_unserialize($row->ekstra_kelas ?? '[]'));

            foreach ($row->mapel_kelas as $mapel) {
                if (empty($mapel->nama_mapel) && ! empty($mapel->id_mapel) && isset($mapelNames[static::intVal($mapel->id_mapel)])) {
                    $mapel->nama_mapel = $mapelNames[static::intVal($mapel->id_mapel)];
                }
                foreach (($mapel->kelas_mapel ?? []) as $kelas) {
                    $kelasId = (int) ($kelas->id_kelas ?? $kelas->kelas ?? 0);
                    if ($kelasId > 0) {
                        $kelasIds[$kelasId] = true;
                    }
                }
            }

            foreach ($row->ekstra_kelas as $ekstra) {
                if (empty($ekstra->nama_ekstra) && ! empty($ekstra->id_ekstra) && isset($ekstraNames[static::intVal($ekstra->id_ekstra)])) {
                    $ekstra->nama_ekstra = $ekstraNames[static::intVal($ekstra->id_ekstra)];
                }
                foreach (($ekstra->kelas_ekstra ?? []) as $kelas) {
                    $kelasId = (int) ($kelas->id_kelas ?? $kelas->kelas ?? 0);
                    if ($kelasId > 0) {
                        $kelasIds[$kelasId] = true;
                    }
                }
            }

            if (! empty($row->id_kelas)) {
                $kelasIds[static::intVal($row->id_kelas)] = true;
            }

            if ($jabatanAktif === null
                && static::intVal($row->id_tp) === static::intVal($tp->id_tp ?? 0)
                && static::intVal($row->id_smt) === static::intVal($smt->id_smt ?? 0)) {
                $jabatanAktif = $row;
            }

            $jabatan[] = $row;
        }

        $kelasMap = [];
        if ($kelasIds) {
            foreach ($db->table('master_kelas')
                ->select('id_kelas', 'nama_kelas')
                ->whereIn('id_kelas', array_keys($kelasIds))
                ->get() as $kelas) {
                $kelasMap[static::intVal($kelas->id_kelas)] = $kelas->nama_kelas;
            }
        }

        $linked = $this->guruLinkedCounts($id_guru);

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Detail Guru',
            'subjudul' => 'Detail Informasi Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'id_guru' => $id_guru,
            'can_manage' => $canManage,
            'guru' => $guru,
            'akun' => $akun,
            'jabatan' => $jabatan,
            'jabatan_aktif' => $jabatanAktif,
            'kelas_map' => $kelasMap,
            'linked' => $linked,
            'total_linked' => array_sum($linked),
        ];

        return view('master.guru.detail', $data);
    }
}

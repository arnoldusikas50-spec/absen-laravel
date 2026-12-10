<?php

namespace App\Http\Controllers;

use App\Libraries\TelegramLink;
use App\Libraries\WhatsAppLink;
use App\Models\DashboardModel;
use App\Models\DropdownModel;
use App\Models\ElearningModel;
use App\Models\JabatanGuruModel;
use App\Models\LogModel;
use App\Models\MasterModel;
use App\Models\UserNotifikasiModel;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Comprehensive teacher management
 */
class DataguruController extends BaseController
{
    protected MasterModel $masterModel;

    protected DashboardModel $dashboardModel;

    protected DropdownModel $dropdownModel;

    protected JabatanGuruModel $jabatanModel;

    protected LogModel $logModel;

    public function __construct()
    {
        parent::__construct();
        $this->masterModel = new MasterModel;
        $this->dashboardModel = new DashboardModel;
        $this->dropdownModel = new DropdownModel;
        $this->jabatanModel = new JabatanGuruModel;
        $this->logModel = new LogModel;
    }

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

    /**
     * Save Guru Profile Update
     */
    /**
     * Kolom master_guru yang boleh diubah via form edit (anti mass-assignment).
     */
    private const EDITABLE_GURU_FIELDS = [
        'nama_guru' => 100, 'email' => 100, 'nip' => 30, 'jenis_kelamin' => 2,
        // Basis eligibilitas kategori cuti + masa kerja (CutiKategoriService
        // membaca status_pegawai & tmt). Dapodik sync hanya menimpa bila
        // nilai sumbernya tidak kosong, jadi pengisian manual tetap berguna.
        'status_pegawai' => 50, 'tmt' => 10,
        // no_hp sengaja TIDAK ada di sini. Kolom itu milik Dapodik dan
        // ditimpa setiap sinkronisasi, jadi mengeditnya dari form hanya
        // memberi ilusi perubahan — lalu hilang saat sync berikutnya.
        // Nomor notifikasi WhatsApp ditangani terpisah lewat wa_number.
        'agama' => 30, 'api_key' => 100, 'no_ktp' => 20,
        'tempat_lahir' => 50, 'tgl_lahir' => 10, 'alamat_jalan' => 255,
        'kecamatan' => 50, 'kabupaten' => 50, 'provinsi' => 50, 'kode_pos' => 10,
        'telegram_id' => 50,
        // UID kartu RFID (dicetak pada kartu fisik, diisi manual admin).
        'nomor_rfid' => 64,
        // UserID mesin sidik jari (GEISA GX330), diisi manual admin.
        'fingerprint_uid' => 64,
    ];

    /** Nilai resmi status kepegawaian yang boleh tersimpan. */
    private const STATUS_PEGAWAI_OPSI = [
        'PNS', 'CPNS', 'PPPK', 'Guru Honor Sekolah', 'Tenaga Honor Sekolah',
    ];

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
        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_guru')) {
                return false;
            }
            if (Schema::hasColumn('master_guru', 'telegram_id')) {
                return true;
            }
            (new SchemaForge)->addColumn('master_guru', [
                'telegram_id' => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            ]);

            return true;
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

    /**
     * Import setup
     */
    public function add(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Guru',
            'subjudul' => 'Tambah Data Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
        ];

        return view('master.guru.add', $data);
    }

    /**
     * Process Excel Import (kolom: 1=No, 2=Nama, 3=NIP, 4=Kode Guru, 5=Username, 6=Password)
     * Validasi per baris + cek duplikat (dalam file & database) + insert grup guru + transaksi.
     */
    public function do_import(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        $input = $this->request->input('guru');
        if (empty($input) || ! is_array($input)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data untuk diimport']);
        }
        if (count($input) > 1000) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 1000 baris per import']);
        }

        $db = DB::connection();

        // Snapshot existing untuk cek duplikat (sekali query, bukan per baris)
        $usedUsernames = [];
        foreach ($db->table('users')->select('username')->get() as $u) {
            $usedUsernames[strtolower(trim(static::strVal($u->username)))] = 'users';
        }
        foreach ($db->table('master_guru')->select('username')->get() as $g) {
            $un = strtolower(trim(static::strVal($g->username ?? '')));
            if ($un !== '') {
                $usedUsernames[$un] = 'master_guru';
            }
        }
        $usedNips = [];
        foreach ($db->table('master_guru')->select('nip')->get() as $g) {
            $nip = trim(static::strVal($g->nip ?? ''));
            if ($nip !== '') {
                $usedNips[$nip] = true;
            }
        }

        $valid = [];
        $errors = [];
        $seenUser = [];
        $seenNip = [];
        $rowNo = 0;

        foreach ($input as $guru) {
            $rowNo++;
            if (! is_array($guru)) {
                continue;
            }
            $nama_guru = trim(static::strVal($guru['2'] ?? ''));
            $nip = trim(static::strVal($guru['3'] ?? ''));
            $kode = trim(static::strVal($guru['4'] ?? ''));
            $username = trim(static::strVal($guru['5'] ?? ''));
            $password = trim(static::strVal($guru['6'] ?? ''));

            // Lewati baris kosong total
            if ($nama_guru === '' && $username === '' && $password === '' && $nip === '' && $kode === '') {
                continue;
            }
            $label = $nama_guru !== '' ? "Baris {$rowNo} ({$nama_guru})" : "Baris {$rowNo}";

            if ($nama_guru === '') {
                $errors[] = "{$label}: nama wajib diisi";

                continue;
            }
            if (strlen(static::strVal($username)) < 4 || strlen(static::strVal($username)) > 30 || ! preg_match('/^[A-Za-z0-9_.-]+$/', $username)) {
                $errors[] = "{$label}: username 4–30 karakter (huruf/angka/titik/strip/underscore)";

                continue;
            }
            $lowUser = strtolower(static::strVal($username));
            if (isset($seenUser[$lowUser])) {
                $errors[] = "{$label}: username ganda dalam file (baris {$seenUser[$lowUser]})";

                continue;
            }
            if (isset($usedUsernames[$lowUser])) {
                $errors[] = "{$label}: username sudah dipakai";

                continue;
            }
            if ($password === '') {
                $password = '123456'; // default bila kosong
            } elseif (strlen(static::strVal($password)) < 5) {
                $errors[] = "{$label}: password minimal 5 karakter";

                continue;
            }
            if ($nip !== '') {
                if (! ctype_digit($nip)) {
                    $errors[] = "{$label}: NIP harus angka";

                    continue;
                }
                if (isset($seenNip[$nip]) || isset($usedNips[$nip])) {
                    $errors[] = "{$label}: NIP sudah terdaftar";

                    continue;
                }
            }

            $seenUser[$lowUser] = $rowNo;
            if ($nip !== '') {
                $seenNip[$nip] = $rowNo;
            }
            $valid[] = [
                'nama_guru' => strtoupper(mb_substr($nama_guru, 0, 100)),
                'nip' => $nip,
                'kode_guru' => mb_substr($kode, 0, 30),
                'username' => $username,
                'password' => $password,
            ];
        }

        if (empty($valid)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada baris valid untuk diimport',
                'imported' => 0,
                'skipped' => count($errors),
                'errors' => array_slice($errors, 0, 50),
            ]);
        }

        $imported = 0;
        DB::beginTransaction();
        try {
            foreach ($valid as $v) {
                $namaArr = preg_split('/\s+/', $v['nama_guru'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $db->table('users')->insert($this->flagWajibGanti([
                    'username' => $v['username'],
                    'password' => Hash::make($v['password']),
                    'first_name' => $namaArr[0] ?? $v['username'],
                    'last_name' => count($namaArr) > 1 ? end($namaArr) : '',
                    'active' => 1,
                    'ip_address' => (string) ($this->request->ip() ?? ''),
                    'created_on' => time(),
                ]));
                $id_user = DB::getPdo()->lastInsertId();
                // Wajib: masukkan ke grup guru (id=2) agar bisa login sebagai guru
                $db->table('users_groups')->insert(['user_id' => $id_user, 'group_id' => 2]);
                $db->table('master_guru')->insert([
                    'id_user' => $id_user,
                    'nama_guru' => $v['nama_guru'],
                    'nip' => $v['nip'],
                    'kode_guru' => $v['kode_guru'],
                    'username' => $v['username'],
                    'foto' => null,
                ]);
                $imported++;
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[Dataguru::do_import] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan ke database — periksa log aplikasi.']);
        }

        try {
            $this->saveAuditLog(1, 'Mengimpor data guru sebanyak: '.$imported);
        } catch (\Throwable $e) {
        }

        return $this->response->json([
            'status' => true,
            'message' => "Berhasil mengimport {$imported} guru".($errors ? ' ('.count($errors).' baris dilewati)' : ''),
            'total' => $imported,
            'imported' => $imported,
            'skipped' => count($errors),
            'errors' => array_slice($errors, 0, 50),
        ]);
    }

    /**
     * Unduh format import guru (CSV kompatibel Excel, dibuka & disimpan
     * sebagai .xlsx bila perlu). Kolom: No | Nama | NIP | Kode Guru | Username | Password
     */
    public function downloadFormat(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $rows = [
            ['No', 'Nama', 'NIP', 'Kode Guru', 'Username', 'Password'],
            ['1', 'Contoh Nama Guru, S.Pd', '199001012015031001', 'GR001', 'contoh.guru', '123456'],
            ['2', '', '', '', '', ''],
        ];

        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new \RuntimeException('Gagal membuat stream CSV sementara');
        }
        // BOM agar Excel Windows membaca UTF-8 dengan benar
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($out, $r, ';');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $this->response
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="format_guru.csv"')
            ->body($csv);
    }

    /**
     * Job assignment page
     */
    public function editJabatan(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return redirect()->to('dataguru')->with('error', 'ID guru tidak valid');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return redirect()->to('dataguru')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }
        $guru = $this->masterModel->getJabatanGuru($id, ($tp->id_tp ?? 0), ($smt->id_smt ?? 0));

        if (! $guru) {
            // Fallback if not found in jabatan_guru, get from master_guru
            $guruRaw = $this->masterModel->getGuruById($id);
            if (! $guruRaw) {
                return redirect()->to('dataguru')->with('error', 'Guru tidak ditemukan');
            }
            $guru = (object) [
                'id_guru' => $id,
                'nama_guru' => $guruRaw->nama_guru,
                'mapel_kelas' => '[]',
                'ekstra_kelas' => '[]',
                'id_level' => null,
                'id_kelas' => null,
            ];
        }

        $guru->mapel_kelas = $this->maybe_unserialize($guru->mapel_kelas ?? '[]');
        if (! is_array($guru->mapel_kelas)) {
            $guru->mapel_kelas = [];
        }
        $guru->ekstra_kelas = $this->maybe_unserialize($guru->ekstra_kelas ?? '[]');
        if (! is_array($guru->ekstra_kelas)) {
            $guru->ekstra_kelas = [];
        }

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Jabatan Guru',
            'subjudul' => 'Edit Jabatan Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'guru' => $guru,
            'kelass' => $this->dropdownModel->getAllKelas(($tp->id_tp ?? 0), ($smt->id_smt ?? 0)),
            'mapels' => $this->dropdownModel->getAllMapel(),
            'levels' => $this->dropdownModel->getAllLevelGuru(),
            'ekskul' => $this->dropdownModel->getAllEkskul(),
        ];

        return view('master.guru.editmapel', $data);
    }

    /**
     * Save job assignment
     */
    public function saveJabatan(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $id_level = trim(static::strVal($this->request->input('level') ?? ''));
        $kelas_wali = static::intVal($this->request->input('kelas_wali') ?? 0);

        if ($id_guru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID guru tidak valid']);
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $db = DB::connection();

        // Guru harus ada
        if (! $db->table('master_guru')->where('id_guru', $id_guru)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }

        // Level jabatan harus terdaftar (boleh kosong = tanpa jabatan)
        if ($id_level !== '') {
            $levelOk = $db->table('level_guru')->where('id_level', $id_level)->count() > 0;
            if (! $levelOk) {
                return $this->response->json(['status' => false, 'message' => 'Jabatan tidak valid']);
            }
        }

        // Peta validasi: mapel/ekstra/kelas yang sah pada TP/SMT aktif
        $validMapel = [];
        foreach ($db->table('master_mapel')->select('id_mapel', 'nama_mapel')->where('status', '1')->get() as $m) {
            $validMapel[static::intVal($m->id_mapel)] = $m->nama_mapel;
        }
        $validEkstra = [];
        if (Schema::hasTable('master_ekstra')) {
            foreach ($db->table('master_ekstra')->select('id_ekstra', 'nama_ekstra')->get() as $e) {
                $validEkstra[static::intVal($e->id_ekstra)] = $e->nama_ekstra;
            }
        }
        $validKelas = [];
        foreach ($db->table('master_kelas')->select('id_kelas')->where('id_tp', ($tp->id_tp ?? 0))->where('id_smt', ($smt->id_smt ?? 0))->get() as $k) {
            $validKelas[static::intVal($k->id_kelas)] = true;
        }

        // Wali kelas harus kelas valid pada TP/SMT aktif
        if ($kelas_wali > 0 && ! isset($validKelas[$kelas_wali])) {
            return $this->response->json(['status' => false, 'message' => 'Kelas wali tidak valid pada TP/SMT aktif']);
        }
        // Hanya level 4 (Wali Kelas) yang boleh punya kelas wali
        if ($id_level !== '4') {
            $kelas_wali = 0;
        }

        $mapels = [];
        $postedMapels = $this->request->input('mapel');
        if (is_array($postedMapels)) {
            $seenMapel = [];
            foreach ($postedMapels as $mapelId) {
                $mapelId = static::intVal($mapelId);
                if (! isset($validMapel[$mapelId])) {
                    continue;
                } // tolak mapel ngawur
                if (isset($seenMapel[$mapelId])) {
                    continue;
                }
                $seenMapel[$mapelId] = true;

                $kelasmapel = $this->request->input('kelasmapel'.$mapelId);

                if (is_array($kelasmapel) && $kelasmapel) {
                    $selectedKelas = [];
                    foreach ($kelasmapel as $kls) {
                        $kls = static::intVal($kls);
                        if (isset($validKelas[$kls])) {
                            $selectedKelas[$kls] = ['kelas' => $kls];
                        }
                    }
                    if ($selectedKelas) {
                        $mapels[] = [
                            'id_mapel' => $mapelId,
                            'nama_mapel' => $validMapel[$mapelId], // nama otoritatif dari master
                            'kelas_mapel' => array_values($selectedKelas),
                        ];
                    }
                }
            }
        }

        $ekstras = [];
        $postedEkstras = $this->request->input('ekstra');
        if (is_array($postedEkstras)) {
            foreach ($postedEkstras as $exId) {
                $exId = static::intVal($exId);
                if (! isset($validEkstra[$exId])) {
                    continue;
                }
                $kelasekstra = $this->request->input('kelasekstra'.$exId);
                if (is_array($kelasekstra) && $kelasekstra) {
                    $selectedKelas = [];
                    foreach ($kelasekstra as $kls) {
                        $kls = static::intVal($kls);
                        if (isset($validKelas[$kls])) {
                            $selectedKelas[] = ['kelas' => $kls];
                        }
                    }
                    if ($selectedKelas) {
                        $ekstras[] = [
                            'id_ekstra' => $exId,
                            'nama_ekstra' => $validEkstra[$exId],
                            'kelas_ekstra' => $selectedKelas,
                        ];
                    }
                }
            }
        }

        // Relasi guru-mapel dijaga tetap sinkron dengan jadwal: pasangan
        // kelas:mapel yang masih punya slot tidak boleh dilepas begitu saja,
        // karena slot akan kehilangan guru pengajar dan hilang dari quick-pick.
        $existingRow = $this->jabatanModel->findForGuru($id_guru, static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0));

        $assignmentModel = new ElearningModel;
        $oldPairs = [];
        if ($existingRow) {
            foreach ($assignmentModel->decodeMapelKelasAssignments($existingRow->mapel_kelas) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $oldMapelId = static::intVal($item['id_mapel'] ?? 0);
                if ($oldMapelId <= 0) {
                    continue;
                }

                foreach ((is_array($item['kelas_mapel'] ?? null) ? $item['kelas_mapel'] : []) as $km) {
                    $oldKelasId = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($oldKelasId > 0) {
                        $oldPairs[$oldKelasId.':'.$oldMapelId] = ['kelas' => $oldKelasId, 'mapel' => $oldMapelId];
                    }
                }
            }
        }

        $newPairs = [];
        foreach ($mapels as $m) {
            foreach ($m['kelas_mapel'] as $km) {
                $newPairs[$km['kelas'].':'.$m['id_mapel']] = ['kelas' => static::intVal($km['kelas']), 'mapel' => static::intVal($m['id_mapel'])];
            }
        }

        $removedPairs = array_diff_key($oldPairs, $newPairs);
        if ($removedPairs) {
            // Pasangan yang masih dipegang guru lain (data ganda lama) tetap
            // aman dilepas karena slot jadwal masih punya pengajar.
            $coveredElsewhere = [];
            foreach ($db->table('jabatan_guru')->select('mapel_kelas')
                ->where('id_tp', ($tp->id_tp ?? 0))
                ->where('id_smt', ($smt->id_smt ?? 0))
                ->where('id_guru', '!=', $id_guru)
                ->get() as $other) {
                foreach ($assignmentModel->decodeMapelKelasAssignments($other->mapel_kelas) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $otherMapelId = static::intVal($item['id_mapel'] ?? 0);
                    if ($otherMapelId <= 0) {
                        continue;
                    }
                    foreach ((is_array($item['kelas_mapel'] ?? null) ? $item['kelas_mapel'] : []) as $km) {
                        $otherKelasId = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                        $otherKey = $otherKelasId.':'.$otherMapelId;
                        if (isset($removedPairs[$otherKey])) {
                            $coveredElsewhere[$otherKey] = true;
                        }
                    }
                }
            }

            $scheduledRows = $db->table('kelas_jadwal_mapel')
                ->select('id_kelas', 'id_mapel')
                ->where('id_tp', ($tp->id_tp ?? 0))
                ->where('id_smt', ($smt->id_smt ?? 0))
                ->where('id_mapel', '>', 0)
                ->whereIn('id_kelas', array_unique(array_column($removedPairs, 'kelas')))
                ->whereIn('id_mapel', array_unique(array_column($removedPairs, 'mapel')))
                ->get();

            $blocked = [];
            foreach ($scheduledRows as $s) {
                $key = static::intVal($s->id_kelas).':'.static::intVal($s->id_mapel);
                if (isset($removedPairs[$key]) && ! isset($coveredElsewhere[$key])) {
                    $blocked[$key] = $removedPairs[$key];
                }
            }

            if ($blocked) {
                $kelasNames = [];
                foreach ($db->table('master_kelas')->select('id_kelas', 'nama_kelas')
                    ->whereIn('id_kelas', array_unique(array_column($blocked, 'kelas')))
                    ->get() as $k) {
                    $kelasNames[static::intVal($k->id_kelas)] = $k->nama_kelas;
                }
                $mapelNames = [];
                foreach ($db->table('master_mapel')->select('id_mapel', 'nama_mapel')
                    ->whereIn('id_mapel', array_unique(array_column($blocked, 'mapel')))
                    ->get() as $m) {
                    $mapelNames[static::intVal($m->id_mapel)] = $m->nama_mapel;
                }

                $labels = [];
                foreach ($blocked as $pair) {
                    $labels[] = ($mapelNames[$pair['mapel']] ?? ('Mapel #'.$pair['mapel']))
                        .' - '.($kelasNames[$pair['kelas']] ?? ('Kelas #'.$pair['kelas']));
                }
                $labelText = implode(', ', array_slice($labels, 0, 3));
                if (count($labels) > 3) {
                    $labelText .= ' dan '.(count($labels) - 3).' lainnya';
                }

                return $this->response->json([
                    'status' => false,
                    'message' => 'Tidak bisa melepas '.$labelText
                        .' karena masih terpasang di jadwal. Tugaskan guru pengganti lewat halaman Edit Jabatan guru baru, atau hapus slot jadwalnya terlebih dahulu.',
                ]);
            }
        }

        $data = [
            'id_jabatan' => $id_level ?: '',
            'id_kelas' => $kelas_wali ?: 0,
            'mapel_kelas' => json_encode($mapels),
            'ekstra_kelas' => json_encode($ekstras),
        ];

        DB::beginTransaction();
        try {
            // Jika guru ini jadi Wali Kelas, copot wali lama di kelas yang sama
            if ($id_level === '4' && $kelas_wali > 0) {
                $this->jabatanModel->releaseWaliKelas(static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0), $kelas_wali, $id_guru);
            }

            if (! $this->jabatanModel->upsert($id_guru, static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0), $data)) {
                throw new \RuntimeException('Query simpan jabatan gagal');
            }

            // master_kelas.guru_id adalah sumber kedua wali kelas; samakan
            // agar dashboard dan scoping presensi tidak melihat wali berbeda.
            $this->jabatanModel->syncWaliToMasterKelas(
                $id_guru,
                static::intVal($tp->id_tp ?? 0),
                static::intVal($smt->id_smt ?? 0),
                ($id_level === '4' && $kelas_wali > 0) ? $kelas_wali : 0
            );

            // Satu pasangan kelas:mapel hanya diampu satu guru. Lepaskan
            // pasangan yang baru disimpan ini dari guru lain agar jadwal,
            // quick-pick jurnal, dan monitoring tidak menampilkan sesi ganda.
            $this->removePairsFromOtherTeachers(static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0), $newPairs, $id_guru);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[saveJabatan] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan data']);
        }

        $this->saveAuditLog(2, "Mengedit jabatan guru ID: $id_guru pada TP: ($tp->id_tp ?? 0) SMT: ($smt->id_smt ?? 0)");

        return $this->response->json(['status' => true, 'message' => 'Data berhasil disimpan']);
    }

    /**
     * Lepas pasangan kelas:mapel yang baru dipegang guru ini dari guru lain
     * pada periode aktif, sehingga satu kelas-mapel tidak punya dua pengampu.
     *
     * @param  array<string, array{kelas:int, mapel:int}>  $pairs
     */
    private function removePairsFromOtherTeachers(int $idTp, int $idSmt, array $pairs, int $keepGuru): void
    {
        if (empty($pairs)) {
            return;
        }

        $db = DB::connection();
        $assignmentModel = new ElearningModel;
        $rows = $db->table('jabatan_guru')
            ->select('id_jabatan_guru', 'mapel_kelas')
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('id_guru', '!=', $keepGuru)
            ->get();

        foreach ($rows as $row) {
            $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $assignmentModel->decodeMapelKelasAssignments($row->mapel_kelas));
            $changed = false;

            foreach ($mapels as $i => $item) {
                $idMapel = static::intVal($item['id_mapel'] ?? 0);
                if ($idMapel <= 0) {
                    continue;
                }

                $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
                $sisa = [];
                $itemChanged = false;

                foreach ($kelasList as $km) {
                    $idKelas = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($idKelas > 0 && isset($pairs[$idKelas.':'.$idMapel])) {
                        $itemChanged = true;

                        continue;
                    }
                    $sisa[] = $km;
                }

                if (! $itemChanged) {
                    continue;
                }

                $changed = true;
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
     * Save signature image
     */
    public function save_signature(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $image = $this->request->input('image');
        if (! is_string($image)) {
            $image = '';
        }

        if (empty($image) || empty($id_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }

        // Batasi ukuran payload base64 ±700KB (≈500KB PNG) cegah DoS
        if (strlen(static::strVal($image)) > 700 * 1024) {
            return $this->response->json(['status' => false, 'message' => 'Gambar tanda tangan terlalu besar']);
        }

        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));
        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }
        if (! $guru->id_user) {
            return $this->response->json(['status' => false, 'message' => 'User ID tidak valid']);
        }

        if (! preg_match('/^data:image\/png;base64,/', $image)) {
            return $this->response->json(['status' => false, 'message' => 'Format gambar tidak valid']);
        }

        $image = preg_replace('#^data:image/\w+;base64,#i', '', $image) ?? '';
        $image = str_replace(' ', '+', $image);
        $data = base64_decode($image, true);

        if ($data === false || $data === '') {
            return $this->response->json(['status' => false, 'message' => 'Gagal decode gambar']);
        }

        // Pastikan benar file PNG (magic bytes), bukan skrip tersamar
        if (substr(static::strVal($data), 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return $this->response->json(['status' => false, 'message' => 'Format gambar tidak valid']);
        }

        $file_name = 'ttd_'.$id_guru.'_'.time().'.png';
        $dirPath = public_path().'/'.'uploads/users/'.$guru->id_user.'/profile/';

        if (! is_dir($dirPath)) {
            mkdir($dirPath, 0755, true);
        }

        $dbPath = 'uploads/users/'.$guru->id_user.'/profile/'.$file_name;

        if (file_put_contents(public_path().'/'.$dbPath, $data)) {
            if (! empty($guru->ttd) && file_exists(public_path().'/'.$guru->ttd)) {
                @unlink(public_path().'/'.$guru->ttd);
            }

            $this->updateMasterData('master_guru', ['ttd' => $dbPath], 'id_guru', $id_guru);

            return $this->response->json([
                'status' => true,
                'src' => url($dbPath),
                'message' => 'Tanda tangan berhasil disimpan',
            ]);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan file tanda tangan']);
    }

    /**
     * Delete signature
     */
    public function delete_ttd(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));

        if ($guru && ! empty($guru->ttd)) {
            if (file_exists(public_path().'/'.$guru->ttd)) {
                unlink(public_path().'/'.$guru->ttd);
            }
            $this->updateMasterData('master_guru', ['ttd' => null], 'id_guru', $id_guru);

            return $this->response->json(['status' => true, 'message' => 'Tanda tangan berhasil dihapus']);
        }

        return $this->response->json(['status' => false, 'message' => 'Tanda tangan tidak ditemukan']);
    }

    /**
     * Upload photo
     */
    public function uploadFile(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $file = $this->request->file('foto');
        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));

        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }

        if ($file && $file->isValid()) {
            $id_user = $guru->id_user;
            if (! $id_user) {
                return $this->response->json(['status' => false, 'message' => 'User ID null']);
            }

            // Validasi foto: JPG/PNG ≤ 2MB — cek MIME asli + is_image,
            // bukan hanya ekstensi nama file (mencegah polyglot/upload PHP).
            if ($file->getSize() > 2 * 1024 * 1024) {
                return $this->response->json(['status' => false, 'message' => 'Ukuran foto maksimal 2MB']);
            }
            if (! in_array($file->getMimeType(), ['image/jpeg', 'image/png'], true)) {
                return $this->response->json(['status' => false, 'message' => 'Format foto harus JPG/PNG']);
            }
            if (! in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png'], true)) {
                return $this->response->json(['status' => false, 'message' => 'Format foto harus JPG/PNG']);
            }

            $newName = $file->hashName();
            $pathDir = public_path().'/'.'uploads/users/'.$id_user.'/profile/';

            if (! is_dir($pathDir)) {
                mkdir($pathDir, 0755, true);
            }

            $file->move($pathDir, $newName);
            $dbPath = 'uploads/users/'.$id_user.'/profile/'.$newName;

            $this->updateMasterData('master_guru', ['foto' => $dbPath], 'id_guru', $id_guru);

            // Sync to Users Table
            $db = DB::connection();
            $db->table('users')->where('id', $id_user)->update(['foto' => $dbPath]);

            $this->saveAuditLog(2, 'Mengubah foto guru: '.$guru->nama_guru);

            return $this->response->json([
                'status' => true,
                'src' => url($dbPath),
                'filename' => $newName,
            ]);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal upload foto']);
    }

    /**
     * Delete Profile Photo
     */
    public function delete_foto(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));

        if ($guru && $guru->foto && file_exists(public_path().'/'.$guru->foto)) {
            // Jangan hapus jika itu file default di assets
            if (strpos($guru->foto, 'assets/img/') === false) {
                @unlink(public_path().'/'.$guru->foto);
            }
        }

        $this->updateMasterData('master_guru', ['foto' => null], 'id_guru', $id_guru);

        // Sync Users
        if ($guru && $guru->id_user) {
            $db = DB::connection();
            $db->table('users')->where('id', $guru->id_user)->update(['foto' => null]);
        }

        return $this->response->json(['status' => true]);
    }

    /**
     * Normalisasi path hapus file: wajib di dalam uploads/ (cegah path traversal
     * seperti ../../.env yang bisa menghapus file sistem). Return null bila tak valid.
     */
    private function resolveDeletablePath(?string $src): ?string
    {
        if ($src === null || $src === '') {
            return null;
        }
        $rel = ltrim(str_replace(url('/'), '', $src), '/');
        // Tolak URL absolut luar, traversal, dan file di luar uploads/
        if (preg_match('#^https?://#i', $rel)) {
            return null;
        }
        if (strpos($rel, '..') !== false) {
            return null;
        }
        if (strpos($rel, 'uploads/') !== 0) {
            return null;
        }
        $abs = realpath(public_path().'/'.$rel);
        $uploadsRoot = realpath(public_path().'/'.'uploads');
        if ($abs === false || $uploadsRoot === false || strpos($abs, $uploadsRoot) !== 0 || ! is_file($abs)) {
            return null;
        }
        // public_path() . '/' berakhir '/' di Linux tapi '\' di Windows; potong dari akar yang
        // sudah dibersihkan lalu paksa separator maju agar sama dengan nilai kolom
        // foto. Irisannya dijaga: di luar uploads/ lebih baik ditolak.
        $out = substr(static::strVal($abs), strlen(rtrim(public_path().'/', '/\\')) + 1);
        $out = str_replace('\\', '/', $out);

        return strpos($out, 'uploads/') === 0 ? $out : null;
    }

    /**
     * Delete photo
     */
    public function deleteFile(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $src = $this->request->query('src');
        $file_path = $this->resolveDeletablePath($src);

        if ($file_path !== null && $file_path != 'assets/img/guru.png' && file_exists(public_path().'/'.$file_path)) {
            unlink(public_path().'/'.$file_path);
            $this->updateMasterData('master_guru', ['foto' => ''], 'id_guru', $id_guru);
            $this->saveAuditLog(3, 'Menghapus foto guru: '.$file_path);

            return $this->response->json(['status' => true]);
        }

        return $this->response->json(['status' => false]);
    }

    /**
     * Delete document
     */
    public function delete_dokumen(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $src = $this->request->query('src');
        // Dokumen guru: path logis uploads/users/{id}/documents/{nama};
        // fisiknya bisa di disk private (baru) atau public_path (lama).
        $file_name = $this->logicalDokumenGuruPath(is_string($src) ? $src : null)
            ?? $this->resolveDeletablePath(is_string($src) ? $src : null);
        if ($file_name === null) {
            return $this->response->json(['status' => false, 'message' => 'Path file tidak valid']);
        }

        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));
        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }
        $dokumen = json_decode($guru->dokumen ?? '{}', true);
        if (! is_array($dokumen)) {
            $dokumen = [];
        }

        // Identify category based on file name prefix
        $type = basename($file_name);
        $file_type = explode('_', $type)[0];
        if ($file_type == 'sert') {
            $file_type = 'sertifikat';
        }

        if (isset($dokumen[$file_type])) {
            if (is_array($dokumen[$file_type])) {
                $dokumen[$file_type] = array_values(array_filter($dokumen[$file_type], function ($item) use ($file_name) {
                    return $item !== $file_name;
                }));
            } else {
                unset($dokumen[$file_type]);
            }
        }

        $target = $this->resolveDokumenGuruPath($file_name) ?? public_path().'/'.$file_name;
        if (is_file($target)) {
            @unlink($target);
            $this->updateMasterData('master_guru', ['dokumen' => json_encode($dokumen)], 'id_guru', $id_guru);
            $this->saveAuditLog(3, 'Menghapus dokumen '.$file_type.' guru: '.$guru->nama_guru);
        }

        return $this->response->json([
            'status' => true,
            'message' => 'Dokumen berhasil dihapus',
            'dokumen' => $dokumen,
        ]);
    }

    /**
     * Edit login credentials
     */
    public function editLogin(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $username = trim(static::strVal($this->request->input('username')));
        $password = static::strVal($this->request->input('new'));
        $passwordConfirm = static::strVal($this->request->input('new_confirm'));

        // Username selalu wajib; password opsional (kosong = tidak diganti, sesuai label form)
        $rules = ['username' => 'required|string|min:4|max:30|alpha_dash'];
        if ($password !== '' || $passwordConfirm !== '') {
            $rules['new'] = 'required|string|min:8|max:72';
            $rules['new_confirm'] = 'required|same:new';
        }

        if (! $this->validate($rules)) {
            return $this->response->json([
                'status' => false,
                'errors' => $this->validation()->getErrors(),
            ]);
        }

        $db = DB::connection();
        $guru = $db->table('master_guru')->where('id_guru', $id_guru)->first();

        if (! $guru) {
            return $this->response->json(['status' => false, 'text' => 'Guru tidak ditemukan']);
        }
        if (! $guru->id_user) {
            return $this->response->json(['status' => false, 'text' => 'Akun user guru belum ada']);
        }

        // Username harus unik (kecuali milik sendiri)
        $dupe = $db->table('users')->where('username', $username)->where('id', '!=', $guru->id_user)->count();
        if ($dupe > 0) {
            return $this->response->json(['status' => false, 'errors' => ['username' => 'Username sudah dipakai akun lain']]);
        }

        // Update identity
        $userUpdate = ['username' => $username];
        $guruUpdate = ['username' => $username];
        $changedPassword = false;
        if ($password !== '') {
            $userUpdate['password'] = Hash::make($password);
            $changedPassword = true;
        }
        $db->table('users')->where('id', $guru->id_user)->update($userUpdate);

        // Update master_guru for compatibility
        $db->table('master_guru')->where('id_guru', $id_guru)->update($guruUpdate);

        $this->saveAuditLog(2, 'Mengubah login guru: '.$guru->nama_guru);

        return $this->response->json([
            'status' => true,
            'text' => $changedPassword ? 'Berhasil mengganti username & password' : 'Username berhasil diperbarui (password tidak diubah)',
        ]);
    }

    /**
     * Update Data Guru page
     */
    public function update(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Update Data Guru',
            'subjudul' => 'Update Data & Foto Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'gurus' => $this->masterModel->getAllDataGuru(($tp->id_tp ?? 0), ($smt->id_smt ?? 0)),
        ];

        return view('master.guru.update', $data);
    }

    /**
     * Download data for update
     */
    public function downloadData(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $db = DB::connection();
        $result = $db->table('master_guru')
            ->select('id_guru', 'nama_guru', 'jenis_kelamin', 'foto', 'username', 'nip')
            ->get();

        foreach ($result as $ind => $guru) {
            $guru->no = ($ind + 1);
            $guru->foto = (! empty($guru->foto) && file_exists(public_path().'/'.$guru->foto)) ? url($guru->foto) : url('assets/img/guru.png');
            $guru->jenis_kelamin = $guru->jenis_kelamin ?? '';
        }

        return $this->response->json(['status' => true, 'guru' => $result]);
    }

    /**
     * Update all teachers from Excel
     */
    public function update_all(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false]);
        }

        $update_guru = $this->request->input('guru');
        if (empty($update_guru) || ! is_array($update_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data untuk diupdate']);
        }
        if (count($update_guru) > 1000) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 1.000 baris per update']);
        }

        // Hanya kolom yang memang boleh ditimpa dari lembar Excel. Sheet selalu
        // mengirim "no" (nomor baris) yang bukan kolom master_guru, jadi
        // seluruh batch pernah ditolak DB tanpa hasilnya pernah diperiksa:
        // UI melaporkan "Berhasil" padahal tidak ada satu baris pun berubah.
        $boleh = ['nip' => 30, 'nama_guru' => 50, 'jenis_kelamin' => 10, 'username' => 50];

        $db = DB::connection();

        $lama = [];
        foreach ($db->table('master_guru')->select('id_guru', 'id_user', 'username')->get()->map(fn ($r) => (array) $r)->all() as $r) {
            $lama[static::intVal($r['id_guru'])] = $r;
        }
        $idUserByUsername = [];
        foreach ($db->table('users')->select('id', 'username')->get()->map(fn ($r) => (array) $r)->all() as $u) {
            $idUserByUsername[strtolower(trim(static::strVal($u['username'])))] = static::intVal($u['id']);
        }

        $clean = [];
        $gantiPassword = [];
        $gantiUsername = [];
        $alasan = [];
        $nipTerpakai = [];
        $usernameBatch = [];
        $nomor = 0;

        foreach ($update_guru as $baris) {
            $nomor++;
            if (! is_array($baris) || empty($baris['id_guru'])) {
                $alasan[] = "baris {$nomor}: id_guru kosong";

                continue;
            }
            $idGuru = static::intVal($baris['id_guru']);
            if (! isset($lama[$idGuru])) {
                $alasan[] = "baris {$nomor}: guru tidak ditemukan (mungkin sudah dihapus)";

                continue;
            }

            $entry = ['id_guru' => $idGuru];
            $username = null;
            $valid = true;

            foreach ($boleh as $kolom => $maks) {
                if (! array_key_exists($kolom, $baris)) {
                    continue;
                }
                $val = trim(static::strVal($baris[$kolom]));

                if ($kolom === 'nama_guru') {
                    if ($val === '' || mb_strlen(static::strVal($val)) > $maks) {
                        $alasan[] = "baris {$nomor}: nama wajib diisi, maksimal {$maks} karakter";
                        $valid = false;
                        break;
                    }
                } elseif ($kolom === 'nip') {
                    if ($val === '' || ! ctype_digit($val) || strlen(static::strVal($val)) > $maks) {
                        $alasan[] = "baris {$nomor}: NIP harus angka (maks {$maks} digit)";
                        $valid = false;
                        break;
                    }
                    if (isset($nipTerpakai[$val])) {
                        $alasan[] = "baris {$nomor}: NIP {$val} dipakai lebih dari satu baris di file ini";
                        $valid = false;
                        break;
                    }
                    $nipTerpakai[$val] = $nomor;
                } elseif ($kolom === 'jenis_kelamin') {
                    $val = strtoupper(static::strVal($val));
                    if (! in_array($val, ['L', 'P'], true)) {
                        $alasan[] = "baris {$nomor}: jenis kelamin isi L atau P";
                        $valid = false;
                        break;
                    }
                } else { // username
                    if (! preg_match('/^[A-Za-z0-9_.\-]{4,50}$/', $val)) {
                        $alasan[] = "baris {$nomor}: username 4-50 karakter (huruf/angka/titik/strip/underscore)";
                        $valid = false;
                        break;
                    }
                    $pemilik = $idUserByUsername[strtolower(static::strVal($val))] ?? null;
                    if ($pemilik !== null && $pemilik !== static::intVal($lama[$idGuru]['id_user'])) {
                        $alasan[] = "baris {$nomor}: username {$val} sudah dipakai akun lain";
                        $valid = false;
                        break;
                    }
                    if (($usernameBatch[strtolower(static::strVal($val))] ?? 0) > 0 && $usernameBatch[strtolower(static::strVal($val))] !== $idGuru) {
                        $alasan[] = "baris {$nomor}: username {$val} dipakai lebih dari satu baris di file ini";
                        $valid = false;
                        break;
                    }
                    $usernameBatch[strtolower(static::strVal($val))] = $idGuru;
                    $username = $val;
                }

                $entry[$kolom] = $val;
            }

            if (! $valid) {
                continue;
            }

            // Password hanya sentuh bila lembar benar-benar mengisinya. Dulu
            // semua baris di-hash ulang dari master_guru.password walau kolomnya
            // kosong, sehingga guru yang sudah mengganti sandi sendiri tiba-tiba
            // kembali ke sandi lama saat admin menjalankan update massal.
            $passwordBaru = trim(static::strVal($baris['password'] ?? ''));
            if ($passwordBaru !== '') {
                if (mb_strlen(static::strVal($passwordBaru)) < 5 || mb_strlen(static::strVal($passwordBaru)) > 72) {
                    $alasan[] = "baris {$nomor}: password minimal 5 dan maksimal 72 karakter";

                    continue;
                }
                $entry['password'] = $passwordBaru;
                $idUser = static::intVal($lama[$idGuru]['id_user']);
                if ($idUser > 0) {
                    $gantiPassword[$idUser] = $passwordBaru;
                }
            }

            if ($username !== null && $username !== trim(static::strVal($lama[$idGuru]['username']))) {
                $idUser = static::intVal($lama[$idGuru]['id_user']);
                if ($idUser > 0) {
                    $gantiUsername[$idUser] = $username;
                }
            }

            if (count($entry) > 1) {
                $clean[] = $entry;
            }
        }

        if ($clean === []) {
            $petikan = $alasan === [] ? '' : ' — '.implode('; ', array_slice($alasan, 0, 8));

            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada baris yang bisa disimpan, jadi tidak ada data yang berubah.'.$petikan,
            ]);
        }

        DB::beginTransaction();
        try {
            foreach ($clean as $row) {
                // Password tetap dipakai untuk menghitung baris berubah dan
                // di-hash ke users di bawah, tetapi kolom legacy master_guru
                // tidak lagi diisi.
                unset($row['password']);
                if (count($row) > 1) {
                    $db->table('master_guru')->where('id_guru', $row['id_guru'])->update($row);
                }
            }

            foreach ($gantiPassword as $idUser => $plain) {
                try {
                    $db->table('users')->where('id', $idUser)->update($this->flagWajibGanti(['password' => Hash::make($plain)]));
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error('[Dataguru::update_all] update users.password gagal untuk id_user '.$idUser.': '.$e->getMessage());

                    return $this->response->json([
                        'status' => false,
                        'message' => 'Sandi guru gagal disimpan. Tidak ada data yang diubah — coba lagi.',
                    ]);
                }
            }

            foreach ($gantiUsername as $idUser => $baru) {
                try {
                    $db->table('users')->where('id', $idUser)->update(['username' => $baru]);
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error('[Dataguru::update_all] update users.username gagal untuk id_user '.$idUser.': '.$e->getMessage());

                    return $this->response->json([
                        'status' => false,
                        'message' => 'Perubahan username gagal disimpan. Tidak ada data yang diubah — coba lagi.',
                    ]);
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[Dataguru::update_all] '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'message' => 'Data guru gagal disimpan. Tidak ada yang diubah — coba lagi, dan bila berulang lapor ke pengembang.',
            ]);
        }

        $kurang = count($update_guru) - count($clean);
        $this->saveAuditLog(2, 'Mengupdate data '.count($clean).' guru');

        return $this->response->json([
            'status' => true,
            'user' => count($clean),
            'message' => 'Berhasil memperbarui '.count($clean).' guru'
                .($kurang > 0 ? ' ('.$kurang.' baris dilewati — periksa ulang file Anda)' : ''),
        ]);
    }

    /**
     * Update photos from Word
     */
    public function update_foto(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false]);
        }

        $input = $this->request->input('guru');
        if (empty($input) || ! is_array($input)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada foto untuk diupdate']);
        }
        if (count($input) > 500) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 500 foto per batch']);
        }

        $db = DB::connection();

        // Hanya id_guru yang benar-benar ada; tanpa ini payload bisa menuliskan
        // path foto ke baris mana pun (termasuk milik guru lain).
        $validIds = [];
        try {
            foreach ($db->table('master_guru')->select('id_guru')->get() as $r) {
                $validIds[static::intVal($r->id_guru)] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[Dataguru::update_foto] preload: '.$e->getMessage());
        }

        $dir = 'uploads/profile_guru/';
        if (! is_dir(public_path().'/'.$dir)) {
            mkdir(public_path().'/'.$dir, 0755, true);
        }

        $siswas = [];
        $skipped = 0;
        foreach ($input as $value) {
            if (! is_array($value) || empty($value['id_guru']) || ! isset($validIds[static::intVal($value['id_guru'])])) {
                $skipped++;

                continue;
            }
            if (empty($value['foto'])) {
                $skipped++;

                continue;
            }

            $ext = strtolower(trim(static::strVal($value['ext'] ?? 'jpg')));
            // Hanya jpg/png — ekstensi lain (mis. php) ditolak mentah-mentah.
            if (! in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
                $skipped++;

                continue;
            }
            $raw = base64_decode(static::strVal($value['foto']), true);
            if ($raw === false || strlen(static::strVal($raw)) > 2 * 1024 * 1024) {
                $skipped++;

                continue;
            }
            // Pastikan benar file gambar (bukan skrip berekstensi gambar).
            $info = @getimagesizefromstring($raw);
            if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                $skipped++;

                continue;
            }

            $idGuru = static::intVal($value['id_guru']);
            $safeNama = preg_replace('/[^0-9A-Za-z\-_]/', '', trim(static::strVal($value['nip'] ?? 'guru'.$idGuru)));
            if ($safeNama === '') {
                $safeNama = 'guru'.$idGuru;
            }
            $file_path = $dir.$safeNama.'.jpg';
            if (file_put_contents(public_path().'/'.$file_path, $raw) === false) {
                $skipped++;

                continue;
            }

            $siswas[] = [
                'id_guru' => $idGuru,
                'foto' => $file_path,
            ];
        }

        $tersimpan = 0;
        if (! empty($siswas)) {
            try {
                foreach ($siswas as $row) {
                    $db->table('master_guru')->where('id_guru', $row['id_guru'])->update($row);
                }
            } catch (\Throwable $e) {
                Log::error('[Dataguru::update_foto] update master_guru ditolak DB ('.count($siswas).' baris): '.$e->getMessage());

                return $this->response->json([
                    'status' => false,
                    'message' => 'Foto gagal ditautkan ke data guru. File gambarnya sudah tersimpan — ulangi menyimpan, dan bila berulang lapor ke pengembang.',
                ]);
            }
            $tersimpan = count($siswas);
            $this->saveAuditLog(2, 'Mengupdate foto '.$tersimpan.' guru');
        }

        return $this->response->json([
            'status' => $tersimpan > 0,
            'user' => $tersimpan,
            'message' => $tersimpan > 0
                ? 'Berhasil memperbarui '.$tersimpan.' foto guru'.($skipped > 0 ? " ({$skipped} dilewati)" : '')
                : 'Tidak ada foto yang tersimpan — semua baris dilewati ('.$skipped.' baris tidak valid).',
        ]);
    }

    /**
     * Tautkan kartu RFID/NFC ke Guru via AJAX (Scan Cepat NFC).
     */
    public function assignRfid(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $idGuru = static::intVal($this->request->input('id_guru'));
        $rfidRaw = trim(static::strVal($this->request->input('nomor_rfid')));
        $rfid = strtoupper(str_replace([':', ' ', '-'], '', $rfidRaw));

        if ($idGuru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID Guru tidak valid']);
        }

        $guru = DB::table('master_guru')->where('id_guru', $idGuru)->first();
        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Data Guru tidak ditemukan']);
        }

        // Hapus tautan jika dikirim kosong
        if ($rfid === '') {
            DB::table('master_guru')->where('id_guru', $idGuru)->update(['nomor_rfid' => null]);

            return $this->response->json([
                'status' => true,
                'message' => 'Kartu RFID guru '.$guru->nama_guru.' berhasil dihapus/dilepas',
                'nomor_rfid' => '',
                'id_guru' => $idGuru,
            ]);
        }

        // Cek duplikasi nomor_rfid pada guru lain
        $duplicateGuru = DB::table('master_guru')
            ->where('id_guru', '!=', $idGuru)
            ->where(function ($q) use ($rfid, $rfidRaw) {
                $q->where('nomor_rfid', $rfid)
                    ->orWhere('nomor_rfid', $rfidRaw)
                    ->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [strtolower(static::strVal($rfid))]);
            })
            ->first();

        if ($duplicateGuru) {
            return $this->response->json([
                'status' => false,
                'message' => 'Kartu RFID ini ('.$rfid.') sudah terdaftar atas nama guru lain: '.$duplicateGuru->nama_guru,
            ]);
        }

        // Cek duplikasi pada data siswa
        if (Schema::hasTable('master_siswa') && Schema::hasColumn('master_siswa', 'nomor_rfid')) {
            $duplicateSiswa = DB::table('master_siswa')
                ->where(function ($q) use ($rfid, $rfidRaw) {
                    $q->where('nomor_rfid', $rfid)
                        ->orWhere('nomor_rfid', $rfidRaw)
                        ->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [strtolower(static::strVal($rfid))]);
                })
                ->first();

            if ($duplicateSiswa) {
                return $this->response->json([
                    'status' => false,
                    'message' => 'Kartu RFID ini ('.$rfid.') sudah terdaftar atas nama Siswa: '.$duplicateSiswa->nama.' (NIS: '.$duplicateSiswa->nis.')',
                ]);
            }
        }

        DB::table('master_guru')->where('id_guru', $idGuru)->update(['nomor_rfid' => $rfid]);

        return $this->response->json([
            'status' => true,
            'message' => 'Kartu RFID '.$rfid.' berhasil disimpan untuk '.$guru->nama_guru,
            'nomor_rfid' => $rfid,
            'id_guru' => $idGuru,
            'nama_guru' => $guru->nama_guru,
        ]);
    }
}

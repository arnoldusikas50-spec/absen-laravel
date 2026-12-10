<?php

namespace App\Http\Controllers;

use App\Models\AuthModel;
use App\Models\MasterModel;
use App\Models\UsersModel;
use App\Services\AvatarService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class UsersiswaController extends BaseController
{
    protected UsersModel $users;

    protected AuthModel $auth;

    protected MasterModel $master;

    public function __construct()
    {
        parent::__construct();
        $this->users = new UsersModel;
        $this->auth = new AuthModel;
        $this->master = new MasterModel;
    }

    public function index(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard');
        }

        $user = $this->getUser();
        $data = [
            'user' => $user,
            'judul' => 'User Management',
            'subjudul' => 'Data User Siswa',
            'profile' => null,
            'setting' => $this->getSettingRow(),
            'is_admin' => $this->isAdmin(),
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt' => DB::table('master_smt')->get(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
        ];

        return view('users.siswa.data', $data);
    }

    /**
     * Kolom password tidak boleh dikirim ke browser selain admin.
     * (Endpoint ini admin-only, jadi normalnya no-op; dipertahankan sebagai
     * pengaman bila query mulai memilih kolom password lagi.)
     */
    /** @param array<array-key, object|array<string, mixed>> $rows */
    private function redactPasswords(array $rows): void
    {
        if ($this->isAdmin()) {
            return;
        }
        foreach ($rows as &$row) {
            if (is_object($row) && property_exists($row, 'password')) {
                $row->password = '********';
            } elseif (is_array($row) && array_key_exists('password', $row)) {
                $row['password'] = '********';
            }
        }
        unset($row);
    }

    // JSON Data endpoint for Datatables
    public function data(): mixed
    {
        if ($deny = $this->requireRole(['admin'])) {
            return $deny;
        }
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return $this->response->json([]);
        }
        $rows = $this->users->getUserSiswa($tp->id_tp, $smt->id_smt);

        return $this->response->json($rows);
    }

    // Manual pagination endpoint
    public function list(): mixed
    {
        if ($deny = $this->requireRole(['admin'])) {
            return $deny;
        }
        $page = max(1, static::intVal($this->request->input('page') ?? 1));
        $limit = static::intVal($this->request->input('limit') ?? 10);
        $limit = in_array($limit, [10, 25, 50, 100], true) ? $limit : 10;
        $search = mb_substr(trim(static::strVal($this->request->input('search'))), 0, 100);
        $reset = $this->request->input('reset') === '1';

        $offset = ($page - 1) * $limit;
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return $this->response->json(['lists' => [], 'total' => 0, 'pages' => 0, 'search' => $search, 'perpage' => $limit]);
        }

        $count_siswa = $this->users->getUserSiswaTotalPage($search, $reset);
        $lists = $this->users->getUserSiswaPage($tp->id_tp, $smt->id_smt, $offset, $limit, $search, null, null, $reset);

        foreach ($lists as $list) {
            $list->foto = AvatarService::url($list->foto, AvatarService::DIREKTORI_SISWA)
                ?? url('assets/img/siswa_sm.png');
        }
        $this->redactPasswords($lists);

        $data = [
            'lists' => $lists,
            'total' => $count_siswa,
            'pages' => ceil($count_siswa / $limit),
            'search' => $search,
            'perpage' => $limit,
        ];

        return $this->response->json($data);
    }

    public function activate(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }

        $id_siswa = static::intVal($this->request->input('id_siswa'));
        $is_active = $this->request->input('is_active') === 'aktifkan' ? 'aktifkan' : 'nonaktifkan';

        if ($id_siswa <= 0) {
            return $this->response->json(['status' => false, 'msg' => 'ID siswa tidak valid']);
        }

        $siswa = $this->master->getSiswa($id_siswa);
        if (! $siswa || empty($siswa->username)) {
            return $this->response->json(['status' => false, 'msg' => 'Data siswa / username tidak ditemukan']);
        }

        $active = false;
        // Get user by username
        $user = $this->authIsExist($siswa->username);
        if ($user) {
            $status = ($is_active == 'aktifkan') ? 1 : 0;
            $tersimpan = $this->updateMasterData('users', ['active' => $status], 'id', $user->id);
            $active = $tersimpan !== false;
        } else {
            // Register if not exists
            if ($is_active == 'aktifkan') {
                // Cegah duplikat username di master (indikasi data ganda)
                $duplikat = $this->users->usernameCheck($siswa->username, 'master_siswa');
                if (count($duplikat) > 1) {
                    return $this->response->json([
                        'status' => false,
                        'msg' => 'Username '.$siswa->username.' dipakai '.count($duplikat).' data siswa — perbaiki dulu datanya',
                    ]);
                }
                // Sandi awal mengikuti kebijakan reset (NISN), bukan kolom
                // master_siswa.password yang sudah tidak diisi lagi.
                $plainPassword = trim(static::strVal($siswa->nisn ?? ''));
                if ($plainPassword === '') {
                    $plainPassword = '123456';
                }
                $user_data = [
                    'username' => $siswa->username,
                    'password' => Hash::make($plainPassword),
                    'first_name' => $siswa->nama,
                    'active' => 1,
                ];
                // register() hanya membuat; 0 berarti akun tidak tercipta,
                // jadi jangan lapor "diaktifkan" untuk siswa tanpa akun.
                // Sandi awal = NISN (identitas publik) → wajib diganti.
                $idUserBaru = $this->authRegister($user_data, '3'); // 3 for siswa
                if ($idUserBaru > 0) {
                    $this->tandaiWajibGantiPassword((int) $idUserBaru);
                }
                $active = $idUserBaru > 0;
            }
        }

        return $this->response->json([
            'status' => $active,
            'msg' => $active ? ('Siswa '.($is_active === 'aktifkan' ? 'diaktifkan' : 'dinonaktifkan')) : 'Gagal mengubah status',
        ]);
    }

    public function reset_login(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }
        $username = trim(static::strVal($this->request->input('username')));
        if ($username === '') {
            return $this->response->json(['status' => false, 'msg' => 'Username kosong']);
        }
        $ok = $this->authResetErrorLogin($username);

        return $this->response->json(['status' => (bool) $ok, 'msg' => $ok ? 'Login berhasil direset' : 'Gagal mereset login']);
    }

    /**
     * Reset password siswa ke default = NISN (khusus admin).
     * Hanya hash di tabel users yang ditulis; kolom master_siswa.password
     *
     * Nilai NISN sengaja TIDAK dikembalikan ke klien: pesan API ini terbaca di
     * layar siapa pun yang berdiri di belakang admin, dan NISN adalah password
     * default yang bisa ditebak dari data siswa yang mudah diperoleh.
     */
    public function reset_password(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }
        $username = trim(static::strVal($this->request->input('username')));
        if ($username === '') {
            return $this->response->json(['status' => false, 'msg' => 'Username kosong']);
        }

        $db = DB::connection();
        $siswa = null;
        if (Schema::hasTable('master_siswa')) {
            $siswa = $db->table('master_siswa')->where('username', $username)->first();
        }
        if (! $siswa) {
            return $this->response->json(['status' => false, 'msg' => 'Data siswa "'.$username.'" tidak ditemukan']);
        }
        $nisn = trim(static::strVal($siswa->nisn ?? ''));
        if ($nisn === '') {
            return $this->response->json(['status' => false, 'msg' => 'NISN siswa kosong — lengkapi data siswa dulu']);
        }

        $account = $db->table('users')->where('username', $username)->first();
        if (! $account) {
            return $this->response->json(['status' => false, 'msg' => 'Akun login "'.$username.'" belum ada — aktifkan akun dulu']);
        }

        // Password hanya disimpan sebagai hash di users. Menulis cermin
        // plaintext ke master_siswa membuat sandi ikut bocor lewat backup/CSV.
        try {
            DB::transaction(function () use ($db, $account, $nisn) {
                $db->table('users')->where('id', static::intVal($account->id))->update($this->flagWajibGanti([
                    'password' => Hash::make($nisn),
                ]));
            });
        } catch (\Throwable $e) {
            Log::error('[Usersiswa::reset_password] update gagal untuk "'.$username.'": '.$e->getMessage());

            return $this->response->json(['status' => false, 'msg' => 'Password gagal direset — periksa log aplikasi.']);
        }

        // Nama, bukan username: di sekolah ini username = NISN = password
        // default, jadi menyebutkan username di pesan berarti menulis password
        // di layar admin.
        $nama = trim(static::strVal($siswa->nama ?? ''));

        return $this->response->json([
            'status' => true,
            'msg' => ($nama !== '' ? 'Password siswa '.$nama.' ' : 'Password siswa ini ')
                .'berhasil direset ke NISN-nya.',
        ]);
    }

    public function aktifkansemua(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false]);
        }

        $is_active = $this->request->input('is_active');
        $status = ($is_active == 'aktifkan') ? 1 : 0;

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $db = DB::connection();
        // QB update() tidak mendukung JOIN (JOIN dibuang → "unknown column").
        // Pakai subquery agar hanya grup siswa (group_id 3) yang tersentuh.
        try {
            $affected = $db->statement(
                'UPDATE users SET active = ? WHERE id IN (SELECT user_id FROM users_groups WHERE group_id = 3)',
                [static::intVal($status)]
            );
        } catch (\Throwable $e) {
            Log::error('[Usersiswa::aktifkansemua] UPDATE users gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'msg' => 'Gagal mengubah status akun siswa — periksa log aplikasi']);
        }

        // "Aktifkan Semua" juga harus membuatkan akun bagi siswa master
        // yang belum punya akun (ini yang membuat bulk terasa "tidak jalan"):
        // samakan dengan logika activate() per-siswa.
        $created = 0;
        $skipped = 0;
        $gagal = 0;
        if ($is_active == 'aktifkan' && Schema::hasTable('master_siswa')) {
            $existing = [];
            foreach ($db->table('users')->select('username')->get() as $u) {
                $existing[trim(static::strVal($u->username))] = true;
            }
            $seen = [];
            foreach ($db->table('master_siswa')->select('username', 'nama', 'nisn')->get() as $s) {
                $uname = trim(static::strVal($s->username ?? ''));
                if ($uname === '' || isset($existing[$uname])) {
                    continue;
                }
                if (isset($seen[$uname])) {
                    $skipped++;

                    continue;
                } // duplikat di master
                $seen[$uname] = true;
                $plain = trim(static::strVal($s->nisn ?? ''));
                if ($plain === '') {
                    $plain = '123456';
                }
                // register() = users + users_groups dalam satu transaksi dan
                // hanya membuat; loop lama menulis dua tabel tanpa transaksi
                // dan tanpa try/catch, sehingga satu username nabrak membuat
                // seluruh request 500 dengan batch separuh jalan.
                $idUser = $this->authRegister([
                    'username' => $uname,
                    'password' => Hash::make($plain),
                    'first_name' => trim(static::strVal($s->nama ?? '')) ?: $uname,
                ], '3');
                if ($idUser > 0) {
                    $this->tandaiWajibGantiPassword((int) $idUser);
                    $created++;
                } else {
                    $gagal++;
                    Log::error('[Usersiswa::aktifkansemua] akun "'.$uname.'" tidak terbuat');
                }
            }
        }

        $parts = [];
        if ($is_active == 'aktifkan') {
            if ($affected > 0) {
                $parts[] = $affected.' akun diaktifkan';
            }
            if ($created > 0) {
                $parts[] = $created.' akun baru dibuat';
            }
            if ($skipped > 0) {
                $parts[] = $skipped.' dilewati (username ganda)';
            }
            if ($gagal > 0) {
                $parts[] = $gagal.' gagal dibuat (lihat log aplikasi)';
            }
            $msg = $parts ? implode(', ', $parts) : 'Tidak ada perubahan (semua akun sudah aktif)';
        } else {
            $msg = $affected > 0 ? $affected.' akun dinonaktifkan' : 'Tidak ada perubahan (semua akun sudah nonaktif)';
        }

        return $this->response->json([
            'status' => $gagal === 0,
            'msg' => 'Siswa berhasil diupdate: '.$msg,
        ]);
    }
}

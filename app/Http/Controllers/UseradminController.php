<?php

namespace App\Http\Controllers;

use App\Models\AuthModel;
use App\Models\DashboardModel;
use App\Models\MasterModel;
use App\Models\UsersModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class UseradminController extends BaseController
{
    protected UsersModel $users;

    protected DashboardModel $dashboard;

    protected AuthModel $auth;

    protected MasterModel $master;

    public function __construct()
    {
        parent::__construct();
        $this->users = new UsersModel;
        $this->dashboard = new DashboardModel;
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
            'judul' => 'Admin Management',
            'subjudul' => 'Data Admin',
            'profile' => null,
            'setting' => $this->getSettingRow(),
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt' => DB::table('master_smt')->get(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'admins' => $this->users->getAllAdmin(),
            'is_admin' => $this->isAdmin(),
        ];

        return view('users.admin.data', $data);
    }

    public function data(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }

        return $this->response->json($this->users->getAllAdmin());
    }

    public function create(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }

        $rules = [
            'username' => 'required|string|min:4|max:30|alpha_dash',
            'first_name' => 'required|string|max:50',
            'email' => 'nullable|email|max:100',
            'password' => 'required|string|min:8|max:72',
            'confirm_password' => 'required|same:password',
        ];

        if (! $this->validate($rules)) {
            return $this->response->json([
                'status' => false,
                'errors' => $this->validation()->getErrors(),
            ]);
        } else {
            $username = trim(static::strVal($this->request->input('username')));
            $password = static::strVal($this->request->input('password'));
            $first_name = trim(static::strVal($this->request->input('first_name')));
            $last_name = trim(static::strVal($this->request->input('last_name')));
            $email = trim(static::strVal($this->request->input('email')));

            if ($this->authIsExist($username)) {
                return $this->response->json([
                    'status' => false,
                    'msg' => 'Username tidak tersedia (sudah digunakan).',
                ]);
            } else {
                $user = [
                    'username' => $username,
                    'password' => Hash::make($password),
                    'first_name' => $first_name,
                    'last_name' => $last_name,
                    'email' => $email !== '' ? $email : null,
                ];
                $id_user = $this->authRegister($user, '1');
                if ($id_user > 0) {
                    // Password awal ditetapkan admin → pemilik akun wajib
                    // menggantinya sendiri pada login pertama.
                    $this->tandaiWajibGantiPassword((int) $id_user);
                }
                if ($id_user <= 0) {
                    return $this->response->json([
                        'status' => false,
                        'msg' => 'Akun gagal dibuat (username baru saja dipakai atau basis data menolak tulisannya).',
                    ]);
                }

                return $this->response->json([
                    'status' => true,
                    'msg' => 'User berhasil dibuat.',
                ]);
            }
        }
    }

    public function edit(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }

        $id = static::intVal($id);
        // Non-admin hanya boleh membuka halaman edit miliknya sendiri
        if (! $this->isAdmin() && $id !== (int) $this->getUserId()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $target = $this->authUser($id);
        if (! $target) {
            return redirect()->to('useradmin')->with('error', 'User tidak ditemukan');
        }

        $user = $this->getUser();
        $data = [
            'user' => $user,
            'judul' => 'Administrator',
            'subjudul' => 'Edit Data Admin',
            'users' => $target,
            'groups' => $this->authGroups(),
            'level' => $this->isAdmin() ? '1' : '2',
            'setting' => $this->getSettingRow(),
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt' => DB::table('master_smt')->get(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'is_admin' => $this->isAdmin(),
        ];

        return view('users.admin.edit', $data);
    }

    public function edit_info(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }
        if (! $this->validate(['first_name' => 'required|string|max:50'])) {
            return $this->response->json([
                'status' => false,
                'errors' => $this->validation()->getErrors(),
            ]);
        } else {
            $id = static::intVal($this->request->input('id'));
            if ($id <= 0 || ! $this->authUser($id)) {
                return $this->response->json(['status' => false, 'msg' => 'User tidak ditemukan']);
            }
            $input = [
                'first_name' => trim(static::strVal($this->request->input('first_name'))),
                'last_name' => trim(static::strVal($this->request->input('last_name'))),
                'email' => trim(static::strVal($this->request->input('email'))) ?: null,
                'jabatan' => mb_substr(trim(static::strVal($this->request->input('jabatan'))), 0, 50) ?: null,
            ];
            $update = $this->updateMasterData('users', $input, 'id', $id);

            return $this->response->json(['status' => (bool) $update]);
        }
    }

    public function edit_status(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }
        if (! $this->validate(['status' => 'required|in:0,1'])) {
            return $this->response->json(['status' => false, 'errors' => $this->validation()->getErrors()]);
        }
        $id = static::intVal($this->request->input('id'));
        $status = static::intVal($this->request->input('status'));
        if ($id <= 0 || ! $this->authUser($id)) {
            return $this->response->json(['status' => false, 'msg' => 'User tidak ditemukan']);
        }
        // Cegah admin menonaktifkan akunnya sendiri
        if ($id === (int) $this->getUserId() && $status === 0) {
            return $this->response->json(['status' => false, 'msg' => 'Tidak bisa menonaktifkan akun sendiri']);
        }
        $update = $this->updateMasterData('users', ['active' => $status], 'id', $id);

        return $this->response->json(['status' => (bool) $update]);
    }

    public function delete(int $id): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }
        // Hanya izinkan POST (route GET sudah dihapus)
        if (strtoupper($this->request->method()) !== 'POST') {
            return $this->response->statusCode(405)->json(['status' => false, 'msg' => 'Metode tidak diizinkan']);
        }
        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'msg' => 'ID tidak valid']);
        }
        // Cegah hapus akun sendiri & superadmin utama (id 1)
        if ($id === (int) $this->getUserId()) {
            return $this->response->json(['status' => false, 'msg' => 'Tidak bisa menghapus akun sendiri']);
        }
        if ($id === 1) {
            return $this->response->json(['status' => false, 'msg' => 'Akun superadmin utama tidak bisa dihapus']);
        }
        if (! $this->authUser($id)) {
            return $this->response->json(['status' => false, 'msg' => 'User tidak ditemukan']);
        }
        $status = $this->authDeleteUser($id);

        return $this->response->json(['status' => (bool) $status, 'msg' => $status ? 'Admin dihapus' : 'Gagal menghapus']);
    }

    public function uploadFile(int $id_user): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        $id_user = static::intVal($id_user);
        if (! $this->isAdmin() && $id_user !== (int) $this->getUserId()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        // Batas ukuran & tipe ditegakkan di server: periksa nama ekstensi saja
        // membiarkan .php yang berganti nama jadi .jpg masuk ke webroot.
        $rules = [
            'foto' => [
                'label' => 'Foto profil',
                'rules' => 'required|file|image|mimetypes:image/jpeg,image/gif,image/png,image/webp|max:2048',
            ],
        ];
        if (! $this->validate($rules)) {
            return $this->response->json([
                'status' => false,
                'message' => implode(' ', $this->validation()->getErrors()),
            ]);
        }

        $file = $this->request->file('foto');
        if (! $file || ! $file->isValid()) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada file yang diunggah.']);
        }

        // Ekstensi simpan diturunkan dari MIME asli (sudah disaring mime_in),
        // bukan nama file dari klien.
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        $ext = $extMap[(string) $file->getMimeType()] ?? null;
        if ($ext === null) {
            return $this->response->json(['status' => false, 'message' => 'Format file tidak diizinkan. Gunakan JPG, PNG, WEBP, atau GIF.']);
        }

        // Kepemilikan baris diperiksa SEBELUM move: dulu file sudah menimpa foto
        // lama baru diketahui usernya tidak ada, sehingga foto lama hilang tanpa
        // pernah ada path yang tersimpan di database.
        $target = $this->authUser($id_user);
        if (! $target) {
            return $this->response->json(['status' => false, 'message' => 'User tidak ditemukan — foto tidak disimpan.']);
        }

        $targetDir = public_path().'/'.'uploads/profiles/';
        if (! is_dir($targetDir) && ! mkdir($targetDir, 0755, true)) {
            Log::error('[Useradmin::uploadFile] folder uploads/profiles gagal dibuat');

            return $this->response->json(['status' => false, 'message' => 'Foto gagal disimpan di server — coba lagi atau lapor ke pengembang.']);
        }

        $newName = 'foto_'.$id_user.'.'.$ext;
        try {
            $file->move($targetDir, $newName);
        } catch (\Throwable $e) {
            Log::error('[Useradmin::uploadFile] move gagal untuk user#'.$id_user.': '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'message' => 'Foto gagal disimpan di server — coba lagi, dan bila berulang lapor ke pengembang.',
            ]);
        }
        $src = 'uploads/profiles/'.$newName;

        $db = DB::connection();
        try {
            $db->table('users')->where('id', $id_user)->update(['foto' => $src]);
        } catch (\Throwable $e) {
            Log::error('[Useradmin::uploadFile] update kolom foto users#'.$id_user.' gagal: '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'message' => 'File foto sudah tersimpan, tapi data user gagal diperbarui — ulangi unggah foto.',
            ]);
        }

        return $this->response->json([
            'status' => true,
            'src' => url($src).'?v='.time(),
            'filename' => $newName,
            'message' => 'Foto profil berhasil diperbarui.',
        ]);
    }

    public function deleteFile(): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        $idUser = static::intVal($this->request->input('id_user'));
        if (! $this->isAdmin() && $idUser !== (int) $this->getUserId()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        if ($idUser <= 0 || ! $this->authUser($idUser)) {
            return $this->response->json(['status' => false, 'message' => 'ID User tidak valid.']);
        }

        $src = static::strVal($this->request->input('src'));
        $rel = $this->resolveProfilePath($src);
        if ($rel !== null && @unlink(public_path().'/'.$rel) === false && is_file(public_path().'/'.$rel)) {
            // File masih ada di disk: jangan laporkan penghapusan yang tidak terjadi.
            Log::error('[Useradmin::deleteFile] unlink gagal untuk '.$rel);

            return $this->response->json([
                'status' => false,
                'message' => 'File foto tidak bisa dihapus dari server — hapus kolomnya saja bila perlu.',
            ]);
        }

        $db = DB::connection();
        try {
            $db->table('users')->where('id', $idUser)->update(['foto' => null]);
        } catch (\Throwable $e) {
            Log::error('[Useradmin::deleteFile] update kolom foto users#'.$idUser.' gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Data gagal diperbarui — periksa log aplikasi.']);
        }

        return $this->response->json(['status' => true, 'message' => 'Foto profil berhasil dihapus.']);
    }

    /**
     * Normalisasi src foto profil: wajib file nyata di dalam uploads/profiles/.
     * Tanpa batas ini, src='../../.env' diikat ke public_path() . '/' sehingga pengguna ter-autentikasi
     * bisa menghapus file di luar webroot (pola yang sama sudah dipakai Dataguru::
     * resolveDeletablePath dan Settings::resolveMediaPath).
     */
    private function resolveProfilePath(?string $src): ?string
    {
        $rel = ltrim(str_replace(url('/'), '', static::strVal($src)), '/');
        $rel = str_replace('\\', '/', $rel);
        if ($rel === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $rel)) {
            return null;
        }
        if (strpos($rel, '..') !== false) {
            return null;
        }
        if (strpos($rel, 'uploads/profiles/') !== 0) {
            return null;
        }
        $abs = realpath(public_path().'/'.$rel);
        $root = realpath(public_path().'/'.'uploads/profiles');
        if ($abs === false || $root === false || strpos($abs, $root) !== 0 || ! is_file($abs)) {
            return null;
        }
        // public_path() . '/' bisa berakhir '/' (Linux) atau '\' (Windows): potong dari akar
        // yang sudah dibersihkan, lalu paksa separator maju agar sama dengan
        // nilai yang tersimpan di kolom foto.
        $rel = substr(static::strVal($abs), strlen(rtrim(public_path().'/', '/\\')) + 1);
        $rel = str_replace('\\', '/', $rel);

        // Jaga irisan: hasil harus tetap berada di bawah uploads/profiles/,
        // kalau tidak (mis. salah potong) lebih baik tolak daripada unlink
        // file yang salah.
        return strpos($rel, 'uploads/profiles/') === 0 ? $rel : null;
    }

    /** Halaman ganti password sendiri (admin berflag must_change_password diarahkan ke sini). */
    public function gantiPassword(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        return view('users.admin.ganti_password', [
            'user' => $this->getUser(),
            'judul' => 'Ganti Password',
            'subjudul' => 'Keamanan akun administrator',
        ]);
    }

    /** Simpan ganti password sendiri; wajib password lama yang benar. */
    public function simpanGantiPassword(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $userId = (int) $this->getUserId();
        $old = static::strVal($this->request->input('old_password') ?? '');
        $new = static::strVal($this->request->input('new_password') ?? '');
        $confirm = static::strVal($this->request->input('new_password_confirmation') ?? '');

        $gagal = static fn (string $pesan) => redirect()->to('admin/ganti-password')->with('error', $pesan);

        if (strlen($new) < 8 || strlen($new) > 72) {
            return $gagal('Password baru minimal 8 karakter.');
        }
        if ($confirm !== $new) {
            return $gagal('Konfirmasi password baru tidak sama.');
        }

        $row = DB::table('users')->select('password')->where('id', $userId)->first();
        if (! $row || ! Hash::check($old, static::strVal($row->password ?? ''))) {
            return $gagal('Password lama salah — password belum diubah.');
        }

        $update = ['password' => Hash::make($new)];
        if (Schema::hasColumn('users', 'must_change_password')) {
            $update['must_change_password'] = 0;
        }
        DB::table('users')->where('id', $userId)->update($update);
        $this->rotateSessionsAfterPasswordChange($userId, $new);
        $this->saveAuditLog(2, 'Admin mengganti password sendiri. UserID: '.$userId);

        return redirect()->to('admin/ganti-password')->with('success', 'Password berhasil diganti. Sesi lain telah dikeluarkan.');
    }

    public function change_password(): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->response->statusCode(403)->json(['status' => false, 'msg' => 'Akses ditolak']);
        }
        // Username selalu divalidasi; password hanya wajib bila ingin diganti
        // (kolom password dikosongkan = hanya ganti username)
        $wantPassword = trim(static::strVal($this->request->input('new'))) !== ''
            || trim(static::strVal($this->request->input('new_confirm'))) !== ''
            || trim(static::strVal($this->request->input('old'))) !== '';
        $rules = [
            'username' => 'required|string|min:4|max:30|regex:/^[A-Za-z0-9_.-]+$/',
        ];
        if ($wantPassword) {
            $rules['old'] = 'required';
            $rules['new'] = 'required|string|min:8|max:72';
            $rules['new_confirm'] = 'required|same:new';
        }

        if (! $this->validate($rules)) {
            return $this->response->json([
                'status' => false,
                'errors' => $this->validation()->getErrors(),
            ]);
        }

        $id = static::intVal($this->request->input('id'));
        $old = $this->request->input('old');
        $new = $this->request->input('new');
        $newUsername = trim(static::strVal($this->request->input('username')));

        // Non-admin hanya boleh mengganti password akunnya sendiri
        if (! $this->isAdmin() && $id !== (int) $this->getUserId()) {
            return $this->response->json(['status' => false, 'msg' => 'Akses ditolak']);
        }

        $user = $this->authUser($id);
        if (! $user) {
            return $this->response->json(['status' => false, 'msg' => 'User not found']);
        }

        // Verifikasi password lama dilakukan SEBELUM ada tulis-menulis.
        // Urutan lama (ganti password, lalu validasi rename) meninggalkan akun
        // dengan password baru ketika rename ditolak.
        if ($wantPassword && ! Hash::check(static::strVal($old), static::strVal($user->password))) {
            return $this->response->json(['status' => false, 'msg' => 'Password lama salah.']);
        }

        $msg = $wantPassword ? 'Password berhasil diubah' : 'Username berhasil diperbarui';
        $renamed = false;
        // Ganti username bila diubah (form menyediakan field username)
        if ($newUsername !== '' && strcasecmp($newUsername, static::strVal($user->username)) !== 0) {
            // users + baris master tersambung dalam satu transaksi: join
            // roster memakai username, rename separuh jalan membuat guru/siswa
            // kehilangan akunnya dan "aktifkan" lalu membuat akun kedua.
            $hasilRename = $this->authRenameUser(static::intVal($user->id), $newUsername);
            if (! $hasilRename['status']) {
                return $this->response->json(['status' => false, 'msg' => $hasilRename['message']]);
            }
            $renamed = (bool) ($hasilRename['changed'] ?? false);
            if ($renamed) {
                $msg = $wantPassword ? 'Password & username berhasil diubah' : 'Username berhasil diubah';
            }
        }

        $usernameLogin = $renamed ? $newUsername : static::strVal($user->username);
        if ($wantPassword && ! $this->authChangePassword($usernameLogin, static::strVal($old), static::strVal($new))) {
            return $this->response->json([
                'status' => false,
                'msg' => $renamed
                    ? 'Username sudah berganti, tapi password gagal diubah — ulangi ubah password.'
                    : 'Gagal mengubah password (password lama salah?)',
            ]);
        }

        if ($wantPassword) {
            if ($id === (int) $this->getUserId()) {
                // Ganti password sendiri: flag kredensial awal dibersihkan
                // dan sesi lain dicabut.
                if (Schema::hasColumn('users', 'must_change_password')) {
                    DB::table('users')->where('id', $id)->update(['must_change_password' => 0]);
                }
                $this->rotateSessionsAfterPasswordChange($id, static::strVal($new));
            } elseif ($this->isAdmin()) {
                // Admin menetapkan password untuk akun lain: pemilik akun
                // wajib menggantinya sendiri pada login berikutnya.
                $this->tandaiWajibGantiPassword($id);
            }
        }

        return $this->response->json(['status' => true, 'msg' => $msg]);
    }
}

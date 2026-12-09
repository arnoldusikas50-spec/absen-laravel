<?php

namespace App\Http\Controllers;

use App\Models\AuthModel;
use App\Models\LogModel;
use App\Models\SettingsModel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Handles user authentication (login, logout, registration)
 */
class AuthController extends BaseController
{
    protected LogModel $logModel;

    protected SettingsModel $settingsModel;

    public function __construct()
    {
        parent::__construct();
        $this->authModel = new AuthModel;
        $this->logModel = new LogModel;
        $this->settingsModel = new SettingsModel;
    }

    /**
     * Halaman login utama — semua role (Admin, Guru, Siswa)
     * Route: GET /auth
     */
    public function index()
    {
        // siswa -> siswa/presensi, guru -> presensi, lainnya -> dashboard).
        if (auth()->check()) {
            $this->loginUser((int) auth()->id());

            return redirect()->to($this->determineRedirect(
                (object) [
                    'role_name' => auth()->user()?->role_name,
                    'company' => auth()->user()?->company,
                ],
                false
            ));
        }

        $data['setting'] = $this->getSettingRow();

        return view('backend.login', $data);
    }

    /**
     * Halaman login siswa — redirect ke halaman login utama
     * Route: GET /auth/siswa
     */
    public function siswa()
    {
        return redirect()->to('auth');
    }

    /**
     * Handle login POST request
     */
    public function login()
    {

        try {
            $success = false;
            $message = '';
            $role = '0';
            $dataUser = null;
            $errors = [];

            $cbtOnly = $this->request->input('cbt-only') === '1';
            $redirectUrl = url('dashboard');

            if (strtolower($this->request->method()) === 'post') {
                // Validation — tidak perlu login_variant lagi
                $rules = [
                    'username' => 'required|string|min:3|max:50',
                    'password' => 'required|string|min:4|max:50',
                ];

                if (! $this->validate($rules)) {
                    $validation = $this->validation();
                    $message = 'Username atau Password salah!';
                    $errors = [
                        'username' => $validation->getError('username'),
                        'password' => $validation->getError('password'),
                    ];

                    return $this->respond(false, $message, null, $errors);
                }

                $username = (string) $this->request->input('username');
                $password = (string) $this->request->input('password');

                // Lockout per-username: 3x gagal dalam 5 menit. Dedup
                // enforcement sudah di RateLimiter (tabel login_attempts
                // hanya lagi dipakai sebagai jejak audit untuk daftar user).
                $detikKunci = 300;
                $userKey = 'login_user_'.md5(Str::lower($username));
                if (RateLimiter::tooManyAttempts($userKey, 3)) {
                    $message = 'Anda sudah 3x melakukan percobaan login. Silakan tunggu 5 menit atau hubungi Administrator.';

                    return $this->respond(false, $message);
                }

                // Throttle tambahan per-IP: lockout di atas hanya mengunci satu
                // username, sehingga penyerang bisa menyemprot banyak username.
                // Hanya kegagalan yang dihitung agar login massal sah (mis. satu
                // IP NAT sekolah) tidak ikut terkunci.
                $ipKey = 'login_ip_'.md5((string) $this->request->ip());
                if (RateLimiter::tooManyAttempts($ipKey, 30)) {
                    $message = 'Terlalu banyak percobaan login dari jaringan ini. Silakan tunggu 5 menit.';

                    return $this->respond(false, $message);
                }

                // Get user
                $user = $this->findUserForLogin($username);

                if ($user) {
                    $roleName = strtolower($user->role_name ?? '');

                    // Cek apakah siswa aktif (hanya untuk role siswa)
                    $dataUser = $this->findSiswaAktif($username);
                    $isSiswa = $dataUser !== null;

                    // PDO mengembalikan kolom integer sebagai int, bukan string
                    if ($isSiswa && isset($dataUser->status) && (string) $dataUser->status !== '1') {
                        return $this->respond(false, 'Akun Anda dinonaktifkan!');
                    }

                    if ((string) $user->active === '1') {
                        // Verify password
                        if (Hash::check((string) $password, (string) $user->password)) {
                            $role = $user->role;

                            // Guard Laravel menangani sesi (regenerate ID anti
                            // session-fixation), sinkronisasi role lewat model
                            // User, dan recaller terenkripsi bila $remember.
                            // Remember-me 30 hari hanya untuk guru & siswa;
                            // admin dikecualikan demi keamanan.
                            $remember = in_array($roleName, ['guru', 'siswa'], true);
                            $this->loginUser((int) $user->id, $remember);

                            RateLimiter::clear($userKey);
                            $this->authModel->resetErrorLogin($username);
                            $message = 'Login berhasil';
                            $success = true;
                            $redirectUrl = $this->determineRedirect($user, $cbtOnly);

                            // Log with explicit userId since session might not be committed yet
                            $this->saveAuditLog(1, 'Login', (int) $user->id);
                        } else {
                            // Wrong password — catat audit + hit limiter.
                            $this->authModel->errorLogin([
                                'ip_address' => $this->request->ip(),
                                'login' => $username,
                                'time' => time(),
                            ]);
                            RateLimiter::hit($userKey, $detikKunci);
                            RateLimiter::hit($ipKey, $detikKunci);
                            $message = 'Username atau Password salah!';
                        }
                    } else {
                        RateLimiter::hit($ipKey, $detikKunci);
                        $message = 'Akun Anda dinonaktifkan!';
                    }
                } else {
                    RateLimiter::hit($ipKey, $detikKunci);
                    $message = 'Akun tidak terdaftar!';
                }
            }

            $respData = [
                'role' => $role,
                'user' => $dataUser,
                'url' => 'dashboard',
                'redirect' => $redirectUrl,
            ];

            return $this->respond($success, $message, $respData, $errors);

        } catch (\Throwable $th) {
            Log::error('[Auth::login] '.$th->getMessage().' di '.$th->getFile().':'.$th->getLine());

            return $this->respond(false, 'Terjadi kesalahan pada server. Silakan coba lagi.');
        }
    }

    /**
     * Determine redirect URL based on user role
     */
    private function determineRedirect(?object $user, bool $cbtOnly): string
    {
        $default = url('dashboard');

        if (! $user) {
            return $default;
        }

        // Akun multi-sekolah (kolom `company`) dulu diarahkan ke '/sekolahpanel',
        // tetapi halaman itu tidak ada di build ini (404). Sementara ini mereka
        // memakai alur berbasis role di bawah sampai panelnya ditambahkan.

        $roleName = strtolower($user->role_name ?? '');

        if ($cbtOnly && $roleName === 'siswa') {
            return url('dashboard');
        }

        if ($roleName === 'siswa') {
            return url('siswa/presensi');
        }

        // Guru → halaman presensi (absensi harian)
        if ($roleName === 'guru') {
            return url('presensi');
        }

        // Admin → dashboard
        if ($roleName === 'admin') {
            return url('dashboard');
        }

        return $default;
    }

    /**
     * Handle logout - redirect ke /auth
     */
    public function logout()
    {
        $this->saveAuditLog(2, 'Logout');
        // auth()->logout() me-rotasi remember_token (mencabut recaller di
        // server) dan menghapus cookie recaller bawaan Laravel.
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->to('auth')->with('success', 'Anda telah berhasil keluar.');
    }

    /**
     * Cari user aktif beserta nama grup untuk proses login.
     */
    private function findUserForLogin(string $username): ?object
    {
        try {
            return DB::table('users as a')
                ->select('a.*', 'b.user_id', 'b.group_id', 'c.id as role', 'c.name as role_name', 'c.description')
                ->join('users_groups as b', 'a.id', '=', 'b.user_id')
                ->join('groups as c', 'b.group_id', '=', 'c.id')
                ->where('a.username', $username)
                ->first();
        } catch (\Throwable $e) {
            Log::error('[Auth::findUserForLogin] '.$e->getMessage());

            return null;
        }
    }

    private function findUserById(int $id): ?object
    {
        try {
            return DB::table('users')->where('id', $id)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function findSiswaAktif(string $username): ?object
    {
        try {
            return DB::table('master_siswa as a')
                ->select('a.id_siswa', 'b.status')
                ->leftJoin('buku_induk as b', 'a.id_siswa', '=', 'b.id_siswa')
                ->where('a.username', $username)
                ->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Masukkan user ke guard 'web' Laravel. Dipanggil setelah login sukses,
     * dari halaman /auth yang sudah login, dan oleh RememberLogin bawaan
     * (recaller cookie). $remember mengaktifkan cookie "ingat saya" 30 hari.
     */
    private function loginUser(int $userId, bool $remember = false): void
    {
        if ($userId <= 0 || auth()->check()) {
            return;
        }
        try {
            $user = User::query()->find($userId);
            if (! $user) {
                return;
            }
            // auth()->login() me-regenerate ID sesi (anti session-fixation),
            // menulis password_hash_web untuk invalidasi ganti password, dan
            // mengantre recaller terenkripsi bila $remember aktif.
            auth()->login($user, $remember);
            if ($remember) {
                DB::table('users')->where('id', $userId)
                    ->update(['remember_issued_at' => time()]);
            }
        } catch (\Throwable $e) {
            Log::error('[Auth::loginUser] '.$e->getMessage());
        }
    }
}

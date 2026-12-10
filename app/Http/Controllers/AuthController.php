<?php

namespace App\Http\Controllers;

use App\Models\AuthModel;
use App\Models\LogModel;
use App\Models\SettingsModel;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\PasswordBroker as PasswordBrokerContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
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
    public function index(): mixed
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
    public function siswa(): mixed
    {
        return redirect()->to('auth');
    }

    /**
     * Handle login POST request
     */
    public function login(): mixed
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
                    // Tanpa minimum di login: kekuatan password ditegakkan
                    // saat pembuatan/pergantian (min. 8). Login harus tetap
                    // menerima password lama yang sah (<8) dan yang >50
                    // karakter dari jalur pembuatan mana pun (maks. 72).
                    'password' => 'required|string|max:72',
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

                $username = static::strVal($this->request->input('username'));
                $password = static::strVal($this->request->input('password'));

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
                    $roleName = strtolower(static::strVal($user->role_name ?? ''));

                    // Cek apakah siswa aktif (hanya untuk role siswa)
                    $dataUser = $this->findSiswaAktif($username);
                    $isSiswa = $dataUser !== null;
                    $siswaNonaktif = $isSiswa && isset($dataUser->status) && static::strVal($dataUser->status) !== '1';

                    // Password selalu diverifikasi lebih dulu (termasuk untuk
                    // akun nonaktif): pesan "dinonaktifkan" hanya boleh keluar
                    // setelah kredensial terbukti benar, supaya respons tidak
                    // bisa dipakai memetakan username/status akun (enumerasi).
                    // PDO mengembalikan kolom integer sebagai int, bukan string.
                    $akunAktif = static::strVal($user->active) === '1' && ! $siswaNonaktif;
                    $passwordOk = Hash::check(static::strVal($password), static::strVal($user->password));

                    if ($akunAktif && $passwordOk) {
                        $role = $user->role;

                        // Guard Laravel menangani sesi (regenerate ID anti
                        // session-fixation), sinkronisasi role lewat model
                        // User, dan recaller terenkripsi bila $remember.
                        // Remember-me 30 hari hanya untuk guru & siswa;
                        // admin dikecualikan demi keamanan.
                        $remember = in_array($roleName, ['guru', 'siswa'], true);
                        $this->loginUser(static::intVal($user->id), $remember);

                        RateLimiter::clear($userKey);
                        $this->authModel->resetErrorLogin($username);
                        $message = 'Login berhasil';
                        $success = true;
                        $redirectUrl = $this->determineRedirect($user, $cbtOnly);

                        // Log with explicit userId since session might not be committed yet
                        $this->saveAuditLog(1, 'Login', static::intVal($user->id));
                    } elseif ($passwordOk) {
                        // Kredensial benar tapi akun nonaktif.
                        RateLimiter::hit($ipKey, $detikKunci);
                        $message = 'Akun Anda dinonaktifkan!';
                    } else {
                        // Wrong password — catat audit + hit limiter. Pesan
                        // generik yang sama untuk semua kegagalan.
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
                    // Username tidak ada: jalankan Hash::check terhadap hash
                    // dummy agar waktu respons menyamai verifikasi sungguhan,
                    // lalu pesan generik yang sama (anti user-enumeration).
                    Hash::check(static::strVal($password), Hash::make(Str::random(32)));
                    RateLimiter::hit($ipKey, $detikKunci);
                    $message = 'Username atau Password salah!';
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
     * Halaman "Lupa password" — reset mandiri lewat email (Password Broker).
     * Sebelumnya satu-satunya jalan adalah admin me-reset ke password
     * default yang diketahui publik.
     */
    public function forgotPassword(): mixed
    {
        return view('backend.forgot_password');
    }

    /** Kirim tautan reset. Respons selalu generik agar tidak membocorkan email terdaftar. */
    public function sendResetLink(): mixed
    {
        $email = strtolower(trim(static::strVal($this->request->input('email'))));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return redirect()->to('lupa-password')->with('error', 'Format email tidak valid.');
        }

        try {
            $status = Password::sendResetLink(['email' => $email]);
        } catch (\Throwable $e) {
            Log::error('[Auth::sendResetLink] '.$e->getMessage());

            return redirect()->to('lupa-password')->with('error', 'Pengiriman tautan reset gagal. Coba lagi atau hubungi admin sekolah.');
        }

        if ($status === PasswordBrokerContract::RESET_THROTTLED) {
            return redirect()->to('lupa-password')->with('error', 'Tautan reset baru saja dikirim. Tunggu beberapa menit sebelum meminta lagi.');
        }

        // RESET_LINK_SENT maupun INVALID_USER sama-sama menjawab generik.
        return redirect()->to('auth')->with('success', 'Jika email tersebut terdaftar, tautan untuk mengatur ulang kata sandi telah dikirim. Periksa kotak masuk email Anda.');
    }

    /** Form atur password baru dari tautan email. */
    public function resetPasswordForm(string $token): mixed
    {
        $email = strtolower(trim(static::strVal($this->request->query('email'))));

        return view('backend.reset_password', [
            'token' => $token,
            'email' => $email,
        ]);
    }

    /** Simpan password baru dari tautan reset yang sah. */
    public function resetPasswordSubmit(): mixed
    {
        $email = strtolower(trim(static::strVal($this->request->input('email'))));
        $token = trim(static::strVal($this->request->input('token')));
        $password = static::strVal($this->request->input('password'));
        $confirm = static::strVal($this->request->input('password_confirmation'));

        $kembali = static fn (string $pesan) => redirect()->to($token !== '' ? 'reset-password/'.$token.'?email='.urlencode($email) : 'lupa-password')->with('error', $pesan);

        if ($token === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return redirect()->to('lupa-password')->with('error', 'Tautan reset tidak valid. Minta tautan baru lewat halaman Lupa Password.');
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            return $kembali('Password baru minimal 8 karakter.');
        }
        if ($confirm !== $password) {
            return $kembali('Konfirmasi password baru tidak sama.');
        }

        try {
            $status = Password::reset(
                [
                    'email' => $email,
                    'password' => $password,
                    'password_confirmation' => $confirm,
                    'token' => $token,
                ],
                function (Authenticatable $user) use ($password): void {
                    $userIdRaw = $user->getAuthIdentifier();
                    $model = is_numeric($userIdRaw) ? User::query()->find((int) $userIdRaw) : null;
                    if ($model === null) {
                        return;
                    }
                    $model->password = Hash::make($password);
                    if (Schema::hasColumn('users', 'must_change_password')) {
                        $model->must_change_password = false;
                    }
                    $model->save();

                    // Cabut remember-me lama: recaller di perangkat lain
                    // tidak boleh tetap memberinya jalan masuk.
                    if (Schema::hasColumn('users', 'remember_token')) {
                        DB::table('users')->where('id', (int) $userIdRaw)
                            ->update(['remember_token' => Str::random(60)]);
                    }
                }
            );
        } catch (\Throwable $e) {
            Log::error('[Auth::resetPasswordSubmit] '.$e->getMessage());

            return $kembali('Pengaturan ulang password gagal. Coba lagi atau hubungi admin sekolah.');
        }

        if ($status === PasswordBrokerContract::PASSWORD_RESET) {
            $userId = static::intVal(DB::table('users')->where('email', $email)->value('id'));
            if ($userId > 0) {
                $this->saveAuditLog(2, 'Reset password mandiri via email. UserID: '.$userId, $userId);
            }

            return redirect()->to('auth')->with('success', 'Password berhasil diatur ulang. Silakan login dengan password baru.');
        }

        return $kembali('Tautan reset tidak valid atau sudah kedaluwarsa. Minta tautan baru lewat halaman Lupa Password.');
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

        $roleName = strtolower(static::strVal($user->role_name ?? ''));

        if ($cbtOnly && $roleName === 'siswa') {
            return url('dashboard');
        }

        if ($roleName === 'siswa') {
            return url('siswa/presensi');
        }

        if ($roleName === 'ortu') {
            return url('ortu/presensi');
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
    public function logout(): mixed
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
    private function findUserForLogin(string $username): ?\stdClass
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

    private function findSiswaAktif(string $username): ?\stdClass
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

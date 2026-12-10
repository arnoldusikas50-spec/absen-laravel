<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\AttendanceSettingsHelper;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Guru Controller untuk login/logout aplikasi presensi guru.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class SesiGuruController extends BaseController
{
    use AttendanceSettingsHelper;

    protected AttendanceModel $attendanceModel;

    protected AttendanceSettingModel $settingModel;

    protected LeaveModel $leaveModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->settingModel = new AttendanceSettingModel;
        $this->leaveModel = new LeaveModel;
        $this->authModel = new AuthModel;
    }

    /**
     * Show attendance page (mobile)
     */
    public function loginPage(): mixed
    {
        if (auth()->check()) {
            if ($this->isAdmin()) {
                return redirect()->to('admin/presensi');
            }

            return redirect()->to('presensi');
        }

        $setting = $this->settingModel->first();
        if (! $setting) {
            $setting = $this->getDefaultSettings();
        }

        return view('members.guru.absen_login', ['setting' => $setting]);
    }

    public function loginAuth(): mixed
    {
        $username = trim(static::strVal($this->request->input('username')));
        $password = static::strVal($this->request->input('password') ?? '');

        if ($username === '' || $password === '') {
            return $this->respond(false, 'Username dan Password wajib diisi');
        }

        // Brute-force: batasi per IP+username seperti endpoint presensi lain.
        // Fail-closed: bila throttler gagal (cache/DB bermasalah), login
        // ditolak — bukan dilanjutkan tanpa batas. Kegagalan itu sendiri
        // dicatat agar terlihat di log, dan administrator dapat memakai
        // login utama (/auth) yang throttler-nya terpisah.
        try {

            $throttleKey = 'applogin_'.md5($this->request->ip().'|'.strtolower(static::strVal($username)));
            if ($this->throttleCheck($throttleKey, 5, 60) === false) {
                return $this->respond(false, 'Terlalu banyak percobaan login. Coba lagi dalam 1 menit.', null, null, 429);
            }
        } catch (\Throwable $e) {
            Log::error('[SesiGuru::loginAuth] throttler gagal, login ditolak (fail-closed): '.$e->getMessage());

            return $this->respond(false, 'Terlalu banyak percobaan login. Coba lagi dalam 1 menit.', null, null, 429);
        }

        $user = $this->authModel->login($username);

        // Pesan disamakan agar tidak bisa dipakai menebak username terdaftar.
        if (! $user || static::strVal($user->active) !== '1' || ! Hash::check(static::strVal($password), static::strVal($user->password))) {
            return $this->respond(false, 'Username atau Password salah!');
        }

        // Check if user is Guru or Admin
        $db = DB::connection();
        $userGroup = $db->table('users_groups as ug')
            ->select('g.name as group_name')
            ->join('groups as g', 'g.id', '=', 'ug.group_id')
            ->where('ug.user_id', $user->id)
            ->first();

        $groupName = strtolower((string) ($userGroup->group_name ?? $user->role_name ?? ''));
        if (! in_array($groupName, ['guru', 'admin'], true)) {
            return $this->respond(false, 'Akses ditolak: Hanya akun Guru atau Admin yang diizinkan.');
        }

        // Guard Laravel menangani sesi (regenerate ID anti session-fixation)
        // dan middleware 'auth'/'role' langsung mengenali user.
        // Remember-me 30 hari hanya untuk guru; admin dikecualikan.
        $remember = $groupName === 'guru';
        auth()->loginUsingId(static::intVal($user->id), $remember);
        if ($remember) {
            DB::table('users')->where('id', static::intVal($user->id))
                ->update(['remember_issued_at' => time()]);
        }

        $redirectUrl = $groupName === 'guru' ? url('presensi') : url('dashboard');

        return $this->respond(true, 'Login berhasil', ['redirect' => $redirectUrl]);
    }

    public function logoutApp(): mixed
    {
        $this->saveAuditLog(2, 'Logout');
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->to('/');
    }

    // ==========================================
    // GOOGLE AUTH INTEGRATION
    // ==========================================

    /**
     * Token CSRF segar untuk halaman mobile yang lama terbuka.
     * GET /presensi/csrf-refresh — cookie CSRF kedaluwarsa 2 jam sementara
     * halaman PWA bisa terbuka semalaman; submit dengan token basi menjawab
     * 403 tanpa pesan yang bisa ditindaklanjuti. Mobile memanggil ini sekali
     * saat submit ditolak 403 lalu mengulang submit dengan token baru.
     * GET tidak melewati filter CSRF sehingga aman dipanggil kapan pun.
     */
    public function csrfRefresh(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->response->statusCode(403)
                ->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        return $this->response
            ->header('Cache-Control', 'no-store, max-age=0')
            ->json([
                'status' => true,
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
    }
}

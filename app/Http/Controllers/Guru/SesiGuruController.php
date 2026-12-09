<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\AttendanceSettingsHelper;
use App\Libraries\RememberLogin;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Guru Controller untuk login/logout aplikasi presensi guru.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class SesiGuruController extends BaseController
{
    use AttendanceSettingsHelper;

    protected $attendanceModel;

    protected $settingModel;

    protected $leaveModel;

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
    public function loginPage()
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

    public function loginAuth()
    {
        $username = trim((string) $this->request->input('username'));
        $password = (string) ($this->request->input('password') ?? '');

        if ($username === '' || $password === '') {
            return $this->respond(false, 'Username dan Password wajib diisi');
        }

        // Brute-force: batasi per IP+username seperti endpoint presensi lain.
        try {

            $throttleKey = 'applogin_'.md5($this->request->ip().'|'.strtolower($username));
            if ($this->throttleCheck($throttleKey, 5, 60) === false) {
                return $this->respond(false, 'Terlalu banyak percobaan login. Coba lagi dalam 1 menit.', null, null, 429);
            }
        } catch (\Throwable $e) {
            // Throttler tidak tersedia → lanjut; verifikasi password tetap berlaku.
        }

        $user = $this->authModel->login($username);

        // Pesan disamakan agar tidak bisa dipakai menebak username terdaftar.
        if (! $user || (string) $user->active !== '1' || ! Hash::check((string) $password, (string) $user->password)) {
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

        // Identitas guru diambil dari relasi id_user. Pencarian berdasarkan
        // nama bisa menempelkan sesi ke guru yang salah.
        $guru = $db->table('master_guru')->where('id_user', $user->id)->first();
        if (! $guru) {
            $guru = $db->table('master_guru')->where(function ($q) {
                $q->where('nip', $username)->orWhere('kode_guru', $username);
            })->first();
        }

        // Cegah session fixation.
        $this->session->regenerate(true);

        $this->session->set([
            'user_id' => $user->id,
            'username' => $user->username,
            'nama' => $user->first_name.($user->last_name ? ' '.$user->last_name : ''),
            'email' => $user->email,
            'role' => $user->group_id,
            'role_name' => $groupName,
            'foto' => $user->foto,
            'is_login' => true,
            'login_variant' => 'staff',
            'id_guru' => $guru ? $guru->id_guru : 0,
        ]);

        $redirectUrl = $groupName === 'guru' ? url('presensi') : url('dashboard');

        // PWA "tetap login" 30 hari — hanya guru (admin dikecualikan).
        if ($groupName === 'guru') {
            RememberLogin::issue((int) $user->id);
        }

        return $this->respond(true, 'Login berhasil', ['redirect' => $redirectUrl]);
    }

    public function logoutApp()
    {
        RememberLogin::clear();
        session()->flush();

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
    public function csrfRefresh()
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

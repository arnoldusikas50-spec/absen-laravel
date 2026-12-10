<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Services\FaceDescriptorService;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk registrasi wajah dan login Google guru.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class GoogleFaceController extends BaseController
{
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

    private function getGoogleClientId(): string
    {
        $db = DB::connection();
        if (Schema::hasTable('absensi_setting') && Schema::hasColumn('absensi_setting', 'google_client_id')) {
            $row = $db->table('absensi_setting')->select('google_client_id')->orderBy('id', 'asc')->limit(1)->first();
            if (! empty($row->google_client_id)) {
                return trim(static::strVal($row->google_client_id));
            }
        }
        $env = getenv('GOOGLE_OAUTH_CLIENT_ID') ?: ($_ENV['GOOGLE_OAUTH_CLIENT_ID'] ?? ($_SERVER['GOOGLE_OAUTH_CLIENT_ID'] ?? ''));

        return trim(static::strVal($env));
    }

    private function getGoogleClientSecret(): string
    {
        $db = DB::connection();
        if (Schema::hasTable('absensi_setting') && Schema::hasColumn('absensi_setting', 'google_client_secret')) {
            $row = $db->table('absensi_setting')->select('google_client_secret')->orderBy('id', 'asc')->limit(1)->first();
            if (! empty($row->google_client_secret)) {
                return trim(static::strVal($row->google_client_secret));
            }
        }
        $env = getenv('GOOGLE_OAUTH_CLIENT_SECRET') ?: ($_ENV['GOOGLE_OAUTH_CLIENT_SECRET'] ?? ($_SERVER['GOOGLE_OAUTH_CLIENT_SECRET'] ?? ''));

        return trim(static::strVal($env));
    }

    public function google(): mixed
    {
        // 1. Check if configured
        $clientId = $this->getGoogleClientId();
        $clientSecret = $this->getGoogleClientSecret();

        $placeholders = ['YOUR_CLIENT_ID_HERE', 'YOUR_CLIENT_ID', 'YOUR_GOOGLE_CLIENT_ID', 'YOUR_CLIENT_SECRET_HERE', 'YOUR_CLIENT_SECRET', 'YOUR_GOOGLE_CLIENT_SECRET', ''];

        if (in_array($clientId, $placeholders) || in_array($clientSecret, $placeholders)) {
            return redirect()->to('auth')->with('error', 'Google Auth belum dikonfigurasi. Harap isi Client ID & Client Secret di Pengaturan Presensi atau file .env.');
        }

        // 2. Prepare Params
        $redirectUri = url('presensi/google-callback');

        // Generate Random State
        $state = bin2hex(random_bytes(16));
        session()->put('oauth2_state', $state);

        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'access_type' => 'offline',
            'prompt' => 'select_account',
        ];

        $url = 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query($params);

        return redirect()->to($url);
    }

    public function googleCallback(): mixed
    {
        $code = $this->request->query('code');
        $state = $this->request->query('state');
        $error = $this->request->query('error');
        $savedState = session()->get('oauth2_state');

        if ($error) {
            return redirect()->to('auth')->with('error', 'Login Google dibatalkan: '.e($error));
        }

        if (! $code) {
            return redirect()->to('auth')->with('error', 'Gagal login dengan Google (Otorisasi tidak memberikan kode verifikasi).');
        }

        if (! $state || ! $savedState || ! hash_equals(static::strVal($savedState), static::strVal($state))) {
            session()->remove('oauth2_state');

            return redirect()->to('auth')->with('error', 'Sesi login Google telah kedaluwarsa. Silakan klik tombol Google lagi.');
        }

        session()->remove('oauth2_state');

        $redirectUri = url('presensi/google-callback');

        // 2. Exchange Code for Token

        try {
            $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'client_id' => $this->getGoogleClientId(),
                'client_secret' => $this->getGoogleClientSecret(),
                'code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => $redirectUri,
            ]);

            $tokenData = json_decode($response->body(), true);
            if (! is_array($tokenData)) {
                $tokenData = [];
            }

            if (! isset($tokenData['access_token'])) {
                Log::error('Google Auth Token Error: '.json_encode($tokenData));
                $errMsg = $tokenData['error_description'] ?? ($tokenData['error'] ?? 'Gagal verifikasi token ke Google');

                return redirect()->to('auth')->with('error', 'Gagal verifikasi ke Google: '.static::strVal($errMsg));
            }

            // 3. Get User Info
            $userResponse = Http::withHeaders([
                'Authorization' => 'Bearer '.static::strVal($tokenData['access_token']),
            ])->get('https://www.googleapis.com/oauth2/v2/userinfo');

            $userData = json_decode($userResponse->body(), true);
            if (! is_array($userData)) {
                $userData = [];
            }
            $email = trim(static::strVal($userData['email'] ?? ''));

            if (empty($email)) {
                return redirect()->to('auth')->with('error', 'Email tidak ditemukan dari profil akun Google Anda.');
            }

            // Email yang belum diverifikasi pemiliknya di Google tidak
            // boleh menjadi kunci pengaitan akun: siapa pun dapat membuat
            // akun Google dengan alamat yang belum terverifikasi.
            $emailVerified = $userData['email_verified'] ?? null;
            if ($emailVerified !== true && $emailVerified !== 'true' && $emailVerified !== 1 && $emailVerified !== '1') {
                return redirect()->to('auth')->with('error', 'Email Google Anda belum terverifikasi. Verifikasi dulu di akun Google Anda, lalu coba lagi.');
            }

            // 4. Check DB for matching user
            $db = DB::connection();

            // 4a. Find by users.email
            $user = $db->table('users as a')
                ->select('a.*', 'b.group_id', 'c.name as role_name')
                ->leftJoin('users_groups as b', 'a.id', '=', 'b.user_id')
                ->leftJoin('groups as c', 'b.group_id', '=', 'c.id')
                ->where('LOWER(a.email)', strtolower(static::strVal($email)))
                ->first();

            // 4b. If not found, check master_guru.email
            if (! $user) {
                $guruRow = $db->table('master_guru')
                    ->where('LOWER(email)', strtolower(static::strVal($email)))
                    ->first();

                if ($guruRow && ! empty($guruRow->id_user)) {
                    $user = $db->table('users as a')
                        ->select('a.*', 'b.group_id', 'c.name as role_name')
                        ->leftJoin('users_groups as b', 'a.id', '=', 'b.user_id')
                        ->leftJoin('groups as c', 'b.group_id', '=', 'c.id')
                        ->where('a.id', $guruRow->id_user)
                        ->first();

                    // Backfill email to users table if missing
                    if ($user && empty($user->email)) {
                        $db->table('users')->where('id', $user->id)->update(['email' => $email]);
                    }
                }
            }

            if (! $user) {
                return redirect()->to('auth')->with('error', 'Email Google ('.e($email).') belum terdaftar pada akun Guru / Pengguna.');
            }

            if (static::strVal($user->active) !== '1') {
                return redirect()->to('auth')->with('error', 'Akun Anda ('.e($email).') saat ini dinonaktifkan.');
            }

            // 5. Resolve role
            $groupName = strtolower(trim(static::strVal($user->role_name ?? '')));
            if ($groupName === '') {
                $groupName = ['1' => 'admin', '2' => 'guru', '3' => 'siswa'][static::strVal($user->group_id)] ?? '';
            }

            // Login Google hanya untuk staf. Tanpa whitelist ini akun siswa
            // (atau user tanpa grup) akan diberi role_name 'Guru' dan lolos
            // pemeriksaan inGroup('guru') di seluruh endpoint /presensi.
            if (! in_array($groupName, ['guru', 'admin'], true)) {
                return redirect()->to('auth')->with('error', 'Akun ini tidak diizinkan login melalui Google.');
            }

            // 6. Login Success — guard Laravel menangani regenerate ID sesi
            // (anti session-fixation) dan middleware 'auth'/'role' langsung
            // mengenali user. Remember-me 30 hari hanya untuk guru.
            $remember = $groupName === 'guru';
            auth()->loginUsingId(static::intVal($user->id), $remember);
            if ($remember) {
                DB::table('users')->where('id', static::intVal($user->id))
                    ->update(['remember_issued_at' => time()]);
            }

            if ($groupName === 'admin') {
                return redirect()->to('admin/presensi');
            }

            return redirect()->to('presensi');

        } catch (\Throwable $e) {
            Log::error('Google Auth Exception: '.$e->getMessage());

            return redirect()->to('auth')->with('error', 'Terjadi kesalahan sistem saat login Google. Silakan coba lagi.');
        }
    }

    /**
     * Register Face Descriptor for Face Recognition
     */
    public function registerFace(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $descriptor = static::strVal($this->request->input('face_descriptor'));
        if (empty($descriptor)) {
            return $this->respond(false, 'Data wajah tidak ditemukan');
        }

        $arr = json_decode($descriptor, true);
        if (! is_array($arr) || count($arr) !== 128) {
            return $this->respond(false, 'Data wajah tidak valid');
        }

        try {
            $db = DB::connection();
            $forge = (new SchemaForge);
            $userId = auth()->id();

            // Auto-create face_descriptor column if missing
            if (! Schema::hasColumn('users', 'face_descriptor')) {
                $forge->addColumn('users', [
                    'face_descriptor' => [
                        'type' => 'TEXT',
                        'null' => true,
                    ],
                ]);
            }

            // Check if user already has a face descriptor
            $user = $db->table('users')
                ->select('face_descriptor')
                ->where('id', $userId)
                ->first();

            $existingFace = ! empty($user->face_descriptor);

            // Pendaftaran pertama (belum punya wajah): MASUK ANTREAN
            // PERSETUJUAN ADMIN, sama seperti perubahan wajah. Dulu langsung
            // aktif tanpa verifikasi apa pun — akun yang diambil alih sebelum
            // wajahnya terdaftar dapat mendaftarkan wajah penyerang sebagai
            // pemilik sah permanen. Selama menunggu, guru dapat absen lewat
            // QR/NFC/manual.
            if (! $existingFace) {
                if (! Schema::hasTable('face_registration_requests')) {
                    return $this->respond(false, 'Pengajuan wajah belum dapat diproses karena tabel pengajuan belum tersedia. Hubungi admin sekolah.');
                }

                $pendingFirst = $db->table('face_registration_requests')
                    ->where('user_id', $userId)
                    ->where('status', 'pending')
                    ->count();
                if ($pendingFirst > 0) {
                    return $this->respond(false, 'Pengajuan pendaftaran wajah Anda masih menunggu persetujuan admin.');
                }

                $db->table('face_registration_requests')->insert([
                    'user_id' => $userId,
                    'face_descriptor' => FaceDescriptorService::encrypt($descriptor),
                    'status' => 'pending',
                    'keterangan' => 'Pendaftaran pertama — menunggu verifikasi admin',
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                $this->saveAuditLog(2, 'Guru mengajukan pendaftaran wajah pertama (pending admin). UserID: '.static::intVal($userId), static::intVal($userId));

                return $this->respond(true, 'Pengajuan wajah terkirim. Menunggu persetujuan admin sebelum dapat dipakai untuk absensi wajah — sementara itu gunakan absen QR/NFC/manual.');
            }

            // Perubahan wajah berikutnya: WAJIB persetujuan admin (anti titip absen —
            // sebelumnya overwrite langsung + auto-approve request pending).
            if (Schema::hasTable('face_registration_requests')) {
                $pending = $db->table('face_registration_requests')
                    ->where('user_id', $userId)
                    ->where('status', 'pending')
                    ->count();
                if ($pending > 0) {
                    return $this->respond(false, 'Pengajuan perubahan wajah Anda masih menunggu persetujuan admin.');
                }

                // Batasi pergantian wajah: maksimal 1x per 30 hari
                $lastApproved = $db->table('face_registration_requests')
                    ->where('user_id', $userId)
                    ->where('status', 'approved')
                    ->orderBy('updated_at', 'desc')
                    ->first();
                if ($lastApproved && ! empty($lastApproved->updated_at)
                    && (time() - strtotime(static::strVal($lastApproved->updated_at))) < 30 * 86400) {
                    return $this->respond(false, 'Data wajah hanya dapat diganti 1x per 30 hari. Hubungi admin bila mendesak.');
                }

                $db->table('face_registration_requests')->insert([
                    'user_id' => $userId,
                    'face_descriptor' => FaceDescriptorService::encrypt($descriptor),
                    'status' => 'pending',
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                return $this->respond(true, 'Pengajuan perubahan wajah terkirim. Wajah lama tetap berlaku hingga admin menyetujui.');
            }

            // Fallback bila tabel request belum ada: tolak perubahan demi keamanan
            return $this->respond(false, 'Perubahan wajah membutuhkan persetujuan admin. Hubungi admin sekolah.');
        } catch (\Throwable $e) {
            Log::error('Register Face Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal mendaftarkan wajah', null, null, 500);
        }
    }

    public function getFaceRegistrationStatus(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = auth()->id();

        try {
            $db = DB::connection();

            $user = $db->table('users')
                ->select('face_descriptor')
                ->where('id', $userId)
                ->first();

            $hasFace = ! empty($user->face_descriptor);
            $pending = null;

            if (Schema::hasTable('face_registration_requests')) {
                $pending = $db->table('face_registration_requests')
                    ->select('id', 'status', 'keterangan', 'created_at', 'updated_at')
                    ->where('user_id', $userId)
                    ->orderBy('created_at', 'desc')
                    ->limit(1)
                    ->first();
            }

            return $this->respond(true, 'Status wajah', [
                'has_face' => $hasFace,
                'pending_request' => $pending ? $pending->status : null,
                'request_data' => $pending,
            ]);
        } catch (\Throwable $e) {
            return $this->respond(false, 'Gagal mendapatkan status', null, null, 500);
        }
    }
}

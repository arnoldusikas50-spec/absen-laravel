<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\ResolveIdGuruHelper;
use App\Libraries\TelegramLink;
use App\Libraries\WhatsAppLink;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Models\UserNotifikasiModel;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk profil guru yang sedang login.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class ProfilController extends BaseController
{
    use ResolveIdGuruHelper;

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
     * Update Profile Data
     */
    public function updateProfile(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        try {
            $userId = (int) auth()->id();
            $idGuru = $this->resolveIdGuru($userId);
            $db = DB::connection();

            // Validate input
            $rules = [
                'nama_guru' => 'required|string|min:3',
                'email' => 'nullable|email',
                'no_hp' => 'nullable|numeric|max_digits:15',
            ];

            if (! $this->validate($rules)) {
                return $this->respond(false, 'Data tidak valid: '.implode(', ', $this->validation()->getErrors()));
            }

            // ID Telegram: opsional, divalidasi terpisah karena formatnya
            // tidak cocok aturan 'numeric' (boleh diawali tanda minus).
            $telegramRaw = null;
            $telegramSent = array_key_exists('telegram_id', $this->request->all());
            if ($telegramSent) {
                $telegramRaw = static::strVal($this->request->input('telegram_id') ?? '');
                try {
                    $telegramRaw = TelegramLink::normalizeChatId($telegramRaw);
                } catch (\InvalidArgumentException $e) {
                    return $this->respond(false, $e->getMessage());
                }
            }

            // Prepare update data
            $data = [
                'nama_guru' => $this->request->input('nama_guru'),
                'email' => $this->request->input('email'),
                'no_hp' => $this->request->input('no_hp'),
                'tempat_lahir' => $this->request->input('tempat_lahir'),
                'tgl_lahir' => $this->request->input('tgl_lahir'),
                'jenis_kelamin' => $this->request->input('jenis_kelamin'),
                'alamat_jalan' => $this->request->input('alamat_jalan'),
            ];

            // Remove empty values
            $data = array_filter($data, function ($value) {
                return $value !== null && $value !== '';
            });

            $hasTgColumn = Schema::hasColumn('master_guru', 'telegram_id');
            if ($telegramSent && $hasTgColumn) {
                // Biarkan string kosong tersimpan supaya tautan bisa dilepas.
                $data['telegram_id'] = $telegramRaw;
            }

            // Update master_guru
            $updated = $db->table('master_guru')
                ->where('id_guru', $idGuru)
                ->update($data);

            $telegramNote = '';
            if ($telegramSent) {
                if (! $hasTgColumn) {
                    $telegramNote = ' Kolom ID Telegram belum tersedia, jalankan: php artisan migrate';
                } elseif ($telegramRaw === '') {
                    $ok = TelegramLink::detachFromGuru($idGuru, $userId);
                    $telegramNote = $ok
                        ? ' Tautan Telegram dilepas.'
                        : ' Gagal melepas tautan Telegram — coba simpan lagi.';
                } else {
                    $r = TelegramLink::attachToGuru($idGuru, $userId, $telegramRaw);
                    $telegramNote = $r['ok'] ? ' '.$r['message'] : ' Gagal menautkan Telegram: '.$r['message'];
                }
            }

            // Nomor WhatsApp notifikasi personal. Berbeda dari Telegram,
            // kolom ini TIDAK masuk $data master_guru lewat update() biasa:
            // hanya kolom catatannya yang ditulis, sedangkan sumber
            // runtime-nya user_notifikasi.wa_number (lihat WhatsAppLink).
            $waNote = '';
            if (array_key_exists('wa_number', $this->request->all())) {
                $waRaw = static::strVal($this->request->input('wa_number') ?? '');
                $hasWaColumn = Schema::hasColumn('master_guru', 'wa_number');

                if (! $hasWaColumn || ! Schema::hasColumn('user_notifikasi', 'wa_number')) {
                    $waNote = ' Kolom WhatsApp belum tersedia, jalankan: php artisan migrate';
                } else {
                    $r = WhatsAppLink::attachToGuru($idGuru, $userId, $waRaw);
                    $waNote = $r['ok'] ? ' '.$r['message'] : ' Gagal menyimpan nomor WhatsApp: '.$r['message'];
                }
            }

            $note = trim($telegramNote.$waNote);

            if ($updated || $waNote !== '') {
                return $this->respond(true, 'Profil berhasil diupdate.'.$note);
            }

            return $this->respond(false, 'Tidak ada perubahan data');

        } catch (\Throwable $e) {
            Log::error('Update Profile Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal update profil.', null, null, 500);
        }
    }

    /**
     * Upload Profile Photo
     */
    public function uploadFoto(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        try {
            $userId = (int) auth()->id();
            $idGuru = $this->resolveIdGuru($userId);
            $file = $this->request->file('foto');

            if (! $file || ! $file->isValid()) {
                return $this->respond(false, 'File tidak valid');
            }

            // Validate file type
            $allowedTypes = ['image/jpeg', 'image/jpg', 'image/png'];
            if (! in_array($file->getMimeType(), $allowedTypes)) {
                return $this->respond(false, 'File harus berupa gambar (JPG, JPEG, PNG)');
            }

            // Validate file size (max 2MB)
            if ($file->getSize() > 2 * 1024 * 1024) {
                return $this->respond(false, 'Ukuran file maksimal 2MB');
            }

            // Create upload directory if not exists
            // Create upload directory if not exists
            $userId = auth()->id();
            $uploadPath = public_path().'/'.'uploads/users/'.$userId.'/profile/';
            if (! is_dir($uploadPath)) {
                mkdir($uploadPath, 0755, true);
            }

            // Get old photo to delete
            $db = DB::connection();
            $oldData = $db->table('master_guru')->where('id_guru', $idGuru)->first();

            // Generate new filename
            // Generate new filename
            $newName = $file->hashName();

            // Move file
            // Move file (melempar exception bila gagal — ditangkap catch luar)
            $file->move($uploadPath, $newName);
            $fullPath = 'uploads/users/'.$userId.'/profile/'.$newName;

            // Update master_guru (Store FULL PATH like Dataguru controller)
            $okMguru = $db->table('master_guru')
                ->where('id_guru', $idGuru)
                ->update(['foto' => $fullPath]) > 0
                || ($oldData && ($oldData->foto ?? null) === $fullPath);

            // Update users table (Store FULL PATH)
            $okUsers = true;
            if ($userId) {
                $okUsers = $db->table('users')
                    ->where('id', $userId)
                    ->update(['foto' => $fullPath]) > 0;
            }

            if (! $okMguru || ! $okUsers) {
                // DB gagal — jangan tinggalkan file yatim, dan jangan hapus foto lama.
                @unlink($uploadPath.$newName);
                Log::error('Upload Foto: update DB gagal (master_guru='.var_export($okMguru, true)
                    .', users='.var_export($okUsers, true).') utk user '.$userId);

                return $this->respond(false, 'Foto terunggah tapi gagal disimpan ke profil. Silakan coba lagi.', null, null, 500);
            }

            // Baru hapus foto lama setelah kedua tulis DB berhasil
            if ($oldData && $oldData->foto && $oldData->foto !== $fullPath && file_exists(public_path().'/'.$oldData->foto)) {
                // Avoid deleting default assets if accidentally stored
                if (strpos($oldData->foto, 'assets/') === false) {
                    @unlink(public_path().'/'.$oldData->foto);
                }
            }

            return $this->respond(true, 'Foto profil berhasil diupdate');

        } catch (\Throwable $e) {
            Log::error('Upload Foto Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal upload foto.', null, null, 500);
        }
    }

    /**
     * Update Login Credentials from Profile
     */
    public function updateLogin(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = (int) auth()->id();
        $idGuru = $this->resolveIdGuru($userId);
        $username = trim(static::strVal($this->request->input('username')));
        $password = static::strVal($this->request->input('new_password') ?? '');
        // Password lama wajib untuk mengganti password — tanpa ini sesi
        // yang terbajak dapat mengunci pemilik asli hanya dengan bermodal
        // sesi dan remember-me. Nama field lama (old/current_password)
        // diterima agar form lama tidak langsung rusak.
        $oldPassword = static::strVal($this->request->input('old_password') ?? $this->request->input('password_lama') ?? $this->request->input('old') ?? $this->request->input('current_password') ?? '');

        if ($username === '') {
            return $this->respond(false, 'Username tidak boleh kosong');
        }
        if (! preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            return $this->respond(false, 'Username 3-50 karakter, hanya huruf, angka, titik, garis bawah, atau tanda hubung.');
        }
        if ($password !== '' && strlen(static::strVal($password)) < 8) {
            return $this->respond(false, 'Password baru minimal 8 karakter.');
        }

        $db = DB::connection();
        $guru = $db->table('master_guru')->where('id_guru', $idGuru)->first();

        if (! $guru) {
            return $this->respond(false, 'Data guru tidak ditemukan');
        }

        try {
            // Username harus unik agar AuthModel::login() tidak ambigu.
            $taken = $db->table('users')
                ->where('username', $username)
                ->where('id', '!=', static::intVal($guru->id_user))
                ->count();
            if ($taken > 0) {
                return $this->respond(false, 'Username sudah digunakan akun lain.');
            }

            // Skema tabel users memakai kolom `password` (hash BCRYPT).
            $userUpdate = ['username' => $username];
            if ($password !== '') {
                if ($oldPassword === '') {
                    return $this->respond(false, 'Password lama wajib diisi untuk mengganti password.');
                }
                $rowUser = $db->table('users')->select('password')->where('id', $guru->id_user)->first();
                if (! $rowUser || ! Hash::check($oldPassword, static::strVal($rowUser->password ?? ''))) {
                    return $this->respond(false, 'Password lama salah — password belum diubah.');
                }
                $userUpdate['password'] = Hash::make($password);
                if (Schema::hasColumn('users', 'must_change_password')) {
                    $userUpdate['must_change_password'] = 0;
                }
            }

            $db->table('users')->where('id', $guru->id_user)->update($userUpdate);

            if ($password !== '') {
                // Rotasi ID sesi tanpa menghapus data login, lalu cabut sesi
                // lain (logoutOtherDevices me-rotasi remember_token).
                session()->regenerate(false);
                $this->rotateSessionsAfterPasswordChange(static::intVal($guru->id_user), $password);
                $this->saveAuditLog(2, 'Guru ganti password. UserID: '.static::intVal($guru->id_user));
            }

            // Kolom password di master_guru bersifat legacy plaintext dan
            // tidak dibaca kode mana pun — jangan disimpan.
            $db->table('master_guru')->where('id_guru', $idGuru)->update(['username' => $username]);

            return $this->respond(true, 'Kredensial login berhasil diperbarui.');
        } catch (\Throwable $e) {
            Log::error('Update Login Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal memperbarui kredensial login.', null, null, 500);
        }
    }

    /**
     * Profile page
     */
    public function profile(): mixed
    {
        try {
            if (! $this->inGroup('guru')) {
                return redirect()->to('auth');
            }

            $userId = (int) auth()->id();
            $idGuru = $this->resolveIdGuru($userId);

            $db = DB::connection();

            // Prioritize fetching from master_guru
            $builder = $db->table('master_guru as a')
                ->select('a.*', 'lg.level as jabatan')
                ->leftJoin('jabatan_guru as jg', 'jg.id_guru', '=', 'a.id_guru')
                ->leftJoin('level_guru as lg', 'lg.id_level', '=', 'jg.id_jabatan');

            if ($idGuru) {
                $builder->where('a.id_guru', $idGuru);
            } elseif ($userId) {
                $builder->where('a.id_user', $userId);
            } else {
                return redirect()->to('auth');
            }

            $guru = $builder->first();

            // Fallback only if master_guru record is completely missing
            if (! $guru) {
                $user = $this->authModel->user($userId);
                $guru = (object) [
                    'id_guru' => 0,
                    'nama_guru' => ($user->first_name ?? '').' '.($user->last_name ?? ''),
                    'foto' => $user->foto ?? null,
                    'nip' => '-', // Fix: Do not use username as NIP
                    'jenis_kelamin' => '-',
                    'kode_guru' => '-',
                    'jabatan' => $user->company ?? 'Staff',
                    'username' => $user->username ?? null,
                ];
            } else {
                // Ensure photo path is correct if missing
                if (empty($guru->foto)) {
                    $user = $this->authModel->user($userId);
                    $guru->foto = $user->foto ?? '';
                }
            }

            // Nomor WA notifikasi personal. Kolom master_guru.wa_number hanya
            // catatan; sumber runtime-nya user_notifikasi (itu yang dibaca
            // NotificationService), jadi ambil dari sana lebih dulu.
            $waNumber = '';
            $waVerified = false;
            try {
                $userIdForWa = (int) auth()->id();
                $waNumber = WhatsAppLink::numberForGuru(
                    static::intVal($guru->id_guru ?? 0),
                    $userIdForWa
                );
                $waVerified = $waNumber !== ''
                    && (new UserNotifikasiModel)->getVerifiedWaNumber($userIdForWa) !== '';
            } catch (\Throwable $e) {
                Log::error('Gagal membaca nomor WA notifikasi: '.$e->getMessage());
            }

            return view('members.guru.absen_profile', [
                'title' => 'Profil Guru',
                'guru' => $guru,
                'waNotifNumber' => $waNumber,
                'waNotifVerified' => $waVerified,
            ]);
        } catch (\Throwable $e) {
            Log::error('Profile Error: '.$e->getMessage());

            return redirect()->to('presensi')->with('error', 'Terjadi kesalahan saat membuka profil');
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AuthModel;
use App\Models\User;
use App\Services\KepsekService;
use App\Support\RequestValidation;
use App\Support\ResponseBuilder;
use App\Support\SerializedData;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Controller dasar dengan helper bersama untuk seluruh controller aplikasi.
 *
 * Properti yang tersedia:
 *   - $this->request  : Illuminate\Http\Request (current request)
 *   - $this->response : ResponseBuilder (builder respons JSON/HTML)
 *
 * Helper yang tersedia: isLoggedIn, getUserId, getUserRole, inGroup,
 * isAdmin/isGuru/isKepsek/isSiswa, requireLogin, requireRole,
 * respond, getUser, showError, renderView, maybe_unserialize, getTpSmt.
 *
 * @property Request $request Disediakan via __get() agar
 *                            selalu request aktif (instance controller di-cache router).
 */
class BaseController extends Controller
{
    /**
     * Request pengganti khusus (mis. CronJobController yang membuat
     * request sintetis). Bila null, $this->request selalu request aktif.
     */
    protected ?Request $requestOverride = null;

    /** @var ResponseBuilder */
    protected $response;

    protected Connection $db;

    protected AuthModel $authModel;

    /** @var \Illuminate\Contracts\Validation\Validator|null */
    protected $validator;

    /** @var array<string, string> */
    protected array $validationErrors = [];

    public function __construct()
    {
        // Kunci timezone aplikasi: seluruh logika presensi memakai Asia/Makassar.
        date_default_timezone_set('Asia/Makassar');

        // $this->request tidak di-cache di sini: router meng-cache instance
        // controller, jadi cache request bisa basi pada request berikutnya
        // (mis. dua request dalam satu feature test). Lihat __get().
        $this->response = new ResponseBuilder;
        $this->db = DB::connection();

        try {
            $this->authModel = new AuthModel;
        } catch (\Throwable $e) {
            // Database connection failed - will be handled by controllers
        }
    }

    // ------------------------------------------------------------------
    // ------------------------------------------------------------------

    protected function isLoggedIn(): bool
    {
        return auth()->check();
    }

    protected function authUserModel(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    protected function getUserId(): ?int
    {
        $user = $this->authUserModel();

        return $user === null ? null : static::intVal($user->getAuthIdentifier());
    }

    protected function getUserRole(): ?string
    {
        return $this->authUserModel()?->role_name;
    }

    /** @param string|list<string> $group */
    protected function inGroup(string|array $group): bool
    {
        $roleNameRaw = $this->authUserModel()?->role_name;
        $role = strtolower((string) ($roleNameRaw ?? ''));
        $norm = static function (string|int $value): string {
            return strtolower(static::strVal($value));
        };
        if (is_array($group)) {
            $group = array_map($norm, $group);

            return in_array($role, $group, true);
        }

        return $role === $norm($group);
    }

    protected function isAdmin(): bool
    {
        $user = $this->authUserModel();
        $roleNameRaw = $user?->role_name;
        $roleName = strtolower(trim((string) ($roleNameRaw ?? '')));

        if ($roleName !== '') {
            return $roleName === 'admin';
        }

        $roleRaw = $user?->role;

        return (int) ($roleRaw ?? 0) === 1;
    }

    protected function isGuru(): bool
    {
        $user = $this->authUserModel();
        $roleNameRaw = $user?->role_name;
        $roleName = strtolower(trim((string) ($roleNameRaw ?? '')));

        if ($roleName !== '') {
            return $roleName === 'guru';
        }

        $roleRaw = $user?->role;

        return (int) ($roleRaw ?? 0) === 2;
    }

    protected function isKepsek(): bool
    {
        return KepsekService::check($this->getUserId() ?? 0);
    }

    protected function isSiswa(): bool
    {
        $user = $this->authUserModel();
        $roleNameRaw = $user?->role_name;
        $roleName = strtolower(trim((string) ($roleNameRaw ?? '')));

        if ($roleName !== '') {
            return $roleName === 'siswa';
        }

        $roleRaw = $user?->role;

        return (int) ($roleRaw ?? 0) === 3;
    }

    protected function requireLogin(): mixed
    {
        if ($this->isLoggedIn()) {
            return null;
        }
        if ($this->request->ajax() || $this->request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => 'Session expired. Please login again.',
            ], 401);
        }

        return redirect()->to('auth')->with('message', 'Silakan login terlebih dahulu.');
    }

    /** @param string|list<string> $roles */
    protected function requireRole(string|array $roles): mixed
    {
        if ($deny = $this->requireLogin()) {
            return $deny;
        }
        $roles = (array) $roles;
        if ($this->inGroup($roles)) {
            return null;
        }
        // Nama grup yang diketahui tetapi tidak cocok = langsung ditolak.
        // Fallback id numerik di bawah hanya untuk user tanpa nama grup,
        // agar group_id=1 milik grup bernama lain tidak lolos sebagai admin.
        $roleNameRaw = $this->authUserModel()?->role_name;
        if (trim((string) ($roleNameRaw ?? '')) !== '') {
            if ($this->request->ajax() || $this->request->expectsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Akses ditolak.',
                ], 403);
            }

            return redirect()->to('dashboard')->with('error', 'Akses ditolak.');
        }
        $idMap = ['admin' => 1, 'guru' => 2, 'siswa' => 3];
        $roleRaw = $this->authUserModel()?->role;
        $roleId = (int) ($roleRaw ?? 0);
        foreach ($roles as $r) {
            $key = strtolower(static::strVal($r));
            if (isset($idMap[$key]) && $roleId === $idMap[$key]) {
                return null;
            }
        }
        if ($this->request->ajax() || $this->request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => 'Akses ditolak.',
            ], 403);
        }

        return redirect()->to('dashboard')->with('error', 'Akses ditolak.');
    }

    protected function respond(bool $status, string $message = '', mixed $data = null, mixed $errors = null, int $httpCode = 200): JsonResponse
    {
        return response()->json([
            'status' => $status,
            'message' => $message,
            'errors' => $errors,
            'data' => $data,
        ], $httpCode);
    }

    protected function getAssetsPath(): string
    {
        return asset('').'assets/';
    }

    protected function getUser(): ?User
    {
        $user = $this->authUserModel();
        if ($user === null) {
            return null;
        }

        // Jika first_name sudah berisi spasi (nama lengkap tersimpan di
        // salah field), jangan tambahkan last_name agar nama tidak ganda.
        $first = trim(static::strVal($user->first_name ?? ''));
        $last = trim(static::strVal($user->last_name ?? ''));
        if (! empty($first) && strpos($first, ' ') !== false) {
            $user->nama_lengkap = $first;
        } elseif ($first === $last) {
            $user->nama_lengkap = $first;
        } else {
            $user->nama_lengkap = trim($first.' '.$last);
        }

        return $user;
    }

    protected function showError(string $message, int $statusCode = 500): never
    {
        abort($statusCode, $message);
    }

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    protected function renderView(string $view, array $data = []): View
    {
        $data['appUrl'] = url('/');
        $data['user'] = $data['user'] ?? $this->getUser();

        return view($view, $data);
    }

    protected function maybe_unserialize(mixed $data): mixed
    {
        return SerializedData::decode($data);
    }

    /** Nilai campuran (input request/JSON/baris DB) menjadi string: skalar saja yang lolos. */
    protected static function strVal(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /** Nilai campuran menjadi int: numerik saja, sisanya 0. */
    protected static function intVal(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }

    /** Nilai campuran menjadi float: numerik saja, sisanya 0.0. */
    protected static function floatVal(mixed $v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }

    protected function getTpSmt(): \stdClass
    {
        try {
            $tp = DB::table('master_tp')->where('active', 1)->first();
        } catch (\Throwable $e) {
            $tp = null;
        }
        try {
            $smt = DB::table('master_smt')->where('active', 1)->first();
        } catch (\Throwable $e) {
            $smt = null;
        }

        return (object) ['tp' => $tp, 'smt' => $smt];
    }

    // ------------------------------------------------------------------
    // ------------------------------------------------------------------

    protected function getSettingRow(): ?\stdClass
    {
        try {
            if (! Schema::hasTable('setting')) {
                return null;
            }
            $setting = DB::table('setting')->first();
        } catch (\Throwable $e) {
            return null;
        }

        if ($setting) {
            if (isset($setting->sekolah) && ! isset($setting->nama_sekolah)) {
                $setting->nama_sekolah = $setting->sekolah;
            }
            if (isset($setting->logo_kiri) && ! isset($setting->logo)) {
                $setting->logo = $setting->logo_kiri;
            }
            if (isset($setting->web) && ! isset($setting->website)) {
                $setting->website = $setting->web;
            }
        }

        return $setting;
    }

    /**
     * tabel `setting`, atau insert bila belum ada.
     */
    /** @param array<string, mixed> $data */
    protected function updateSettingRow(array $data): bool
    {
        if (empty($data)) {
            // Tidak ada kolom yang perlu diperbarui — tidak ada yang bisa gagal.
            return true;
        }

        try {
            if (! Schema::hasTable('setting')) {
                return false;
            }
            $setting = DB::table('setting')->first();
            if ($setting) {
                $idCol = isset($setting->id_setting) ? 'id_setting' : 'id';
                // update() mengembalikan jumlah baris yang benar-benar berubah.
                // Nilai 0 terjadi ketika semua nilai yang dikirim identik dengan
                // yang sudah ada di database — bukan kegagalan, bukan error.
                DB::table('setting')->where($idCol, $setting->{$idCol})->update($data);

                return true;
            }

            return DB::table('setting')->insert($data);
        } catch (\Throwable $e) {
            Log::error('[BaseController::updateSettingRow] '.$e->getMessage());

            return false;
        }
    }

    protected function saveAuditLog(int $aktivitas, string $keterangan = '', ?int $userId = null): bool
    {
        $userId = $userId ?? (int) (auth()->id() ?? 0);
        if (! $userId) {
            return false;
        }

        try {
            if (! Schema::hasTable('logs')) {
                return false;
            }

            return DB::table('logs')->insert([
                'id_user' => $userId,
                'aktivitas' => $aktivitas,
                'keterangan' => $keterangan,
                'ip_address' => $this->request->ip(),
                'user_agent' => (string) $this->request->userAgent(),
                'waktu' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Setelah password user berubah di database: segarkan instance user di
     * guard dan hash sesi saat ini (agar sesi ini tidak ikut ter-logout oleh
     * pemeriksaan password_hash_web), lalu cabut sesi lain lewat
     * logoutOtherDevices() — yang juga me-rotasi remember_token sehingga
     * recaller lama di perangkat lain mati.
     *
     * Pemanggil wajib sudah menulis hash password baru ke `users.password`.
     * Kegagalan pencabutan sesi lain tidak boleh menggagalkan pergantian
     * password itu sendiri; sesi lain toh akan ditolak guard pada request
     * berikutnya karena password_hash_web mereka tidak lagi cocok.
     */
    protected function rotateSessionsAfterPasswordChange(int $userId, string $newPasswordPlain): void
    {
        try {
            $fresh = User::query()->find($userId);
            if ($fresh !== null) {
                auth()->setUser($fresh);
                session()->put('password_hash_web', (string) $fresh->password);
            }
            auth()->logoutOtherDevices($newPasswordPlain);
        } catch (\Throwable $e) {
            Log::error('[BaseController::rotateSessionsAfterPasswordChange] '.$e->getMessage());
        }
    }

    /**
     * Tambahkan flag wajib-ganti-password ke array update/insert tabel
     * users bila kolomnya ada (instalasi lama tanpa migrasi terbaru tidak
     * boleh gagal hanya karena flag ini).
     *
     * @param  array<string, mixed>  $update
     * @return array<string, mixed>
     */
    protected function flagWajibGanti(array $update): array
    {
        try {
            if (Schema::hasColumn('users', 'must_change_password')) {
                $update['must_change_password'] = 1;
            }
        } catch (\Throwable $e) {
            Log::error('[BaseController::flagWajibGanti] '.$e->getMessage());
        }

        return $update;
    }

    /** Tandai satu akun users wajib mengganti password saat login berikutnya. */
    protected function tandaiWajibGantiPassword(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            if (Schema::hasColumn('users', 'must_change_password')) {
                DB::table('users')->where('id', $userId)->update(['must_change_password' => 1]);
            }
        } catch (\Throwable $e) {
            Log::error('[BaseController::tandaiWajibGantiPassword] '.$e->getMessage());
        }
    }

    /**
     * ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'default' => x].
     */
    /** @param array<string, array<string, mixed>> $fields */
    protected function addTableColumns(string $table, array $fields): void
    {
        try {
            if (! Schema::hasTable($table)) {
                return;
            }
            $existing = Schema::getColumnListing($table);
            $toAdd = array_diff_key($fields, array_flip($existing));
            if (empty($toAdd)) {
                return;
            }
            Schema::table($table, function (Blueprint $t) use ($toAdd) {
                foreach ($toAdd as $name => $def) {
                    $this->addColumnDefinition($t, $name, $def);
                }
            });
        } catch (\Throwable $e) {
            Log::error('[BaseController::addTableColumns] '.$e->getMessage());
        }
    }

    /** @param array<string, mixed> $def */
    protected function addColumnDefinition(Blueprint $table, string $name, array $def): void
    {
        $type = strtoupper(static::strVal($def['type'] ?? 'VARCHAR'));
        $constraint = $def['constraint'] ?? null;
        $nullable = ! empty($def['null']);
        $default = $def['default'] ?? null;
        $hasDefault = array_key_exists('default', $def);
        $unsigned = ! empty($def['unsigned']);
        $autoIncrement = ! empty($def['auto_increment']);

        switch ($type) {
            case 'VARCHAR':
                $col = $table->string($name, is_numeric($constraint) ? static::intVal($constraint) : 255);
                break;
            case 'CHAR':
                $col = $table->char($name, is_numeric($constraint) ? static::intVal($constraint) : 255);
                break;
            case 'TEXT':
                $col = $table->text($name);
                break;
            case 'MEDIUMTEXT':
                $col = $table->mediumText($name);
                break;
            case 'LONGTEXT':
                $col = $table->longText($name);
                break;
            case 'INT':
            case 'INTEGER':
                $col = $autoIncrement ? $table->increments($name) : $table->integer($name);
                break;
            case 'BIGINT':
                $col = $autoIncrement ? $table->bigIncrements($name) : $table->bigInteger($name);
                break;
            case 'SMALLINT':
                $col = $table->smallInteger($name);
                break;
            case 'TINYINT':
                $col = $table->tinyInteger($name);
                break;
            case 'FLOAT':
                $col = $table->float($name);
                break;
            case 'DOUBLE':
                $col = $table->double($name);
                break;
            case 'DECIMAL':
                $bits = is_string($constraint) ? explode(',', $constraint) : [10, 2];
                $col = $table->decimal($name, static::intVal($bits[0]), (int) ($bits[1] ?? 2));
                break;
            case 'BOOLEAN':
            case 'BOOL':
                $col = $table->boolean($name);
                break;
            case 'DATETIME':
                $col = $table->dateTime($name);
                break;
            case 'DATE':
                $col = $table->date($name);
                break;
            case 'TIME':
                $col = $table->time($name);
                break;
            case 'TIMESTAMP':
                $col = $table->timestamp($name);
                break;
            case 'ENUM':
                $col = $table->enum($name, is_array($constraint) ? $constraint : [$constraint]);
                break;
            default:
                $col = $table->string($name, 255);
                break;
        }

        if ($unsigned && method_exists($col, 'unsigned')) {
            $col->unsigned();
        }
        if ($nullable) {
            $col->nullable();
        }
        if ($hasDefault && $default !== null) {
            $col->default($default);
        }
    }

    // ------------------------------------------------------------------
    // ------------------------------------------------------------------

    /**
     * $this->validation()->getError('field') / getErrors().
     */
    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     */
    protected function validate(array $rules, array $messages = []): bool
    {
        $laravelRules = [];
        $attributes = [];
        foreach ($rules as $field => $spec) {
            if (is_array($spec)) {
                $ruleStr = $spec['rules'] ?? '';
                if (isset($spec['label'])) {
                    $attributes[$field] = $spec['label'];
                }
                if (isset($spec['errors']) && is_array($spec['errors'])) {
                    foreach ($spec['errors'] as $rule => $msg) {
                        $messages[$field.'.'.$rule] = $msg;
                    }
                }
            } else {
                $ruleStr = $spec;
            }
            $laravelRules[$field] = static::strVal($ruleStr);
        }

        $this->validator = Validator::make($this->request->all(), $laravelRules, $messages, $attributes);
        $this->validationErrors = [];
        if ($this->validator->fails()) {
            foreach ($this->validator->errors()->messages() as $field => $msgs) {
                $this->validationErrors[$field] = $msgs[0] ?? '';
            }

            return false;
        }

        return true;
    }

    protected function validation(): RequestValidation
    {
        return new RequestValidation($this->validator, $this->validationErrors);
    }

    /**
     * masih dalam batas, false bila sudah melebihi batas.
     */
    protected function throttleCheck(string $key, int $capacity, int $seconds): bool
    {
        if (RateLimiter::tooManyAttempts($key, $capacity)) {
            return false;
        }
        RateLimiter::hit($key, $seconds);

        return true;
    }

    protected function authUser(?int $id = null): ?User
    {
        try {
            return $this->authModel()->user($id);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function authModel(): AuthModel
    {
        return $this->authModel ?? new AuthModel;
    }

    protected function authIsExist(string $username): ?AuthModel
    {
        try {
            return $this->authModel()->isExist($username);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Hanya membuat; bila username sudah dipakai, kembalikan 0 tanpa menulis.
     */
    /** @param array<string, mixed> $data */
    protected function authRegister(array $data, string $group): int
    {
        try {
            return $this->authModel()->register($data, $group);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    protected function authDeleteUser(int $id): bool
    {
        try {
            return $this->authModel()->deleteUser($id);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array{status: bool, message: string, changed?: bool, old?: string} */
    protected function authRenameUser(int $userId, string $newUsername): array
    {
        try {
            return $this->authModel()->renameUser($userId, $newUsername);
        } catch (\Throwable $e) {
            return ['status' => false, 'message' => 'Gagal mengganti username — tidak ada yang berubah.'];
        }
    }

    /** @return array<int, \stdClass> */
    protected function authGroups(): array
    {
        try {
            return $this->authModel()->groups();
        } catch (\Throwable $e) {
            return [];
        }
    }

    protected function authChangePassword(string $username, string $oldPassword, string $newPassword): bool
    {
        try {
            return $this->authModel()->changePassword($username, $oldPassword, $newPassword);
        } catch (\Throwable $e) {
            Log::error('[BaseController::authChangePassword] '.$e->getMessage());

            return false;
        }
    }

    protected function authResetErrorLogin(string $username): bool
    {
        try {
            return $this->authModel()->resetErrorLogin($username);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @param array<string, mixed> $data */
    protected function updateMasterData(string $table, array $data, string $pk, int|string $id): bool
    {
        try {
            // Query Builder update() returns affected row count (int);
            // 0 = identical data, still success. Failures throw.
            DB::table($table)->where($pk, $id)->update($data);

            return true;
        } catch (\Throwable $e) {
            Log::error('[BaseController::updateMasterData] '.$e->getMessage());

            return false;
        }
    }

    /**
     * Normalisasi path logis dokumen guru `uploads/users/{id}/documents/{nama}`
     * dari nilai kolom dokumen (file lama di public_path maupun file baru di
     * disk private memakai format logis yang sama). Null bila pola tak cocok.
     */
    protected function logicalDokumenGuruPath(?string $src): ?string
    {
        if ($src === null || $src === '') {
            return null;
        }

        $rel = ltrim(str_replace(url('/'), '', $src), '/');

        if (preg_match('#^https?://#i', $rel) || str_contains($rel, '..')) {
            return null;
        }

        if (! preg_match('#^uploads/users/(\d+)/documents/([A-Za-z0-9._-]+)$#', $rel)) {
            return null;
        }

        return $rel;
    }

    /**
     * Path fisik dokumen guru dari path logisnya: disk private lebih dulu,
     * lalu file legacy di public_path. Bila $userId diisi, segmen user pada
     * path logis wajib sama dengan nilai itu.
     */
    protected function resolveDokumenGuruPath(?string $src, ?int $userId = null): ?string
    {
        $logical = $this->logicalDokumenGuruPath($src);

        if ($logical === null) {
            return null;
        }

        if (preg_match('#^uploads/users/(\d+)/documents/([A-Za-z0-9._-]+)$#', $logical, $m) !== 1) {
            return null;
        }
        $ownerId = static::intVal($m[1]);
        $filename = $m[2];

        if ($userId !== null && $ownerId !== $userId) {
            return null;
        }

        $disk = Storage::disk('private');
        $relativePrivate = 'documents/users/'.$ownerId.'/'.$filename;

        if ($disk->exists($relativePrivate)) {
            return $disk->path($relativePrivate);
        }

        $legacyDir = realpath(public_path('uploads/users/'.$ownerId.'/documents'));
        $legacy = $legacyDir === false ? false : realpath($legacyDir.DIRECTORY_SEPARATOR.$filename);

        if ($legacy !== false && is_file($legacy) && str_starts_with($legacy, $legacyDir.DIRECTORY_SEPARATOR)) {
            return $legacy;
        }

        return null;
    }

    public function __get(string $key): mixed
    {
        if ($key === 'request') {
            return $this->requestOverride ?? request();
        }

        trigger_error('Undefined property: '.static::class.'::$'.$key, E_USER_WARNING);

        return null;
    }

    public function __set(string $key, mixed $value): void
    {
        if ($key === 'request' && $value instanceof Request) {
            $this->requestOverride = $value;

            return;
        }

        $this->{$key} = $value;
    }
}

<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $ip_address
 * @property string|null $username
 * @property string $password
 * @property string|null $email
 * @property int|null $active
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $company
 * @property string|null $phone
 * @property string|null $foto
 * @property string|null $jabatan
 * @property int $created_on
 * @property int|null $last_login
 * @property string|null $face_descriptor
 * @property string|null $nama_guru Di-merge dari master_guru oleh AttendanceController.
 * @property string|null $nip Di-merge dari master_guru.
 * @property string|null $kode_guru Di-merge dari master_guru.
 * @property string|null $nuptk Di-merge dari master_guru.
 * @property int|null $id_guru Di-merge dari master_guru.
 * @property bool $must_change_password Wajib ganti password (kredensial awal dari admin).
 * @property string|null $two_factor_secret Secret TOTP (terdekripsi oleh cast 'encrypted').
 * @property list<string>|null $two_factor_recovery_codes Hash kode pemulihan 2FA (cast 'encrypted:array').
 * @property Carbon|null $two_factor_confirmed_at Waktu aktivasi 2FA.
 * @property string|null $jenis_ptk Di-merge dari master_guru.
 * @property string|null $tgs_tambahan Di-merge dari master_guru.
 * @property int|null $role ID grup pertama user (accessor, memoized).
 * @property string|null $role_name Nama grup pertama user (accessor).
 * @property string $nama Nama lengkap dari first_name + last_name (accessor).
 * @property string|null $nama_lengkap Di-set dinamis oleh BaseController::getUser().
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    protected $table = 'users';

    protected $primaryKey = 'id';

    public $incrementing = true;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ip_address',
        'username',
        'password',
        'email',
        'activation_selector',
        'activation_code',
        'forgotten_password_selector',
        'forgotten_password_code',
        'forgotten_password_time',
        'remember_selector',
        'remember_code',
        'remember_token',
        'remember_issued_at',
        'must_change_password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'created_on',
        'last_login',
        'active',
        'first_name',
        'last_name',
        'company',
        'phone',
        'foto',
        'jabatan',
        'face_descriptor',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'activation_selector',
        'activation_code',
        'forgotten_password_selector',
        'forgotten_password_code',
        'remember_selector',
        'remember_code',
        'remember_token',
        'face_descriptor',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'integer',
            'created_on' => 'integer',
            'last_login' => 'integer',
            'forgotten_password_time' => 'integer',
            'remember_issued_at' => 'integer',
            'must_change_password' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /** Hasil accessor role di-memoize per instance: tanpa ini, setiap akses
     *  `$user->role_name` (middleware, Blade, loop daftar guru) menjalankan
     *  satu query baru. Ubah grup user hanya berlaku setelah model di-refresh. */
    private ?int $cachedRoleGroupId = null;

    private bool $roleGroupIdResolved = false;

    private ?string $cachedRoleName = null;

    private bool $roleNameResolved = false;

    /**
     * Grup user (admin/guru/siswa) via pivot users_groups.
     * Pakai eager loading `User::with('groups')` untuk daftar user agar
     * accessor di bawah tidak menembakkan query per baris.
     *
     * @return BelongsToMany<Group, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(
            Group::class,
            'users_groups',
            'user_id',
            'group_id',
        );
    }

    /** @return Attribute<int|null, mixed> */
    protected function role(): Attribute
    {
        return Attribute::get(function (): ?int {
            if ($this->relationLoaded('groups')) {
                $group = $this->groups->first();

                $key = $group?->getKey();

                return $group === null ? null : (is_numeric($key) ? (int) $key : null);
            }

            if (! $this->roleGroupIdResolved) {
                $groupId = DB::table('users_groups')
                    ->where('user_id', $this->getKey())
                    ->value('group_id');

                $this->cachedRoleGroupId = is_numeric($groupId) ? (int) $groupId : null;
                $this->roleGroupIdResolved = true;
            }

            return $this->cachedRoleGroupId;
        });
    }

    /** @return Attribute<string|null, mixed> */
    protected function roleName(): Attribute
    {
        return Attribute::get(function (): ?string {
            if ($this->relationLoaded('groups')) {
                $group = $this->groups->first();

                return $group === null ? null : (string) $group->name;
            }

            if (! $this->roleNameResolved) {
                $name = DB::table('groups')
                    ->join('users_groups', 'groups.id', '=', 'users_groups.group_id')
                    ->where('users_groups.user_id', $this->getKey())
                    ->value('groups.name');

                $this->cachedRoleName = is_scalar($name) ? (string) $name : null;
                $this->roleNameResolved = true;
            }

            return $this->cachedRoleName;
        });
    }

    /** @return Attribute<string, mixed> */
    protected function nama(): Attribute
    {
        return Attribute::get(function (): string {
            return trim(($this->first_name ?? '').' '.($this->last_name ?? ''));
        });
    }

    public function isActive(): bool
    {
        return (string) $this->active === '1';
    }
}

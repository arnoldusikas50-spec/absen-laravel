<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * @property int|null $role ID grup pertama user (accessor, memoized).
 * @property string|null $role_name Nama grup pertama user (accessor).
 * @property string $nama Nama lengkap dari first_name + last_name (accessor).
 * @property string|null $nama_lengkap Di-set dinamis oleh BaseController::getUser().
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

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

    protected function role(): Attribute
    {
        return Attribute::get(function (): ?int {
            if ($this->relationLoaded('groups')) {
                $group = $this->groups->first();

                return $group === null ? null : (int) $group->getKey();
            }

            if (! $this->roleGroupIdResolved) {
                $groupId = DB::table('users_groups')
                    ->where('user_id', $this->getKey())
                    ->value('group_id');

                $this->cachedRoleGroupId = $groupId === null ? null : (int) $groupId;
                $this->roleGroupIdResolved = true;
            }

            return $this->cachedRoleGroupId;
        });
    }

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

                $this->cachedRoleName = $name === null ? null : (string) $name;
                $this->roleNameResolved = true;
            }

            return $this->cachedRoleName;
        });
    }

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

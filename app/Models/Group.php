<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Tabel: groups (admin, guru, siswa).
 */
class Group extends Model
{
    protected $table = 'groups';

    protected $fillable = [
        'name',
        'description',
    ];

    public $timestamps = false;

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'users_groups',
            'group_id',
            'user_id',
        );
    }
}

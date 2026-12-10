<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Tabel: reward_redemptions
 */
class RewardRedemptionModel extends Model
{
    protected $table = 'reward_redemptions';

    protected $fillable = [
        'user_id',
        'reward_id',
        'poin_digunakan',
        'status',
        'keterangan',
        'approved_by',
        'claimed_at',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'id' => 'integer',
        'user_id' => 'integer',
        'reward_id' => 'integer',
        'poin_digunakan' => 'integer',
        'approved_by' => 'integer',
        'claimed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** @return array<int, \stdClass> */
    public function getRiwayat(int $userId, int $limit = 20): array
    {
        return DB::table('reward_redemptions as rr')
            ->select('rr.*', 'r.nama as reward_nama', 'r.poin_dibutuhkan', 'r.nominal')
            ->join('rewards as r', 'r.id', '=', 'rr.reward_id')
            ->where('rr.user_id', $userId)
            ->orderBy('rr.created_at', 'desc')
            ->limit($limit)
            ->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getPending(): array
    {
        return DB::table('reward_redemptions as rr')
            ->select('rr.*', 'r.nama as reward_nama', 'r.nominal', 'r.poin_dibutuhkan as reward_poin', 'u.first_name', 'u.last_name')
            ->leftJoin('rewards as r', 'r.id', '=', 'rr.reward_id')
            ->leftJoin('users as u', 'u.id', '=', 'rr.user_id')
            ->where('rr.status', 'PENDING')
            ->orderBy('rr.created_at', 'asc')
            ->get()->all();
    }
}

<?php

namespace App\Http\Controllers\Guru\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Resolusi id guru (master_guru.id_guru) dari user id yang login.
 */
trait ResolveIdGuruHelper
{
    /**
     * Resolve id_guru for user ID.
     * Looks up master_guru table, or creates linkage if missing.
     */
    private function resolveIdGuru(int $userId): int
    {
        try {
            $db = DB::connection();
            if (Schema::hasTable('master_guru')) {
                $guru = $db->table('master_guru')->where('id_user', $userId)->first();
                if ($guru && ! empty($guru->id_guru)) {
                    return static::intVal($guru->id_guru);
                }

                // If not yet linked in master_guru, create a matching row
                if (Schema::hasTable('users')) {
                    $u = $db->table('users')->where('id', $userId)->first();
                    if ($u) {
                        $fullName = trim(($u->first_name ?? '').' '.($u->last_name ?? ''));
                        if (empty($fullName)) {
                            $fullName = $u->username ?? ('User '.$userId);
                        }
                        $db->table('master_guru')->insert([
                            'id_user' => $userId,
                            'nama_guru' => $fullName,
                            'username' => $u->username ?? '',
                            'nip' => '',
                            'foto' => $u->foto ?? null,
                        ]);
                        $newId = (int) DB::getPdo()->lastInsertId();
                        if ($newId > 0) {
                            return $newId;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('resolveIdGuru error: '.$e->getMessage());
        }

        return 0;
    }
}

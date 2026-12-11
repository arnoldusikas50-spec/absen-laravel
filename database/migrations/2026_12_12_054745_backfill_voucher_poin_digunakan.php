<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Isi poin_digunakan pada baris pembayaran voucher lama.
     *
     * Insert pembayaran voucher oleh Guru\RewardController tidak pernah
     * mengisi kolom ini (selalu 0), sehingga batalLunas tidak bisa
     * membedakan pembayaran voucher dari pembayaran POIN langsung dan
     * refund poinnya tidak pernah tercatat. Nilai diambil dari
     * reward_redemptions.poin_digunakan yang tertaut.
     */
    public function up(): void
    {
        if (! Schema::hasTable('absensi_pembayaran_denda')
            || ! Schema::hasTable('reward_redemptions')
            || ! Schema::hasColumn('absensi_pembayaran_denda', 'reward_redemption_id')
            || ! Schema::hasColumn('absensi_pembayaran_denda', 'poin_digunakan')) {
            return;
        }

        DB::table('absensi_pembayaran_denda')
            ->whereNotNull('reward_redemption_id')
            ->where(function ($q): void {
                $q->whereNull('poin_digunakan')->orWhere('poin_digunakan', 0);
            })
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $poin = (int) (DB::table('reward_redemptions')
                        ->where('id', (int) $row->reward_redemption_id)
                        ->value('poin_digunakan') ?? 0);
                    if ($poin > 0) {
                        DB::table('absensi_pembayaran_denda')
                            ->where('id', (int) $row->id)
                            ->update(['poin_digunakan' => $poin]);
                    }
                }
            });
    }

    /**
     * Backfill data tidak dibatalkan: nilai ini memang poin yang terpakai
     * pada redemption tertaut sejak awal.
     */
    public function down(): void
    {
        //
    }
};

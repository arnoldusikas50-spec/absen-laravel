<?php

namespace App\Console\Commands;

use App\Models\PoinHistoryModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Finalisasi bonus skor bulanan guru ke poin_history.
 *
 * Bonus hanya ditulis sekali per guru per bulan (ref bonus-score-{tahun}-{bulan}),
 * dihitung dari skor bulan yang sudah lengkap — bukan saat guru pertama kali
 * membuka halaman Reward pada bulan berjalan, yang dulu membekukan bonus
 * pada nilai parsial bulan itu. Dijadwalkan tanggal 1 (bulan lalu) dan bisa
 * dijalankan manual per periode untuk backfill.
 */
class FinalizeMonthlyBonusCommand extends Command
{
    protected $signature = 'points:finalize-monthly-bonus {--bulan=} {--tahun=}';

    protected $description = 'Finalisasi bonus skor bulanan guru (default: bulan lalu)';

    public function handle(): int
    {
        $bulanLalu = now()->subMonth();

        $bulan = $this->option('bulan') !== null && $this->option('bulan') !== ''
            ? (int) $this->option('bulan')
            : (int) $bulanLalu->format('n');
        $tahun = $this->option('tahun') !== null && $this->option('tahun') !== ''
            ? (int) $this->option('tahun')
            : (int) $bulanLalu->format('Y');

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > 2100) {
            $this->error('Parameter tidak valid: --bulan harus 1-12 dan --tahun 2000-2100.');

            return self::FAILURE;
        }

        $bulanStr = sprintf('%02d', $bulan);
        // Atribusi tahun di poin_history mengikuti bulan bonus, bukan
        // tanggal 1 bulan berikutnya saat command ini berjalan.
        $createdAt = sprintf('%04d-%02d-%02d 23:59:59', $tahun, $bulan, (int) date('t', strtotime(sprintf('%04d-%02d-01', $tahun, $bulan))));

        $users = DB::table('users as u')
            ->select('u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->get();

        $poinHistory = new PoinHistoryModel;
        $dibuat = 0;
        $dilewati = 0;

        foreach ($users as $user) {
            $userId = (int) $user->id;
            $hasil = $poinHistory->syncMonthlyScoreBonus($userId, $bulanStr, $tahun, $createdAt);
            if (($hasil['action'] ?? null) === 'created') {
                // Cache master_guru.poin_tahunan adalah total tahun berjalan;
                // bonus bulan lalu yang difinalkan Januari tidak boleh
                // menimpanya dengan total tahun bonus.
                $poinHistory->updateTotalPoin($userId);
                $dibuat++;
            } else {
                $dilewati++;
            }
        }

        $this->info(sprintf(
            'Bonus skor %04d-%02d: %d guru dibuat, %d dilewati (sudah ada / skor ≤ 0).',
            $tahun,
            $bulan,
            $dibuat,
            $dilewati
        ));

        return self::SUCCESS;
    }
}

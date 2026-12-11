<?php

namespace App\Console\Commands;

use App\Models\PoinHistoryModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rekonsiliasi poin absensi_harian vs ledger poin_history.
 *
 * Default read-only: hanya melaporkan. Dengan --fix, perbaikan yang aman
 * diterapkan:
 *  - mutasi harian att-{id}-daily yang tidak sama dengan absensi_harian.points
 *    ditulis ulang lewat syncAttendancePoint();
 *  - entri lembur terpisah (ref lembur-{id}) untuk hari yang baris
 *    absensinya ada dihapus setelah ledger harian disinkronkan (poin lembur
 *    sudah termasuk di points harian — entri terpisah menggandakannya);
 *  - mutasi NFC yatim tanpa ref_id dihapus bila mutasi harian untuk
 *    guru/tanggal yang sama sudah ada;
 *  - poin_digunakan pembayaran voucher lama (0) diisi dari redemption.
 */
class ReconcileAttendancePointsCommand extends Command
{
    protected $signature = 'attendance:reconcile-points {--fix} {--limit=20}';

    protected $description = 'Laporkan (dan dengan --fix, perbaiki) ketidaksesuaian ledger poin guru';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');
        $limit = max(1, (int) $this->option('limit'));

        $this->info($fix
            ? 'Mode --fix: perbaikan aman akan diterapkan.'
            : 'Mode read-only (tambah --fix untuk memperbaiki).');

        $this->reconcileDailyLedger($fix, $limit);
        $this->reconcileLemburEntries($fix, $limit);
        $this->reconcileNfcOrphans($fix, $limit);
        $this->reconcileVoucherPayments($fix, $limit);
        $this->reportSettingAnomalies();

        $this->info('Rekonsiliasi selesai.');

        return self::SUCCESS;
    }

    /** @return array<string, int> ref_id -> total poin */
    private function dailySums(): array
    {
        if (! Schema::hasTable('poin_history')) {
            return [];
        }

        $sums = [];
        DB::table('poin_history')
            ->select('ref_id')
            ->selectRaw('SUM(poin) as total')
            ->where('ref_id', 'like', 'att-%-daily')
            ->groupBy('ref_id')
            ->get()
            ->each(function ($row) use (&$sums): void {
                $sums[(string) $row->ref_id] = (int) $row->total;
            });

        return $sums;
    }

    private function reconcileDailyLedger(bool $fix, int $limit): void
    {
        if (! Schema::hasTable('absensi_harian') || ! Schema::hasTable('poin_history')) {
            $this->line('Ledger harian: tabel absensi_harian/poin_history tidak ada — dilewati.');

            return;
        }

        $daily = $this->dailySums();
        $mismatch = 0;
        $samples = [];

        DB::table('absensi_harian')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$daily, &$mismatch, &$samples, $fix, $limit): void {
                foreach ($rows as $row) {
                    $ref = 'att-'.(int) $row->id.'-daily';
                    $ledger = $daily[$ref] ?? null;
                    $points = (int) ($row->points ?? 0);
                    if ($ledger === $points) {
                        continue;
                    }
                    $mismatch++;
                    if (count($samples) < $limit) {
                        $samples[] = sprintf('#%d user=%s tgl=%s points=%d ledger=%s', $row->id, $row->user_id, $row->tgl, $points, $ledger === null ? '(tidak ada)' : (string) $ledger);
                    }
                    if ($fix) {
                        (new PoinHistoryModel)->syncAttendancePoint((int) $row->id);
                        $daily[$ref] = $points;
                    }
                }
            });

        $this->line(sprintf('Ledger harian: %d baris tidak sinkron (%s).', $mismatch, $fix ? 'sudah disinkronkan ulang' : 'belum diperbaiki'));
        foreach ($samples as $sample) {
            $this->line('  - '.$sample);
        }
    }

    private function reconcileLemburEntries(bool $fix, int $limit): void
    {
        if (! Schema::hasTable('presensi_lembur') || ! Schema::hasTable('poin_history') || ! Schema::hasTable('absensi_harian')) {
            return;
        }

        $daily = $this->dailySums();
        $ganda = 0;
        $stale = 0;
        $samples = [];

        $lemburs = DB::table('presensi_lembur')
            ->where('status', 'APPROVED')
            ->orderBy('id')
            ->get();

        foreach ($lemburs as $lembur) {
            $entry = DB::table('poin_history')
                ->where('ref_id', 'lembur-'.(int) $lembur->id)
                ->first();
            if (! $entry) {
                continue;
            }

            $absensi = DB::table('absensi_harian')
                ->where('user_id', $lembur->user_id)
                ->where('tgl', $lembur->tgl)
                ->first();
            if (! $absensi) {
                continue; // entri lembur adalah satu-satunya catatan — sah
            }

            $refDaily = 'att-'.(int) $absensi->id.'-daily';
            $dailyPoin = $daily[$refDaily] ?? null;
            $harianPoin = (int) ($absensi->points ?? 0);
            $entryPoin = (int) $entry->poin;

            if ($dailyPoin === $harianPoin) {
                $ganda++;
                $kategori = 'ganda (ledger harian sudah termasuk lembur)';
            } elseif ($dailyPoin !== null && $dailyPoin + $entryPoin === $harianPoin) {
                $stale++;
                $kategori = 'ledger harian basi (belum termasuk lembur)';
            } else {
                continue;
            }

            if (count($samples) < $limit) {
                $samples[] = sprintf('lembur#%d user=%s tgl=%s +%d poin: %s', $lembur->id, $lembur->user_id, $lembur->tgl, $entryPoin, $kategori);
            }

            if ($fix) {
                (new PoinHistoryModel)->syncAttendancePoint((int) $absensi->id);
                DB::table('poin_history')->where('id', (int) $entry->id)->delete();
                $daily[$refDaily] = $harianPoin;
            }
        }

        if ($ganda + $stale > 0) {
            $this->line(sprintf('Lembur: %d entri ganda, %d ledger harian basi (%s).', $ganda, $stale, $fix ? 'sudah disinkronkan + entri terpisah dihapus' : 'belum diperbaiki'));
            foreach ($samples as $sample) {
                $this->line('  - '.$sample);
            }
        }
    }

    private function reconcileNfcOrphans(bool $fix, int $limit): void
    {
        if (! Schema::hasTable('poin_history')) {
            return;
        }

        $orphans = DB::table('poin_history')
            ->where(function ($q): void {
                $q->whereNull('ref_id')->orWhere('ref_id', '');
            })
            ->where('keterangan', 'like', 'Absen NFC%')
            ->get();

        if ($orphans->isEmpty()) {
            return;
        }

        // Tanggal mutasi harian per guru: created_at mutasi harian =
        // tgl absensi + jam masuk, jadi tanggalnya sama dengan hari absen.
        $dailyDates = [];
        DB::table('poin_history')
            ->where('ref_id', 'like', 'att-%-daily')
            ->get()
            ->each(function ($row) use (&$dailyDates): void {
                $dailyDates[(int) $row->user_id.'|'.substr((string) $row->created_at, 0, 10)] = true;
            });

        $dihapus = 0;
        $samples = [];
        foreach ($orphans as $orphan) {
            $key = (int) $orphan->user_id.'|'.substr((string) $orphan->created_at, 0, 10);
            if (! isset($dailyDates[$key])) {
                continue;
            }
            if (count($samples) < $limit) {
                $samples[] = sprintf('#%d user=%s %s poin=%s (sudah ada mutasi harian)', $orphan->id, $orphan->user_id, $orphan->created_at, $orphan->poin);
            }
            if ($fix) {
                DB::table('poin_history')->where('id', (int) $orphan->id)->delete();
                $dihapus++;
            }
        }

        if ($samples !== []) {
            $this->line(sprintf('Mutasi NFC yatim: %d kandidat (%s).', count($samples), $fix ? $dihapus.' dihapus' : 'belum diperbaiki'));
            foreach ($samples as $sample) {
                $this->line('  - '.$sample);
            }
        }
    }

    private function reconcileVoucherPayments(bool $fix, int $limit): void
    {
        if (! Schema::hasTable('absensi_pembayaran_denda')
            || ! Schema::hasTable('reward_redemptions')
            || ! Schema::hasColumn('absensi_pembayaran_denda', 'reward_redemption_id')
            || ! Schema::hasColumn('absensi_pembayaran_denda', 'poin_digunakan')) {
            return;
        }

        $rows = DB::table('absensi_pembayaran_denda')
            ->whereNotNull('reward_redemption_id')
            ->where(function ($q): void {
                $q->whereNull('poin_digunakan')->orWhere('poin_digunakan', 0);
            })
            ->orderBy('id')
            ->get();

        $count = 0;
        $samples = [];
        foreach ($rows as $row) {
            $poin = (int) (DB::table('reward_redemptions')->where('id', (int) $row->reward_redemption_id)->value('poin_digunakan') ?? 0);
            if ($poin <= 0) {
                continue;
            }
            $count++;
            if (count($samples) < $limit) {
                $samples[] = sprintf('pembayaran#%d redemption#%s → poin_digunakan %d', $row->id, $row->reward_redemption_id, $poin);
            }
            if ($fix) {
                DB::table('absensi_pembayaran_denda')->where('id', (int) $row->id)->update(['poin_digunakan' => $poin]);
            }
        }

        if ($count > 0) {
            $this->line(sprintf('Pembayaran voucher poin_digunakan=0: %d baris (%s).', $count, $fix ? 'sudah di-backfill' : 'belum diperbaiki'));
            foreach ($samples as $sample) {
                $this->line('  - '.$sample);
            }
        }
    }

    private function reportSettingAnomalies(): void
    {
        if (! Schema::hasTable('absensi_setting')) {
            return;
        }

        $setting = DB::table('absensi_setting')->orderBy('id', 'asc')->first();
        if (! $setting) {
            $this->line('Setting: baris absensi_setting tidak ada (fallback kode yang berlaku).');

            return;
        }

        $kunci = [
            'denda_tier_1', 'denda_tier_2', 'denda_tier_3',
            'point_tier_1', 'point_tier_2', 'point_tier_3',
            'reward_point_tier_1', 'reward_point_tier_2', 'reward_point_tier_3',
            'denda_per_point', 'max_denda_bulan', 'denda_alpha_per_hari', 'point_alpa',
        ];

        $anomalies = [];
        foreach ($kunci as $key) {
            if (! Schema::hasColumn('absensi_setting', $key)) {
                $anomalies[] = $key.' (kolom tidak ada)';

                continue;
            }
            $value = $setting->$key ?? null;
            if ($value === null) {
                $anomalies[] = $key.' (NULL — fallback kode)';
            } elseif (is_numeric($value) && (float) $value < 0) {
                $anomalies[] = $key.' ('.$value.' — negatif)';
            }
        }

        if ($anomalies !== []) {
            $this->line('Anomali setting (hanya laporan, tidak diubah):');
            foreach ($anomalies as $anomaly) {
                $this->line('  - '.$anomaly);
            }
        } else {
            $this->line('Setting: tidak ada anomali tarif.');
        }
    }
}

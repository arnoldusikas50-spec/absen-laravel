<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\AuditLogModel;
use App\Models\PoinHistoryModel;
use App\Services\AttendancePenaltyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper denda untuk DendaController (DendaPembayaranHelpers).
 */
trait DendaPembayaranHelpers
{
    public function markLunas(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $userId = static::intVal($this->request->input('user_id'));
        $bulan = static::strVal($this->request->input('bulan'));
        $tahun = is_numeric($this->request->input('tahun')) ? (int) $this->request->input('tahun') : null;
        $keterangan = static::strVal($this->request->input('keterangan'));
        $tanggalBayar = static::strVal($this->request->input('tanggal_bayar')) ?: date('Y-m-d');
        $metodeBayar = strtoupper(trim(static::strVal($this->request->input('metode_bayar') ?? 'TUNAI')));
        if (! in_array($metodeBayar, ['TUNAI', 'POIN', 'SALDO'])) {
            $metodeBayar = 'TUNAI';
        }
        $poinDigunakan = static::intVal($this->request->input('poin_digunakan') ?? 0);

        if (empty($userId) || empty($bulan) || empty($tahun)) {
            return $this->respond(false, 'Data tidak lengkap');
        }

        $db = DB::connection();

        // Baca-sisa-lalu-tulis: kunci dulu pembayarannya per guru.
        if (! $this->cobaKunciTulisDenda(static::intVal($userId))) {
            return $this->respond(false, 'Pembayaran lain untuk guru ini masih diproses, ulangi sebentar lagi.', null, null, 409);
        }

        // Sisa bulan target diambil dari getSisaDendaPerBulan agar konsisten dengan
        // tampilan & FIFO: sudah termasuk fallback nominal legacy (COALESCE) dan
        // pengurangan kredit lebih-bayar dari bulan lain.
        $sisaList = $this->getSisaDendaPerBulan($userId, $tahun);
        $match = null;
        foreach ($sisaList as $sRow) {
            if (static::intVal($sRow['bulan']) === static::intVal($bulan) && static::intVal($sRow['tahun']) === static::intVal($tahun)) {
                $match = $sRow;
                break;
            }
        }
        if ($match === null) {
            return $this->respond(false, 'Denda bulan ini sudah lunas');
        }
        $calculatedDenda = static::floatVal($match['total_denda']);
        $sisaDenda = static::floatVal($match['sisa']);

        if ($sisaDenda <= 0) {
            return $this->respond(false, 'Denda bulan ini sudah lunas');
        }

        // Pelunasan POIN memakai tarif Rupiah-per-poin dari pengaturan, dan
        // jumlahnya dihitung server. Dulu `poin_digunakan` diambil apa adanya
        // dari modal sementara nominal_bayar selalu sisa penuh, jadi 1 poin
        // cukup untuk melunasi Rp 500.000 dan ledger poin tidak lagi
        // mencerminkan uang yang hilang. Angka di UI hanya saran.
        if ($metodeBayar === 'POIN') {
            $tarifPoin = $this->tarifDendaPerPoin();
            $poinDigunakan = (int) ceil($sisaDenda / $tarifPoin);
        }

        // Idempotensi klik ganda: kunci unik per aksi bayar (lihat
        // denda.php: UUID baru tiap buka modal). Aksi yang sama dikirim
        // ulang menjawab sukses tanpa menulis ganda.
        $idemKey = $this->normalisasiIdempotencyKey();
        if ($idemKey !== null && $this->pembayaranKunciSudahAda($idemKey)) {
            return $this->respond(true, 'Pembayaran denda ('.$metodeBayar.') sudah tercatat sebelumnya');
        }

        DB::beginTransaction();
        try {
            // If paid via SALDO, verify & deduct from absensi_saldo_denda
            if ($metodeBayar === 'SALDO') {
                $saldoDenda = $this->getSaldoDenda($userId);
                if ($saldoDenda < $sisaDenda) {
                    DB::rollBack();

                    return $this->respond(false, 'Saldo denda guru tidak mencukupi (Saldo: Rp '.number_format($saldoDenda, 0, ',', '.').', Dibutuhkan: Rp '.number_format($sisaDenda, 0, ',', '.').')');
                }
                $this->potongSaldoDenda($userId, $sisaDenda, null, 'Pelunasan Denda Periode '.$bulan.'/'.$tahun.(! empty($keterangan) ? ' ('.$keterangan.')' : ''));
            }

            // If paid via POIN and poinDigunakan is set, verify & deduct points
            $poinModel = new PoinHistoryModel;
            if ($metodeBayar === 'POIN') {
                $saldo = $poinModel->getSaldo($userId);
                if ($saldo < $poinDigunakan) {
                    DB::rollBack();

                    return $this->respond(false, 'Poin guru tidak mencukupi (Saldo: '.number_format($saldo).' pts, Dibutuhkan: '.number_format($poinDigunakan).' pts untuk Rp '.number_format($sisaDenda, 0, ',', '.').' pada tarif '.number_format($tarifPoin, 0, ',', '.').' Rp/poin)');
                }

                $tercatat = $poinModel->newQuery()->insertGetId([
                    'user_id' => $userId,
                    'poin' => -1 * abs($poinDigunakan),
                    'tipe' => 'REDEEM',
                    'keterangan' => 'Potong Denda Periode '.$bulan.'/'.$tahun.(! empty($keterangan) ? ' ('.$keterangan.')' : ''),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                if (! $tercatat) {
                    // insert — tanpanya denda dianggap lunas tanpa poin terpakai.
                    DB::rollBack();
                    Log::error('[PresensiAdmin] insert poin REDEEM ditolak DB user#'.$userId.' periode '.$bulan.'/'.$tahun);

                    return $this->respond(false, 'Poin belum berhasil dikurangi, sehingga pembayaran denda dibatalkan. Silakan coba lagi.');
                }
                $poinModel->updateTotalPoin($userId);
            }

            $defaultKet = 'Pelunasan Tunai/Transfer';
            if ($metodeBayar === 'POIN') {
                $defaultKet = 'Pelunasan via Potongan Poin';
            }
            if ($metodeBayar === 'SALDO') {
                $defaultKet = 'Pelunasan via Potongan Saldo Denda';
            }

            $db->table('absensi_pembayaran_denda')->insert([
                'user_id' => $userId,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'total_denda' => $calculatedDenda,
                'nominal_bayar' => $sisaDenda,
                'metode_bayar' => $metodeBayar,
                'poin_digunakan' => ($metodeBayar === 'POIN') ? $poinDigunakan : 0,
                'idempotency_key' => $idemKey,
                'status' => 'lunas',
                'keterangan' => $keterangan ?: $defaultKet,
                'tanggal_bayar' => $tanggalBayar,
                'paid_at' => date('Y-m-d H:i:s'),
                'paid_by' => auth()->id(),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            // Pembayaran uang tanpa jejak siapa yang mencatat = tidak bisa
            // direkonstruksi saat selisih. Baris audit ini yang jadi jejaknya.
            try {
                (new AuditLogModel)->log('absensi_pembayaran_denda', (int) DB::getPdo()->lastInsertId(), 'INSERT', static::intVal($userId), $this->getUserId(),
                    null,
                    [
                        'bulan' => $bulan,
                        'tahun' => $tahun,
                        'total_denda' => $calculatedDenda,
                        'nominal_bayar' => $sisaDenda,
                        'metode_bayar' => $metodeBayar,
                        'poin_digunakan' => $poinDigunakan,
                    ],
                    'Pelunasan Denda '.$bulan.'/'.$tahun.' via '.$metodeBayar);
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            // Balapan tulis: kunci unik menolak INSERT kedua. Karena
            // potongan poin/saldo ikut rollback, cukup jawab sudah tercatat.
            if ($idemKey !== null && stripos($e->getMessage(), 'uplicate') !== false && $this->pembayaranKunciSudahAda($idemKey)) {
                return $this->respond(true, 'Pembayaran denda ('.$metodeBayar.') sudah tercatat sebelumnya');
            }
            Log::error('markLunas gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal mencatat pembayaran — periksa log aplikasi.', null, null, 500);
        }

        return $this->respond(true, 'Pembayaran denda ('.$metodeBayar.') berhasil dicatat'
            .($metodeBayar === 'POIN' ? ' — poin dipotong '.number_format($poinDigunakan).' pts' : ''));
    }

    public function batalLunas(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $userId = static::intVal($this->request->input('user_id'));
        $bulan = static::strVal($this->request->input('bulan'));
        $tahun = is_numeric($this->request->input('tahun')) ? (int) $this->request->input('tahun') : null;

        if (empty($userId) || empty($bulan) || empty($tahun)) {
            return $this->respond(false, 'Data tidak lengkap');
        }

        $db = DB::connection();

        // Refund poin/saldo juga baca-lalu-tulis; pakai kunci yang sama dengan
        // jalur bayar supaya pembatalan tidak bersilang dengan pelunasan.
        if (! $this->cobaKunciTulisDenda(static::intVal($userId))) {
            return $this->respond(false, 'Transaksi denda lain untuk guru ini masih diproses, ulangi sebentar lagi.', null, null, 409);
        }

        // Batalkan SEMUA baris non-batal bulan ini (bayar nominal bisa membuat
        // >1 baris: sebagian + lunas). Refund poin/saldo per baris.
        $existingRows = $db->table('absensi_pembayaran_denda')
            ->where('user_id', $userId)
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->where('status', '!=', 'batal')
            ->get();

        if ($existingRows->isNotEmpty()) {
            DB::beginTransaction();
            try {
                $poinModel = new PoinHistoryModel;
                foreach ($existingRows as $existing) {
                    $redemptionId = static::intVal($existing->reward_redemption_id ?? 0);
                    if ($redemptionId > 0 && Schema::hasTable('reward_redemptions')) {
                        // Pembayaran voucher: poin sudah ditukar menjadi voucher saat
                        // redeem — baris ini hanya penerapan voucher ke denda.
                        // Pembatalan mengembalikan redemption CLAIMED → APPROVED
                        // (voucher bisa dipakai lagi), BUKAN refund poin. Refund poin
                        // di sini akan menggandakan nilai voucher (poin kembali DAN
                        // voucher hidup lagi), dan untuk baris lama yang
                        // poin_digunakan-nya 0 refund memang tidak pernah tercatat.
                        $updateRedemption = ['status' => 'APPROVED'];
                        if (Schema::hasColumn('reward_redemptions', 'claimed_at')) {
                            $updateRedemption['claimed_at'] = null;
                        }
                        if (Schema::hasColumn('reward_redemptions', 'updated_at')) {
                            $updateRedemption['updated_at'] = date('Y-m-d H:i:s');
                        }
                        $db->table('reward_redemptions')
                            ->where('id', $redemptionId)
                            ->where('status', 'CLAIMED')
                            ->update($updateRedemption);
                    } elseif (($existing->metode_bayar === 'POIN' || ! empty($existing->poin_digunakan)) && static::intVal($existing->poin_digunakan) > 0) {
                        // Pembayaran POIN langsung (tanpa voucher): refund poin yang dipotong.
                        $tercatatRefund = $poinModel->newQuery()->insertGetId([
                            'user_id' => $userId,
                            'poin' => abs(static::intVal($existing->poin_digunakan)),
                            'tipe' => 'MANUAL_ADD',
                            'keterangan' => 'Pengembalian Poin (Pembatalan Pelunasan Denda '.$bulan.'/'.$tahun.')',
                            'created_at' => date('Y-m-d H:i:s'),
                        ]);
                        if (! $tercatatRefund) {
                            // Pembatalan tanpa pencatatan refund = poin guru
                            // hilang diam. Batalkan seluruh pembatalan.
                            DB::rollBack();
                            Log::error('[PresensiAdmin] insert refund poin ditolak DB user#'.$userId.' periode '.$bulan.'/'.$tahun);

                            return $this->respond(false, 'Poin pengembalian belum berhasil dicatat, pembatalan dibatalkan. Silakan coba lagi.');
                        }
                        $poinModel->updateTotalPoin($userId);
                    }

                    // If payment was made with SALDO, refund saldo denda
                    if ($existing->metode_bayar === 'SALDO') {
                        $nominalRefund = (float) ($existing->nominal_bayar ?: $existing->total_denda);
                        $this->tambahSaldoDenda($userId, $nominalRefund, $existing->id, 'Pengembalian Saldo Denda (Pembatalan Pelunasan Periode '.$bulan.'/'.$tahun.')');
                    }

                    // Lepas tautan ke redemption: vouchernya hidup lagi
                    // (APPROVED), sedangkan UNIQUE(reward_redemption_id)
                    // menolak baris pembayaran kedua untuk voucher yang sama.
                    // Tanpa ini voucher yang dibatalkan tidak bisa diterapkan
                    // ulang dan hilang dari daftar "voucher tersedia".
                    $db->table('absensi_pembayaran_denda')
                        ->where('id', $existing->id)
                        ->update([
                            'status' => 'batal',
                            'reward_redemption_id' => null,
                            'updated_at' => date('Y-m-d H:i:s'),
                        ]);

                    try {
                        (new AuditLogModel)->log('absensi_pembayaran_denda', $existing->id, 'UPDATE', static::intVal($userId), $this->getUserId(),
                            ['status' => $existing->status, 'nominal_bayar' => $existing->nominal_bayar, 'poin_digunakan' => $existing->poin_digunakan],
                            ['status' => 'batal'],
                            'Pembatalan Pelunasan Denda '.$bulan.'/'.$tahun);
                    } catch (\Throwable $ex) {
                    }
                }
                DB::commit();
            } catch (\Throwable $e) {
                try {
                    DB::rollBack();
                } catch (\Throwable $e2) {
                }
                Log::error('batalLunas gagal: '.$e->getMessage());

                return $this->respond(false, 'Gagal membatalkan pelunasan — periksa log aplikasi.', null, null, 500);
            }
        }

        return $this->respond(true, 'Status lunas berhasil dibatalkan');
    }

    /**
     * Bayar denda dengan nominal tertentu, auto-distribusi FIFO ke bulan yang belum lunas.
     * POST: user_id, nominal_bayar, metode_bayar, tanggal_bayar, keterangan, poin_digunakan
     */
    public function bayarDendaNominal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $userId = static::intVal($this->request->input('user_id'));
        $nominalBayar = static::floatVal($this->request->input('nominal_bayar') ?? 0);
        $metodeBayar = strtoupper(trim(static::strVal($this->request->input('metode_bayar') ?? 'TUNAI')));
        $tanggalBayar = $this->request->input('tanggal_bayar') ?: date('Y-m-d');
        $keterangan = static::strVal($this->request->input('keterangan'));
        $poinDigunakan = static::intVal($this->request->input('poin_digunakan') ?? 0);
        // Lintas tahun: satu pembayaran melunasi tunggakan tertua dulu
        // tanpa memandang tahun (baris distribusi membawa tahunnya
        // masing-masing). Param tahun lama diabaikan agar arsip ikut lunas.
        $tahunFilter = null;

        if (! in_array($metodeBayar, ['TUNAI', 'POIN', 'SALDO'])) {
            $metodeBayar = 'TUNAI';
        }

        if (empty($userId) || $nominalBayar <= 0) {
            return $this->respond(false, 'Data tidak lengkap. Pastikan user dan nominal bayar terisi.');
        }

        // Idempotensi klik ganda (kunci unik per aksi, sufiks per bulan).
        $idemKey = $this->normalisasiIdempotencyKey();
        if ($idemKey !== null && $this->pembayaranKunciSudahAda($idemKey)) {
            return $this->respond(true, 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' sudah tercatat sebelumnya');
        }

        // If paying via SALDO (Saldo Denda), verify balance
        if (! $this->cobaKunciTulisDenda(static::intVal($userId))) {
            return $this->respond(false, 'Pembayaran lain untuk guru ini masih diproses, ulangi sebentar lagi.', null, null, 409);
        }

        if ($metodeBayar === 'SALDO') {
            $saldoDenda = $this->getSaldoDenda($userId);
            if ($saldoDenda < $nominalBayar) {
                return $this->respond(false, 'Saldo denda guru tidak mencukupi (Saldo: Rp '.number_format($saldoDenda, 0, ',', '.').', Dibutuhkan: Rp '.number_format($nominalBayar, 0, ',', '.').')');
            }
        }

        // Get unpaid months FIFO
        $sisaPerBulan = $this->getSisaDendaPerBulan($userId, $tahunFilter);

        // If no unpaid months, but teacher pays TUNAI, top up directly to Saldo Denda
        if (empty($sisaPerBulan)) {
            if ($metodeBayar === 'SALDO') {
                return $this->respond(false, 'Guru ini tidak memiliki tunggakan denda.');
            }
            $saldoBaru = $this->tambahSaldoDenda($userId, $nominalBayar, null, 'Setoran Saldo Denda (Tidak ada tunggakan denda)');

            return $this->respond(true, 'Guru tidak memiliki tunggakan denda. Nominal Rp '.number_format($nominalBayar, 0, ',', '.').' telah disimpan menjadi Saldo Denda guru (Total Saldo: Rp '.number_format($saldoBaru, 0, ',', '.').').');
        }

        // Total remaining fines
        $totalSisaAll = array_sum(array_column($sisaPerBulan, 'sisa'));

        // When paying via SALDO, payment is capped at total sisa
        if ($metodeBayar === 'SALDO' && $nominalBayar > $totalSisaAll) {
            $nominalBayar = $totalSisaAll;
        }

        // Bayar dengan POIN: nominal yang menentukan, poin dihitung server
        // dari tarif denda_per_point. Sama seperti markLunas — dulu kolom poin
        // di modal bisa diketik berapa saja sementara Rp-nya tetap penuh,
        // sehingga 1 poin bisa "membayar" ratusan ribu.
        $db = DB::connection();
        $poinModel = new PoinHistoryModel;
        if ($metodeBayar === 'POIN') {
            $tarifPoin = $this->tarifDendaPerPoin();
            $poinDigunakan = (int) ceil($nominalBayar / $tarifPoin);
            $saldo = $poinModel->getSaldo($userId);
            if ($poinDigunakan <= 0 || $saldo < $poinDigunakan) {
                return $this->respond(false, 'Poin guru tidak mencukupi (Saldo: '.number_format($saldo).' pts, Dibutuhkan: '.number_format($poinDigunakan).' pts untuk Rp '.number_format($nominalBayar, 0, ',', '.').' pada tarif '.number_format($tarifPoin, 0, ',', '.').' Rp/poin)');
            }
        }

        // Distribute payment FIFO
        $sisaNominal = $nominalBayar;
        $distribusi = [];
        $bulanTerbayar = [];

        foreach ($sisaPerBulan as $item) {
            if ($sisaNominal <= 0) {
                break;
            }

            $bayarBulanIni = min($sisaNominal, $item['sisa']);
            $statusBulanIni = ($bayarBulanIni >= $item['sisa']) ? 'lunas' : 'sebagian';

            $distribusi[] = [
                'bulan' => $item['bulan'],
                'tahun' => $item['tahun'],
                'total_denda' => $item['total_denda'],
                'nominal_bayar' => $bayarBulanIni,
                'status' => $statusBulanIni,
            ];

            $sisaNominal -= $bayarBulanIni;
            $bulanTerbayar[] = str_pad(static::strVal($item['bulan']), 2, '0', STR_PAD_LEFT).'/'.$item['tahun'];
        }

        // Semua tulis (poin/saldo/payment) dalam satu transaksi agar double-submit
        // tidak menghasilkan potongan ganda atau baris pembayaran ganda.
        DB::beginTransaction();
        try {
            // Deduct points once for the whole payment if POIN method
            if ($metodeBayar === 'POIN') {
                $bulanStr = implode(', ', $bulanTerbayar);
                $tercatat = $poinModel->newQuery()->insertGetId([
                    'user_id' => $userId,
                    'poin' => -1 * abs($poinDigunakan),
                    'tipe' => 'REDEEM',
                    'keterangan' => 'Potong Denda Periode '.$bulanStr.(! empty($keterangan) ? ' ('.$keterangan.')' : ''),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                if (! $tercatat) {
                    DB::rollBack();
                    Log::error('[PresensiAdmin] insert poin REDEEM ditolak DB user#'.$userId.' periode '.$bulanStr);

                    return $this->respond(false, 'Poin belum berhasil dikurangi, sehingga pembayaran denda dibatalkan. Silakan coba lagi.');
                }
                $poinModel->updateTotalPoin($userId);
            }

            // Handle excess payment or saldo deduction
            $lebihBayar = max(0, $nominalBayar - $totalSisaAll);
            $saldoAkhir = 0;

            if ($metodeBayar === 'SALDO') {
                $nominalPakai = min($nominalBayar, $totalSisaAll);
                $saldoAkhir = $this->potongSaldoDenda($userId, $nominalPakai, null, 'Pembayaran denda periode '.implode(', ', $bulanTerbayar));
            } elseif ($lebihBayar > 0) {
                $saldoAkhir = $this->tambahSaldoDenda($userId, $lebihBayar, null, 'Kelebihan pembayaran denda tanggal '.date('d/m/Y', (strtotime(static::strVal($tanggalBayar)) ?: time())));
            }

            // Default keterangan
            $defaultKet = 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' - distribusi otomatis';
            if ($metodeBayar === 'SALDO') {
                $defaultKet = 'Pembayaran via Potongan Saldo Denda';
            }

            // Insert payment records per month — poin_digunakan didistribusikan
            // proporsional per baris agar batalLunas bisa refund per baris
            // (sebelumnya selalu 0 → poin FIFO hangus saat dibatalkan).
            $totalDistribusi = array_sum(array_column($distribusi, 'nominal_bayar'));
            $sisaPoin = static::intVal($poinDigunakan);
            $nDist = count($distribusi);
            foreach ($distribusi as $idx => $d) {
                $poinBaris = 0;
                if ($metodeBayar === 'POIN' && $totalDistribusi > 0 && $sisaPoin > 0) {
                    if ($idx === $nDist - 1) {
                        $poinBaris = $sisaPoin;
                    } else {
                        $poinBaris = (int) floor($d['nominal_bayar'] / $totalDistribusi * $poinDigunakan);
                        $sisaPoin -= $poinBaris;
                    }
                }
                $db->table('absensi_pembayaran_denda')->insert([
                    'user_id' => $userId,
                    'bulan' => $d['bulan'],
                    'tahun' => $d['tahun'],
                    'total_denda' => $d['total_denda'],
                    'nominal_bayar' => $d['nominal_bayar'],
                    'metode_bayar' => $metodeBayar,
                    'poin_digunakan' => $poinBaris,
                    'idempotency_key' => $idemKey !== null ? $idemKey.':'.$d['tahun'].'-'.str_pad(static::strVal($d['bulan']), 2, '0', STR_PAD_LEFT) : null,
                    'status' => $d['status'],
                    'keterangan' => $keterangan ?: $defaultKet,
                    'tanggal_bayar' => $tanggalBayar,
                    'paid_at' => date('Y-m-d H:i:s'),
                    'paid_by' => auth()->id(),
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }

            try {
                (new AuditLogModel)->log('absensi_pembayaran_denda', null, 'INSERT', static::intVal($userId), $this->getUserId(),
                    null,
                    [
                        'nominal_bayar' => $nominalBayar,
                        'metode_bayar' => $metodeBayar,
                        'poin_digunakan' => $poinDigunakan,
                        'distribusi' => array_map(
                            static fn ($d) => ['bulan' => $d['bulan'], 'tahun' => $d['tahun'], 'nominal' => $d['nominal_bayar'], 'status' => $d['status']],
                            $distribusi
                        ),
                    ],
                    'Pembayaran Nominal Denda Rp '.number_format($nominalBayar, 0, ',', '.').' via '.$metodeBayar);
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            // Balapan tulis: kunci unik menolak baris kedua. Potongan
            // poin/saldo ikut rollback, cukup jawab sudah tercatat.
            if ($idemKey !== null && stripos($e->getMessage(), 'uplicate') !== false && $this->pembayaranKunciSudahAda($idemKey)) {
                return $this->respond(true, 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' sudah tercatat sebelumnya');
            }
            Log::error('bayarDendaNominal gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal mencatat pembayaran — periksa log aplikasi.', null, null, 500);
        }

        // Build summary message
        $bulanStr = implode(', ', $bulanTerbayar);
        if ($lebihBayar > 0) {
            $msg = 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' ('.$metodeBayar.') berhasil dicatat. Seluruh denda ('.$bulanStr.') telah lunas, dan kelebihan sebesar Rp '.number_format($lebihBayar, 0, ',', '.').' disimpan sebagai Saldo Denda guru (Total Saldo: Rp '.number_format($saldoAkhir, 0, ',', '.').').';
        } else {
            $msg = 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' ('.$metodeBayar.') berhasil dicatat untuk '.count($distribusi).' bulan: '.$bulanStr;
            if ($metodeBayar === 'SALDO') {
                $msg .= ' (Sisa Saldo Denda: Rp '.number_format($saldoAkhir, 0, ',', '.').')';
            }
        }

        return $this->respond(true, $msg, ['distribusi' => $distribusi, 'lebih_bayar' => $lebihBayar]);
    }

    /**
     * AJAX: Preview distribusi pembayaran nominal ke bulan-bulan belum lunas (FIFO)
     */
    public function previewDistribusi(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $userId = static::intVal($this->request->query('user_id') ?? $this->request->input('user_id'));
        $nominalBayar = static::floatVal($this->request->query('nominal_bayar') ?? $this->request->input('nominal_bayar') ?? 0);

        if (empty($userId) || $nominalBayar <= 0) {
            return $this->respond(false, 'Data tidak lengkap');
        }

        // Lintas tahun seperti bayarDendaNominal agar preview = realisasi.
        $sisaPerBulan = $this->getSisaDendaPerBulan($userId, null);
        $totalSisa = array_sum(array_column($sisaPerBulan, 'sisa'));
        $saldoDendaSekarang = $this->getSaldoDenda($userId);

        if (empty($sisaPerBulan)) {
            return $this->respond(true, 'Tidak ada tunggakan', [
                'distribusi' => [],
                'total_sisa' => 0,
                'nominal_bayar' => $nominalBayar,
                'alokasi_denda' => 0,
                'lebih_bayar' => $nominalBayar,
                'sisa_setelah_bayar' => 0,
                'saldo_denda_sekarang' => $saldoDendaSekarang,
            ]);
        }

        // Simulate FIFO distribution
        $sisaNominal = $nominalBayar;
        $distribusi = [];

        foreach ($sisaPerBulan as $item) {
            if ($sisaNominal <= 0) {
                break;
            }

            $bayarBulanIni = min($sisaNominal, $item['sisa']);
            $distribusi[] = [
                'bulan' => $item['bulan'],
                'tahun' => $item['tahun'],
                'total_denda' => $item['total_denda'],
                'sisa_sebelum' => $item['sisa'],
                'nominal_bayar' => $bayarBulanIni,
                'sisa_sesudah' => $item['sisa'] - $bayarBulanIni,
                'status' => ($bayarBulanIni >= $item['sisa']) ? 'LUNAS' : 'SEBAGIAN',
            ];

            $sisaNominal -= $bayarBulanIni;
        }

        $alokasiDenda = min($nominalBayar, $totalSisa);
        $lebihBayar = max(0, $nominalBayar - $totalSisa);
        $sisaSetelahBayar = max(0, $totalSisa - $nominalBayar);

        return $this->respond(true, 'Preview distribusi', [
            'distribusi' => $distribusi,
            'total_sisa' => $totalSisa,
            'nominal_bayar' => $nominalBayar,
            'alokasi_denda' => $alokasiDenda,
            'lebih_bayar' => $lebihBayar,
            'sisa_setelah_bayar' => $sisaSetelahBayar,
            'saldo_denda_sekarang' => $saldoDendaSekarang,
        ]);
    }

    /**
     * Laporan Pembayaran Denda - with filters for teacher, date range, method
     */
    private function cobaKunciTulisDenda(int $userId): bool
    {
        $nama = 'absen:denda:'.$userId;
        try {
            $row = DB::connection()->select('SELECT GET_LOCK(?, 5) AS l', [$nama])[0] ?? null;
        } catch (\Throwable $e) {
            Log::error("[denda] GET_LOCK({$nama}) gagal: ".$e->getMessage());

            // Mekanisme lock bukan syarat benar/salahnya pembukuan; kalau query
            // GET_LOCK ditolak, biarkan pembayaran tetap jalan seperti sebelumnya.
            return true;
        }

        if (static::intVal($row->l ?? 0) === 1) {
            return true;
        }

        Log::warning("[denda] pembayaran user {$userId} ditunda: writer lain masih memegang lock.");

        return false;
    }

    /**
     * Get sisa (remaining) denda per bulan for a given user, ordered oldest first (FIFO).
     * Returns array of ['bulan'=>int, 'tahun'=>int, 'total_denda'=>float, 'sudah_dibayar'=>float, 'sisa'=>float]
     *
     * @return array<int, array{bulan: int, tahun: int, total_denda: float, sudah_dibayar: float, sisa: float}>
     */
    private function getSisaDendaPerBulan(int $userId, ?int $tahun = null): array
    {
        // Sumber tunggal: AttendancePenaltyService::sisaDendaPerBulan().
        // $tahun null = lintas tahun (dipakai bayar nominal + preview agar
        // tunggakan lama ikut terlunasi sekaligus). Bentuk kembalian sama:
        // list bulan {bulan,tahun,total_denda,sudah_dibayar,sisa}.
        return (new AttendancePenaltyService)->sisaDendaPerBulan(static::intVal($userId), $tahun);
    }

    /**
     * Validasi kunci idempotensi dari client (UUID/unik per aksi bayar).
     * NULL = client lama tanpa kunci → alur lama (tanpa proteksi ganda).
     */
    private function normalisasiIdempotencyKey(): ?string
    {
        $key = trim(static::strVal($this->request->input('idempotency_key') ?? ''));
        if ($key === '') {
            return null;
        }
        if (! preg_match('/^[A-Za-z0-9-]{8,80}$/', $key)) {
            return null;
        }

        return $key;
    }

    /**
     * Cek apakah aksi bayar dengan kunci ini sudah tercatat (klik ganda /
     * retry). Mencakup baris FIFO berkunci `key:YYYY-MM`.
     */
    private function pembayaranKunciSudahAda(string $key): bool
    {
        try {
            $db = DB::connection();
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'idempotency_key')) {
                return false;
            }

            return $db->table('absensi_pembayaran_denda')
                ->where('status', '!=', 'batal')
                ->where(function ($q) use ($key) {
                    $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key.':'.'%');
                })
                ->count() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get current active Saldo Denda (fine deposit/balance) for a user
     */
    private function getSaldoDenda(int $userId): float|int
    {
        $db = DB::connection();
        if (! Schema::hasTable('absensi_saldo_denda')) {
            return 0;
        }
        $row = $db->table('absensi_saldo_denda')
            ->selectRaw('SUM(nominal) as total_saldo')
            ->where('user_id', $userId)
            ->first();

        return max(0, static::floatVal($row->total_saldo ?? 0));
    }

    /**
     * Potong Saldo Denda (misal digunakan bayar denda)
     */
    private function potongSaldoDenda(int $userId, float|int $nominal, ?int $pembayaranId = null, string $keterangan = ''): float|int
    {
        if ($nominal <= 0) {
            return 0;
        }
        $db = DB::connection();
        $currentSaldo = $this->getSaldoDenda($userId);
        $newSaldo = max(0, $currentSaldo - $nominal);
        $db->table('absensi_saldo_denda')->insert([
            'user_id' => $userId,
            'tipe' => 'POTONG_DENDA',
            'nominal' => -1 * abs($nominal),
            'saldo_akhir' => $newSaldo,
            'pembayaran_id' => $pembayaranId,
            'keterangan' => $keterangan ?: 'Penggunaan saldo untuk denda',
            'created_by' => auth()->id(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $newSaldo;
    }

    /**
     * Tambah Saldo Denda (misal kelebihan pembayaran)
     */
    private function tambahSaldoDenda(int $userId, float|int $nominal, ?int $pembayaranId = null, string $keterangan = ''): float|int
    {
        if ($nominal <= 0) {
            return 0;
        }
        $db = DB::connection();
        $currentSaldo = $this->getSaldoDenda($userId);
        $newSaldo = $currentSaldo + $nominal;
        $db->table('absensi_saldo_denda')->insert([
            'user_id' => $userId,
            'tipe' => 'LEBIH_BAYAR',
            'nominal' => $nominal,
            'saldo_akhir' => $newSaldo,
            'pembayaran_id' => $pembayaranId,
            'keterangan' => $keterangan ?: 'Kelebihan pembayaran denda',
            'created_by' => auth()->id(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $newSaldo;
    }

    /**
     * Query laporan pembayaran + ringkasan (dipakai halaman & PDF).
     *
     * @return array<string, mixed>
     */
}

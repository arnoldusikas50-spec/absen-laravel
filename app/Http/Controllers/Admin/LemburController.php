<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Models\LemburModel;
use App\Models\PoinHistoryModel;
use App\Support\Attendance\Workday;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class LemburController extends BaseController
{
    protected LemburModel $lemburModel;

    public function __construct()
    {
        parent::__construct();
        $this->lemburModel = new LemburModel;
        $this->db = DB::connection();
    }

    /**
     * Cukup sekali probe per request: setiap pemanggilan adalah satu DESCRIBE,
     * dan halaman riwayat memanggil ini di index, approve, dan reject.
     */
    private static bool $catatanDipastikan = false;

    /**
     * Pastikan kolom catatan_admin tersedia (tambahan non-destruktif).
     * Mengembalikan false bila kolom tetap tidak ada, pemanggil wajib jujur
     * ke admin bahwa alasannya tidak tersimpan.
     */
    private function ensureCatatanAdmin(): bool
    {
        if (self::$catatanDipastikan) {
            return true;
        }

        try {
            if (! Schema::hasColumn('presensi_lembur', 'catatan_admin')) {
                $forge = (new SchemaForge);
                $forge->addColumn('presensi_lembur', [
                    'catatan_admin' => ['type' => 'TEXT', 'null' => true, 'after' => 'keterangan'],
                ]);
            }
            $tersedia = (bool) Schema::hasColumn('presensi_lembur', 'catatan_admin');
            if ($tersedia) {
                self::$catatanDipastikan = true;
            }

            return $tersedia;
        } catch (\Throwable $e) {
            Log::error('ensureCatatanAdmin: '.$e->getMessage());

            return false;
        }
    }

    private function getPointPerJam(): int
    {
        try {
            $row = $this->db->table('absensi_setting')->orderBy('id', 'asc')->first();
            $rate = (int) ($row->point_lembur_per_jam ?? 5);
        } catch (\Throwable $e) {
            $rate = 5;
        }

        return max(0, min(50, $rate));
    }

    /**
     * Baca SEKALIGUS kunci satu pengajuan yang masih PENDING.
     *
     * telanjang. Tanpa kunci, dua admin yang klik "Setujui" bersamaan sama-sama
     * membaca PENDING dan poin bisa dibukukan dua kali. Bila driver tidak
     * mendukung FOR UPDATE (SQLite), pemanggil tetap terlindungi oleh
     * UPDATE ... WHERE status = 'PENDING' plus pemeriksaan affectedRows.
     */
    private function ambilUntukDikunci(int $id): ?\stdClass
    {
        $sql = 'SELECT * FROM '.'presensi_lembur'
             .' WHERE id = ? AND status = ? FOR UPDATE';

        try {
            $hasil = $this->db->select($sql, [$id, 'PENDING']);
            $row = ($hasil[0] ?? null);

            return $row instanceof \stdClass ? $row : null;
        } catch (\Throwable $e) {
            Log::warning('[Lembur] FOR UPDATE tidak tersedia, kembali ke baca biasa: '.$e->getMessage());

            $row = $this->db->table('presensi_lembur')
                ->where('id', $id)->where('status', 'PENDING')
                ->first();

            return $row ?: null;
        }
    }

    public function index(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->ensureCatatanAdmin();

        $bulan = str_pad((string) (int) ($this->request->query('bulan') ?? date('m')), 2, '0', STR_PAD_LEFT);
        $tahun = (int) ($this->request->query('tahun') ?? date('Y'));
        $curYear = (int) date('Y');
        if (static::intVal($bulan) < 1 || static::intVal($bulan) > 12) {
            $bulan = date('m');
        }
        if ($tahun < Workday::tahunTertua() || $tahun > $curYear + 1) {
            $tahun = $curYear;
        }

        $pending = $this->lemburModel->getPending();
        $rekap = $this->lemburModel->getRekap($bulan, $tahun);
        $riwayat = $this->lemburModel->getRiwayat($bulan, $tahun);
        $pointPerJam = $this->getPointPerJam();

        $summary = [
            'pending' => count($pending),
            'jam_pending' => 0.0,
            'jam_disetujui' => 0.0,
            'guru_lembur' => count($rekap),
        ];
        foreach ($pending as $p) {
            $summary['jam_pending'] += static::floatVal($p->total_jam);
        }
        foreach ($rekap as $r) {
            $summary['jam_disetujui'] += static::floatVal($r->jam_disetujui ?? 0);
        }
        $summary['poin_bulan'] = (int) round($summary['jam_disetujui'] * $pointPerJam);

        $dashboardModel = new DashboardModel;
        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.lembur', [
            'title' => 'Lembur / Overtime',
            'judul' => 'Lembur / Overtime',
            'pending' => $pending,
            'rekap' => $rekap,
            'riwayat' => $riwayat,
            'summary' => $summary,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'pointPerJam' => $pointPerJam,
            'setting' => $setting,
            'user' => $this->getUser(),
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
        ]);
    }

    public function approve(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID lembur tidak valid');
        }

        $this->ensureCatatanAdmin();
        DB::beginTransaction();

        try {
            // Kunci baris: hanya PENDING yang bisa diproses (cegah double-approve)
            $lembur = $this->ambilUntukDikunci($id);
            if (! $lembur) {
                DB::rollBack();

                return $this->respond(false, 'Data tidak ditemukan atau sudah diproses admin lain');
            }

            $diperbarui = $this->db->table('presensi_lembur')
                ->where('id', $id)->where('status', 'PENDING')
                ->update([
                    'status' => 'APPROVED',
                    'approved_by' => $this->getUserId(),
                    'approved_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if ($diperbarui < 1) {
                DB::rollBack();

                return $this->respond(false, 'Lembur ini sudah diproses admin lain. Muat ulang halaman.');
            }

            $pointPerJam = $this->getPointPerJam();
            $poinLembur = (int) round(static::floatVal($lembur->total_jam) * $pointPerJam);
            $poinDitambah = 0;

            if ($poinLembur > 0) {
                $absensi = null;
                if (Schema::hasColumn('absensi_harian', 'points')) {
                    $absensi = $this->db->table('absensi_harian')
                        ->where('user_id', $lembur->user_id)
                        ->where('tgl', $lembur->tgl)
                        ->first();
                }

                if ($absensi) {
                    // Sumber tunggal: increment points absensi_harian lalu
                    // sinkronkan ledger harian. Dulu poin lembur juga ditulis
                    // sebagai mutasi poin_history terpisah (ref lembur-{id}),
                    // sehingga syncAttendancePoint berikutnya — yang menulis
                    // ulang total points harian (sudah termasuk lembur) —
                    // menggandakan poin lembur di saldo guru.
                    $this->db->table('absensi_harian')
                        ->where('id', $absensi->id)
                        ->whereNull('points')
                        ->update(['points' => DB::raw('COALESCE(points, 0)')]);
                    $tertulis = $this->db->table('absensi_harian')
                        ->where('id', $absensi->id)
                        ->increment('points', $poinLembur);
                    if ($tertulis < 1
                        || ! (new PoinHistoryModel)->syncAttendancePoint((int) $absensi->id)) {
                        // Poin harian/ledger gagal: lebih baik seluruh persetujuan
                        // dibatalkan daripada status APPROVED tanpa poin.
                        Log::error('[approveLembur] gagal membukukan poin lembur absensi '.$absensi->id);
                        DB::rollBack();

                        return $this->respond(false, 'Poin lembur gagal dibukukan. Persetujuan dibatalkan, silakan coba lagi.');
                    }
                    $poinDitambah = $poinLembur;
                } else {
                    // Tidak ada baris absensi pada tanggal lembur: mutasi
                    // lembur terpisah tetap satu-satunya catatan poinnya.
                    $exists = $this->db->table('poin_history')
                        ->where('ref_id', 'lembur-'.$lembur->id)
                        ->where('user_id', $lembur->user_id)
                        ->first();
                    if (! $exists) {
                        try {
                            $this->db->table('poin_history')->insert([
                                'user_id' => $lembur->user_id,
                                'poin' => $poinLembur,
                                'tipe' => 'BONUS',
                                'keterangan' => 'Lembur '.$lembur->tgl.' ('.rtrim(rtrim(number_format(static::floatVal($lembur->total_jam), 2), '0'), '.').' jam)',
                                'ref_id' => 'lembur-'.$lembur->id,
                                'created_at' => date('Y-m-d H:i:s'),
                            ]);
                        } catch (\Throwable $e) {
                            Log::error('[approveLembur] gagal menulis poin_history lembur '.$lembur->id.': '.$e->getMessage());
                            DB::rollBack();

                            return $this->respond(false, 'Poin lembur gagal dibukukan. Persetujuan dibatalkan, silakan coba lagi.');
                        }
                        $poinDitambah = $poinLembur;
                        (new PoinHistoryModel)->updateTotalPoin($lembur->user_id);
                    } else {
                        $poinDitambah = static::intVal($exists->poin);
                    }
                }
            }

            DB::commit();

            try {
                (new AuditLogModel)->log('presensi_lembur', static::intVal($lembur->id), 'APPROVE',
                    static::intVal($lembur->user_id), $this->getUserId(),
                    ['status' => 'PENDING', 'total_jam' => static::floatVal($lembur->total_jam)],
                    ['status' => 'APPROVED', 'poin' => $poinDitambah, 'tarif_poin_per_jam' => $pointPerJam],
                    'Persetujuan lembur '.$lembur->tgl);
            } catch (\Throwable $ex) {
                Log::error('Audit approveLembur gagal: '.$ex->getMessage());
            }

            $msg = 'Lembur disetujui. Poin +'.$poinDitambah.' masuk ke saldo guru.';
            if ($poinDitambah === 0) {
                $msg = 'Lembur disetujui (tarif poin 0, tidak ada poin ditambahkan).';
            }

            return $this->respond(true, $msg, ['poin' => $poinDitambah]);
        } catch (\Throwable $e) {
            DB::rollBack();
            // Pesan exception (isi DB, nama tabel, path) tidak dikirim ke klien.
            Log::error('Approve Lembur Error (id '.$id.'): '.$e->getMessage());

            return $this->respond(false, 'Gagal menyetujui lembur. Perubahan dibatalkan, silakan coba lagi atau periksa log server.', null, null, 500);
        }
    }

    public function reject(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID lembur tidak valid');
        }

        $alasan = trim(static::strVal($this->request->input('alasan')));
        if (mb_strlen(static::strVal($alasan)) < 5 || mb_strlen(static::strVal($alasan)) > 500) {
            return $this->respond(false, 'Alasan penolakan wajib diisi (5–500 karakter)');
        }

        $kolomCatatan = $this->ensureCatatanAdmin();
        DB::beginTransaction();

        try {
            $lembur = $this->ambilUntukDikunci($id);
            if (! $lembur) {
                DB::rollBack();

                return $this->respond(false, 'Data tidak ditemukan atau sudah diproses admin lain');
            }

            $update = [
                'status' => 'REJECTED',
                'approved_by' => $this->getUserId(),
                'approved_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($kolomCatatan) {
                $update['catatan_admin'] = $alasan;
            }

            $diperbarui = $this->db->table('presensi_lembur')
                ->where('id', $id)->where('status', 'PENDING')
                ->update($update);

            if ($diperbarui < 1) {
                DB::rollBack();

                return $this->respond(false, 'Lembur ini sudah diproses admin lain. Muat ulang halaman.');
            }

            DB::commit();

            try {
                (new AuditLogModel)->log('presensi_lembur', static::intVal($lembur->id), 'REJECT',
                    static::intVal($lembur->user_id), $this->getUserId(),
                    ['status' => 'PENDING'],
                    ['status' => 'REJECTED', 'catatan_admin' => $kolomCatatan ? $alasan : null],
                    'Penolakan lembur '.$lembur->tgl);
            } catch (\Throwable $ex) {
                Log::error('Audit rejectLembur gagal: '.$ex->getMessage());
            }

            // Penolakannya sendiri berhasil, jadi status tetap true; hanya
            // pencatatan alasannya yang harus jujur kalau kolomnya tidak ada.
            return $this->respond(true,
                $kolomCatatan
                    ? 'Lembur ditolak dengan alasan tercatat'
                    : 'Lembur ditolak, tetapi kolom catatan admin tidak tersedia sehingga alasannya tidak tersimpan.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject Lembur Error (id '.$id.'): '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak lembur. Perubahan dibatalkan, silakan coba lagi atau periksa log server.', null, null, 500);
        }
    }
}

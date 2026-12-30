<?php

namespace App\Services;

use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Layanan verifikasi pengajuan izin pulang awal guru/pegawai.
 * Dipakai bersama oleh admin (/admin/presensi/izin-pulang) dan
 * petugas piket (/guru/piket/izin-pulang) agar aturan penalti, audit,
 * dan notifikasi tetap satu sumber.
 */
class IzinPulangService
{
    /**
     * Ambil daftar pengajuan pending dan riwayat keputusan terbaru.
     *
     * @return array{pending: Collection<int, \stdClass>, history: Collection<int, \stdClass>}
     */
    public function listData(): array
    {
        if (! Schema::hasTable('absensi_harian') || ! Schema::hasColumn('absensi_harian', 'izin_pulang_status')) {
            return [
                'pending' => collect(),
                'history' => collect(),
            ];
        }

        $base = DB::table('absensi_harian as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'a.user_id')
            ->select(
                'a.id', 'a.user_id', 'a.tgl', 'a.jam_masuk', 'a.jam_pulang',
                'a.status_masuk', 'a.status_pulang', 'a.pulang_cepat_menit',
                'a.points', 'a.denda', 'a.keterangan',
                'a.izin_pulang_status', 'a.izin_pulang_keterangan',
                'a.izin_pulang_decided_at', 'a.updated_at',
                'g.nama_guru', 'u.username'
            );

        $pending = (clone $base)
            ->where('a.izin_pulang_status', 'pending')
            ->orderBy('a.tgl', 'desc')
            ->orderBy('a.id', 'desc')
            ->limit(200)
            ->get();

        $history = (clone $base)
            ->whereIn('a.izin_pulang_status', ['approved', 'rejected'])
            ->orderBy('a.izin_pulang_decided_at', 'desc')
            ->orderBy('a.id', 'desc')
            ->limit(100)
            ->get();

        return [
            'pending' => $pending,
            'history' => $history,
        ];
    }

    /**
     * Hitung jumlah pengajuan izin pulang awal yang masih menunggu keputusan.
     */
    public function countPending(): int
    {
        try {
            if (! Schema::hasTable('absensi_harian') || ! Schema::hasColumn('absensi_harian', 'izin_pulang_status')) {
                return 0;
            }

            return (int) DB::table('absensi_harian')
                ->where('izin_pulang_status', 'pending')
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Setujui klaim izin pulang awal: penalti pulang awal yang ditahan
     * selama 'pending' menjadi batal secara permanen.
     *
     * @return array{status: bool, message: string, code: int}
     */
    public function approve(int $id, int $actorUserId, bool $allowSelf = true): array
    {
        $guard = $this->validatePendingRow($id, $actorUserId, $allowSelf);
        if ($guard['error'] !== null) {
            return $guard['error'];
        }

        $row = $guard['row'];
        $db = DB::connection();

        DB::beginTransaction();
        try {
            // Guard atomik: hanya transisi pending → approved yang boleh lolos,
            // dua verifikator yang klik bersamaan tidak menimpa keputusan satu sama lain.
            $affected = $db->table('absensi_harian')
                ->where('id', $id)
                ->where('izin_pulang_status', 'pending')
                ->update([
                    'izin_pulang_status' => 'approved',
                    'izin_pulang_decided_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            if ($affected === 0) {
                throw new \RuntimeException('Status sudah diproses verifikator lain. Muat ulang halaman.');
            }

            try {
                (new AuditLogModel)->log(
                    'absensi_harian',
                    $id,
                    'UPDATE',
                    (int) $row->user_id,
                    $actorUserId,
                    ['izin_pulang_status' => 'pending'],
                    ['izin_pulang_status' => 'approved', 'izin_pulang_decided_at' => date('Y-m-d H:i:s')],
                    'Izin Pulang Awal Disetujui'
                );
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Approve izin pulang awal gagal: '.$e->getMessage());

            return [
                'status' => false,
                'message' => 'Gagal menyetujui izin pulang awal — periksa log aplikasi.',
                'code' => 500,
            ];
        }

        try {
            // $bolehGrup wajib false. Pesan ini memakai sapaan pribadi untuk guru
            // yang bersangkutan. Pesan tidak boleh jatuh ke grup sekolah apabila
            // kanal pribadi guru tidak tertaut atau gagal terkirim.
            $namaPenerima = $this->namaGuru((int) $row->user_id);
            (new NotificationService)->notifyUser(
                (int) $row->user_id,
                "✅ <b>IZIN PULANG AWAL DISETUJUI</b>\n\n"
                    .'Yth. Bapak/Ibu <b>'.htmlspecialchars($namaPenerima, ENT_QUOTES, 'UTF-8')."</b>,\n\n"
                    .'Izin pulang awal pada tanggal <b>'.date('d/m/Y', (strtotime((string) $row->tgl) ?: time()))."</b> telah disetujui. Denda atas kepulangan awal tersebut dibebaskan.\n\n"
                    .'Dikirim pada '.date('d/m/Y H:i'),
                'Izin Pulang Awal Disetujui',
                'Izin pulang awal tanggal '.date('d/m/Y', (strtotime((string) $row->tgl) ?: time())).' telah disetujui. Denda dibebaskan.',
                '',
                false
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi approve izin pulang awal gagal: '.$ex->getMessage());
        }

        return [
            'status' => true,
            'message' => 'Izin pulang awal disetujui. Denda pulang awal dibebaskan.',
            'code' => 200,
        ];
    }

    /**
     * Tolak klaim izin pulang awal: penalti pulang awal yang ditahan selama
     * 'pending' langsung diterapkan (denda + poin negatif, cap bulanan).
     *
     * @return array{status: bool, message: string, code: int}
     */
    public function reject(int $id, int $actorUserId, string $alasan = '', bool $allowSelf = true): array
    {
        $guard = $this->validatePendingRow($id, $actorUserId, $allowSelf);
        if ($guard['error'] !== null) {
            return $guard['error'];
        }

        $row = $guard['row'];
        $db = DB::connection();
        $alasan = mb_substr(trim($alasan), 0, 500);
        $tanggal = substr((string) $row->tgl, 0, 10);
        $userId = (int) $row->user_id;

        $setting = (new AttendanceSettingModel)->first();
        $penaltySvc = new AttendancePenaltyService;

        // Pulang cepat menit: pakai nilai tersimpan; fallback hitung ulang dari
        // jam_pulang + jadwal efektif bila kolomnya kosong/rusak.
        $pulangCepat = (int) ($row->pulang_cepat_menit ?? 0);
        if ($pulangCepat <= 0) {
            $jamPulangTs = AttendancePolicy::pickTime($row->jam_pulang ?? null);
            if ($jamPulangTs !== null && $setting) {
                $dayOfWeek = (int) date('N', (strtotime($tanggal) ?: time()));
                $jadwal = Schema::hasTable('absensi_jadwal_kerja')
                    ? $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first()
                    : null;
                $sched = (new ShiftModel)->getScheduleForUser($userId, $dayOfWeek, $jadwal, $setting);
                $threshold = strtotime($tanggal.' '.$sched['jam_pulang']);
                $pulangTime = strtotime($tanggal.' '.$jamPulangTs);
                if ($threshold !== false && $pulangTime !== false && $pulangTime < $threshold) {
                    $pulangCepat = (int) ceil(($threshold - $pulangTime) / 60);
                }
            }
        }

        DB::beginTransaction();
        try {
            $affected = $db->table('absensi_harian')
                ->where('id', $id)
                ->where('izin_pulang_status', 'pending')
                ->update([
                    'izin_pulang_status' => 'rejected',
                    'izin_pulang_decided_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            if ($affected === 0) {
                throw new \RuntimeException('Status sudah diproses verifikator lain. Muat ulang halaman.');
            }

            $penaltiKet = null;
            $totalPoints = (int) ($row->points ?? 0);
            $totalDenda = (float) ($row->denda ?? 0);

            if ($pulangCepat > 0 && $setting) {
                $calc = $penaltySvc->calculatePenalty($pulangCepat, $setting, 'Pulang Awal');
                $totalPoints -= (int) $calc['points'];
                $totalDenda += (float) $calc['denda'];
                $penaltiKet = $calc['keterangan'];

                // Cap denda bulanan (baris sendiri dikecualikan, lock aktif).
                $capped = $penaltySvc->applyMonthlyCap(
                    $userId,
                    $tanggal,
                    (float) $totalDenda,
                    $setting,
                    $id,
                    true
                );
                if ($capped['capped']) {
                    $totalDenda = $capped['total'];
                    $capNote = '(dibatasi cap bulanan Rp '.number_format($totalDenda, 0, ',', '.').')';
                    $penaltiKet = trim($penaltiKet.' '.$capNote);
                }
            }

            // Keterangan denda lama (porsi telat masuk dll.) dipertahankan,
            // porsi pulang awal yang tadinya ditahan ditambahkan di belakang.
            $kets = array_values(array_filter([
                trim((string) ($row->keterangan_denda ?? '')),
                $penaltiKet,
                $alasan !== '' ? 'Izin pulang awal ditolak: '.$alasan : null,
            ]));

            $db->table('absensi_harian')->where('id', $id)->update([
                'points' => $totalPoints,
                'denda' => $totalDenda,
                'keterangan_denda' => $kets ? implode('; ', $kets) : null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            (new PoinHistoryModel)->syncAttendancePoint($id);

            try {
                $penaltySvc->syncSuratTeguranOnAttendanceChange(
                    $userId,
                    (int) date('n', (strtotime($tanggal) ?: time())),
                    (int) date('Y', (strtotime($tanggal) ?: time())),
                    $setting
                );
            } catch (\Throwable $ex) {
            }

            try {
                (new AuditLogModel)->log(
                    'absensi_harian',
                    $id,
                    'UPDATE',
                    $userId,
                    $actorUserId,
                    ['izin_pulang_status' => 'pending'],
                    [
                        'izin_pulang_status' => 'rejected',
                        'izin_pulang_decided_at' => date('Y-m-d H:i:s'),
                        'points' => $totalPoints,
                        'denda' => $totalDenda,
                        'alasan' => $alasan !== '' ? $alasan : null,
                    ],
                    'Izin Pulang Awal Ditolak'
                );
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Reject izin pulang awal gagal: '.$e->getMessage());

            return [
                'status' => false,
                'message' => 'Gagal menolak izin pulang awal — periksa log aplikasi.',
                'code' => 500,
            ];
        }

        try {
            // $bolehGrup wajib false. Penolakan dan jumlah denda bersifat pribadi.
            // Pesan tidak boleh jatuh ke grup sekolah apabila kanal pribadi guru
            // tidak tertaut atau gagal terkirim.
            $namaPenerima = $this->namaGuru($userId);
            (new NotificationService)->notifyUser(
                $userId,
                "❌ <b>IZIN PULANG AWAL DITOLAK</b>\n\n"
                    .'Yth. Bapak/Ibu <b>'.htmlspecialchars($namaPenerima, ENT_QUOTES, 'UTF-8')."</b>,\n\n"
                    .'Izin pulang awal pada tanggal <b>'.date('d/m/Y', (strtotime($tanggal) ?: time())).'</b> dengan menyesal belum dapat disetujui. Denda atas kepulangan awal sebesar <b>Rp '.number_format($totalDenda - (float) ($row->denda ?? 0), 0, ',', '.').'</b> dikenakan.'
                    .($alasan !== '' ? "\n\nAlasan: ".htmlspecialchars($alasan, ENT_QUOTES, 'UTF-8') : '')
                    ."\n\nMohon maaf atas ketidaknyamanan ini. Terima kasih atas perhatiannya.\n\n"
                    .'Dikirim pada '.date('d/m/Y H:i'),
                'Izin Pulang Awal Ditolak',
                'Izin pulang awal tanggal '.date('d/m/Y', (strtotime($tanggal) ?: time())).' ditolak. Denda Rp '.number_format($totalDenda - (float) ($row->denda ?? 0), 0, ',', '.').' dikenakan.',
                '',
                false
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi reject izin pulang awal gagal: '.$ex->getMessage());
        }

        return [
            'status' => true,
            'message' => 'Izin pulang awal ditolak. Denda & poin pulang awal diterapkan.',
            'code' => 200,
        ];
    }

    /** Nama tampil guru penerima untuk sapaan pribadi. Kosong bila tidak ditemukan. */
    private function namaGuru(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        try {
            $guru = DB::table('master_guru')->select('nama_guru')->where('id_user', $userId)->first();
            $nama = trim((string) ($guru->nama_guru ?? ''));
            if ($nama !== '') {
                return $nama;
            }
            $user = DB::table('users')->select('first_name', 'last_name', 'username')->where('id', $userId)->first();
            $nama = trim(trim((string) ($user->first_name ?? '')).' '.trim((string) ($user->last_name ?? '')));
            if ($nama !== '') {
                return $nama;
            }

            return trim((string) ($user->username ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Validasi baris absensi sebelum diputuskan.
     *
     * @return array{row: null, error: array{status: bool, message: string, code: int}}|array{row: \stdClass, error: null}
     */
    private function validatePendingRow(int $id, int $actorUserId, bool $allowSelf): array
    {
        if (! Schema::hasTable('absensi_harian') || ! Schema::hasColumn('absensi_harian', 'izin_pulang_status')) {
            return [
                'row' => null,
                'error' => [
                    'status' => false,
                    'message' => 'Fitur izin pulang awal belum tersedia di database ini',
                    'code' => 200,
                ],
            ];
        }

        $row = DB::table('absensi_harian')->where('id', $id)->first();
        if (! $row) {
            return [
                'row' => null,
                'error' => [
                    'status' => false,
                    'message' => 'Data tidak ditemukan',
                    'code' => 200,
                ],
            ];
        }

        if (! $allowSelf && (int) ($row->user_id ?? 0) === $actorUserId) {
            return [
                'row' => null,
                'error' => [
                    'status' => false,
                    'message' => 'Anda tidak dapat memproses pengajuan izin pulang awal milik sendiri.',
                    'code' => 403,
                ],
            ];
        }

        if (strtolower((string) ($row->izin_pulang_status ?? '')) !== 'pending') {
            return [
                'row' => null,
                'error' => [
                    'status' => false,
                    'message' => 'Pengajuan sudah diproses sebelumnya',
                    'code' => 200,
                ],
            ];
        }

        // Keputusan hanya masuk akal selama baris masih tercatat pulang awal;
        // bila jam sudah dikoreksi jadi tepat waktu, klaimnya tidak relevan.
        if (strtoupper((string) ($row->status_pulang ?? '')) !== 'EARLY'
            || (int) ($row->pulang_cepat_menit ?? 0) <= 0) {
            return [
                'row' => null,
                'error' => [
                    'status' => false,
                    'message' => 'Baris ini bukan lagi pencatatan pulang awal. Muat ulang halaman.',
                    'code' => 200,
                ],
            ];
        }

        return ['row' => $row, 'error' => null];
    }
}

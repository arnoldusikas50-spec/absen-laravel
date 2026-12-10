<?php

namespace App\Services;

use App\Models\AuditLogModel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Pemrosesan pengajuan izin/sakit siswa dari portal orang tua —
 * dipakai bersama halaman admin dan panel guru piket.
 *
 * Persetujuan bersifat atomik (pending→approved dalam satu transaksi
 * bersama penulisan presensi + audit), tidak pernah menimpa hari yang
 * sudah punya jam masuk, dan tidak boleh dilakukan oleh pemilik
 * pengajuan itu sendiri.
 */
class IzinSiswaService
{
    /**
     * @return array{ditulis: int, dilewati: int}
     */
    public function approve(int $id, int $actorId): array
    {
        return DB::transaction(function () use ($id, $actorId): array {
            $db = DB::connection();
            $pengajuan = $db->table('izin_siswa_pengajuan')->where('id', $id)->first();
            if ($pengajuan === null) {
                throw new RuntimeException('Pengajuan tidak ditemukan.');
            }
            if (self::intVal($pengajuan->user_ortu_id ?? 0) === $actorId) {
                throw new RuntimeException('Anda tidak dapat memproses pengajuan milik akun Anda sendiri.');
            }

            $affected = $db->table('izin_siswa_pengajuan')
                ->where('id', $id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'approved',
                    'processed_by' => $actorId,
                    'processed_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            if ($affected !== 1) {
                throw new RuntimeException('Pengajuan sudah diproses. Muat ulang halaman.');
            }

            $idSiswa = self::intVal($pengajuan->id_siswa ?? 0);
            $statusPresensi = strtoupper(self::strVal($pengajuan->jenis ?? '')) === 'SAKIT' ? 'SAKIT' : 'IZIN';
            $keterangan = 'Izin/Sakit via portal orang tua: '.self::strVal($pengajuan->keterangan ?? '');
            $idKelas = $this->idKelasAktifSiswa($db, $idSiswa);

            $ditulis = 0;
            $dilewati = 0;
            $cursor = strtotime(self::strVal($pengajuan->tgl_mulai ?? ''));
            $akhir = strtotime(self::strVal($pengajuan->tgl_selesai ?? ''));
            while ($cursor !== false && $akhir !== false && $cursor <= $akhir) {
                $tgl = date('Y-m-d', $cursor);
                $existing = $db->table('presensi_siswa')
                    ->where('id_siswa', $idSiswa)
                    ->where('tgl', $tgl)
                    ->first();

                if ($existing !== null && ! empty($existing->jam_masuk)) {
                    $dilewati++;
                } elseif ($existing !== null) {
                    $db->table('presensi_siswa')->where('id', $existing->id)->update([
                        'status' => $statusPresensi,
                        'keterangan' => $keterangan,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    $ditulis++;
                } elseif ($idKelas !== null) {
                    $insert = [
                        'id_kelas' => $idKelas,
                        'id_siswa' => $idSiswa,
                        'tgl' => $tgl,
                        'status' => $statusPresensi,
                        'keterangan' => $keterangan,
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];
                    if (Schema::hasColumn('presensi_siswa', 'sumber_masuk')) {
                        $insert['sumber_masuk'] = 'izin_ortu';
                    }
                    $db->table('presensi_siswa')->insert($insert);
                    $ditulis++;
                } else {
                    $dilewati++;
                }

                $cursor = strtotime('+1 day', $cursor);
            }

            (new AuditLogModel)->log('izin_siswa_pengajuan', $id, 'APPROVE', $idSiswa, $actorId, null,
                ['ditulis' => $ditulis, 'dilewati' => $dilewati], 'Menyetujui izin siswa dari portal ortu');

            return ['ditulis' => $ditulis, 'dilewati' => $dilewati];
        });
    }

    public function reject(int $id, int $actorId, ?string $note): void
    {
        $db = DB::connection();
        $pengajuan = $db->table('izin_siswa_pengajuan')->where('id', $id)->first();
        if ($pengajuan === null) {
            throw new RuntimeException('Pengajuan tidak ditemukan.');
        }
        if (self::intVal($pengajuan->user_ortu_id ?? 0) === $actorId) {
            throw new RuntimeException('Anda tidak dapat memproses pengajuan milik akun Anda sendiri.');
        }

        $noteTr = $note !== null ? mb_substr(trim($note), 0, 500) : '';
        $affected = $db->table('izin_siswa_pengajuan')
            ->where('id', $id)
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'admin_note' => $noteTr !== '' ? $noteTr : null,
                'processed_by' => $actorId,
                'processed_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        if ($affected !== 1) {
            throw new RuntimeException('Pengajuan sudah diproses atau tidak ditemukan.');
        }

        try {
            (new AuditLogModel)->log('izin_siswa_pengajuan', $id, 'REJECT', null, $actorId, null,
                ['admin_note' => $noteTr], 'Menolak izin siswa dari portal ortu');
        } catch (\Throwable $e) {
            Log::error('[IzinSiswa] audit reject gagal: '.$e->getMessage());
        }
    }

    private function idKelasAktifSiswa(Connection $db, int $idSiswa): ?int
    {
        if ($idSiswa <= 0 || ! Schema::hasTable('kelas_siswa')) {
            return null;
        }

        $tp = Schema::hasTable('master_tp') ? $db->table('master_tp')->where('active', 1)->first() : null;
        $smt = Schema::hasTable('master_smt') ? $db->table('master_smt')->where('active', 1)->first() : null;

        $query = $db->table('kelas_siswa')->select('id_kelas')->where('id_siswa', $idSiswa);
        if ($tp && Schema::hasColumn('kelas_siswa', 'id_tp')) {
            $query->where('id_tp', self::intVal($tp->id_tp ?? 0));
        }
        if ($smt && Schema::hasColumn('kelas_siswa', 'id_smt')) {
            $query->where('id_smt', self::intVal($smt->id_smt ?? 0));
        }

        $row = $query->first();
        $idKelas = $row ? self::intVal($row->id_kelas ?? 0) : 0;

        return $idKelas > 0 ? $idKelas : null;
    }

    private static function intVal(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }

        return 0;
    }

    private static function strVal(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}

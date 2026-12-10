<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Patch skema tabel `absensi_harian` (runtime DDL lama).
 */
trait PatchAbsensiHarianTable
{
    private function patchAbsensiHarianTable(): void
    {
        $db = DB::connection();
        if (! Schema::hasTable('absensi_harian')) {
            return;
        }

        // Pastikan jam_masuk dan jam_pulang bisa NULL untuk status Sakit/Ijin/Cuti
        $fields = Schema::getColumns('absensi_harian');
        $jamMasukField = null;
        $jamPulangField = null;
        foreach ($fields as $f) {
            if ($f['name'] === 'jam_masuk') {
                $jamMasukField = $f;
            }
            if ($f['name'] === 'jam_pulang') {
                $jamPulangField = $f;
            }
        }
        if ($jamMasukField && ! $jamMasukField['nullable']) {
            $db->statement('ALTER TABLE absensi_harian MODIFY jam_masuk DATETIME NULL');
        }
        if ($jamPulangField && ! $jamPulangField['nullable']) {
            $db->statement('ALTER TABLE absensi_harian MODIFY jam_pulang DATETIME NULL');
        }

        $forge = (new SchemaForge);

        if (! Schema::hasColumn('absensi_harian', 'status_pulang')) {
            $forge->addColumn('absensi_harian', [
                'status_pulang' => [
                    'type' => 'VARCHAR',
                    'constraint' => 20,
                    'null' => true,
                    'after' => 'foto_pulang',
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'pulang_cepat_menit')) {
            $forge->addColumn('absensi_harian', [
                'pulang_cepat_menit' => [
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 0,
                    'null' => true,
                    'after' => 'status_pulang',
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'points')) {
            $forge->addColumn('absensi_harian', [
                'points' => [
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 0,
                    'null' => true,
                    'after' => 'pulang_cepat_menit', // or after pulang_akhir_menit if it exists, but strict order doesn't matter much
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'denda')) {
            $forge->addColumn('absensi_harian', [
                'denda' => [
                    'type' => 'DECIMAL',
                    'constraint' => '10,2',
                    'default' => 0,
                    'null' => true,
                    'after' => 'points',
                ],
            ]);
        }

        // Penanda + jumlah penalti "tidak absen pulang" (migrasi 20261105000000).
        // Jumlahnya disimpan per baris, bukan dihitung ulang dari pengaturan,
        // supaya koreksi admin mengembalikan tepat poin yang dulu dipotong
        // walau tarifnya sudah berubah di tengah jalan.
        if (! Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat')) {
            $forge->addColumn('absensi_harian', [
                'pulang_tidak_tercatat' => [
                    'type' => 'TINYINT',
                    'constraint' => 1,
                    'default' => 0,
                    'null' => false,
                ],
                'poin_penalti_pulang' => [
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 0,
                    'null' => false,
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'keterangan_denda')) {
            $forge->addColumn('absensi_harian', [
                'keterangan_denda' => [
                    'type' => 'TEXT',
                    'null' => true,
                    'after' => 'denda',
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'is_wfh')) {
            $forge->addColumn('absensi_harian', [
                'is_wfh' => [
                    'type' => 'TINYINT',
                    'constraint' => 1,
                    'default' => 0,
                    'null' => true,
                    'after' => 'keterangan_denda',
                ],
            ]);
        }

        // Izin pulang awal (sakit/berhalangan): klaim guru ditahan sebagai
        // 'pending' sampai admin approve/reject. Selama pending/approved
        // penalti pulang awal tidak dihitung oleh jalur mana pun.
        if (! Schema::hasColumn('absensi_harian', 'izin_pulang_status')) {
            $forge->addColumn('absensi_harian', [
                'izin_pulang_status' => [
                    'type' => 'VARCHAR',
                    'constraint' => 20,
                    'null' => true,
                    'after' => 'poin_penalti_pulang',
                ],
                'izin_pulang_keterangan' => [
                    'type' => 'VARCHAR',
                    'constraint' => 500,
                    'null' => true,
                    'after' => 'izin_pulang_status',
                ],
                'izin_pulang_decided_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                    'after' => 'izin_pulang_keterangan',
                ],
            ]);
        }
    }
}

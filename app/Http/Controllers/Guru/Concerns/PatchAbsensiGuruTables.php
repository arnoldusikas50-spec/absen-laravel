<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Patch skema tabel absensi_harian/absensi_koreksi versi controller guru (runtime DDL lama).
 */
trait PatchAbsensiGuruTables
{
    /**
     * Patch absensi_harian table schema
     */
    /**
     * Kolom id_guru sudah nullable INT default 0? Kalau sudah, tidak ada
     * ALTER yang perlu dijalankan.
     */
    private function idGuruPerluDiperbaiki(string $tabel): bool
    {
        if (! Schema::hasTable($tabel)) {
            return false;
        }
        foreach (Schema::getColumns($tabel) as $f) {
            if ($f['name'] !== 'id_guru') {
                continue;
            }
            $tipe = strtolower(static::strVal($f['type_name']));

            return ! ($tipe === 'int' && ! empty($f['nullable']) && static::strVal($f['default'] ?? '') === '0');
        }

        return false;
    }

    private function patchAbsensiHarianTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        $harianFields = [
            'denda' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0, 'after' => 'status_masuk'],
            'keterangan_denda' => ['type' => 'TEXT', 'null' => true, 'after' => 'denda'],
            'points' => ['type' => 'INT', 'default' => 0, 'after' => 'keterangan_denda'],
            // Izin pulang awal: klaim pending/approved menahan penalti
            // pulang awal di semua jalur hitung (lihat storeCheckout).
            'izin_pulang_status' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'izin_pulang_keterangan' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'izin_pulang_decided_at' => ['type' => 'DATETIME', 'null' => true],
        ];

        // Ensure id_guru column allows NULL / default 0
        // Hanya bila bentuknya memang belum sesuai. Dulu modifyColumn jalan tanpa
        // syarat di SETIAP request absen (jalur scan ikut memanggil method ini):
        // ALTER TABLE absensi_harian mengunci dan menulis ulang tabel tepat di jam
        // sibuk check-in, dan kegagalannya ditelan catch.
        if ($this->idGuruPerluDiperbaiki('absensi_harian')) {
            try {
                $forge->modifyColumn('absensi_harian', [
                    'id_guru' => [
                        'name' => 'id_guru',
                        'type' => 'INT',
                        'constraint' => 11,
                        'unsigned' => true,
                        'null' => true,
                        'default' => 0,
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::error('[patchAbsensiHarianTable] id_guru absensi_harian: '.$e->getMessage());
            }
        }

        if (Schema::hasTable('absensi_izin') && $this->idGuruPerluDiperbaiki('absensi_izin')) {
            try {
                $forge->modifyColumn('absensi_izin', [
                    'id_guru' => [
                        'name' => 'id_guru',
                        'type' => 'INT',
                        'constraint' => 11,
                        'unsigned' => true,
                        'null' => true,
                        'default' => 0,
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::error('[patchAbsensiHarianTable] id_guru absensi_izin: '.$e->getMessage());
            }
        }

        foreach ($harianFields as $fieldName => $config) {
            if (! Schema::hasColumn('absensi_harian', $fieldName)) {
                try {
                    $forge->addColumn('absensi_harian', [$fieldName => $config]);
                } catch (\Throwable $e) {
                    Log::error('[patchAbsensiHarianTable] kolom absensi_harian.'.$fieldName.': '.$e->getMessage());
                }
            }
        }

        $settingFields = [
            'denda_tier_1' => ['type' => 'INT', 'default' => 100],
            'denda_tier_2' => ['type' => 'INT', 'default' => 200],
            'denda_tier_3' => ['type' => 'INT', 'default' => 500],
            'denda_alpha_per_hari' => ['type' => 'INT', 'default' => 5000],
            'point_tier_1' => ['type' => 'INT', 'default' => 1],
            'point_tier_2' => ['type' => 'INT', 'default' => 2],
            'point_tier_3' => ['type' => 'INT', 'default' => 5],
            'reward_cap_menit' => ['type' => 'INT', 'default' => 30],
            'reward_point_tier_1' => ['type' => 'INT', 'default' => 1],
            'reward_point_tier_2' => ['type' => 'INT', 'default' => 1],
            'reward_point_tier_3' => ['type' => 'INT', 'default' => 2],
        ];

        foreach ($settingFields as $fieldName => $config) {
            if (Schema::hasTable('absensi_setting') && ! Schema::hasColumn('absensi_setting', $fieldName)) {
                try {
                    $forge->addColumn('absensi_setting', [$fieldName => $config]);
                } catch (\Throwable $e) {
                    Log::error('[patchAbsensiHarianTable] kolom absensi_setting.'.$fieldName.': '.$e->getMessage());
                }
            }
        }

        if (Schema::hasTable('rewards') && ! Schema::hasColumn('rewards', 'nominal')) {
            try {
                $forge->addColumn('rewards', [
                    'nominal' => [
                        'type' => 'DECIMAL',
                        'constraint' => '15,2',
                        'default' => 0,
                        'after' => 'poin_dibutuhkan',
                        'null' => false,
                    ],
                ]);
            } catch (\Throwable $e) {
            }
        }

        if (Schema::hasTable('absensi_pembayaran_denda') && ! Schema::hasColumn('absensi_pembayaran_denda', 'reward_redemption_id')) {
            try {
                $forge->addColumn('absensi_pembayaran_denda', [
                    'reward_redemption_id' => [
                        'type' => 'INT',
                        'constraint' => 11,
                        'unsigned' => true,
                        'null' => true,
                        'default' => null,
                        'after' => 'keterangan',
                    ],
                ]);
            } catch (\Throwable $e) {
            }
        }

        // NOTE: Jangan pernah menimpa nilai setting di sini (GET harus idempoten).
        // Nilai 0 adalah setting sah (artinya: nonaktifkan denda) dan tidak boleh
        // diubah kembali ke default. Default hanya berlaku via skema kolom
        // (addColumn di atas) dan fallback `??` di kode pembaca.

        if (Schema::hasTable('absensi_harian')) {
            try {
                // Clear denda, telat_menit, pulang_cepat_menit on any record marked as Dinas
                $db->select("UPDATE absensi_harian SET denda = 0, keterangan_denda = NULL, telat_menit = 0, pulang_cepat_menit = 0 WHERE status_masuk LIKE 'DINAS%' OR status_pulang LIKE 'DINAS%'");
                // If keterangan explicitly mentions dinas, ensure status is DINAS and clean penalties
                $db->select("UPDATE absensi_harian SET status_masuk = 'DINAS_APPROVED', status_pulang = 'DINAS_APPROVED', denda = 0, keterangan_denda = NULL, telat_menit = 0, pulang_cepat_menit = 0, points = 10 WHERE (keterangan LIKE '%dinas%' OR keterangan LIKE '%tugas luar%') AND (denda > 0 OR telat_menit > 0 OR status_masuk = 'LATE')");
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * Patch absensi_koreksi table schema
     */
    private function patchAbsensiKoreksiTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_koreksi')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'attendance_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'field_name' => ['type' => 'VARCHAR', 'constraint' => 50],
                'old_value' => ['type' => 'TEXT', 'null' => true],
                'new_value' => ['type' => 'TEXT'],
                'reason' => ['type' => 'TEXT'],
                'status' => ['type' => 'ENUM', 'constraint' => ['pending', 'approved', 'rejected'], 'default' => 'pending'],
                'processed_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'processed_at' => ['type' => 'DATETIME', 'null' => true],
                'admin_note' => ['type' => 'TEXT', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_koreksi', true);

            return;
        }

        // Check and add missing columns
        $requiredColumns = [
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ];

        foreach ($requiredColumns as $field => $def) {
            if (! Schema::hasColumn('absensi_koreksi', $field)) {
                $forge->addColumn('absensi_koreksi', [$field => $def]);
            }
        }
    }
}

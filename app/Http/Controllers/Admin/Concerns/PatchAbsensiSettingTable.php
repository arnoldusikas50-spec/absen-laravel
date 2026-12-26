<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Patch skema tabel `absensi_setting` (runtime DDL lama).
 * Dipakai bersama PresensiAdminController dan DendaController.
 */
trait PatchAbsensiSettingTable
{
    private function patchAbsensiSettingTable(): void
    {
        $db = DB::connection();
        // Skip if table doesn't exist yet
        if (! Schema::hasTable('absensi_setting')) {
            return;
        }

        $forge = (new SchemaForge);

        if (! Schema::hasColumn('absensi_setting', 'foto_wajib')) {
            $forge->addColumn('absensi_setting', [
                'foto_wajib' => [
                    'type' => 'TINYINT',
                    'constraint' => 1,
                    'default' => 1,
                    'null' => true,
                    'after' => 'radius_meter',
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'libur_kalender')) {
            $forge->addColumn('absensi_setting', [
                'libur_kalender' => [
                    'type' => 'TINYINT',
                    'constraint' => 1,
                    'default' => 1,
                    'null' => true,
                    'after' => 'radius_meter',
                ],
            ]);
        }

        // Kolom resmi hari libur mingguan (dulu: dibaca di mana-mana tapi tidak
        // pernah ada di skema/allowedFields → selalu fallback 'Sun').
        if (! Schema::hasColumn('absensi_setting', 'hari_libur_mingguan')) {
            $forge->addColumn('absensi_setting', [
                'hari_libur_mingguan' => [
                    'type' => 'VARCHAR',
                    'constraint' => 32,
                    'default' => 'Sun',
                    'null' => true,
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'updated_at')) {
            $forge->addColumn('absensi_setting', [
                'updated_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'point_telat')) {
            $forge->addColumn('absensi_setting', [
                'point_telat' => ['type' => 'INT', 'constraint' => 11, 'default' => 1],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'point_alpa')) {
            $forge->addColumn('absensi_setting', [
                'point_alpa' => ['type' => 'INT', 'constraint' => 11, 'default' => 5],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'denda_per_point')) {
            $forge->addColumn('absensi_setting', [
                'denda_per_point' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'default' => 1000],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'max_denda_bulan')) {
            $forge->addColumn('absensi_setting', [
                'max_denda_bulan' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'default' => 50000],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'grace_period')) {
            $forge->addColumn('absensi_setting', [
                'grace_period' => ['type' => 'INT', 'constraint' => 11, 'default' => 15, 'null' => true],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'point_pulang_awal')) {
            $forge->addColumn('absensi_setting', [
                'point_pulang_awal' => ['type' => 'INT', 'constraint' => 11, 'default' => 1, 'null' => true],
            ]);
        }

        // Penalti poin guru yang tidak absen pulang (migrasi 20261105000000).
        // Default 5 = point_alpa; watermark lupa_pulang_dari_tgl yang masih
        // NULL berarti cron belum pernah berjalan sejak fitur ini ada, jadi
        // ia memasang dirinya pada tanggal hari itu alih-alih memotong
        // seluruh hari yang historisnya sudah terbuka.
        if (! Schema::hasColumn('absensi_setting', 'point_lupa_pulang')) {
            $forge->addColumn('absensi_setting', [
                'point_lupa_pulang' => ['type' => 'INT', 'constraint' => 11, 'default' => 5, 'null' => true],
                'lupa_pulang_dari_tgl' => ['type' => 'DATE', 'null' => true, 'default' => null],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'point_hadir')) {
            $forge->addColumn('absensi_setting', [
                'point_hadir' => ['type' => 'INT', 'constraint' => 11, 'default' => 10, 'null' => true],
                'point_izin' => ['type' => 'INT', 'constraint' => 11, 'default' => 0, 'null' => true],
                'point_sakit' => ['type' => 'INT', 'constraint' => 11, 'default' => 0, 'null' => true],
                'point_cuti' => ['type' => 'INT', 'constraint' => 11, 'default' => 0, 'null' => true],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'denda_alpha_per_hari')) {
            $forge->addColumn('absensi_setting', [
                'denda_alpha_per_hari' => ['type' => 'INT', 'constraint' => 11, 'default' => 5000, 'null' => true],
            ]);
        }

        // Denda siswa (migrasi 20261106000000). Default 0 = fitur mati: tarif
        // pada instalasi lama harus tetap nol sampai sekolah sendiri
        // mengisinya, bukan ikut menagih riwayat absensi.
        if (! Schema::hasColumn('absensi_setting', 'denda_alpha_siswa_per_hari')) {
            $forge->addColumn('absensi_setting', [
                'denda_alpha_siswa_per_hari' => ['type' => 'INT', 'constraint' => 11, 'default' => 0, 'null' => true],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'denda_bolos_siswa_per_hari')) {
            $forge->addColumn('absensi_setting', [
                'denda_bolos_siswa_per_hari' => ['type' => 'INT', 'constraint' => 11, 'default' => 0, 'null' => true],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'max_denda_siswa_bulan')) {
            $forge->addColumn('absensi_setting', [
                'max_denda_siswa_bulan' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'default' => 0, 'null' => true],
            ]);
        }

        // DEPRECATED: kolom progresif alpa tidak lagi dipakai (denda kini flat).
        // Blok dibiarkan kosong agar instalasi lama tetap kompatibel tanpa menambah kolom baru.

        if (! Schema::hasColumn('absensi_setting', 'denda_tier_1')) {
            $forge->addColumn('absensi_setting', [
                'denda_tier_1' => ['type' => 'INT', 'constraint' => 11, 'default' => 100, 'null' => true],
                'denda_tier_2' => ['type' => 'INT', 'constraint' => 11, 'default' => 200, 'null' => true],
                'denda_tier_3' => ['type' => 'INT', 'constraint' => 11, 'default' => 500, 'null' => true],
            ]);
        }

        // Kolom standar SMA: persentase minimum kehadiran dan alert
        if (! Schema::hasColumn('absensi_setting', 'min_kehadiran_persen')) {
            $forge->addColumn('absensi_setting', [
                'min_kehadiran_persen' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'default' => 90.00, 'null' => true],
                'alert_kehadiran_enabled' => ['type' => 'TINYINT', 'constraint' => 1,     'default' => 1,     'null' => true],
                'notif_kehadiran_rendah' => ['type' => 'TINYINT', 'constraint' => 1,     'default' => 1,     'null' => true],
            ]);
        }

        // WFH settings
        if (! Schema::hasColumn('absensi_setting', 'wfh_enabled')) {
            $forge->addColumn('absensi_setting', [
                'wfh_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => true],
                'wfh_mulai' => ['type' => 'TIME',    'default' => '08:00:00', 'null' => true],
                'wfh_selesai' => ['type' => 'TIME',    'default' => '16:00:00', 'null' => true],
                'wfh_max_per_bulan' => ['type' => 'INT',     'constraint' => 3, 'default' => 5, 'null' => true],
                'wfh_wajib_wajah' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'null' => true],
            ]);
        }

        // Syarat jurnal mengajar sebelum absen pulang
        if (! Schema::hasColumn('absensi_setting', 'wajib_jurnal_sebelum_pulang')) {
            $forge->addColumn('absensi_setting', [
                'wajib_jurnal_sebelum_pulang' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'null' => true],
            ]);
        }

        // Jurnal harus sudah divalidasi piket sebelum absen pulang (opt-in)
        if (! Schema::hasColumn('absensi_setting', 'wajib_jurnal_tervalidasi_sebelum_pulang')) {
            $forge->addColumn('absensi_setting', [
                'wajib_jurnal_tervalidasi_sebelum_pulang' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => true],
            ]);
        }

        // Syarat tugas piket selesai sebelum absen pulang (opt-in)
        if (! Schema::hasColumn('absensi_setting', 'wajib_piket_sebelum_pulang')) {
            $forge->addColumn('absensi_setting', [
                'wajib_piket_sebelum_pulang' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => true],
            ]);
        }
        if (! Schema::hasColumn('absensi_setting', 'piket_mode_sanksi')) {
            $forge->addColumn('absensi_setting', [
                'piket_mode_sanksi' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'blokir', 'null' => true],
            ]);
        }

        // Telegram & WA notification columns
        if (! Schema::hasColumn('absensi_setting', 'telegram_bot_token')) {
            $forge->addColumn('absensi_setting', [
                'telegram_bot_token' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'telegram_chat_id' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            ]);
        }
        if (! Schema::hasColumn('absensi_setting', 'wa_gateway_url')) {
            $forge->addColumn('absensi_setting', [
                'wa_gateway_url' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'wa_token' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'wa_target_number' => ['type' => 'VARCHAR', 'constraint' => 50,  'null' => true],
            ]);
        }

        // Poin lembur per jam
        if (! Schema::hasColumn('absensi_setting', 'point_lembur_per_jam')) {
            $forge->addColumn('absensi_setting', [
                'point_lembur_per_jam' => ['type' => 'INT', 'constraint' => 11, 'default' => 5, 'null' => true],
            ]);
        }

        // Google OAuth Integration
        if (! Schema::hasColumn('absensi_setting', 'google_client_id')) {
            $forge->addColumn('absensi_setting', [
                'google_client_id' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'google_client_secret' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'google_login_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'null' => true],
            ]);
        }

        // Biometric Face Match Threshold & Mode
        if (! Schema::hasColumn('absensi_setting', 'face_threshold')) {
            $forge->addColumn('absensi_setting', [
                'face_threshold' => ['type' => 'DECIMAL', 'constraint' => '4,2', 'default' => 0.72, 'null' => true],
            ]);
        }
        if (! Schema::hasColumn('absensi_setting', 'face_match_mode')) {
            $forge->addColumn('absensi_setting', [
                'face_match_mode' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'ai_match', 'null' => true],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'point_tier_1')) {
            $forge->addColumn('absensi_setting', [
                'point_tier_1' => ['type' => 'INT', 'constraint' => 11, 'default' => 1, 'null' => true],
                'point_tier_2' => ['type' => 'INT', 'constraint' => 11, 'default' => 2, 'null' => true],
                'point_tier_3' => ['type' => 'INT', 'constraint' => 11, 'default' => 5, 'null' => true],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'reward_point_tier_1')) {
            $forge->addColumn('absensi_setting', [
                'reward_point_tier_1' => ['type' => 'INT', 'constraint' => 11, 'default' => 1, 'null' => true],
                'reward_point_tier_2' => ['type' => 'INT', 'constraint' => 11, 'default' => 1, 'null' => true],
                'reward_point_tier_3' => ['type' => 'INT', 'constraint' => 11, 'default' => 2, 'null' => true],
                'reward_cap_menit' => ['type' => 'INT', 'constraint' => 11, 'default' => 30, 'null' => true],
            ]);
        }

        if (! Schema::hasColumn('absensi_setting', 'denda_per_menit')) {
            $forge->addColumn('absensi_setting', [
                'denda_per_menit' => ['type' => 'INT', 'constraint' => 11, 'default' => 1000, 'null' => true],
                'denda_pulang_awal' => ['type' => 'INT', 'constraint' => 11, 'default' => 1000, 'null' => true],
            ]);
        }

        // Jam operasional scanner QR siswa (default aktif 05:30–18:00)
        if (! Schema::hasColumn('absensi_setting', 'qr_scan_aktif')) {
            $forge->addColumn('absensi_setting', [
                'qr_scan_aktif' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'null' => true],
                'qr_scan_mulai' => ['type' => 'TIME', 'default' => '05:30:00', 'null' => true],
                'qr_scan_selesai' => ['type' => 'TIME', 'default' => '18:00:00', 'null' => true],
            ]);
        }
        if (! Schema::hasColumn('absensi_setting', 'qr_kiosk_token')) {
            $forge->addColumn('absensi_setting', [
                'qr_kiosk_token' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true, 'default' => null],
            ]);
        }
    }
}

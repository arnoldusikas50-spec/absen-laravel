<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeder jabatan default OSIS.
 *
 * Menambahkan struktur jabatan standar OSIS sesuai AD/ART:
 * Ketua, Wakil Ketua, Sekretaris, Bendahara, dan Koordinator/Ketua Bidang.
 */
class OsisJabatanSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('osis_jabatan')->count() > 0) {
            return;
        }

        $now = now();
        $jabatan = [
            ['nama_jabatan' => 'Ketua Umum',          'singkatan' => 'KET',  'urutan' => 1,  'deskripsi' => 'Ketua OSIS'],
            ['nama_jabatan' => 'Wakil Ketua Umum',    'singkatan' => 'WAK',  'urutan' => 2,  'deskripsi' => 'Wakil Ketua OSIS'],
            ['nama_jabatan' => 'Sekretaris',          'singkatan' => 'SEK',  'urutan' => 3,  'deskripsi' => 'Sekretaris OSIS'],
            ['nama_jabatan' => 'Wakil Sekretaris',    'singkatan' => 'WSE',  'urutan' => 4,  'deskripsi' => 'Wakil Sekretaris OSIS'],
            ['nama_jabatan' => 'Bendahara',           'singkatan' => 'BEN',  'urutan' => 5,  'deskripsi' => 'Bendahara OSIS'],
            ['nama_jabatan' => 'Wakil Bendahara',     'singkatan' => 'WBE',  'urutan' => 6,  'deskripsi' => 'Wakil Bendahara OSIS'],
            ['nama_jabatan' => 'Koordinator Bidang I',   'singkatan' => 'K1', 'urutan' => 7, 'deskripsi' => 'Bidang Ketaqwaan Terhadap Tuhan YME'],
            ['nama_jabatan' => 'Koordinator Bidang II',  'singkatan' => 'K2', 'urutan' => 8, 'deskripsi' => 'Bidang Kebersihan, Kerapian, dan Ketertiban'],
            ['nama_jabatan' => 'Koordinator Bidang III', 'singkatan' => 'K3', 'urutan' => 9, 'deskripsi' => 'Bidang Sekolah dan Asrama'],
            ['nama_jabatan' => 'Koordinator Bidang IV',  'singkatan' => 'K4', 'urutan' => 10, 'deskripsi' => 'Bidang Olahraga dan Seni'],
            ['nama_jabatan' => 'Koordinator Bidang V',   'singkatan' => 'K5', 'urutan' => 11, 'deskripsi' => 'Bidang Kesehatan dan Keamanan'],
            ['nama_jabatan' => 'Koordinator Bidang VI',  'singkatan' => 'K6', 'urutan' => 12, 'deskripsi' => 'Bidang Humas dan Media'],
            ['nama_jabatan' => 'Anggota',             'singkatan' => 'AGT',  'urutan' => 99, 'deskripsi' => 'Anggota OSIS'],
        ];

        foreach ($jabatan as $j) {
            $j['created_at'] = $now;
            $j['updated_at'] = $now;
            DB::table('osis_jabatan')->insert($j);
        }
    }
}

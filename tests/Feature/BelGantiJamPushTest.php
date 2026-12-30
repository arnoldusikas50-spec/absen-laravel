<?php

namespace Tests\Feature;

use App\Services\BelGantiJamPushService;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Push web saat bel jenis ganti_jam berbunyi: guru yang mengajar jam itu,
 * guru piket hari itu, dan pengumuman bel ke guru berlangganan lainnya.
 */
class BelGantiJamPushTest extends TestCase
{
    use RefreshDatabase;

    private string $tanggal = '2026-12-21'; // Senin

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('master_tp')->insert([
            'id_tp' => 1,
            'tahun' => '2026/2027',
            'active' => 1,
        ]);
        DB::table('master_smt')->insert([
            'id_smt' => 1,
            'smt' => 'Ganjil',
            'nama_smt' => 'Ganjil',
            'active' => 1,
        ]);
        DB::table('absensi_setting')->insert([
            'id' => 1,
            'hari_libur_mingguan' => 'Minggu',
        ]);
        DB::table('groups')->insert(['id' => 2, 'name' => 'guru', 'description' => '']);

        foreach ([101 => 'Guru Mapel', 102 => 'Guru Piket', 103 => 'Guru Lain', 104 => 'Guru Jadwal Pribadi'] as $id => $nama) {
            DB::table('users')->insert([
                'id' => $id,
                'ip_address' => '127.0.0.1',
                'username' => 'guru'.$id,
                'email' => "guru{$id}@example.test",
                'password' => bcrypt('secret'),
                'created_on' => time(),
                'active' => 1,
            ]);
            DB::table('users_groups')->insert(['user_id' => $id, 'group_id' => 2]);
            DB::table('master_guru')->insert([
                'id_guru' => $id,
                'id_user' => $id,
                'nip' => (string) $id,
                'nama_guru' => $nama,
            ]);
        }

        DB::table('level_kelas')->insertOrIgnore(['id_level' => 10, 'level' => 'X']);
        DB::table('master_kelas')->insert([
            'id_kelas' => 1, 'id_tp' => 1, 'id_smt' => 1, 'nama_kelas' => 'X-A', 'level_id' => 10, 'jurusan_id' => 0,
        ]);
        DB::table('master_mapel')->insert([
            'id_mapel' => 1, 'nama_mapel' => 'Matematika', 'kode' => 'MTK', 'urutan' => 1,
        ]);
        DB::table('jabatan_guru')->insert([
            'id_jabatan_guru' => '1',
            'id_guru' => 101,
            'id_jabatan' => 4,
            'id_kelas' => 0,
            'id_tp' => 1,
            'id_smt' => 1,
            'mapel_kelas' => serialize([
                ['id_mapel' => 1, 'kelas_mapel' => [['kelas' => 1]]],
            ]),
        ]);
        DB::table('kelas_jadwal_mapel')->insert([
            'id_tp' => 1, 'id_smt' => 1, 'id_kelas' => 1, 'id_hari' => 1,
            'jam_ke' => 2, 'id_mapel' => 1, 'dari' => '09:45', 'sampai' => '10:30',
        ]);
        DB::table('piket_jadwal')->insert([
            'id_tp' => 1, 'id_smt' => 1, 'hari' => 'Senin', 'id_guru' => 102, 'urutan' => 1,
        ]);
        DB::table('guru_jadwal_pribadi')->insert([
            'id_tp' => 1, 'id_smt' => 1, 'id_guru' => 104, 'hari' => 1,
            'jam_mulai' => '09:45:00', 'jam_selesai' => '10:30:00',
            'id_mapel' => 1, 'id_kelas' => 1, 'ruangan' => 'Lab 1',
        ]);

        DB::table('bel_sekolah')->insert([
            'nama' => 'Jam Ke-2',
            'hari' => 1,
            'jam' => '09:45',
            'jenis' => 'ganti_jam',
            'nada' => 'chime',
            'durasi_detik' => 5,
            'aktif' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        [$publicKey, $privateKey] = WebPushService::generateKeyPair();
        config()->set('webpush.public_key', $publicKey);
        config()->set('webpush.private_key', $privateKey);
        config()->set('webpush.subject', 'mailto:admin@sekolah.id');

        Http::fake(['push.example/*' => Http::response('', 201)]);

        foreach ([101, 102, 103, 104] as $userId) {
            [$uaPublic] = WebPushService::generateKeyPair();
            $endpoint = 'https://push.example/u'.$userId;
            DB::table('web_push_subscriptions')->insert([
                'user_id' => $userId,
                'endpoint' => $endpoint,
                'endpoint_hash' => hash('sha256', $endpoint),
                'p256dh' => $uaPublic,
                'auth' => WebPushService::base64UrlEncode(random_bytes(16)),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    public function test_bel_ganti_jam_mengirim_push_ke_tiga_kelompok_sekali_saja(): void
    {
        $svc = new BelGantiJamPushService;

        $hasil = $svc->proses($this->tanggal, '09:45');

        $this->assertSame(1, $hasil['bells']);
        // 101 (jadwal mapel) + 104 (jadwal pribadi)
        $this->assertSame(2, $hasil['jadwal']);
        $this->assertSame(1, $hasil['piket']);
        $this->assertSame(1, $hasil['pengumuman']);
        $this->assertSame(4, $hasil['terkirim']);

        $urls = collect(Http::recorded())
            ->map(fn ($pair) => (string) $pair[0]->url())
            ->sort()->values()->all();
        $this->assertSame([
            'https://push.example/u101',
            'https://push.example/u102',
            'https://push.example/u103',
            'https://push.example/u104',
        ], $urls);

        // Proses ulang pada menit berikutnya tidak mengirim dobel.
        $ulang = $svc->proses($this->tanggal, '09:45');
        $this->assertSame(0, $ulang['terkirim']);
        $this->assertCount(4, Http::recorded());
    }
}

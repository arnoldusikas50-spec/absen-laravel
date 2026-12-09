<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GuruDokumenPrivatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
    }

    public function test_guru_bisa_melihat_dokumen_privat_miliknya(): void
    {
        $guru = $this->createUserWithGroup('guru');
        Storage::disk('private')->put('documents/users/'.$guru->id.'/ktp_test.pdf', 'isi-pdf');

        $response = $this->actingAs($guru)
            ->get(route('guru.dokumen.show', [$guru->id, 'ktp_test.pdf']));

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_guru_tidak_bisa_melihat_dokumen_guru_lain(): void
    {
        $pemilik = $this->createUserWithGroup('guru');
        $orangLain = $this->createUserWithGroup('guru');
        Storage::disk('private')->put('documents/users/'.$pemilik->id.'/ktp_test.pdf', 'isi-pdf');

        $this->actingAs($orangLain)
            ->get(route('guru.dokumen.show', [$pemilik->id, 'ktp_test.pdf']))
            ->assertForbidden();
    }

    public function test_admin_bisa_melihat_dokumen_guru(): void
    {
        $pemilik = $this->createUserWithGroup('guru');
        $admin = $this->createUserWithGroup('admin');
        Storage::disk('private')->put('documents/users/'.$pemilik->id.'/kk_test.pdf', 'isi-pdf');

        $this->actingAs($admin)
            ->get(route('guru.dokumen.show', [$pemilik->id, 'kk_test.pdf']))
            ->assertOk();
    }

    public function test_tamu_diarahkan_ke_login(): void
    {
        $pemilik = $this->createUserWithGroup('guru');
        Storage::disk('private')->put('documents/users/'.$pemilik->id.'/ktp_test.pdf', 'isi-pdf');

        $this->get(route('guru.dokumen.show', [$pemilik->id, 'ktp_test.pdf']))
            ->assertRedirect(route('login'));
    }

    public function test_file_tidak_ada_404_dan_file_legacy_public_tetap_terbaca(): void
    {
        $guru = $this->createUserWithGroup('guru');

        $this->actingAs($guru)
            ->get(route('guru.dokumen.show', [$guru->id, 'tidak_ada.pdf']))
            ->assertNotFound();

        $filename = 'legacy_'.uniqid().'.jpg';
        $dir = public_path('uploads/users/'.$guru->id.'/documents');
        $createdDir = ! is_dir($dir);
        @mkdir($dir, 0775, true);
        file_put_contents($dir.'/'.$filename, 'isi-legacy');

        try {
            $this->actingAs($guru)
                ->get(route('guru.dokumen.show', [$guru->id, $filename]))
                ->assertOk();
        } finally {
            @unlink($dir.'/'.$filename);
            if ($createdDir) {
                @rmdir($dir);
            }
        }
    }

    private function createUserWithGroup(string $groupName): User
    {
        $user = User::factory()->create();

        $groupId = (int) DB::table('groups')->insertGetId([
            'name' => $groupName,
            'description' => '',
        ]);
        DB::table('users_groups')->insert([
            'user_id' => $user->id,
            'group_id' => $groupId,
        ]);

        return $user;
    }
}

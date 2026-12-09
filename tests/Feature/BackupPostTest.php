<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackupPostTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_generation_routes_are_post_only(): void
    {
        $admin = $this->createUserWithGroup('admin');

        $this->actingAs($admin)
            ->get(route('admin.presensi.backup.backup_database'))
            ->assertStatus(405);

        $this->actingAs($admin)
            ->get(route('admin.presensi.backup-json.backup_data_json'))
            ->assertStatus(405);

        $this->actingAs($admin)
            ->get(route('admin.sistem.backup.backup_database'))
            ->assertStatus(405);
    }

    public function test_post_backup_json_as_admin_downloads_json(): void
    {
        $admin = $this->createUserWithGroup('admin');

        $response = $this->actingAs($admin)
            ->post(route('admin.presensi.backup-json.backup_data_json'));

        $response->assertOk();
        $this->assertStringContainsString('backup_absensi_json_', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('generated_at', $response->streamedContent());
    }

    public function test_post_backup_as_guru_is_forbidden(): void
    {
        // Grup guru sengaja dibuat sebagai baris pertama (id=1): fallback
        // id numerik lama akan meloloskan guru ini sebagai admin.
        $guru = $this->createUserWithGroup('guru');

        $this->actingAs($guru)
            ->postJson(route('admin.presensi.backup-json.backup_data_json'))
            ->assertForbidden();
    }

    public function test_post_backup_as_guest_redirected_to_login(): void
    {
        $this->post(route('admin.presensi.backup-json.backup_data_json'))
            ->assertRedirect(route('login'));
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

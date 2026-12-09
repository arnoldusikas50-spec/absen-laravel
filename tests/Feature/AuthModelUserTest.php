<?php

namespace Tests\Feature;

use App\Models\AuthModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthModelUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_tidak_menggandakan_nama_yang_sama(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Budi',
            'last_name' => 'Budi',
        ]);

        $result = (new AuthModel)->user($user->id);

        $this->assertNotNull($result);
        $this->assertSame('Budi', $result->nama_lengkap);
    }

    public function test_user_menggabungkan_nama_depan_dan_belakang(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
        ]);

        $result = (new AuthModel)->user($user->id);

        $this->assertNotNull($result);
        $this->assertSame('Budi Santoso', $result->nama_lengkap);
    }

    public function test_role_name_diakses_berulang_tidak_query_ulang(): void
    {
        $user = User::factory()->create();
        $groupId = (int) DB::table('groups')->insertGetId(['name' => 'guru', 'description' => '']);
        DB::table('users_groups')->insert(['user_id' => $user->id, 'group_id' => $groupId]);

        $fresh = User::find($user->id);

        $roleQueries = 0;
        DB::listen(function ($query) use (&$roleQueries): void {
            if (str_contains($query->sql, 'users_groups') || str_contains($query->sql, '"groups"')) {
                $roleQueries++;
            }
        });

        $this->assertSame('guru', $fresh->role_name);
        $queriesAfterFirstAccess = $roleQueries;

        // Akses kedua pada accessor yang sama harus dari cache instance.
        $this->assertSame('guru', $fresh->role_name);
        $this->assertSame($queriesAfterFirstAccess, $roleQueries);

        $this->assertSame($groupId, $fresh->role);
        $queriesAfterRoleAccess = $roleQueries;

        $this->assertSame($groupId, $fresh->role);
        $this->assertSame($queriesAfterRoleAccess, $roleQueries);

        // Total query role untuk satu instance maksimal satu per accessor.
        $this->assertLessThanOrEqual(2, $roleQueries);
    }

    public function test_reset_error_login_hanya_menghapus_username_tertentu(): void
    {
        $now = time();
        DB::table('login_attempts')->insert([
            ['ip_address' => '127.0.0.1', 'login' => 'budi', 'time' => $now],
            ['ip_address' => '127.0.0.1', 'login' => 'siti', 'time' => $now],
        ]);

        $this->assertTrue((new AuthModel)->resetErrorLogin('budi'));
        $this->assertDatabaseMissing('login_attempts', ['login' => 'budi']);
        $this->assertDatabaseHas('login_attempts', ['login' => 'siti']);
    }
}

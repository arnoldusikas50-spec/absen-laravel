<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regresi error Alpine "X is not defined" dari browser.log:
 * ekspresi Alpine di luar subpohon x-data komponennya, dan identifier
 * yang hanya ada di state bersarang (config.*) dipakai sebagai bare.
 */
class BladeAlpineScopeTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $attrs */
    private function buatUser(string $role, array $attrs = []): User
    {
        $idByRole = ['admin' => 1, 'guru' => 2, 'siswa' => 3];
        $groupId = DB::table('groups')->where('name', $role)->value('id');
        if ($groupId === null) {
            $groupId = $idByRole[$role] ?? DB::table('groups')->insertGetId([
                'name' => $role,
                'description' => '',
            ]);
            DB::table('groups')->insert([
                'id' => $groupId,
                'name' => $role,
                'description' => '',
            ]);
        }

        $user = User::factory()->create($attrs);
        DB::table('users_groups')->insert([
            'user_id' => $user->id,
            'group_id' => $groupId,
        ]);
        DB::table('master_guru')->insert([
            'id_user' => $user->id,
            'nama_guru' => 'Pengguna Uji',
            'nip' => '1987654321',
            'kode_guru' => 'GU',
        ]);

        return $user;
    }

    public function test_kalender_page_does_not_reference_bare_bulan_nama(): void
    {
        $admin = $this->buatUser('admin');

        $response = $this->actingAs($admin)->get('admin/kalender');

        $response->assertOk();
        $response->assertDontSee('x-text="bulanNama[', false);
        $response->assertSee('config.bulanNama[viewMonth - 1]', false);
    }

    public function test_permits_modals_are_inside_permits_page_component(): void
    {
        $admin = $this->buatUser('admin');

        $response = $this->actingAs($admin)->get('admin/presensi/izin');

        $response->assertOk();
        $html = $response->getContent();
        $root = strpos($html, 'x-data="permitsPage');
        $manual = strpos($html, 'manualPermitModal');
        $bukti = strpos($html, 'buktiModal');
        $script = strpos($html, "Alpine.data('permitsPage'");

        $this->assertNotFalse($root);
        $this->assertNotFalse($manual);
        $this->assertNotFalse($bukti);
        $this->assertGreaterThan($root, $manual);
        $this->assertGreaterThan($manual, $bukti);
        $this->assertGreaterThan($bukti, $script);
    }

    public function test_leave_and_wfh_quota_endpoints_do_not_500_for_guru(): void
    {
        $guru = $this->buatUser('guru');

        $this->actingAs($guru)->get('presensi/izin-kuota')->assertOk();
        $this->actingAs($guru)->get('presensi/wfh-quota')->assertOk();
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PresensiPruneOrphansCommandTest extends TestCase
{
    public function test_command_refuses_non_mysql_driver(): void
    {
        $this->artisan('presensi:prune-orphans')
            ->expectsOutputToContain('hanya untuk MySQL/MariaDB')
            ->assertExitCode(1);
    }

    public function test_command_execute_also_refused_on_non_mysql(): void
    {
        // --execute tidak boleh mengubah apa pun pada driver non-MySQL:
        // guard driver adalah satu-satunya jalur keluar.
        $this->artisan('presensi:prune-orphans', ['--execute' => true, '--delete-orphan-kelas' => true])
            ->expectsOutputToContain('hanya untuk MySQL/MariaDB')
            ->assertExitCode(1);

        $this->assertSame('sqlite', config('database.default'));
        $this->assertFalse(Schema::hasTable('presensi_siswa'));
    }
}

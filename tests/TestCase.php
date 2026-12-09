<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTestingDatabaseIsolation();
    }

    /**
     * Test tidak boleh pernah berjalan di database selain SQLite in-memory.
     *
     * Guard ini adalah jaringan pengaman terakhir: bila config ter-cache
     * dari .env produksi/lokal (MySQL sekolah) atau .env.testing hilang,
     * test berhenti dengan pesan jelas — bukan menjalankan Schema::create
     * terhadap database asli.
     */
    protected function assertTestingDatabaseIsolation(): void
    {
        $connection = config('database.default');
        $database = config('database.connections.'.$connection.'.database');

        if (app()->environment() !== 'testing' || $connection !== 'sqlite' || $database !== ':memory:') {
            throw new LogicException(
                'Test dibatalkan: database test harus sqlite :memory: (environment=testing), '
                .'tetapi terdeteksi connection='.$connection.', database='.$database.'. '
                .'Jalankan `php artisan config:clear`, pastikan .env.testing ada '
                .'(salin dari .env.testing.example), lalu jalankan test lagi.'
            );
        }
    }
}

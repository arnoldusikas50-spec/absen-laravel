<?php

namespace Tests\Feature;

use App\Services\BackupEncryptionService;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Round-trip enkripsi backup (chunked AES-256-GCM) melintasi batas chunk.
 */
class BackupEncryptionTest extends TestCase
{
    public function test_enkripsi_dekripsi_roundtrip_dan_passphrase_salah_ditolak(): void
    {
        $dir = sys_get_temp_dir().'/absen_enc_test_'.uniqid();
        mkdir($dir, 0755, true);
        $src = $dir.'/dump.sql.gz';
        $enc = $src.'.enc';
        $dec = $dir.'/hasil.sql.gz';
        $decSalah = $dir.'/salah.sql.gz';

        try {
            // ±3,3 MB agar melewati lebih dari satu chunk 1 MiB.
            file_put_contents($src, str_repeat('SiswaHadir;', 300000));
            $hashAsli = hash_file('sha256', $src);

            $svc = new BackupEncryptionService('passphrase-uji-yang-kuat');
            $this->assertTrue($svc->encryptFile($src, $enc));
            $this->assertFileExists($enc);
            $this->assertNotSame($hashAsli, hash_file('sha256', $enc));

            $this->assertTrue($svc->decryptFile($enc, $dec));
            $this->assertSame($hashAsli, hash_file('sha256', $dec));

            $svcSalah = new BackupEncryptionService('passphrase-yang-salah');
            $this->assertFalse($svcSalah->decryptFile($enc, $decSalah));
            $this->assertFileDoesNotExist($decSalah);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_command_dekripsi_backup(): void
    {
        $dir = sys_get_temp_dir().'/absen_enc_cmd_'.uniqid();
        mkdir($dir, 0755, true);
        $src = $dir.'/db_uji.sql.gz';
        $enc = $src.'.enc';
        $out = $dir.'/db_uji_dec.sql.gz';

        try {
            file_put_contents($src, 'isi-dump-uji');
            $svc = new BackupEncryptionService('passphrase-command');
            $this->assertTrue($svc->encryptFile($src, $enc));

            $exit = Artisan::call('db:backup-decrypt', [
                'file' => $enc,
                'output' => $out,
                '--passphrase' => 'passphrase-command',
            ]);
            $this->assertSame(0, $exit);
            $this->assertSame('isi-dump-uji', (string) file_get_contents($out));

            $exitSalah = Artisan::call('db:backup-decrypt', [
                'file' => $enc,
                'output' => $dir.'/gagal.sql.gz',
                '--passphrase' => 'salah',
            ]);
            $this->assertSame(1, $exitSalah);
            $this->assertFileDoesNotExist($dir.'/gagal.sql.gz');
        } finally {
            foreach (glob($dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Services\BackupEncryptionService;
use Illuminate\Console\Command;

/**
 * Dekripsi backup hasil db:backup yang terenkripsi (BACKUP_ENCRYPTION_KEY).
 *
 *   php artisan db:backup-decrypt {file.enc} {output.sql.gz?} [--passphrase=]
 *
 * Tanpa output, nama .enc dibuang dari akhir nama file sumber.
 * Restore lewat UI hanya menerima SQL plaintext — dekripsikan dulu
 * ke berkas .sql.gz lalu pakai jalur restore biasa.
 */
class DbBackupDecryptCommand extends Command
{
    protected $signature = 'db:backup-decrypt
                            {file : Berkas .sql.gz.enc hasil db:backup}
                            {output? : Path hasil dekripsi (default: nama sumber tanpa .enc)}
                            {--passphrase= : Passphrase alternatif bila berbeda dari BACKUP_ENCRYPTION_KEY}';

    protected $description = 'Dekripsi berkas backup terenkripsi (db:backup dengan BACKUP_ENCRYPTION_KEY)';

    public function handle(): int
    {
        $source = (string) $this->argument('file');
        if (! is_file($source)) {
            $this->error('Berkas tidak ditemukan: '.$source);

            return self::FAILURE;
        }

        $passphrase = trim((string) ($this->option('passphrase') ?: ''));
        if ($passphrase === '') {
            $fromConfig = config('backup.encryption_key');
            $passphrase = is_string($fromConfig) ? trim($fromConfig) : '';
        }
        if ($passphrase === '') {
            $this->error('BACKUP_ENCRYPTION_KEY tidak terisi dan --passphrase tidak diberikan.');

            return self::FAILURE;
        }

        $output = $this->argument('output');
        $target = is_string($output) && trim($output) !== ''
            ? trim($output)
            : (str_ends_with($source, '.enc') ? substr($source, 0, -4) : $source.'.dec.sql.gz');

        $service = new BackupEncryptionService($passphrase);
        if (! $service->decryptFile($source, $target)) {
            $this->error('Dekripsi gagal — passphrase salah atau berkas rusak. Tidak ada berkas hasil yang tersisa.');

            return self::FAILURE;
        }

        $this->info('Hasil dekripsi: '.$target.' ('.round(((filesize($target) ?: 0) / 1024 / 1024), 2).' MB)');

        return self::SUCCESS;
    }
}

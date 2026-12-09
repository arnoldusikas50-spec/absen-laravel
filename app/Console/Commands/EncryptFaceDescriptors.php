<?php

namespace App\Console\Commands;

use App\Services\FaceDescriptorService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EncryptFaceDescriptors extends Command
{
    protected $signature = 'face:encrypt-descriptors';

    protected $description = 'Enkripsi ulang face_descriptor plaintext lama di users dan face_registration_requests';

    public function handle(): int
    {
        $total = 0;

        foreach (['users' => 'id', 'face_registration_requests' => 'id'] as $table => $key) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'face_descriptor')) {
                continue;
            }

            $rows = DB::table($table)
                ->whereNotNull('face_descriptor')
                ->where('face_descriptor', '!=', '')
                ->get([$key, 'face_descriptor']);

            $count = 0;
            foreach ($rows as $row) {
                $value = (string) $row->face_descriptor;

                // Sudah ciphertext? Lewati.
                try {
                    Crypt::decryptString($value);

                    continue;
                } catch (DecryptException) {
                    // Plaintext lama — enkripsi ulang.
                }

                DB::table($table)->where($key, $row->{$key})->update([
                    'face_descriptor' => FaceDescriptorService::encrypt($value),
                ]);
                $count++;
            }

            $this->info("{$table}: {$count} baris dienkripsi ulang.");
            $total += $count;
        }

        $this->info("Selesai. Total {$total} descriptor dienkripsi.");

        return self::SUCCESS;
    }
}

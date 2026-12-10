<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Enkripsi backup database
    |--------------------------------------------------------------------------
    |
    | Bila BACKUP_ENCRYPTION_KEY diisi (passphrase apa pun, kuat), hasil
    | db:backup disimpan sebagai .sql.gz.enc (AES-256-GCM per chunk) dan
    | salinan plaintext-nya dihapus. Restore dari halaman UI tidak bisa
    | membaca berkas terenkripsi — dekripsi dulu dengan:
    |   php artisan db:backup-decrypt storage/app/backups/db_xxx.sql.gz.enc
    | Kosongkan untuk perilaku lama (plaintext .sql.gz).
    */
    'encryption_key' => env('BACKUP_ENCRYPTION_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Salinan kedua (off-site)
    |--------------------------------------------------------------------------
    |
    | Direktori tujuan salinan kedua setiap backup berhasil, misalnya
    | mount penyimpanan lain atau folder bersama. Kosong = nonaktif.
    | Rotasi folder ini mengikuti --keep yang sama dengan folder utama.
    */
    'secondary_dir' => env('BACKUP_SECONDARY_DIR'),
];

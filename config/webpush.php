<?php

return [
    /*
    |--------------------------------------------------------------------------
    | VAPID web push
    |--------------------------------------------------------------------------
    | Hasilkan pasangan kunci dengan: php artisan webpush:generate-keys
    | lalu isi keduanya di .env server (jangan commit nilai asli).
    | Tanpa keduanya, fitur web push nonaktif dengan aman.
    */
    'public_key' => env('WEBPUSH_PUBLIC_KEY'),
    'private_key' => env('WEBPUSH_PRIVATE_KEY'),
    'subject' => env('WEBPUSH_SUBJECT'),
];

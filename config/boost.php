<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Boost browser-logs watcher
    |--------------------------------------------------------------------------
    |
    | Watcher menyuntikkan skrip browser-logger ke setiap halaman HTML dan
    | membuka endpoint POST /_boost/browser-logs tanpa autentikasi. Fitur
    | ini hanya berguna untuk pengembangan lokal (APP_ENV=local), jadi di
    | production dimatikan secara default — termasuk saat APP_DEBUG=true,
    | yang juga mengaktifkan Boost. Aktifkan eksplisit bila memang perlu:
    | BOOST_BROWSER_LOGS_WATCHER=true pada .env server.
    |
    */

    'browser_logs_watcher' => env('BOOST_BROWSER_LOGS_WATCHER', env('APP_ENV') !== 'production'),

];

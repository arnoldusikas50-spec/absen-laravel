<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * Rate limiter terpusat. Sebelumnya throttle tersebar manual di tiap
     * controller dengan batas berbeda-beda; limiter bernama ini dipakai
     * route untuk endpoint sensitif (login publik, scan kiosk, cron HTTP).
     * Throttle manual di dalam controller tetap dipertahankan sebagai
     * lapis kedua.
     */
    public function boot(): void
    {
        // Login: per IP + username, supaya satu IP NAT sekolah dengan banyak
        // pengguna sah tidak terkunci hanya oleh percobaan satu akun.
        RateLimiter::for('login', function (Request $request): Limit {
            $usernameRaw = $request->input('username', '');
            $username = Str::lower(is_scalar($usernameRaw) ? (string) $usernameRaw : '');

            return Limit::perMinute(30)->by($request->ip().'|'.$username);
        });

        // Scan QR/RFID kiosk: satu perangkat per IP dapat melakukan scan
        // beruntun saat pergantian jam; batas ini hanya plafon darurat.
        RateLimiter::for('scan', function (Request $request): Limit {
            return Limit::perMinute(300)->by($request->ip());
        });

        // Cron HTTP (/cron/*): pemanggil sah hanya scheduler/server dengan
        // secret key, jadi volume normalnya sangat rendah.
        RateLimiter::for('cron', function (Request $request): Limit {
            return Limit::perMinute(20)->by($request->ip());
        });

        // Aksi admin sensitif (backup/restore database): per user login,
        // cadangan bila user belum terdeteksi memakai IP.
        RateLimiter::for('admin-sensitive', function (Request $request): Limit {
            return Limit::perMinute(20)->by(
                $request->user()?->getAuthIdentifier() ?? $request->ip()
            );
        });
    }
}

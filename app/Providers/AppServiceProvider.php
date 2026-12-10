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

        // Unlock kiosk publik (POST /kiosk, /scanner): token bersama adalah
        // satu-satunya pengaman jalur publik, jadi tebakan online harus
        // dibatasi ketat. Halaman kunci yang sah hanya membuka kunci sekali.
        RateLimiter::for('kiosk-unlock', function (Request $request): Limit {
            return Limit::perMinute(5)->by($request->ip());
        });

        // API berkunci (routes/api.php): grup api tidak punya throttle
        // bawaan. Batas ini menutup brute-force api_key online; endpoint
        // bervolume tinggi (scan NFC) punya limiter sendiri di controller.
        RateLimiter::for('api-key', function (Request $request): Limit {
            return Limit::perMinute(60)->by($request->ip());
        });

        // Daftar seluruh kartu NFC adalah sinkronisasi perangkat, bukan
        // endpoint operasi — volume sahnya rendah, jadi jauh lebih ketat.
        RateLimiter::for('api-cards', function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->ip());
        });

        // Reset password mandiri: percobaan sah jarang, jadi ketat per IP.
        RateLimiter::for('password-reset', function (Request $request): Limit {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Verifikasi/setup/disable 2FA: ruang kode hanya 10^6, jadi
        // percobaan per akun dibatasi ketat (fallback IP bila belum login
        // terdeteksi sebagai user pada limiter ini).
        RateLimiter::for('two-factor', function (Request $request): Limit {
            return Limit::perMinute(5)->by(
                $request->user()?->getAuthIdentifier() ?? $request->ip()
            );
        });
    }
}

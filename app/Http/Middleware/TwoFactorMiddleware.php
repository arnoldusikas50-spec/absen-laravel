<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gerbang dua faktor: pengguna yang sudah mengaktifkan TOTP wajib
 * memverifikasi kode pada sesi ini sebelum memakai aplikasi.
 *
 * Terdaftar pada grup 'web' sesudah RevalidateAuthenticatedUser.
 * Akun tanpa two_factor_confirmed_at tidak pernah digerbang.
 * Rute alur 2FA sendiri dan logout selalu boleh dicapai.
 */
class TwoFactorMiddleware
{
    /** @var list<string> */
    private const PATH_BOLEH = [
        'dua-faktor',
        'dua-faktor/setup',
        'dua-faktor/confirm',
        'dua-faktor/disable',
        'dua-faktor/recovery',
        'auth/logout',
        'admin/logout',
        'presensi/logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! auth()->check()) {
            return $next($request);
        }

        $user = auth()->user();
        if ($user === null) {
            return $next($request);
        }

        $secret = $user->getAttribute('two_factor_secret');
        $confirmedAt = $user->getAttribute('two_factor_confirmed_at');
        if (! is_string($secret) || $secret === '' || empty($confirmedAt)) {
            return $next($request);
        }

        if (session()->get('two_factor_verified') === true) {
            return $next($request);
        }

        $path = $request->path();
        if (in_array($path, self::PATH_BOLEH, true) || str_starts_with($path, 'assets/')) {
            return $next($request);
        }

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => 'Verifikasi dua faktor diperlukan.',
                'redirect' => url('dua-faktor'),
            ], 403);
        }

        if ($request->method() === 'GET') {
            session()->put('two_factor_intended', $request->fullUrl());
        }

        return redirect()->to('dua-faktor')->with('error', 'Demi keamanan, verifikasi kode dua faktor terlebih dahulu.');
    }
}

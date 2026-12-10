<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware validasi sesi autentikasi.
 *
 * Terdaftar pada grup middleware 'web' di bootstrap/app.php.
 *
 * Perilaku:
 *   1. Kebijakan remember-me: recaller bawaan Laravel hanya berlaku untuk
 *      guru & siswa dan maksimal 30 hari sejak diterbitkan. Pelanggaran
 *      mencabut token (auth()->logout() me-rotasi remember_token) lalu
 *      mengarahkan ke login.
 *   2. Revalidasi akun: status aktif & role diverifikasi ulang dari database
 *      tiap 60 detik. Akun nonaktif/logout paksa.
 */
class RevalidateAuthenticatedUser
{
    private const REVALIDATION_INTERVAL = 60;

    private const REMEMBER_DAYS = 30;

    private const REMEMBER_ROLES = ['guru', 'siswa'];

    public function handle(Request $request, Closure $next): Response
    {
        if (auth()->check()) {
            $response = $this->enforceRememberPolicy($request)
                ?? $this->revalidateActive($request);
            if ($response !== null) {
                return $response;
            }
        }

        return $next($request);
    }

    /**
     * Recaller cookie hanya sah untuk guru/siswa dan tidak lebih tua dari
     * REMEMBER_DAYS. Dicek tepat setelah guard memulihkan user via remember
     * (auth()->viaRemember()); sesi biasa tidak tersentuh.
     */
    private function enforceRememberPolicy(Request $request): ?Response
    {
        if (! auth()->viaRemember()) {
            return null;
        }

        $user = auth()->user();
        if ($user === null) {
            return null;
        }

        $roleName = strtolower((string) ($user->role_name ?? ''));
        $issuedAt = (int) ($user->remember_issued_at ?? 0);
        $allowed = in_array($roleName, self::REMEMBER_ROLES, true)
            && $issuedAt > 0
            && (time() - $issuedAt) <= self::REMEMBER_DAYS * 86400;

        if ($allowed) {
            return null;
        }

        return $this->forceLogout($request, 'Sesi "ingat saya" tidak berlaku untuk akun ini. Silakan login kembali.');
    }

    private function revalidateActive(Request $request): ?Response
    {
        $lastCheckRaw = session()->get('role_checked_at', 0);
        $lastCheck = is_numeric($lastCheckRaw) ? (int) $lastCheckRaw : 0;
        if (time() - $lastCheck < self::REVALIDATION_INTERVAL) {
            return null;
        }

        $user = auth()->user();
        if ($user === null) {
            return null;
        }

        try {
            $row = DB::table('users as a')
                ->select('a.active', 'c.name as role_name', 'b.group_id')
                ->join('users_groups as b', 'a.id', '=', 'b.user_id')
                ->join('groups as c', 'b.group_id', '=', 'c.id')
                ->where('a.id', $user->getAuthIdentifier())
                ->first();
        } catch (\Throwable $e) {
            Log::error('RevalidateAuthenticatedUser gagal: '.$e->getMessage());

            return null;
        }

        if ($row === null || (string) ($row->active ?? '') !== '1') {
            return $this->forceLogout($request, 'Akun dinonaktifkan.');
        }

        session()->put('role_checked_at', time());

        return null;
    }

    /**
     * Logout penuh: guard me-rotasi remember_token (mencabut recaller di
     * server) dan menghapus cookie recaller, lalu sesi dihancurkan.
     */
    private function forceLogout(Request $request, string $message): Response
    {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => $message,
                'redirect' => route('login'),
            ], 401);
        }

        return redirect()->route('login')->with('error', $message);
    }
}

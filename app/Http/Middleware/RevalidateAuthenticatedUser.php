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
                ?? $this->revalidateActive($request)
                ?? $this->enforceMustChangePassword($request);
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
     * Akun dengan kredensial awal dari admin (flag must_change_password)
     * wajib menetapkan password sendiri sebelum memakai aplikasi.
     * Semua route diblokir kecuali halaman/proses ganti password milik
     * role-nya, logout, dan aset — supaya sesi hasil tebakan password
     * default tidak bisa dipakai untuk apa pun selain mengganti password.
     */
    private function enforceMustChangePassword(Request $request): ?Response
    {
        $user = auth()->user();
        if ($user === null) {
            return null;
        }

        $must = $user->getAttribute('must_change_password');
        if (! $must) {
            return null;
        }

        $path = $request->path();
        $boleh = [
            'auth/logout', 'admin/logout', 'presensi/logout',
            'siswa/ganti-password', 'admin/ganti-password', 'ortu/ganti-password',
            'presensi/profile', 'presensi/update-profile', 'presensi/update-login',
            'presensi/upload-foto', 'presensi/csrf-refresh',
            'guru', 'guru/updateProfil', 'guru/updateLogin', 'guru/uploadFoto',
            'guru/deleteFoto', 'guru/saveSignature', 'guru/deleteTtd', 'guru/deleteDokumen',
        ];
        if (in_array($path, $boleh, true) || str_starts_with($path, 'assets/')) {
            return null;
        }

        $roleName = strtolower(trim((string) ($user->role_name ?? '')));
        $target = match ($roleName) {
            'siswa' => 'siswa/ganti-password',
            'admin' => 'admin/ganti-password',
            'ortu' => 'ortu/ganti-password',
            default => 'presensi/profile',
        };
        $pesan = 'Demi keamanan, Anda wajib mengganti password terlebih dahulu.';

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => $pesan,
                'redirect' => url($target),
            ], 403);
        }

        return redirect()->to($target)->with('error', $pesan);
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

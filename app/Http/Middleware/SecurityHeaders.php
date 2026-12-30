<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menambahkan header keamanan dasar ke semua response.
 *
 * CSP sengaja masih mengizinkan inline script/style dan eval karena banyak
 * halaman memakai inline script serta Alpine.js (butuh 'unsafe-eval').
 * Domain peta dan Google Fonts diizinkan eksplisit supaya fitur tetap jalan.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(self), geolocation=(self), microphone=(self), fullscreen=(self), payment=(), usb=()');

        if (! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $this->contentSecurityPolicy());
        }

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function contentSecurityPolicy(): string
    {
        $dev = app()->environment('local');
        $vite = $dev ? ' http://localhost:5173 http://127.0.0.1:5173' : '';
        $viteWs = $dev ? ' ws://localhost:5173 ws://127.0.0.1:5173' : '';

        $directives = [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'".$vite,
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com".$vite,
            "font-src 'self' data: https://fonts.gstatic.com",
            "img-src 'self' data: blob: https://mt0.google.com https://mt1.google.com https://mt2.google.com https://mt3.google.com https://server.arcgisonline.com https://*.tile.openstreetmap.fr https://tile.openstreetmap.org https://*.tile.openstreetmap.org",
            "connect-src 'self' https://nominatim.openstreetmap.org https://photon.komoot.io".$vite.$viteWs,
            "media-src 'self' blob:",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ];

        return implode('; ', $directives);
    }
}

<?php

namespace App\Support;

/**
 * Validasi URL gateway eksternal yang URL-nya diatur admin (WA/Fonnte).
 *
 * Tujuannya bukan memblokir gateway lokal yang sah (OpenWA self-hosted
 * di localhost/LAN adalah pola deployment yang masuk akal untuk aplikasi
 * ini), melainkan menolak SSRF ke alamat metadata cloud dan link-local:
 * server tidak boleh bisa diarahkan memukul 169.254.169.254 dsb. hanya
 * dengan mengganti URL gateway. Resolusi nama dilakukan best-effort —
 * nama yang tidak ter-resolve saat disimpan tidak otomatis ditolak,
 * karena DNS server sekolah bisa berbeda.
 */
class UrlGuard
{
    /** @var list<string> */
    private const HOST_TERLARANG = [
        '169.254.169.254',
        '100.100.100.200',
        'metadata.google.internal',
        'metadata',
        'fd00:ec2::254',
        '0.0.0.0',
        '::',
        '[::]',
    ];

    public static function isSafeGatewayUrl(?string $url): bool
    {
        $url = trim((string) $url);
        if ($url === '') {
            return true; // kosong = fitur nonaktif, bukan ancaman
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            return false;
        }
        if (in_array($host, self::HOST_TERLARANG, true)) {
            return false;
        }
        if (self::isMetadataIp($host)) {
            return false;
        }

        // Nama host yang ter-resolve ke IP metadata/link-local juga ditolak.
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (self::isMetadataIp((string) $ip)) {
                return false;
            }
        }

        return true;
    }

    private static function isMetadataIp(string $ip): bool
    {
        $ip = strtolower(trim($ip, '[]'));
        if (in_array($ip, self::HOST_TERLARANG, true)) {
            return true;
        }

        // 169.254.0.0/16 = link-local (metadata cloud ada di 169.254.169.254).
        return str_starts_with($ip, '169.254.');
    }
}

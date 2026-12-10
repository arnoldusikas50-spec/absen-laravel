<?php

namespace App\Http\Controllers;

use App\Libraries\TteQr;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Support\Facades\Hash;

/**
 * Dua faktor TOTP untuk admin & guru: tantangan pasca-login,
 * pendaftaran (scan QR + konfirmasi kode), dan pencabutan.
 *
 * Secret tersimpan terenkripsi (cast model). Kode pemulihan hanya
 * disimpan sebagai hash dan ditampilkan sekali saat dibuat.
 */
class TwoFactorController extends BaseController
{
    public function challenge(): mixed
    {
        $user = $this->freshUser();
        if ($user === null) {
            return redirect()->to('auth');
        }
        if (! $this->isEnabled($user) || session()->get('two_factor_verified') === true) {
            return redirect()->to($this->roleHome());
        }

        return view('backend.two_factor_challenge');
    }

    public function verifyChallenge(): mixed
    {
        $user = $this->freshUser();
        if ($user === null) {
            return redirect()->to('auth');
        }
        if (! $this->isEnabled($user)) {
            return redirect()->to($this->roleHome());
        }

        $code = trim(static::strVal($this->request->input('kode')));
        if (! $this->kodeValid($user, $code)) {
            return redirect()->to('dua-faktor')->with('error', 'Kode dua faktor tidak valid. Coba lagi.');
        }

        session()->put('two_factor_verified', true);
        session()->put('two_factor_verified_at', time());

        $intended = session()->pull('two_factor_intended');
        if (is_string($intended) && $intended !== '' && str_starts_with($intended, url('/'))) {
            return redirect()->to($intended);
        }

        return redirect()->to($this->roleHome());
    }

    public function setup(): mixed
    {
        if (! $this->inGroup(['admin', 'guru'])) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $user = $this->freshUser();
        if ($user === null) {
            return redirect()->to('auth');
        }

        $service = new TwoFactorService;
        $enabled = $this->isEnabled($user);

        $pendingSecret = '';
        $otpUri = '';
        $qrDataUri = '';
        $recoveryCount = 0;

        if ($enabled) {
            session()->forget('two_factor_pending_secret');
            $codes = $user->two_factor_recovery_codes;
            $recoveryCount = is_array($codes) ? count($codes) : 0;
        } else {
            $pending = session()->get('two_factor_pending_secret');
            if (! is_string($pending) || strlen($pending) < 16) {
                $pending = $service->generateSecret();
                session()->put('two_factor_pending_secret', $pending);
            }
            $pendingSecret = $pending;

            $appUrl = config('app.url');
            $host = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;
            $account = ($user->username ?? 'pengguna').'@'.(is_string($host) && $host !== '' ? $host : 'absen');
            $otpUri = $service->otpAuthUri($pending, $account);
            $qrDataUri = TteQr::dataUri($otpUri, 220);
        }

        return view('backend.two_factor_setup', [
            'enabled' => $enabled,
            'pendingSecret' => $pendingSecret,
            'otpUri' => $otpUri,
            'qrDataUri' => $qrDataUri,
            'recoveryCount' => $recoveryCount,
            'recoveryBaru' => session()->get('recovery_codes_baru'),
            'user' => $user,
        ]);
    }

    public function confirmSetup(): mixed
    {
        if (! $this->inGroup(['admin', 'guru'])) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $user = $this->freshUser();
        if ($user === null) {
            return redirect()->to('auth');
        }
        if ($this->isEnabled($user)) {
            return redirect()->to('dua-faktor/setup');
        }

        $pending = session()->get('two_factor_pending_secret');
        if (! is_string($pending) || $pending === '') {
            return redirect()->to('dua-faktor/setup')->with('error', 'Sesi pendaftaran kedaluwarsa. Muat ulang halaman dan pindai QR lagi.');
        }

        $service = new TwoFactorService;
        $code = trim(static::strVal($this->request->input('kode')));
        if (! $service->verify($pending, $code)) {
            return redirect()->to('dua-faktor/setup')->with('error', 'Kode konfirmasi salah. Periksa aplikasi authenticator Anda lalu coba lagi.');
        }

        $plainCodes = $service->generateRecoveryCodes();
        $user->two_factor_secret = $pending;
        $user->two_factor_recovery_codes = array_map(static fn (string $c): string => $service->hashRecoveryCode($c), $plainCodes);
        $user->two_factor_confirmed_at = now();
        $user->save();

        session()->forget('two_factor_pending_secret');
        session()->put('two_factor_verified', true);
        session()->put('two_factor_verified_at', time());
        $this->saveAuditLog(2, 'Mengaktifkan 2FA TOTP. UserID: '.static::intVal($user->getAuthIdentifier()), static::intVal($user->getAuthIdentifier()));

        return redirect()->to('dua-faktor/setup')
            ->with('success', 'Dua faktor berhasil diaktifkan. Simpan kode pemulihan berikut di tempat aman — hanya ditampilkan sekali.')
            ->with('recovery_codes_baru', $plainCodes);
    }

    public function disable(): mixed
    {
        if (! $this->inGroup(['admin', 'guru'])) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $user = $this->freshUser();
        if ($user === null) {
            return redirect()->to('auth');
        }

        if (! Hash::check(static::strVal($this->request->input('password')), (string) $user->password)) {
            return redirect()->to('dua-faktor/setup')->with('error', 'Password salah — dua faktor tidak dinonaktifkan.');
        }
        if (! $this->kodeValid($user, trim(static::strVal($this->request->input('kode'))))) {
            return redirect()->to('dua-faktor/setup')->with('error', 'Kode dua faktor salah — dua faktor tidak dinonaktifkan.');
        }

        $user->two_factor_secret = null;
        $user->two_factor_recovery_codes = null;
        $user->two_factor_confirmed_at = null;
        $user->save();

        session()->forget('two_factor_verified');
        $this->saveAuditLog(2, 'Menonaktifkan 2FA TOTP. UserID: '.static::intVal($user->getAuthIdentifier()), static::intVal($user->getAuthIdentifier()));

        return redirect()->to('dua-faktor/setup')->with('success', 'Dua faktor berhasil dinonaktifkan.');
    }

    public function regenerateRecovery(): mixed
    {
        if (! $this->inGroup(['admin', 'guru'])) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $user = $this->freshUser();
        if ($user === null) {
            return redirect()->to('auth');
        }
        if (! $this->isEnabled($user)) {
            return redirect()->to('dua-faktor/setup');
        }

        if (! Hash::check(static::strVal($this->request->input('password')), (string) $user->password)) {
            return redirect()->to('dua-faktor/setup')->with('error', 'Password salah — kode pemulihan tidak diganti.');
        }
        if (! $this->kodeValid($user, trim(static::strVal($this->request->input('kode'))))) {
            return redirect()->to('dua-faktor/setup')->with('error', 'Kode dua faktor salah — kode pemulihan tidak diganti.');
        }

        $service = new TwoFactorService;
        $plainCodes = $service->generateRecoveryCodes();
        $user->two_factor_recovery_codes = array_map(static fn (string $c): string => $service->hashRecoveryCode($c), $plainCodes);
        $user->save();
        $this->saveAuditLog(2, 'Mengganti kode pemulihan 2FA. UserID: '.static::intVal($user->getAuthIdentifier()), static::intVal($user->getAuthIdentifier()));

        return redirect()->to('dua-faktor/setup')
            ->with('success', 'Kode pemulihan baru dibuat. Kode lama tidak lagi berlaku.')
            ->with('recovery_codes_baru', $plainCodes);
    }

    private function freshUser(): ?User
    {
        $id = $this->getUserId();

        return $id !== null && $id > 0 ? User::query()->find($id) : null;
    }

    private function isEnabled(User $user): bool
    {
        $secret = $user->two_factor_secret;

        return is_string($secret) && $secret !== '' && $user->two_factor_confirmed_at !== null;
    }

    /**
     * Kode TOTP berlaku, atau kode pemulihan cocok (sekali pakai —
     * hash-nya langsung dicabut dari daftar tersimpan).
     */
    private function kodeValid(User $user, string $input): bool
    {
        $secret = $user->two_factor_secret;
        $service = new TwoFactorService;
        if (is_string($secret) && $secret !== '' && $service->verify($secret, $input)) {
            return true;
        }

        $codes = $user->two_factor_recovery_codes;
        if (! is_array($codes) || $codes === []) {
            return false;
        }

        $hash = $service->hashRecoveryCode($input);
        foreach ($codes as $index => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($codes[$index]);
                $user->two_factor_recovery_codes = array_values($codes);
                $user->save();

                return true;
            }
        }

        return false;
    }

    private function roleHome(): string
    {
        if ($this->inGroup('admin')) {
            return 'dashboard';
        }
        if ($this->inGroup('guru')) {
            return 'presensi';
        }
        if ($this->inGroup('siswa')) {
            return 'siswa/presensi';
        }

        return 'dashboard';
    }
}

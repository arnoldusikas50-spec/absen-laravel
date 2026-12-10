<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Keamanan Akun — Dua Faktor</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f6fb;margin:0;display:flex;min-height:100vh;align-items:flex-start;justify-content:center;padding:24px 16px}
.card{background:#fff;border-radius:16px;box-shadow:0 10px 30px rgba(15,23,42,.12);max-width:520px;width:100%;padding:28px}
h1{font-size:18px;margin:0 0 6px;color:#0f172a}
h2{font-size:15px;margin:24px 0 8px;color:#0f172a}
p.hint{font-size:13px;color:#64748b;margin:0 0 14px;line-height:1.55}
label{display:block;font-size:12px;font-weight:700;color:#475569;margin:12px 0 6px;text-transform:uppercase;letter-spacing:.04em}
input{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:14px}
input.code{font-size:17px;letter-spacing:.2em;text-align:center}
button{width:100%;margin-top:16px;padding:12px;border:0;border-radius:999px;background:#2563eb;color:#fff;font-weight:700;font-size:14px;cursor:pointer}
button.danger{background:#dc2626}
.alert{border-radius:10px;padding:10px 12px;font-size:13px;margin-bottom:14px;line-height:1.5}
.alert.error{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.alert.success{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
.codes{background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px 16px;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:14px;line-height:1.9;margin:12px 0}
.qr{display:block;margin:14px auto;max-width:220px}
.secret{font-family:ui-monospace,Menlo,Consolas,monospace;word-break:break-all}
hr{border:0;border-top:1px solid #e2e8f0;margin:24px 0 0}
.back{display:block;text-align:center;margin-top:16px;font-size:13px;color:#2563eb;text-decoration:none}
</style>
</head>
<body>
<main class="card">
  <h1>Keamanan Akun — Verifikasi Dua Faktor (2FA)</h1>
  <p class="hint">Setelah login, Anda akan diminta memasukkan kode dari aplikasi authenticator (Google/Microsoft Authenticator, FreeOTP, dll). Ini melindungi akun walaupun password diketahui orang lain.</p>

  @if (session('error'))
    <div class="alert error">{{ session('error') }}</div>
  @endif
  @if (session('success'))
    <div class="alert success">{{ session('success') }}</div>
  @endif

  @if (is_array($recoveryBaru) && $recoveryBaru !== [])
    <div class="alert error"><b>Simpan kode pemulihan ini sekarang.</b> Kode hanya ditampilkan sekali dan hanya bisa dipakai satu kali bila authenticator hilang.</div>
    <div class="codes">
      @foreach ($recoveryBaru as $kodePemulihan)
        <div>{{ $kodePemulihan }}</div>
      @endforeach
    </div>
  @endif

  @if ($enabled)
    <div class="alert success">Dua faktor <b>aktif</b> untuk akun Anda. Kode pemulihan tersisa: {{ $recoveryCount }}.</div>

    <h2>Ganti Kode Pemulihan</h2>
    <p class="hint">Kode lama langsung tidak berlaku. Wajib password dan kode authenticator saat ini.</p>
    <form method="POST" action="{{ url('dua-faktor/recovery') }}">
      @csrf
      <label for="password_recovery">Password</label>
      <input id="password_recovery" type="password" name="password" autocomplete="current-password" required>
      <label for="kode_recovery">Kode Authenticator / Pemulihan Lama</label>
      <input id="kode_recovery" class="code" type="text" name="kode" autocomplete="one-time-code" required>
      <button type="submit">Buat Kode Pemulihan Baru</button>
    </form>

    <hr>
    <h2>Nonaktifkan Dua Faktor</h2>
    <p class="hint">Hanya bila Anda yakin. Akun kembali hanya dilindungi password.</p>
    <form method="POST" action="{{ url('dua-faktor/disable') }}" onsubmit="return confirm('Nonaktifkan dua faktor untuk akun ini?')">
      @csrf
      <label for="password_disable">Password</label>
      <input id="password_disable" type="password" name="password" autocomplete="current-password" required>
      <label for="kode_disable">Kode Authenticator / Pemulihan</label>
      <input id="kode_disable" class="code" type="text" name="kode" autocomplete="one-time-code" required>
      <button type="submit" class="danger">Nonaktifkan 2FA</button>
    </form>
  @else
    <h2>Pindai Kode Berikut</h2>
    @if ($qrDataUri !== '')
      <img class="qr" src="{{ $qrDataUri }}" alt="QR pendaftaran dua faktor">
    @endif
    <p class="hint">Atau masukkan kunci ini manual di aplikasi authenticator:</p>
    <input class="secret" type="text" readonly value="{{ $pendingSecret }}" onclick="this.select()">
    <p class="hint" style="margin-top:8px">URI: <span class="secret">{{ $otpUri }}</span></p>

    <h2>Konfirmasi</h2>
    <p class="hint">Masukkan kode 6 digit yang muncul di aplikasi untuk mengaktifkan.</p>
    <form method="POST" action="{{ url('dua-faktor/confirm') }}">
      @csrf
      <label for="kode">Kode Konfirmasi</label>
      <input id="kode" class="code" type="text" name="kode" autocomplete="one-time-code" inputmode="numeric" required autofocus>
      <button type="submit">Aktifkan Dua Faktor</button>
    </form>
  @endif

  <a class="back" href="{{ url('dashboard') }}">Kembali ke Dashboard</a>
</main>
</body>
</html>

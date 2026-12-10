<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Atur Ulang Password — Absen Sekolah</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f6fb;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px}
.card{background:#fff;border-radius:16px;box-shadow:0 10px 30px rgba(15,23,42,.12);max-width:400px;width:100%;padding:28px}
h1{font-size:18px;margin:0 0 6px;color:#0f172a}
p.hint{font-size:13px;color:#64748b;margin:0 0 18px;line-height:1.5}
label{display:block;font-size:12px;font-weight:700;color:#475569;margin:14px 0 6px;text-transform:uppercase;letter-spacing:.04em}
input{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:15px}
button{width:100%;margin-top:20px;padding:12px;border:0;border-radius:999px;background:#2563eb;color:#fff;font-weight:700;font-size:15px;cursor:pointer}
.alert{border-radius:10px;padding:10px 12px;font-size:13px;margin-bottom:14px;line-height:1.5}
.alert.error{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.alert.success{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
.back{display:block;text-align:center;margin-top:14px;font-size:13px;color:#2563eb;text-decoration:none}
</style>
</head>
<body>
<main class="card">
  <h1>Atur Ulang Password</h1>
  <p class="hint">Tetapkan password baru untuk akun @if ($email !== '') <b>{{ $email }}</b> @endif (minimal 8 karakter). Sesi login lain akan dikeluarkan demi keamanan.</p>

  @if (session('error'))
    <div class="alert error">{{ session('error') }}</div>
  @endif
  @if (session('success'))
    <div class="alert success">{{ session('success') }}</div>
  @endif

  <form method="POST" action="{{ url('reset-password') }}">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <input type="hidden" name="email" value="{{ $email }}">

    <label for="password">Password Baru</label>
    <input id="password" type="password" name="password" autocomplete="new-password" minlength="8" required autofocus>

    <label for="password_confirmation">Konfirmasi Password Baru</label>
    <input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required>

    <button type="submit">Simpan Password Baru</button>
  </form>

  <a class="back" href="{{ url('lupa-password') }}">Minta tautan reset baru</a>
</main>
</body>
</html>

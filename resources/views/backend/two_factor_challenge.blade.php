<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Verifikasi Dua Faktor — Absen Sekolah</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f6fb;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px}
.card{background:#fff;border-radius:16px;box-shadow:0 10px 30px rgba(15,23,42,.12);max-width:400px;width:100%;padding:28px}
h1{font-size:18px;margin:0 0 6px;color:#0f172a}
p.hint{font-size:13px;color:#64748b;margin:0 0 18px;line-height:1.5}
label{display:block;font-size:12px;font-weight:700;color:#475569;margin:14px 0 6px;text-transform:uppercase;letter-spacing:.04em}
input{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:18px;letter-spacing:.2em;text-align:center}
button{width:100%;margin-top:20px;padding:12px;border:0;border-radius:999px;background:#2563eb;color:#fff;font-weight:700;font-size:15px;cursor:pointer}
.alert{border-radius:10px;padding:10px 12px;font-size:13px;margin-bottom:14px;line-height:1.5}
.alert.error{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.logout{display:block;text-align:center;margin-top:14px;font-size:13px;color:#2563eb;text-decoration:none}
</style>
</head>
<body>
<main class="card">
  <h1>Verifikasi Dua Faktor</h1>
  <p class="hint">Masukkan kode 6 digit dari aplikasi authenticator Anda (atau satu kode pemulihan). Kode berlaku 30 detik.</p>

  @if (session('error'))
    <div class="alert error">{{ session('error') }}</div>
  @endif

  <form method="POST" action="{{ url('dua-faktor') }}">
    @csrf
    <label for="kode">Kode Verifikasi</label>
    <input id="kode" type="text" name="kode" autocomplete="one-time-code" inputmode="text" required autofocus>
    <button type="submit">Verifikasi</button>
  </form>

  <a class="logout" href="{{ url('dua-faktor/setup') }}">Kelola dua faktor</a>
  <a class="logout" href="{{ url('auth/logout') }}">Keluar</a>
</main>
</body>
</html>

<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ganti Password — Portal Orang Tua</title>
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
.logout{display:block;text-align:center;margin-top:14px;font-size:13px;color:#2563eb;text-decoration:none}
</style>
</head>
<body>
<main class="card">
  <h1>Ganti Password</h1>
  <p class="hint">Tetapkan password baru Anda (minimal 8 karakter). Akun yang masih memakai password awal dari sekolah wajib menggantinya di sini.</p>

  @if (session('error'))
    <div class="alert error">{{ session('error') }}</div>
  @endif
  @if (session('success'))
    <div class="alert success">{{ session('success') }}</div>
  @endif

  <form method="POST" action="{{ url('ortu/ganti-password') }}">
    @csrf
    <label for="old_password">Password Lama</label>
    <input id="old_password" type="password" name="old_password" autocomplete="current-password" required>

    <label for="new_password">Password Baru</label>
    <input id="new_password" type="password" name="new_password" autocomplete="new-password" minlength="8" required>

    <label for="new_password_confirmation">Konfirmasi Password Baru</label>
    <input id="new_password_confirmation" type="password" name="new_password_confirmation" autocomplete="new-password" minlength="8" required>

    <button type="submit">Simpan Password Baru</button>
  </form>

  <a class="logout" href="{{ url('ortu/presensi') }}">Kembali ke Presensi Anak</a>
</main>
</body>
</html>

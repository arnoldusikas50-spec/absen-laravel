<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Presensi Anak — Portal Orang Tua</title>
<style>
:root{--ink:#0f172a;--muted:#64748b;--line:#e2e8f0;--blue:#2563eb;--bg:#f3f6fb}
*{box-sizing:border-box}
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--ink);margin:0}
.wrap{max-width:880px;margin:0 auto;padding:20px 16px 40px}
h1{font-size:20px;margin:4px 0 2px}
.sub{color:var(--muted);font-size:13px;margin:0 0 18px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px;margin-bottom:16px}
.card h2{font-size:15px;margin:0 0 12px}
label{display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:.05em;margin:12px 0 6px}
input,select,textarea{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:14px;background:#fff}
button{padding:11px 18px;border:0;border-radius:999px;background:var(--blue);color:#fff;font-weight:700;font-size:14px;cursor:pointer}
button.ghost{background:#fff;color:var(--blue);border:1px solid var(--blue)}
.alert{border-radius:12px;padding:12px 14px;font-size:13px;margin-bottom:14px;line-height:1.5}
.alert.error{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.alert.success{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(105px,1fr));gap:10px}
.stat{background:#f8fafc;border:1px solid var(--line);border-radius:12px;padding:12px;text-align:center}
.stat b{display:block;font-size:20px}
.stat span{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
table{width:100%;border-collapse:collapse;font-size:13px}
th{text-align:left;color:var(--muted);font-size:11px;text-transform:uppercase;letter-spacing:.04em;padding:8px 6px;border-bottom:1px solid var(--line)}
td{padding:8px 6px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.badge{display:inline-block;border-radius:999px;padding:2px 9px;font-size:11px;font-weight:700}
.b-hadir{background:#dcfce7;color:#166534}.b-izin{background:#dbeafe;color:#1d4ed8}.b-sakit{background:#fef3c7;color:#92400e}
.b-alpha{background:#fee2e2;color:#991b1b}.b-bdr{background:#e0e7ff;color:#3730a3}.b-tanpa{background:#f1f5f9;color:#475569}
.b-pending{background:#fef3c7;color:#92400e}.b-approved{background:#dcfce7;color:#166534}.b-rejected{background:#fee2e2;color:#991b1b}
.row{display:flex;gap:10px;flex-wrap:wrap}.row>*{flex:1 1 160px}
.top{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}
.links a{color:var(--blue);text-decoration:none;font-size:13px;margin-left:12px}
.empty{text-align:center;color:var(--muted);padding:22px 0;font-size:14px}
</style>
</head>
<body>
@php
    $labelStatus = [
        'hadir' => 'Hadir', 'izin' => 'Izin', 'sakit' => 'Sakit', 'alpha' => 'Alpha',
        'bdr' => 'BDR', 'tanpa_keterangan' => 'Tanpa Keterangan', 'lainnya' => 'Lainnya',
    ];
@endphp
<main class="wrap">
    <div class="top">
        <div>
            <h1>Presensi Anak</h1>
            <p class="sub">Portal Orang Tua/Wali — hanya anak yang tertaut ke akun Anda yang ditampilkan.</p>
        </div>
        <div class="links">
            <a href="{{ url('ortu/ganti-password') }}">Ganti Password</a>
            <a href="{{ url('auth/logout') }}">Keluar</a>
        </div>
    </div>

    @if (session('error'))
        <div class="alert error">{{ session('error') }}</div>
    @endif
    @if (session('success'))
        <div class="alert success">{{ session('success') }}</div>
    @endif

    @if (($siswa ?? null) === null)
        <section class="card">
            <div class="empty">Belum ada anak yang tertaut ke akun Anda.<br>Silakan hubungi Tata Usaha sekolah untuk menautkan akun dengan data anak Anda.</div>
        </section>
    @else
        <section class="card">
            <div class="row">
                <div>
                    <label for="pilih-anak">Anak</label>
                    <form method="GET" action="{{ url('ortu/presensi') }}">
                        <input type="hidden" name="bulan" value="{{ $bulan }}">
                        <select id="pilih-anak" name="id_siswa" onchange="this.form.submit()">
                            @foreach ($anakList as $anak)
                                <option value="{{ (int) $anak->id_siswa }}" @selected((int) $anak->id_siswa === (int) $siswa->id_siswa)>
                                    {{ $anak->nama }}@if (! empty($anak->nama_kelas)) ({{ $anak->nama_kelas }}) @endif
                                </option>
                            @endforeach
                        </select>
                    </form>
                </div>
                <div>
                    <label for="pilih-bulan">Bulan</label>
                    <form method="GET" action="{{ url('ortu/presensi') }}">
                        <input type="hidden" name="id_siswa" value="{{ (int) $siswa->id_siswa }}">
                        <input id="pilih-bulan" type="month" name="bulan" value="{{ $bulan }}" onchange="this.form.submit()">
                    </form>
                </div>
            </div>

            <h2 style="margin-top:18px">
                {{ $siswa->nama }}
                <span style="color:var(--muted);font-weight:400;font-size:13px">
                    @if (! empty($siswa->nama_kelas)) Kelas {{ $siswa->nama_kelas }} · @endif
                    @if (! empty($siswa->hubungan)) Hubungan: {{ $siswa->hubungan }} · @endif
                    NIS {{ $siswa->nis ?? '-' }}
                </span>
            </h2>
            <p style="margin:0 0 4px;font-size:14px">
                Status hari ini:
                @if ($today)
                    <span class="badge b-{{ $todayCat }}">{{ $labelStatus[$todayCat] ?? $todayCat }}</span>
                    @if (! empty($today->jam_masuk)) <span style="color:var(--muted)">masuk {{ substr((string) $today->jam_masuk, 0, 5) }}</span> @endif
                    @if (! empty($today->jam_keluar)) <span style="color:var(--muted)">pulang {{ substr((string) $today->jam_keluar, 0, 5) }}</span> @endif
                @else
                    <span style="color:var(--muted)">Belum tercatat</span>
                @endif
            </p>
        </section>

        <section class="card">
            <h2>Rekap {{ $bulan }}</h2>
            <div class="grid">
                <div class="stat"><b>{{ $stats['hadir'] }}</b><span>Hadir</span></div>
                <div class="stat"><b>{{ $stats['izin'] }}</b><span>Izin</span></div>
                <div class="stat"><b>{{ $stats['sakit'] }}</b><span>Sakit</span></div>
                <div class="stat"><b>{{ $stats['alpha'] }}</b><span>Alpha</span></div>
                <div class="stat"><b>{{ $stats['tanpa_keterangan'] }}</b><span>Tanpa Ket.</span></div>
                <div class="stat"><b>{{ $stats['total'] }}</b><span>Total Tercatat</span></div>
            </div>
        </section>

        <section class="card">
            <h2>Riwayat Kehadiran</h2>
            @if ($riwayat === [])
                <div class="empty">Belum ada catatan pada bulan ini.</div>
            @else
                <table>
                    <thead><tr><th>Tanggal</th><th>Status</th><th>Masuk</th><th>Pulang</th><th>Keterangan</th></tr></thead>
                    <tbody>
                    @foreach ($riwayat as $r)
                        <tr>
                            <td>{{ $r->tgl }}</td>
                            <td><span class="badge b-{{ $r->kategori }}">{{ $labelStatus[$r->kategori] ?? $r->kategori }}</span></td>
                            <td>{{ $r->jam_masuk ? substr((string) $r->jam_masuk, 0, 5) : '—' }}</td>
                            <td>{{ $r->jam_keluar ? substr((string) $r->jam_keluar, 0, 5) : '—' }}</td>
                            <td>{{ $r->keterangan ?? '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section class="card">
            <h2>Ajukan Izin / Sakit</h2>
            <p style="color:var(--muted);font-size:13px;margin:0 0 6px;line-height:1.55">
                Pengajuan akan diverifikasi sekolah terlebih dahulu. Status kehadiran pada rentang
                tanggal hanya diubah setelah disetujui admin.
            </p>
            <form method="POST" action="{{ url('ortu/izin') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="id_siswa" value="{{ (int) $siswa->id_siswa }}">
                <div class="row">
                    <div>
                        <label for="jenis">Jenis</label>
                        <select id="jenis" name="jenis" required>
                            <option value="izin">Izin</option>
                            <option value="sakit">Sakit</option>
                        </select>
                    </div>
                    <div>
                        <label for="tgl_mulai">Tanggal Mulai</label>
                        <input id="tgl_mulai" type="date" name="tgl_mulai" required>
                    </div>
                    <div>
                        <label for="tgl_selesai">Tanggal Selesai</label>
                        <input id="tgl_selesai" type="date" name="tgl_selesai" required>
                    </div>
                </div>
                <label for="keterangan">Keterangan</label>
                <textarea id="keterangan" name="keterangan" rows="3" minlength="10" maxlength="500" required placeholder="Contoh: Demam sejak semalam, sudah diperiksa di puskesmas…"></textarea>
                <label for="bukti">Lampiran Bukti (opsional, PDF/JPG/PNG maks 2 MB)</label>
                <input id="bukti" type="file" name="bukti" accept=".pdf,.jpg,.jpeg,.png">
                <button type="submit" style="margin-top:14px">Kirim Pengajuan</button>
            </form>

            @if ($pengajuan !== [])
                <h2 style="margin-top:22px">Pengajuan Saya</h2>
                <table>
                    <thead><tr><th>Tanggal</th><th>Jenis</th><th>Status</th><th>Keterangan</th></tr></thead>
                    <tbody>
                    @foreach ($pengajuan as $p)
                        <tr>
                            <td>{{ $p->tgl_mulai }} s.d. {{ $p->tgl_selesai }}</td>
                            <td>{{ ucfirst($p->jenis) }}</td>
                            <td><span class="badge b-{{ $p->status }}">{{ ucfirst($p->status) }}</span>@if ($p->status === 'rejected' && ! empty($p->admin_note))<div style="font-size:11px;color:var(--muted)">{{ $p->admin_note }}</div>@endif @if (! empty($p->bukti))<a href="{{ route('ortu.izin.bukti', $p->id) }}" target="_blank" rel="noopener" style="font-size:12px">Lihat bukti</a>@endif</td>
                            <td>{{ $p->keterangan }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    @endif
</main>
</body>
</html>

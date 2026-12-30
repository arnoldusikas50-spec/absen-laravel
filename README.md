# Absen Sekolah

Aplikasi presensi digital dan manajemen kedisiplinan sekolah berbasis Laravel.

## Fitur Utama

- Presensi guru: masuk dan pulang melalui Face ID, QR acara, RFID/NFC, atau input manual.
- Presensi siswa: kiosk RFID/NFC, pemindai QR (kamera atau scanner gun), NIS, dan input per rombel.
- Jurnal mengajar guru per sesi/jam pelajaran beserta validasi guru piket atau kepala sekolah.
- Monitoring dan rekap absensi, keterlambatan, alpha, jurnal, piket, lembur, dan izin.
- Manajemen data master sekolah, guru, siswa, kelas, jadwal, tahun ajaran, dan semester.
- Pengaturan notifikasi WhatsApp/Telegram, integrasi perangkat, dan sinkronisasi data.

## Peran

| Peran | Tugas utama |
| --- | --- |
| Admin / Tata Usaha | Data master, pengaturan, monitoring, persetujuan, dan rekap |
| Guru | Presensi, jurnal, jadwal, presensi siswa, piket, lembur, dan izin |
| Guru Piket | Validasi jurnal dan pemantauan piket harian |
| Kepala Sekolah | Persetujuan dan pengawasan akademik |
| Siswa | Presensi melalui kiosk atau QR |

Zona waktu aplikasi: `Asia/Makassar` (WITA).

## Persyaratan

- PHP 8.3 atau newer
- Composer 2
- MySQL/MariaDB
- Node.js 20 atau newer untuk build aset frontend

## Instalasi

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Isi variabel database di `.env`, lalu jalankan:

```bash
php artisan migrate
npm install
npm run build
php artisan serve
```

## Penjadwalan

Tambahkan satu baris crontab berikut agar scheduler Laravel berjalan:

```cron
* * * * * php /path/ke/absen-laravel/artisan schedule:run
```

Semua jadwal cron didefinisikan di `routes/console.php` dengan timezone `Asia/Makassar`.

Untuk memeriksa apakah scheduler sudah terhubung ke cron di server produksi, jalankan:

```bash
bash scripts/cek-scheduler.sh
```

Skrip itu hanya membaca crontab, jadwal Laravel, dan catatan pengiriman `apel_kesadaran`. Skrip itu tidak mengubah apa pun.

Endpoint HTTP `/cron/*` hanya untuk pemanggil eksternal dengan header `Authorization: Bearer <CRON_SECRET_KEY>` (bukan `?key=` di URL). Bila `CRON_SECRET_KEY` kosong, semua endpoint HTTP tersebut menolak request.

## Antrian notifikasi

Notifikasi keterlambatan check-in dapat dikirim lewat antrian agar scan presensi tidak menunggu gateway WhatsApp/Telegram:

```bash
NOTIFICATION_QUEUE_ENABLED=true
php artisan queue:work
```

Jalankan `queue:work` sebagai proses latar (supervisor/systemd). Bila flag nonaktif, notifikasi dikirim langsung seperti sebelumnya.

## Catatan deploy

Setiap kali memperbarui aplikasi di server produksi:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm ci
npm run build
php artisan config:clear
php artisan view:clear
```

- Jalankan `npm run build` di server (atau unggah folder `public/build` hasil build) karena view memakai manifest Vite. Tanpa itu halaman akan error `Vite manifest not found`.
- `npm run build` juga menjalankan `scripts/stamp-sw.mjs`. Skrip itu mengisi `CACHE_VERSION` di `public/sw.js` dari hash build, jadi versi cache naik otomatis saat aset berubah. Pastikan file `public/sw.js` hasil build ikut ter-deploy.
- Font (Plus Jakarta Sans, Outfit, Inter, JetBrains Mono) diunduh ke `public/build` saat build lewat plugin Vite fonts, jadi tidak ada permintaan ke Google Fonts saat aplikasi dipakai.
- Pastikan proses `php artisan queue:work` aktif (supervisor/systemd) bila antrian notifikasi dipakai.
- Pastikan crontab server menjalankan `php artisan schedule:run` setiap menit.

## Menjalankan test

Test **wajib** memakai SQLite in-memory dan tidak pernah boleh menyentuh database sekolah:

```bash
cp .env.testing.example .env.testing
php artisan key:generate --env=testing
php artisan config:clear
php artisan test
```

`tests/TestCase.php` akan menggagalkan test bila konfigurasi database bukan `sqlite` `:memory:`.

## Dokumentasi

Panduan operasional untuk admin, guru, piket, kepala sekolah, dan siswa ada di `docs/PANDUAN-PENGGUNAAN.md`.

## Struktur Singkat

- `app/Http/Controllers` — controller web dan API
- `app/Models` — model Eloquent
- `app/Services` — logika bisnis dan integrasi
- `app/Console/Commands` — perintah Artisan
- `resources/views` — tampilan Blade
- `routes` — rute web, API, dan scheduler
- `database/migrations` — skema database

## License

Proprietary.

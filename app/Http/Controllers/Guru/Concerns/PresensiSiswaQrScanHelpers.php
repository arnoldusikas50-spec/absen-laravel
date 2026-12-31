<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Services\AttendancePolicy;
use App\Support\Geo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

trait PresensiSiswaQrScanHelpers
{
    private function wantMobileView(): bool
    {
        $req = request();
        $force = strtolower(trim(static::strVal($req->input('view') ?? $req->query('view'))));
        if ($force === 'mobile') {
            return true;
        }
        if ($force === 'desktop') {
            return false;
        }

        // 1. Client Hints (Chrome/Edge/browser modern di Android/iOS mengirim ?1)
        if ($req->header('sec-ch-ua-mobile') === '?1') {
            return true;
        }

        // 2. Deteksi regex pada User-Agent string
        $ua = (string) ($req->userAgent() ?? '');
        if ($ua === '') {
            return false;
        }

        return (bool) preg_match('/(android|iphone|ipad|ipod|mobile|blackberry|iemobile|opera mini|webos)/i', $ua);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HALAMAN SCANNER QR DESKTOP (ADMIN / KIOSK / PETUGAS)
    // Otomatis tampilkan versi mobile bila dibuka dari HP.
    // ─────────────────────────────────────────────────────────────────────────

    private function checkScanLokasi(float $lat, float $lng, float $accuracy): array
    {
        $acc = static::intVal($accuracy);

        if (($lat === 0.0 && $lng === 0.0) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return ['ok' => false, 'message' => 'Koordinat GPS tidak valid. Pindah ke area terbuka lalu scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }

        // Sinyal mock: hanya akurasi 0 yang pasti palsu. Nilai 1/5 dan
        // koordinat bulat (.0000) sering muncul dari GPS asli presisi
        // tinggi, jadi jangan ditolak agar tidak false-positive.
        if ($acc === 0) {
            return ['ok' => false, 'message' => 'Terdeteksi lokasi palsu (mock location). Matikan Fake GPS lalu scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }
        if ($acc > 1000) {
            return ['ok' => false, 'message' => 'Akurasi GPS terlalu rendah (±'.$acc.'m). Nyalakan GPS presisi tinggi lalu scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }

        try {
            $db = DB::connection();
            if (! Schema::hasTable('absensi_lokasi')) {
                return ['ok' => false, 'message' => 'Titik lokasi sekolah belum dikonfigurasi admin.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
            }
            $rows = $db->table('absensi_lokasi')->get();
            if ($rows->isEmpty()) {
                return ['ok' => false, 'message' => 'Titik lokasi sekolah belum dikonfigurasi admin.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
            }

            $setting = $this->getSettingRow();
            $defaultRadius = (float) ($setting->radius_meter ?? 100);
            if ($defaultRadius <= 0) {
                $defaultRadius = 100;
            }

            $best = null;
            foreach ($rows as $loc) {
                $radius = (float) (! empty($loc->radius_meter) ? $loc->radius_meter : $defaultRadius);
                if ($radius <= 0) {
                    continue;
                }
                $dist = Geo::distanceMeter($lat, $lng, static::floatVal($loc->lat), static::floatVal($loc->lng));
                if ($dist <= $radius && ($best === null || $dist < $best['jarak'])) {
                    $best = ['lokasi_id' => static::intVal($loc->id), 'jarak' => $dist];
                }
            }

            if ($best === null) {
                return ['ok' => false, 'message' => 'Di luar area sekolah. Scan QR hanya bisa dilakukan di lokasi yang sudah ditentukan.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
            }

            return ['ok' => true, 'message' => '', 'lat' => $lat, 'lng' => $lng, 'accuracy' => $acc, 'lokasi_id' => $best['lokasi_id']];
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::checkScanLokasi] '.$e->getMessage());

            return ['ok' => false, 'message' => 'Gagal memverifikasi lokasi. Coba scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }
    }

    /**
     * Deteksi error duplikat key lintas driver (MySQL 1062, SQLite, Postgres).
     */
    private static function isDuplicateKeyError(\Throwable $e): bool
    {
        $msg = strtolower($e->getMessage().' '.$e->getCode());

        return str_contains($msg, 'duplicate')
            || str_contains($msg, 'uq_ps')
            || str_contains($msg, 'unique constraint')
            || str_contains($msg, '1062');
    }

    /**
     * Cek jendela jam operasional scanner QR (absensi_setting).
     * Berlaku untuk kedua mode: dulu hanya scan masuk yang dijaga, sehingga
     * scanner yang ditinggal menyala bisa mencatat "pulang" pukul 23:00 atau
     * bahkan 05:00 keesokan harinya.
     *
     * @return string|null pesan penolakan bila di luar jam, null bila boleh
     */
    private function isOutsideScanWindow(string $mode = 'masuk', ?string $jamSekarang = null): ?string
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('absensi_setting')) {
                return null;
            }
            $row = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
            if (! $row) {
                return null;
            }
            if (static::intVal($row->qr_scan_aktif ?? 0) !== 1) {
                return null;
            }

            $mulai = substr(static::strVal($row->qr_scan_mulai ?? '05:30:00'), 0, 5);
            $selesai = substr(static::strVal($row->qr_scan_selesai ?? '18:00:00'), 0, 5);
            if ($mulai === '' || $selesai === '' || $mulai >= $selesai) {
                return null;
            }

            // $jamSekarang dipakai getModeTabState supaya status tab dan
            // penolakan scan memakai angka yang sama.
            $now = substr($jamSekarang ?? date('H:i:s'), 0, 5);
            if ($now < $mulai || $now > $selesai) {
                $arah = $mode === 'keluar'
                    ? 'Scan pulang ditutup pukul '.$selesai.'.'
                    : 'Scan masuk dibuka kembali pukul '.$mulai.'.';

                return 'Di luar jam operasional scan ('.$mulai.'–'.$selesai.'). '.$arah;
            }
        } catch (\Throwable $e) {
            // Gagal baca setting → jangan blokir
        }

        return null;
    }

    /**
     * Jadwal efektif siswa pada satu tanggal: absensi_jadwal_kerja (per hari)
     * → absensi_setting. Mendelegasikan ke AttendancePolicy agar ambang telat,
     * jendela scan, poin, dan rekap memakai angka yang sama persis.
     *
     * @return array{jam_masuk: string, jam_pulang: string, grace_menit: int, sumber: string}
     */
    private function getJadwalEfektifSiswa(string $tanggal): array
    {
        return AttendancePolicy::jadwalSiswa($tanggal);
    }

    /**
     * Batasan scan MASUK siswa ala absen wajah guru (Attendance::checkIn):
     * dibuka 1 jam sebelum jam_masuk, ditutup 3 jam setelah jam_masuk.
     *
     * @return string|null pesan penolakan bila di luar jendela, null bila boleh
     */
    private function isOutsideJadwalMasukSiswa(string $tanggal, ?string $jamSekarang = null): ?string
    {
        try {
            $jadwal = $this->getJadwalEfektifSiswa($tanggal);
            $jamMasuk = $jadwal['jam_masuk'];
            $bukaMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) - 3600);
            $tutupMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) + (3 * 3600));
            $now = $jamSekarang ?? date('H:i:s');
            // Normalisasi ke H:i:s bila pemanggil mengirim H:i
            if (strlen(static::strVal($now)) === 5) {
                $now .= ':00';
            }
            if ($now < $bukaMasuk) {
                return 'Absen Masuk belum dibuka. Jadwal: '.substr(static::strVal($jamMasuk), 0, 5)
                    .' (Dibuka '.substr(static::strVal($bukaMasuk), 0, 5).')';
            }
            if ($now > $tutupMasuk) {
                return 'Waktu Absen Masuk habis. Batas: '.substr(static::strVal($tutupMasuk), 0, 5);
            }
        } catch (\Throwable $e) {
            // Gagal hitung → jangan blokir
        }

        return null;
    }

    /**
     * Jam buka efektif scan PULANG siswa: langsung dibuka begitu jendela
     * absen masuk ditutup (tutup_masuk), atau saat jam_pulang — mana yang
     * lebih dulu. Normalnya tutup_masuk (mis. 10:15) lebih awal dari
     * jam_pulang (mis. 14:00), sehingga tab/scan pulang aktif sejak
     * jendela masuk ditutup.
     *
     * @return string H:i:s
     */
    private function getBukaPulangEfektifSiswa(string $tanggal): string
    {
        $jadwal = $this->getJadwalEfektifSiswa($tanggal);
        $tutup = date('H:i:s', strtotime(static::strVal($jadwal['jam_masuk'])) + (3 * 3600));
        $plg = $jadwal['jam_pulang'];
        if (strlen(static::strVal($plg)) === 5) {
            $plg .= ':00';
        }

        return min($tutup, $plg);
    }

    /**
     * Batasan scan PULANG/KELUAR siswa: ditolak bila belum sampai jam buka
     * efektif (tutup_masuk terlewati atau jam_pulang tercapai).
     *
     * @return string|null pesan penolakan bila terlalu awal, null bila boleh
     */
    private function isTooEarlyPulangSiswa(string $tanggal, ?string $jamSekarang = null): ?string
    {
        try {
            $buka = $this->getBukaPulangEfektifSiswa($tanggal);
            $now = $jamSekarang ?? date('H:i:s');
            if (strlen(static::strVal($now)) === 5) {
                $now .= ':00';
            }
            if ($now < $buka) {
                return 'Belum waktunya pulang. Pulang dibuka pukul '.substr(static::strVal($buka), 0, 5).'.';
            }
        } catch (\Throwable $e) {
            // Gagal hitung → jangan blokir
        }

        return null;
    }

    /**
     * Status tab mode scanner untuk view (menyesuaikan jadwal hari ini).
     * Masuk terbuka bila: dalam jendela operasional qr_scan_* DAN dalam
     * jendela jadwal [jam_masuk−1jam, jam_masuk+3jam] (ala absen wajah).
     * Pulang terbuka bila: jendela masuk sudah ditutup ATAU jam_pulang
     * tercapai (mana yang lebih dulu) — tab Pulang langsung aktif
     * begitu scan masuk ditutup — dan tertutup lagi oleh jendela
     * operasional qr_scan_* yang sama seperti tab Masuk.
     *
     * @return array{jam_masuk:string,jam_pulang:string,buka_masuk:string,tutup_masuk:string,buka_pulang:string,masuk_open:bool,pulang_open:bool,masuk_msg:string,pulang_msg:string,now:string,default_mode:string,qr_aktif:bool,qr_mulai:string,qr_selesai:string}
     */
    private function getModeTabState(string $tanggal, ?string $nowHms = null): array
    {
        $now = $nowHms ?? date('H:i:s');
        if (strlen(static::strVal($now)) === 5) {
            $now .= ':00';
        }
        $jadwal = $this->getJadwalEfektifSiswa($tanggal);
        $jamMasuk = $jadwal['jam_masuk'];
        $jamPulang = $jadwal['jam_pulang'];
        $bukaMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) - 3600);
        $tutupMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) + (3 * 3600));

        $masukOpen = ($now >= $bukaMasuk && $now <= $tutupMasuk);
        $masukMsg = '';
        if ($now < $bukaMasuk) {
            $masukMsg = 'Absen Masuk belum dibuka. Jadwal: '.substr(static::strVal($jamMasuk), 0, 5)
                .' (Dibuka '.substr(static::strVal($bukaMasuk), 0, 5).')';
        } elseif ($now > $tutupMasuk) {
            $masukMsg = 'Waktu Absen Masuk habis. Batas: '.substr(static::strVal($tutupMasuk), 0, 5);
        }
        // Lapisan jendela operasional qr_scan_* (khusus masuk) + datanya
        // untuk hitung ulang di browser (auto-switch tanpa reload).
        $qrAktif = false;
        $qrMulai = '';
        $qrSelesai = '';
        try {
            $db = DB::connection();
            if (Schema::hasTable('absensi_setting')) {
                $row = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
                if ($row && static::intVal($row->qr_scan_aktif ?? 0) === 1) {
                    $qrAktif = true;
                    $qrMulai = substr(static::strVal($row->qr_scan_mulai ?? '05:30:00'), 0, 5);
                    $qrSelesai = substr(static::strVal($row->qr_scan_selesai ?? '18:00:00'), 0, 5);
                    if ($qrMulai === '' || $qrSelesai === '' || $qrMulai >= $qrSelesai) {
                        $qrAktif = false;
                    }
                }
            }
        } catch (\Throwable $e) {
        }
        if ($masukOpen && ($winMsg = $this->isOutsideScanWindow('masuk', $now)) !== null) {
            $masukOpen = false;
            $masukMsg = $winMsg;
        }

        $bukaPulang = $this->getBukaPulangEfektifSiswa($tanggal);
        $pulangOpen = ($now >= $bukaPulang);
        $pulangMsg = $pulangOpen ? '' : 'Belum waktunya pulang. Pulang dibuka pukul '.substr(static::strVal($bukaPulang), 0, 5).'.';
        // Tab pulang dulu hanya punya batas bawah, jadi scanner yang ditinggal
        // menyala tetap membuka tab pulang sampai lewat tengah malam. Jendela
        // operasional yang sama dengan tab masuk sekarang ikut menutupnya.
        if ($pulangOpen && ($winMsgKeluar = $this->isOutsideScanWindow('keluar', $now)) !== null) {
            $pulangOpen = false;
            $pulangMsg = $winMsgKeluar;
        }

        return [
            'jam_masuk' => substr(static::strVal($jamMasuk), 0, 5),
            'jam_pulang' => substr(static::strVal($jamPulang), 0, 5),
            'buka_masuk' => substr(static::strVal($bukaMasuk), 0, 5),
            'tutup_masuk' => substr(static::strVal($tutupMasuk), 0, 5),
            'buka_pulang' => substr(static::strVal($bukaPulang), 0, 5),
            'masuk_open' => $masukOpen,
            'pulang_open' => $pulangOpen,
            'masuk_msg' => $masukMsg,
            'pulang_msg' => $pulangMsg,
            'now' => substr(static::strVal($now), 0, 5),
            'default_mode' => (! $masukOpen && $pulangOpen) ? 'keluar' : 'masuk',
            'qr_aktif' => $qrAktif,
            'qr_mulai' => $qrMulai,
            'qr_selesai' => $qrSelesai,
        ];
    }

    /**
     * Cek hari libur mingguan / nasional. Sumber tunggal: AttendancePolicy.
     *
     * Sebelumnya fungsi ini membaca `setting.hari_libur_mingguan` — kolom yang
     * tidak pernah ada di tabel `setting` — sehingga hasilnya selalu jatuh ke
     * default 'Sun' dan bisa berbeda dari halaman absensi manual.
     *
     * @return string|null keterangan libur, atau null bila hari kerja
     */
    private function isHariLibur(string $tgl): ?string
    {
        try {
            return AttendancePolicy::alasanLibur($tgl);
        } catch (\Throwable $e) {
            // Biarkan null (tidak memblok)
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Riwayat scan hari ini
    // GET: ?tanggal=YYYY-MM-DD (opsional), ?id_kelas=X (opsional), ?limit=50
    // ─────────────────────────────────────────────────────────────────────────

}

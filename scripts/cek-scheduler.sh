#!/usr/bin/env bash
# cek-scheduler.sh — periksa apakah Laravel scheduler sudah terhubung ke cron produksi.
#
# Cara pakai di server produksi, dari folder proyek:
#   bash scripts/cek-scheduler.sh
#
# Skrip ini hanya membaca. Skrip ini tidak mengubah crontab, tidak mengirim
# notifikasi, dan tidak menulis ke basis data.
#
# Skrip memeriksa enam hal:
#   1. Baris schedule:run ada di crontab pengguna ini, atau di /etc/cron.d.
#   2. Jalur php dan jalur artisan pada baris itu benar-benar ada.
#   3. Jadwal apel-kesadaran terdaftar di Laravel.
#   4. Kolom kanal apel_kesadaran di basis data (jika php tersedia).
#   5. Catatan pengiriman apel_kesadaran terakhir di basis data (jika php tersedia).
#   6. Log scheduler Laravel bila log itu ada.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 1

ok=0
warn=0
fail=0
print_ok()   { printf '  [OK]    %s\n' "$1"; ok=$((ok + 1)); }
print_warn() { printf '  [CEK]   %s\n' "$1"; warn=$((warn + 1)); }
print_fail() { printf '  [GAGAL] %s\n' "$1"; fail=$((fail + 1)); }
print_info() { printf '  [INFO]  %s\n' "$1"; }

echo "== Pemeriksaan scheduler Laravel =="
echo "Folder proyek : $ROOT"
echo "Pengguna      : $(id -un 2>/dev/null || echo '?')"
echo "Tanggal server: $(date '+%Y-%m-%d %H:%M:%S %Z' 2>/dev/null || date)"
echo "Zona waktu    : $(timedatectl show -p Timezone --value 2>/dev/null || echo 'timedatectl tidak tersedia')"
echo

echo "1) Baris crontab schedule:run"
FOUND=""
if command -v crontab >/dev/null 2>&1; then
    USER_CRONTAB="$(crontab -l 2>/dev/null || true)"
else
    USER_CRONTAB=""
fi

if printf '%s\n' "$USER_CRONTAB" | grep -q 'artisan schedule:run'; then
    FOUND="pengguna"
    CRON_LINE="$(printf '%s\n' "$USER_CRONTAB" | grep 'artisan schedule:run' | grep -v '^[[:space:]]*#' | head -n 1)"
    print_ok "Baris schedule:run ditemukan di crontab pengguna."
    print_info "Isi baris: $CRON_LINE"
elif [ -d /etc/cron.d ]; then
    for f in /etc/cron.d/*; do
        [ -f "$f" ] || continue
        if grep -q 'artisan schedule:run' "$f" 2>/dev/null; then
            FOUND="cron.d:$f"
            CRON_LINE="$(grep 'artisan schedule:run' "$f" | grep -v '^[[:space:]]*#' | head -n 1)"
            print_ok "Baris schedule:run ditemukan di $f."
            print_info "Isi baris: $CRON_LINE"
            break
        fi
    done
fi

# Baris untuk semua pengguna hanya muncul bila perintahnya diizinkan.
if [ -z "$FOUND" ] && command -v crontab >/dev/null 2>&1 && [ "$(id -u)" = "0" ]; then
    for u in $(cut -d: -f1 /etc/passwd 2>/dev/null); do
        if crontab -u "$u" -l 2>/dev/null | grep -q 'artisan schedule:run'; then
            FOUND="pengguna:$u"
            CRON_LINE="$(crontab -u "$u" -l 2>/dev/null | grep 'artisan schedule:run' | head -n 1)"
            print_ok "Baris schedule:run ditemukan di crontab pengguna $u."
            print_info "Isi baris: $CRON_LINE"
            break
        fi
    done
fi

if [ -z "$FOUND" ]; then
    print_fail "Baris schedule:run TIDAK ditemukan di crontab."
    print_info "Scheduler Laravel tidak akan jalan tanpa baris ini."
    print_info "Tambahkan baris ini (ganti jalur sesuai server):"
    print_info "  * * * * * php $ROOT/artisan schedule:run >> /dev/null 2>&1"
    print_info "Perintah: crontab -e"
fi

# Jadwal pola lama */1 dan pola minutely sama-sama benar. Pola lain tetap
# bisa jalan, tetapi velidasi di bawah hanya memberi catatan.
if [ -n "$FOUND" ] && [ -n "${CRON_LINE:-}" ]; then
    if printf '%s' "$CRON_LINE" | grep -Eq '^\*[[:space:]]+\*[[:space:]]+\*[[:space:]]+\*[[:space:]]+\*'; then
        print_ok "Pola menitnya benar: jalan tiap menit."
    else
        print_warn "Pola menitnya bukan tiap menit. Scheduler Laravel butuh dipanggil tiap menit."
    fi
fi
echo

echo "2) Jalur php dan artisan pada baris crontab"
if [ -n "${CRON_LINE:-}" ]; then
    # Ambil kata pertama sesudah lima kolom waktu sebagai perintah php.
    PHP_FROM_CRON="$(printf '%s\n' "$CRON_LINE" | awk '{print $6}')"
    ARTISAN_FROM_CRON="$(printf '%s\n' "$CRON_LINE" | awk '{print $7}')"

    if [ -n "$PHP_FROM_CRON" ] && [ -x "$PHP_FROM_CRON" ]; then
        print_ok "php pada baris crontab bisa dijalankan: $PHP_FROM_CRON"
        "$PHP_FROM_CRON" -v 2>/dev/null | head -n 1 | sed 's/^/    /'
    elif command -v php >/dev/null 2>&1; then
        print_warn "Kata pertama pada baris crontab bukan php yang bisa dijalankan ('$PHP_FROM_CRON'). php di PATH ada di: $(command -v php)"
    else
        print_fail "Perintah php tidak ditemukan."
    fi

    if [ -n "$ARTISAN_FROM_CRON" ] && [ -f "$ARTISAN_FROM_CRON" ]; then
        print_ok "Berkas artisan pada baris crontab ada: $ARTISAN_FROM_CRON"
    else
        print_warn "Berkas artisan pada baris crontab tidak ditemukan ('$ARTISAN_FROM_CRON'). Jalur folder proyek mungkin sudah pindah."
    fi
else
    print_warn "Tidak ada baris crontab yang bisa diperiksa. Langkah ini dilewati."
fi

if [ -f "$ROOT/artisan" ]; then
    print_ok "Folder proyek ini punya artisan: $ROOT/artisan"
else
    print_fail "artisan tidak ada di folder ini."
fi
echo

HAVE_PHP=0
if command -v php >/dev/null 2>&1; then
    HAVE_PHP=1
fi

echo "3) Jadwal apel-kesadaran terdaftar di Laravel"
if [ "$HAVE_PHP" = "1" ]; then
    SCHEDULE_OUT="$(timeout 20 php "$ROOT/artisan" schedule:list 2>&1 || true)"
    if printf '%s\n' "$SCHEDULE_OUT" | grep -qi 'apel-kesadaran'; then
        print_ok "Jadwal apel-kesadaran terdaftar."
        printf '%s\n' "$SCHEDULE_OUT" | grep -i 'apel-kesadaran' | sed 's/^/    /'
    else
        print_fail "Jadwal apel-kesadaran TIDAK muncul di schedule:list."
        print_info "Kode jadwal ada di routes/console.php. Periksa apakah berkas itu ikut terunggah ke produksi."
    fi
else
    print_warn "php tidak tersedia di PATH. Pemeriksaan schedule:list dilewati."
    print_info "Di server produksi, jalankan manual: php artisan schedule:list"
fi
echo

echo "4) Kolom kanal dan catatan pengiriman apel_kesadaran"
if [ "$HAVE_PHP" = "1" ]; then
    TMP_PHP="$(mktemp "${TMPDIR:-/tmp}/cek-apel.XXXXXX.php")"
    cat > "$TMP_PHP" <<'PHP'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (!Schema::hasTable('notif_channel_config')) {
    echo "KANAL: tabel notif_channel_config tidak ada.\n";
} else {
    $row = DB::table('notif_channel_config')->where('jenis', 'apel_kesadaran')->first();
    if (!$row) {
        echo "KANAL: baris apel_kesadaran tidak ada (sistem memakai bawaan aktif).\n";
    } else {
        echo "KANAL: tg_grup=".((int)$row->tg_grup === 1 ? 'AKTIF' : 'MATI')
            ." wa_grup=".((int)$row->wa_grup === 1 ? 'AKTIF' : 'MATI')
            ." tg_personal=".((int)$row->tg_personal === 1 ? 'AKTIF' : 'MATI')
            ." wa_personal=".((int)$row->wa_personal === 1 ? 'AKTIF' : 'MATI')."\n";
    }
}

if (!Schema::hasTable('cron_notifikasi_log')) {
    echo "CATATAN: tabel cron_notifikasi_log tidak ada.\n";
} else {
    $rows = DB::table('cron_notifikasi_log')
        ->where('jenis', 'apel_kesadaran')
        ->orderByDesc('id')
        ->limit(3)
        ->get();
    if ($rows->isEmpty()) {
        echo "CATATAN: kosong. Belum pernah ada percobaan pengiriman apel_kesadaran.\n";
    } else {
        foreach ($rows as $r) {
            echo "CATATAN: periode=".$r->periode
                ." terkirim=".(int)$r->terkirim
                ." percobaan=".(int)$r->percobaan
                ." updated_at=".$r->updated_at
                ." catatan=".($r->catatan ?? '')."\n";
        }
    }
}
PHP
    APEL_OUT="$(timeout 20 php "$TMP_PHP" "$ROOT" 2>&1 || true)"
    rm -f "$TMP_PHP"
    if printf '%s\n' "$APEL_OUT" | grep -q '^KANAL:'; then
        printf '%s\n' "$APEL_OUT" | grep -E '^(KANAL|CATATAN):' | sed 's/^/    /'
        print_ok "Basis data bisa dibaca. Lihat baris KANAL dan CATATAN di atas."
    else
        print_warn "Basis data tidak bisa dibaca dari skrip ini."
        printf '%s\n' "$APEL_OUT" | head -n 3 | sed 's/^/    /'
    fi
else
    print_warn "php tidak tersedia. Pemeriksaan basis data dilewati."
fi
echo

echo "5) Log scheduler Laravel"
LOG_FILE="$ROOT/storage/logs/laravel.log"
if [ -f "$LOG_FILE" ]; then
    print_info "Berkas log ada: $LOG_FILE"
    RECENT="$(tail -n 200 "$LOG_FILE" 2>/dev/null | grep -i 'apel\|schedule' | tail -n 5 || true)"
    if [ -n "$RECENT" ]; then
        printf '%s\n' "$RECENT" | sed 's/^/    /'
    else
        print_info "Tidak ada baris apel/schedule pada 200 baris terakhir. Ini normal bila scheduler diam saat sehat."
    fi
else
    print_warn "Berkas log tidak ada: $LOG_FILE"
fi
echo

echo "== Kesimpulan =="
if [ "$fail" -gt 0 ]; then
    echo "Ada pemeriksaan GAGAL. Perbaiki baris crontab lebih dulu:"
    echo "  * * * * * php $ROOT/artisan schedule:run >> /dev/null 2>&1"
    echo "Lalu jalankan lagi: bash scripts/cek-scheduler.sh"
    echo "Setelah crontab benar, jadwal apel-kesadaran akan jalan sendiri tiap tanggal 16 pukul 19:00 WITA."
elif [ "$warn" -gt 0 ]; then
    echo "Tidak ada kegagalan fatal, tetapi ada catatan CEK di atas. Baca catatan itu."
    echo "Bila baris crontab schedule:run sudah OK, tunggu tanggal 16 pukul 19:00 WITA, lalu periksa tabel cron_notifikasi_log untuk jenis apel_kesadaran."
else
    echo "Semua pemeriksaan utama lolos."
    echo "Bila catatan apel_kesadaran tetap kosong setelah tanggal 16 pukul 19:00 WITA, periksa log Laravel dan konfigurasi Telegram/WhatsApp grup."
fi
echo
echo "Hasil ringkas: OK=$ok CEK=$warn GAGAL=$fail"

exit 0

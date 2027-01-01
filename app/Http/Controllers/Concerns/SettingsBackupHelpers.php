<?php

namespace App\Http\Controllers\Concerns;

use App\Models\LogModel;
use App\Support\ByteSize;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Helper settings untuk SettingsController (SettingsBackupHelpers).
 */
trait SettingsBackupHelpers
{
    public function dbManager(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth');
        }

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Backup dan Restore',
            'subjudul' => 'Backup dan Restore',
        ];

        $data['tp'] = DB::table('master_tp')->orderBy('id_tp', 'desc')->get();
        $data['tp_active'] = DB::table('master_tp')->where('active', 1)->first();
        $data['smt'] = DB::table('master_smt')->get();
        $data['smt_active'] = DB::table('master_smt')->where('active', 1)->first();
        $data['setting'] = $this->getSettingRow();
        // Arsip backup disimpan di storage/app/backups (di luar webroot) dan
        // diunduh lewat downloadBackup(), bukan sebagai file publik.
        $backupPath = storage_path('app').'/'.'backups/';
        if (! is_dir($backupPath)) {
            mkdir($backupPath, 0755, true);
        }
        $list = [];
        $totalBytes = 0;
        $dbCount = 0;
        $fileCount = 0;
        $arsipCount = 0;
        $lastBackup = null;
        foreach (glob($backupPath.'*') ?: [] as $filepath) {
            if (! is_file($filepath)) {
                continue;
            }
            $filename = basename($filepath);
            if ($filename === 'index.html' || $filename === '.htaccess') {
                continue;
            }
            $info = pathinfo($filename);
            $bytes = (int) filesize($filepath);
            $mtime = (int) filemtime($filepath);
            $totalBytes += $bytes;
            if ($lastBackup === null || $mtime > $lastBackup) {
                $lastBackup = $mtime;
            }
            $lower = strtolower(static::strVal($filename));
            $isSql = str_ends_with($lower, '.sql');
            if (str_starts_with($lower, 'db_backup_')) {
                $kind = 'database';
                $dbCount++;
            } elseif (str_starts_with($lower, 'pre_restore_')) {
                // Snapshot otomatis yang dibuat restore sebelum menimpa data.
                $kind = 'snapshot';
                $dbCount++;
            } elseif (str_starts_with($lower, 'files_backup_')) {
                $kind = 'file';
                $fileCount++;
            } else {
                // Arsip otomatis cron (db_*.sql.gz) dan file lain di folder ini.
                $kind = 'arsip';
                $arsipCount++;
            }

            // Integritas: true = dump lengkap, false = bertanda tidak-lengkap,
            // null = dump lama tanpa header (tidak bisa direstore dari sini).
            $lengkap = null;
            if (($kind === 'database' || $kind === 'snapshot') && $isSql && is_readable($filepath)) {
                $head = (string) file_get_contents($filepath, false, null, 0, 1024);
                if (str_contains($head, 'absen:backup-tidak-lengkap')) {
                    $lengkap = false;
                } elseif (str_starts_with($head, '-- ABSEN-DB-BACKUP')) {
                    $lengkap = true;
                }
            }

            $list[] = [
                'nama' => $info['filename'],
                'type' => $info['extension'] ?? '',
                'size' => ByteSize::format($bytes, 2),
                'size_bytes' => $bytes,
                'tgl' => $mtime,
                'src' => $filename,
                'kind' => $kind,
                'is_sql' => $isSql,
                'lengkap' => $lengkap,
            ];
        }
        usort($list, static fn ($a, $b) => $b['tgl'] <=> $a['tgl']);
        $data['list'] = $list;
        $data['stats'] = [
            'total' => count($list),
            'db' => $dbCount,
            'file' => $fileCount,
            'arsip' => $arsipCount,
            'total_bytes' => $totalBytes,
            'total_size' => count($list) > 0 ? ByteSize::format($totalBytes, 2) : '0 KB',
            'last' => $lastBackup,
        ];

        return view('setting.db', $data);
    }

    /**
     * Backup Database only
     */
    public function backupDb(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }

        $hasil = $this->buatDumpDatabase('db_backup_'.date('Ymd_His').'.sql');

        if (! $hasil['ok']) {
            return $this->response->json([
                'status' => false,
                'message' => $hasil['error'] ?? 'Gagal menulis file backup',
                'file' => $hasil['file'],
                'dilewati' => $hasil['dilewati'],
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $this->catatLog(3, 'Backup database: '.$hasil['file'].' ('.ByteSize::format($hasil['size'], 2).')');

        return $this->response->json([
            'status' => true,
            'message' => 'Backup database berhasil: '.$hasil['file'],
            'file' => $hasil['file'],
            'size' => $hasil['size'],
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    /**
     * Inti backup database: dump seluruh tabel milik database koneksi ke file
     * .sql di storage/app/backups (di luar webroot). Dipakai backupDb() (tombol
     * manual) dan snapshot pre-restore otomatis, sehingga aturan dump selalu
     * konsisten: header versi, FOREIGN_KEY_CHECKS di matikan/dinyalakan, dan
     * penanda lengkap/tidak-lengkap di dalam file.
     *
     * @return array{ok: bool, file: string, size: int, dilewati: list<string>, error: ?string}
     */
    private function buatDumpDatabase(string $filename): array
    {
        $backupPath = storage_path('app').'/'.'backups/';
        if (! is_dir($backupPath)) {
            mkdir($backupPath, 0755, true);
        }

        $db = DB::connection();
        // penting: (1) $schemaQualified=false agar nama tabel polos, bukan
        // "schema.tabel"; (2) schema HARUS diisi nama database koneksi —
        // bila null, Laravel men-list tabel dari SEMUA schema user di server
        // (schema 'absen' lama, 'cms_sekolah', dll.) dan SELECT/DDL akan gagal
        // untuk tabel yang tidak ada di database ini.
        $tables = Schema::getTableListing($db->getDatabaseName(), false);

        $filepath = $backupPath.$filename;
        $sql = static::DUMP_HEADER."\n"
            .'-- Database: '.$db->getDatabaseName()."\n"
            .'-- Dibuat  : '.date('Y-m-d H:i:s')."\n"
            ."-- Jangan edit isi file ini; restore memvalidasi header di atas.\n"
            ."\n"
            ."SET FOREIGN_KEY_CHECKS=0;\n\n";

        $dilewati = [];
        foreach ($tables as $table) {
            if (strpos($table, 'migration') === 0) {
                continue;
            } // skip migration tables
            $result = $db->table($table)->get();
            $fields = Schema::getColumnListing($table);
            if (empty($fields)) {
                Log::error('[Settings::buatDumpDatabase] tidak bisa membaca kolom '.$table);
                $dilewati[] = $table;

                continue;
            }

            $createQ = $db->select("SHOW CREATE TABLE `$table`");
            $create = $createQ ? ($createQ[0] ?? null) : null;
            $ddl = is_object($create) ? ($create->{'Create Table'} ?? $create->{'Create View'} ?? null) : null;
            if ($ddl === null) {
                Log::error('[Settings::buatDumpDatabase] tidak ada DDL untuk '.$table);
                $dilewati[] = $table;

                continue;
            }

            $sql .= "DROP TABLE IF EXISTS `$table`;\n";
            $sql .= $ddl.";\n\n";

            if ($result->count() > 0) {
                $sql .= "INSERT INTO `$table` VALUES\n";
                $rows = [];
                // get() Laravel mengembalikan Collection — iterasi langsung
                // (array_map() menolak Collection sebagai argumen #2).
                foreach ($result as $row) {
                    $row = (array) $row;
                    $values = [];
                    foreach ($fields as $field) {
                        $val = $row[$field] ?? null;
                        if ($val === null) {
                            $values[] = 'NULL';
                        } else {
                            // Selalu diberi kutip. is_numeric() juga benar untuk
                            // string seperti '0611450719200011' (NIP/ponsel/kodepos),
                            // dan tanpa kutip angka itu menjadi literal numerik saat
                            // restore, sehingga semua angka 0 di depan hilang.
                            // PDO::quote() sudah menambahkan kutip sekaligus
                            $values[] = $db->getPdo()->quote(static::strVal($val));
                        }
                    }
                    $rows[] = '('.implode(',', $values).')';
                }
                $sql .= implode(",\n", $rows).";\n\n";
            }
        }

        $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";
        if ($dilewati === []) {
            $sql .= static::DUMP_MARK_LENGKAP."\n";
        } else {
            // Penanda di baris pertama: restore menolak file bertanda ini, karena
            // "sebagian lengkap" jauh lebih berbahaya daripada tidak ada backup.
            $sql = static::DUMP_MARK_TIDAK_LENGKAP.' tabel='.implode(',', $dilewati)."\n"
                .'# Dibuat '.date('Y-m-d H:i:s')." — jangan dipakai untuk restore.\n\n".$sql;
        }

        if (file_put_contents($filepath, $sql, LOCK_EX) === false) {
            Log::error('[Settings::buatDumpDatabase] gagal menulis '.$filepath);

            return ['ok' => false, 'file' => $filename, 'size' => 0, 'dilewati' => $dilewati, 'error' => 'Gagal menulis file backup (ruang disk/permission?)'];
        }

        return ['ok' => true, 'file' => $filename, 'size' => (int) filesize($filepath), 'dilewati' => $dilewati, 'error' => null];
    }

    /**
     * Audit log aktivitas backup/restore ke tabel logs via LogModel.
     * Kode aktivitas mengikuti konvensi LogModel: 3=create, 5=update, 6=delete.
     */
    private function catatLog(int $aktivitas, string $keterangan): void
    {
        try {
            (new LogModel)->saveLog($aktivitas, substr(static::strVal($keterangan), 0, 240), $this->getUserId());
        } catch (\Throwable $e) {
            Log::error('[Settings::catatLog] '.$e->getMessage());
        }
    }

    /**
     * Selesaikan nama file backup menjadi path absolut di dalam folder
     * storage/app/backups, dengan pengaman berlapis: regex nama file, tolak
     * '..', whitelist awalan nama file, dan realpath harus tetap di dalam
     * folder backup (cegah path traversal dan symlink keluar folder).
     *
     * @param  list<string>|null  $ekstensiDiizinkan  batasi ekstensi (mis. ['.sql'])
     * @param  list<string>|null  $prefiksDiizinkan  batasi awalan nama file
     * @return string|null path absolut bila valid, null bila ditolak
     */
    private function resolveBackupFile(?string $src, ?array $ekstensiDiizinkan = null, ?array $prefiksDiizinkan = null): ?string
    {
        if ($src === null || $src === '' || strlen(static::strVal($src)) > 200) {
            return null;
        }
        if (! preg_match('/^[a-zA-Z0-9_\-\.]+$/', $src) || str_contains($src, '..')) {
            return null;
        }

        $lower = strtolower(static::strVal($src));
        $lolosPrefiks = false;
        foreach ($prefiksDiizinkan ?? static::BACKUP_PREFIXES as $prefiks) {
            if (str_starts_with($lower, $prefiks)) {
                $lolosPrefiks = true;
                break;
            }
        }
        if (! $lolosPrefiks) {
            return null;
        }

        if ($ekstensiDiizinkan !== null) {
            $lolosEkstensi = false;
            foreach ($ekstensiDiizinkan as $ekstensi) {
                if (str_ends_with($lower, strtolower(static::strVal($ekstensi)))) {
                    $lolosEkstensi = true;
                    break;
                }
            }
            if (! $lolosEkstensi) {
                return null;
            }
        }

        $root = realpath(storage_path('app').'/backups');
        if ($root === false) {
            return null;
        }
        $abs = realpath($root.'/'.$src);
        if ($abs === false || ! is_file($abs) || strpos($abs, $root) !== 0) {
            return null;
        }

        return $abs;
    }

    /**
     * Backup File Uploads (public/uploads)
     */
    public function backupData(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }

        if (! class_exists('ZipArchive')) {
            return $this->response->json(['status' => false, 'message' => 'Ekstensi ZipArchive tidak tersedia']);
        }

        $backupPath = storage_path('app').'/'.'backups/';
        if (! is_dir($backupPath)) {
            mkdir($backupPath, 0755, true);
        }

        $srcPath = base_path().'/'.'public/uploads/';
        if (! is_dir($srcPath)) {
            return $this->response->json(['status' => false, 'message' => 'Folder uploads tidak ditemukan']);
        }

        $filename = 'files_backup_'.date('Ymd_His').'.zip';
        $filepath = $backupPath.$filename;

        $zip = new ZipArchive;
        if ($zip->open($filepath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return $this->response->json(['status' => false, 'message' => 'Gagal membuat file zip']);
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcPath, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        $dimasukkan = 0;
        foreach ($files as $name => $file) {
            if (! $file instanceof \SplFileInfo) {
                continue;
            }
            if (! $file->isDir()) {
                $filePath = $file->getRealPath();
                if ($filePath === false) {
                    continue;
                }
                $relativePath = substr(static::strVal($filePath), strlen(static::strVal($srcPath)));
                $zip->addFile($filePath, $relativePath);
                $dimasukkan++;
            }
        }
        // close() mengembalikan false bila arsip gagal ditulis/ditutup (disk penuh,
        // izin berubah). Tanpa pemeriksaan ini admin mendapat pesan "berhasil"
        // sementara file .zip-nya rusak atau kosong.
        if ($zip->close() !== true) {
            @unlink($filepath);

            return $this->response->json([
                'status' => false,
                'message' => 'Backup file gagal ditutup/dirusak — arsip tidak disimpan. Periksa ruang disk folder storage.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        if ($dimasukkan === 0) {
            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada file di public/uploads — backup tidak dibuat.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $this->catatLog(3, 'Backup file uploads: '.$filename.' ('.$dimasukkan.' file, '.ByteSize::format(filesize($filepath), 2).')');

        return $this->response->json([
            'status' => true,
            'message' => 'Backup file berhasil: '.$filename,
            'file' => $filename,
            'jumlah_file' => $dimasukkan,
            'size' => filesize($filepath),
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    /**
     * Delete all backup files
     */
    public function delBackup(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }

        $backupPath = storage_path('app').'/'.'backups/';
        if (! is_dir($backupPath)) {
            return $this->response->json(['status' => true, 'message' => 'Folder backup tidak ada',
                'csrfName' => '_token', 'csrfHash' => csrf_token()]);
        }

        // Hanya sapu file yang endpoint ini buat sendiri (termasuk snapshot
        // pre-restore). Sebelumnya glob '*.*' menghapus SEMUA isi folder,
        // termasuk arsip malam cron db_*.sql.gz (satu-satunya recovery point
        // otomatis) dan index.html/.htaccess pelindung folder — semua hilang
        // tanpa jejak dan tetap dilaporkan bersih.
        $polaDiizinkan = static::BACKUP_PREFIXES;
        $dilindungi = [];
        $gagalHapus = [];
        $count = 0;
        foreach (glob($backupPath.'*') ?: [] as $file) {
            if (! is_file($file)) {
                continue;
            }
            $nama = basename($file);
            foreach ($polaDiizinkan as $pola) {
                if (str_starts_with($nama, $pola)) {
                    if (@unlink($file)) {
                        $count++;
                    } else {
                        $gagalHapus[] = $nama;
                    }

                    continue 2;
                }
            }
            $dilindungi[] = $nama;
        }

        if ($count === 0 && $gagalHapus === []) {
            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada file backup manual yang bisa dihapus'
                    .(empty($dilindungi) ? '' : '. '.count($dilindungi).' file arsip otomatis dipertahankan.'),
                'dilindungi' => $dilindungi,
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $pesan = "$count file backup dihapus";
        if ($gagalHapus !== []) {
            $pesan .= ', '.count($gagalHapus).' gagal dihapus: '.implode(', ', array_slice($gagalHapus, 0, 5));
        }
        if ($dilindungi !== []) {
            $pesan .= '. '.count($dilindungi).' file arsip otomatis dipertahankan';
        }

        $this->catatLog(6, "Hapus massal backup manual: $count file dihapus".($gagalHapus !== [] ? ', '.count($gagalHapus).' gagal' : ''));

        return $this->response->json([
            'status' => $gagalHapus === [],
            'message' => $pesan,
            'dihapus' => $count,
            'gagal' => $gagalHapus,
            'dilindungi' => $dilindungi,
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    /**
     * Delete single backup file (alias for view)
     */
    public function hapusBackup(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }

        $src = trim(static::strVal($this->request->input('src')));
        if ($src === '') {
            return $this->response->json(['status' => false, 'message' => 'Nama file tidak boleh kosong']);
        }

        // Hanya file buatan halaman ini (db_backup_/files_backup_/pre_restore_)
        // yang boleh dihapus; arsip cron db_*.sql.gz dan index.html/.htaccess
        // pelindung folder dilindungi whitelist di resolveBackupFile(), yang
        // juga menahan path traversal (realpath harus tetap di folder backups).
        $filepath = $this->resolveBackupFile($src);
        if ($filepath === null) {
            return $this->response->json(['status' => false, 'message' => 'File tidak ditemukan atau tidak boleh dihapus']);
        }

        if (! @unlink($filepath)) {
            Log::error('[Settings::hapusBackup] gagal menghapus '.$filepath);

            return $this->response->json(['status' => false, 'message' => 'File tidak bisa dihapus (permission/owner?)']);
        }

        $this->catatLog(6, 'Hapus file backup: '.$src);

        return $this->response->json([
            'status' => true,
            'message' => 'File backup dihapus',
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    /**
     * Pecah isi dump SQL menjadi daftar statement.
     *
     * explode(';') tidak aman untuk data sekolah: alamat, catatan wali, dan
     * token bisa mengandung tanda titik koma, sehingga statement terpotong di
     * tengah string literal dan restore menulis data yang sudah rusak.
     *
     * @return list<string>
     */
    private function pisahStatement(string $sql): array
    {
        $statements = [];
        $current = '';
        $quote = null;
        $len = strlen(static::strVal($sql));

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($quote !== null) {
                $current .= $ch;
                if ($ch === '\\' && $quote !== '`' && $i + 1 < $len) {
                    $current .= $sql[++$i];

                    continue;
                }
                if ($ch === $quote) {
                    if ($quote !== '`' && $i + 1 < $len && $sql[$i + 1] === $quote) {
                        // kutip berganda ('' di dalam ') adalah literal, bukan penutup
                        $current .= $sql[++$i];

                        continue;
                    }
                    $quote = null;
                }

                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $current .= $ch;

                continue;
            }

            if (($ch === '#' || ($ch === '-' && ($sql[$i + 1] ?? '') === '-'))
                && ($ch === '#' || preg_match('/^--(\s|$)/', substr(static::strVal($sql), $i, 3)))) {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $current .= "\n";

                continue;
            }

            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $tutup = strpos($sql, '*/', $i + 2);
                $i = $tutup === false ? $len : $tutup + 1;

                continue;
            }

            if ($ch === ';') {
                $trim = trim(static::strVal($current));
                if ($trim !== '') {
                    $statements[] = $trim;
                }
                $current = '';

                continue;
            }

            $current .= $ch;
        }

        $trim = trim(static::strVal($current));
        if ($trim !== '') {
            $statements[] = $trim;
        }

        return $statements;
    }

    /**
     * Restore database from SQL backup
     */
    public function restore(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }

        // Konfirmasi ketik RESTORE: menahan klik-kecelakaan, klik ganda, dan
        // form autofill; restore menimpa seluruh database sehingga konfirmasi
        // sadar (bukan sekadar tombol OK) wajib.
        if (strtoupper(trim(static::strVal($this->request->input('konfirmasi')))) !== 'RESTORE') {
            return $this->response->json([
                'status' => false,
                'message' => 'Konfirmasi diperlukan: ketik RESTORE pada kolom konfirmasi.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        // Throttle: satu restore per 2 menit, supaya spam/klik ganda tidak
        // menghajar server dan admin sempat menyadari restore yang salah kirim.
        $terakhir = static::intVal(Cache::get('absen_restore_terakhir', 0));
        if ($terakhir > 0 && time() - $terakhir < 120) {
            return $this->response->json([
                'status' => false,
                'message' => 'Restore baru saja dijalankan '.(time() - $terakhir).' detik lalu. Tunggu beberapa saat lagi.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $src = trim(static::strVal($this->request->input('src')));

        // resolveBackupFile() menahan path traversal (realpath), whitelist
        // awalan nama file, dan membatasi ekstensi ke .sql — arsip terkompresi
        // (.gz/.zip) dibaca sebagai teks menghasilkan byte acak yang bisa
        // lolos parser lalu dieksekusi sebagai SQL rusak.
        $filepath = $this->resolveBackupFile($src, ['.sql']);
        if ($filepath === null) {
            return $this->response->json([
                'status' => false,
                'message' => 'File backup tidak valid atau tidak ditemukan (hanya db_backup_*.sql / pre_restore_*.sql).',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $sql = file_get_contents($filepath);
        if ($sql === false || trim(static::strVal($sql)) === '') {
            return $this->response->json(['status' => false, 'message' => 'File backup kosong atau tidak bisa dibaca']);
        }

        // Dump yang dilaporkan tidak lengkap saat dibuat tidak boleh dipakai untuk
        // restore: DROP TABLE di dalamnya akan menyapu data sedangkan tabel yang
        // tadi dilewati tidak ikut dipulihkan.
        if (preg_match('/^'.preg_quote(static::DUMP_MARK_TIDAK_LENGKAP, '/').'/m', $sql)) {
            return $this->response->json([
                'status' => false,
                'message' => 'File ini ditandai sebagai backup TIDAK lengkap saat dibuat. Buat backup baru dulu, lalu restore yang lengkap.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        // Hanya terima dump buatan aplikasi ini (header eksplisit). Dump dari
        // alat lain, atau payload SQL arbitrer yang menyamar sebagai backup,
        // ditolak — buat backup baru dari halaman ini bila perlu.
        if (! str_starts_with(ltrim($sql), static::DUMP_HEADER)) {
            return $this->response->json([
                'status' => false,
                'message' => 'File ini bukan dump hasil backup aplikasi (header tidak dikenal). Buat backup baru dari halaman ini, lalu restore file tersebut.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        // Snapshot pre-restore wajib: bila gagal dibuat, restore dibatalkan —
        // lebih baik tidak terjadi apa-apa daripada menimpa data tanpa jalan
        // kembali.
        $snapshot = $this->buatDumpDatabase('pre_restore_'.date('Ymd_His').'.sql');
        if (! $snapshot['ok']) {
            return $this->response->json([
                'status' => false,
                'message' => 'Restore dibatalkan: gagal membuat snapshot keadaan saat ini ('.($snapshot['error'] ?? 'tidak diketahui').').',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        // Eksekusi per statement TANPA transaksi pembungkus: MySQL melakukan
        // implicit commit untuk DDL (DROP/CREATE/ALTER), sehingga begin/commit
        // tidak bisa membatalkan apa pun dan hanya memberi ilusi keamanan.
        // Pemulihan dari hasil yang rusak ditangani lewat snapshot pre-restore.
        $pdo = DB::connection()->getPdo();
        $berhasil = 0;
        $gagal = 0;
        $ditolak = 0;
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->pisahStatement($sql) as $stmt) {
            if (! $this->statementDiizinkan($stmt)) {
                // GRANT/CREATE USER/LOAD DATA dll. bukan bagian dump sekolah;
                // menolaknya mencegah privilege/OS diserang lewat file backup.
                $ditolak++;
                Log::warning('[Settings::restore] statement ditolak (di luar whitelist): '.substr(static::strVal($stmt), 0, 120));

                continue;
            }
            try {
                $pdo->exec($stmt);
                $berhasil++;
            } catch (\Throwable $e) {
                // Statement gagal dicatat lalu dilanjutkan: menghentikan di
                // tengah jalan justru meninggalkan database setengah jadi.
                $gagal++;
                Log::error('[Settings::restore] SQL error: '.$e->getMessage());
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        Cache::put('absen_restore_terakhir', time(), 600);

        $ringkasan = 'berhasil '.$berhasil.', gagal '.$gagal.', ditolak '.$ditolak;

        if ($gagal > 0 || $ditolak > 0) {
            $this->catatLog(5, 'Restore TIDAK lengkap dari '.$src.' ('.$ringkasan.')');

            return $this->response->json([
                'status' => false,
                'message' => 'Restore TIDAK lengkap ('.$ringkasan.'). Snapshot keadaan sebelum restore tersimpan sebagai '
                    .$snapshot['file'].'. Periksa log server sebelum mencoba lagi.',
                'snapshot' => $snapshot['file'],
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $this->catatLog(5, 'Restore database dari '.$src.' ('.$ringkasan.'), snapshot pre-restore: '.$snapshot['file']);

        return $this->response->json([
            'status' => true,
            'message' => 'Restore database berhasil ('.$ringkasan.'). Snapshot otomatis pre-restore: '.$snapshot['file'],
            'snapshot' => $snapshot['file'],
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    /**
     * Whitelist keyword pertama statement yang boleh dieksekusi saat restore.
     * Dump aplikasi hanya berisi statement di daftar ini; keyword seperti
     * GRANT/CREATE USER/LOAD DATA ditolak karena bukan bagian dump sekolah dan
     * berbahaya bila diselundupkan lewat file yang terlihat seperti backup.
     */
    private function statementDiizinkan(string $stmt): bool
    {
        preg_match('/^[A-Za-z]+/', ltrim($stmt), $m);

        return in_array(
            strtoupper(static::strVal($m[0] ?? '')),
            ['SET', 'USE', 'DROP', 'CREATE', 'ALTER', 'INSERT', 'REPLACE', 'DELETE', 'UPDATE', 'TRUNCATE', 'LOCK', 'UNLOCK', 'RENAME', 'START', 'BEGIN', 'COMMIT', 'ROLLBACK', 'ANALYZE', 'OPTIMIZE'],
            true
        );
    }

    /**
     * Download backup file
     */
    public function downloadBackup(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth');
        }

        $src = (string) ($this->request->query('src') ?? '');

        // Unduhan mencakup backup halaman ini + arsip cron db_*.sql.gz;
        // resolveBackupFile() memvalidasi nama, whitelist awalan, dan realpath
        // (anti path traversal).
        $filepath = $this->resolveBackupFile($src, null, ['db_backup_', 'files_backup_', 'pre_restore_', 'db_']);
        if ($filepath === null) {
            abort(404);
        }
        // File backup sering dibuat cron yang berjalan sebagai user lain; kalau
        // ownership/umask-nya tidak bisa dibaca PHP, DownloadResponse akan
        // gagal di tengah stream tanpa pesan yang jelas di log.
        if (! is_readable($filepath)) {
            Log::error('[Settings::downloadBackup] tidak bisa membaca '.$filepath
                .' — cek permission/owner file (dibuat cron sebagai user lain?).');
            abort(404);
        }

        // Laravel: response()->download() mengembalikan BinaryFileResponse yang
        // tidak punya setFileName(); nama file harus diberikan di parameter kedua.
        return $this->response->download($filepath, basename($filepath));
    }
}

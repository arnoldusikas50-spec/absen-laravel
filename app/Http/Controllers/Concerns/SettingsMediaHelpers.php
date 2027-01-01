<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Helper settings untuk SettingsController (SettingsMediaHelpers).
 */
trait SettingsMediaHelpers
{
    /**
     * Ubah src (URL/relatif) menjadi path relatif aman di dalam uploads/settings/.
     * Return null bila di luar direktori yang diizinkan (cegah path traversal).
     */
    private function resolveMediaPath(?string $src): ?string
    {
        if ($src === null || $src === '') {
            return null;
        }
        $rel = ltrim(str_replace(url('/'), '', $src), '/');
        $rel = str_replace('\\', '/', $rel);
        if (preg_match('#^https?://#i', $rel)) {
            return null;
        }
        if (strpos($rel, '..') !== false) {
            return null;
        }
        if (strpos($rel, 'uploads/settings/') !== 0) {
            return null;
        }
        $abs = realpath(public_path($rel));
        $root = realpath(public_path('uploads/settings'));
        if ($abs === false || $root === false || strpos($abs, $root) !== 0 || ! is_file($abs)) {
            return null;
        }
        $out = substr(static::strVal($abs), strlen(rtrim(public_path(), '/\\')) + 1);
        $out = str_replace('\\', '/', $out);

        return strpos($out, 'uploads/settings/') === 0 ? $out : null;
    }

    public function uploadFile(string $logo): mixed
    {
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        if (! in_array($logo, static::MEDIA_FIELDS, true)) {
            return $this->response->json(['status' => false, 'message' => 'Field media tidak valid']);
        }

        $file = $this->request->file('logo');
        $validationRule = [
            'logo' => [
                'label' => 'Image File',
                'rules' => 'required|file|image|mimetypes:image/jpeg,image/gif,image/png,image/webp|max:5120',
            ],
        ];

        if (! $this->validate($validationRule)) {
            $errors = $this->validation()->getErrors();
            $message = $errors['logo'] ?? 'File gambar tidak valid.';

            return $this->response->statusCode(422)->json([
                'status' => false,
                'message' => $message,
                'errors' => $errors,
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        if (! $file || ! $file->isValid()) {
            $message = $file ? $file->getErrorMessage() : 'Pilih file gambar untuk diunggah.';

            return $this->response->statusCode(422)->json([
                'status' => false,
                'message' => $message,
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $mimeMap = [
            'image/jpeg' => 'jpg', 'image/jpg' => 'jpg',
            'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        ];
        $ext = $mimeMap[$file->getMimeType()] ?? null;
        if ($ext === null) {
            return $this->response->statusCode(422)->json([
                'status' => false,
                'message' => 'Format gambar tidak didukung. Gunakan JPG, PNG, GIF, atau WEBP.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $uploadPath = public_path('uploads/settings');
        if (! is_dir($uploadPath) && ! mkdir($uploadPath, 0755, true) && ! is_dir($uploadPath)) {
            return $this->response->statusCode(500)->json([
                'status' => false,
                'message' => 'Folder uploads/settings tidak dapat dibuat. Periksa izin tulis folder public.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        // Nama unik mencegah browser memakai cache gambar lama setelah file diganti.
        $fileName = $logo.'.'.Str::uuid().'.'.$ext;
        $destination = $uploadPath.DIRECTORY_SEPARATOR.$fileName;

        try {
            $file->move($uploadPath, $fileName);
        } catch (\Throwable $e) {
            Log::error('[Settings::uploadFile] move '.$fileName.' gagal: '.$e->getMessage());

            return $this->response->statusCode(500)->json([
                'status' => false,
                'message' => 'File gagal disimpan ke server. Periksa izin tulis folder public/uploads/settings.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        if (! is_file($destination) || (int) @filesize($destination) === 0) {
            return $this->response->statusCode(500)->json([
                'status' => false,
                'message' => 'File gambar tidak ditemukan setelah proses unggah.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $relativePath = 'uploads/settings/'.$fileName;
        if (! $this->updateSettingRow([$logo => $relativePath])) {
            @unlink($destination);
            Log::error('[Settings::uploadFile] simpan path '.$relativePath.' ke setting gagal');

            return $this->response->statusCode(500)->json([
                'status' => false,
                'message' => 'File diterima, tetapi path-nya gagal disimpan ke pengaturan sekolah. File lama tetap dipertahankan.',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        // Bersihkan versi lama hanya setelah path baru berhasil tersimpan di database.
        foreach ((glob($uploadPath.DIRECTORY_SEPARATOR.$logo.'.*') ?: []) as $oldFile) {
            if (is_file($oldFile) && realpath($oldFile) !== realpath($destination)) {
                @unlink($oldFile);
            }
        }

        return $this->response->json([
            'status' => true,
            'src' => url($relativePath),
            'relative_path' => $relativePath,
            'filename' => $fileName,
            'type' => $file->getClientMimeType(),
            'size' => (int) @filesize($destination),
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    public function deleteFile(): mixed
    {
        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405);
        }
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $src = $this->request->input('src');
        $field = $this->request->input('field');

        if (empty($field) || ! in_array($field, static::MEDIA_FIELDS, true)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Field media tidak valid',
                'csrfName' => '_token',
                'csrfHash' => csrf_token(),
            ]);
        }

        $deletedFile = false;
        if (! empty($src)) {
            $rel = $this->resolveMediaPath(is_scalar($src) ? (string) $src : null);
            if ($rel !== null && is_file(public_path($rel))) {
                @unlink(public_path($rel));
                $deletedFile = true;
            }
        }

        // Hapus juga file fisik yang ada di direktori settings dengan prefix nama field
        $uploadPath = public_path('uploads/settings').DIRECTORY_SEPARATOR;
        $existing = glob($uploadPath.$field.'.*');
        if (! empty($existing)) {
            foreach ($existing as $oldFile) {
                if (is_file($oldFile)) {
                    @unlink($oldFile);
                    $deletedFile = true;
                }
            }
        }

        // Selalu sinkronkan DB agar kolom media dikosongkan
        $dbTersimpan = $this->updateSettingRow([$field => '']);

        if (! $dbTersimpan) {
            Log::error('[Settings::deleteFile] kosongkan kolom '.$field.' di setting gagal');
        }

        return $this->response->json([
            'status' => $dbTersimpan,
            'message' => $dbTersimpan
                ? ($deletedFile ? 'File media dihapus.' : 'Kolom media dikosongkan (file sudah tidak ada di server).')
                : 'File di server sudah dihapus, tapi datanya di pengaturan gagal dibersihkan. Isi form pengaturan lalu simpan lagi untuk membereskan.',
            'fileDeleted' => $deletedFile,
            'csrfName' => '_token',
            'csrfHash' => csrf_token(),
        ]);
    }

    private function normalizeMediaPath(mixed $path): string
    {
        $path = trim(static::strVal($path));
        if ($path === '') {
            return '';
        }

        $normalized = str_replace(url('/'), '', $path);

        return ltrim($normalized, '/');
    }
}

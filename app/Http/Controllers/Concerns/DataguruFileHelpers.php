<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Helper DataguruController untuk berkas guru: tanda tangan, foto,
 * dan dokumen pendukung.
 */
trait DataguruFileHelpers
{
    /**
     * Save signature image
     */
    public function save_signature(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $image = $this->request->input('image');
        if (! is_string($image)) {
            $image = '';
        }

        if (empty($image) || empty($id_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }

        // Batasi ukuran payload base64 ±700KB (≈500KB PNG) cegah DoS
        if (strlen(static::strVal($image)) > 700 * 1024) {
            return $this->response->json(['status' => false, 'message' => 'Gambar tanda tangan terlalu besar']);
        }

        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));
        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }
        if (! $guru->id_user) {
            return $this->response->json(['status' => false, 'message' => 'User ID tidak valid']);
        }

        if (! preg_match('/^data:image\/png;base64,/', $image)) {
            return $this->response->json(['status' => false, 'message' => 'Format gambar tidak valid']);
        }

        $image = preg_replace('#^data:image/\w+;base64,#i', '', $image) ?? '';
        $image = str_replace(' ', '+', $image);
        $data = base64_decode($image, true);

        if ($data === false || $data === '') {
            return $this->response->json(['status' => false, 'message' => 'Gagal decode gambar']);
        }

        // Pastikan benar file PNG (magic bytes), bukan skrip tersamar
        if (substr(static::strVal($data), 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return $this->response->json(['status' => false, 'message' => 'Format gambar tidak valid']);
        }

        $file_name = 'ttd_'.$id_guru.'_'.time().'.png';
        $dirPath = public_path().'/'.'uploads/users/'.$guru->id_user.'/profile/';

        if (! is_dir($dirPath)) {
            mkdir($dirPath, 0755, true);
        }

        $dbPath = 'uploads/users/'.$guru->id_user.'/profile/'.$file_name;

        if (file_put_contents(public_path().'/'.$dbPath, $data)) {
            if (! empty($guru->ttd) && file_exists(public_path().'/'.$guru->ttd)) {
                @unlink(public_path().'/'.$guru->ttd);
            }

            $this->updateMasterData('master_guru', ['ttd' => $dbPath], 'id_guru', $id_guru);

            return $this->response->json([
                'status' => true,
                'src' => url($dbPath),
                'message' => 'Tanda tangan berhasil disimpan',
            ]);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan file tanda tangan']);
    }

    /**
     * Delete signature
     */
    public function delete_ttd(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));

        if ($guru && ! empty($guru->ttd)) {
            if (file_exists(public_path().'/'.$guru->ttd)) {
                unlink(public_path().'/'.$guru->ttd);
            }
            $this->updateMasterData('master_guru', ['ttd' => null], 'id_guru', $id_guru);

            return $this->response->json(['status' => true, 'message' => 'Tanda tangan berhasil dihapus']);
        }

        return $this->response->json(['status' => false, 'message' => 'Tanda tangan tidak ditemukan']);
    }

    /**
     * Upload photo
     */
    public function uploadFile(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $file = $this->request->file('foto');
        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));

        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }

        if ($file && $file->isValid()) {
            $id_user = $guru->id_user;
            if (! $id_user) {
                return $this->response->json(['status' => false, 'message' => 'User ID null']);
            }

            // Validasi foto: JPG/PNG ≤ 2MB — cek MIME asli + is_image,
            // bukan hanya ekstensi nama file (mencegah polyglot/upload PHP).
            if ($file->getSize() > 2 * 1024 * 1024) {
                return $this->response->json(['status' => false, 'message' => 'Ukuran foto maksimal 2MB']);
            }
            if (! in_array($file->getMimeType(), ['image/jpeg', 'image/png'], true)) {
                return $this->response->json(['status' => false, 'message' => 'Format foto harus JPG/PNG']);
            }
            if (! in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png'], true)) {
                return $this->response->json(['status' => false, 'message' => 'Format foto harus JPG/PNG']);
            }

            $newName = $file->hashName();
            $pathDir = public_path().'/'.'uploads/users/'.$id_user.'/profile/';

            if (! is_dir($pathDir)) {
                mkdir($pathDir, 0755, true);
            }

            $file->move($pathDir, $newName);
            $dbPath = 'uploads/users/'.$id_user.'/profile/'.$newName;

            $this->updateMasterData('master_guru', ['foto' => $dbPath], 'id_guru', $id_guru);

            // Sync to Users Table
            $db = DB::connection();
            $db->table('users')->where('id', $id_user)->update(['foto' => $dbPath]);

            $this->saveAuditLog(2, 'Mengubah foto guru: '.$guru->nama_guru);

            return $this->response->json([
                'status' => true,
                'src' => url($dbPath),
                'filename' => $newName,
            ]);
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal upload foto']);
    }

    /**
     * Delete Profile Photo
     */
    public function delete_foto(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));

        if ($guru && $guru->foto && file_exists(public_path().'/'.$guru->foto)) {
            // Jangan hapus jika itu file default di assets
            if (strpos($guru->foto, 'assets/img/') === false) {
                @unlink(public_path().'/'.$guru->foto);
            }
        }

        $this->updateMasterData('master_guru', ['foto' => null], 'id_guru', $id_guru);

        // Sync Users
        if ($guru && $guru->id_user) {
            $db = DB::connection();
            $db->table('users')->where('id', $guru->id_user)->update(['foto' => null]);
        }

        return $this->response->json(['status' => true]);
    }

    /**
     * Normalisasi path hapus file: wajib di dalam uploads/ (cegah path traversal
     * seperti ../../.env yang bisa menghapus file sistem). Return null bila tak valid.
     */
    private function resolveDeletablePath(?string $src): ?string
    {
        if ($src === null || $src === '') {
            return null;
        }
        $rel = ltrim(str_replace(url('/'), '', $src), '/');
        // Tolak URL absolut luar, traversal, dan file di luar uploads/
        if (preg_match('#^https?://#i', $rel)) {
            return null;
        }
        if (strpos($rel, '..') !== false) {
            return null;
        }
        if (strpos($rel, 'uploads/') !== 0) {
            return null;
        }
        $abs = realpath(public_path().'/'.$rel);
        $uploadsRoot = realpath(public_path().'/'.'uploads');
        if ($abs === false || $uploadsRoot === false || strpos($abs, $uploadsRoot) !== 0 || ! is_file($abs)) {
            return null;
        }
        // public_path() . '/' berakhir '/' di Linux tapi '\' di Windows; potong dari akar yang
        // sudah dibersihkan lalu paksa separator maju agar sama dengan nilai kolom
        // foto. Irisannya dijaga: di luar uploads/ lebih baik ditolak.
        $out = substr(static::strVal($abs), strlen(rtrim(public_path().'/', '/\\')) + 1);
        $out = str_replace('\\', '/', $out);

        return strpos($out, 'uploads/') === 0 ? $out : null;
    }

    /**
     * Delete photo
     */
    public function deleteFile(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $src = $this->request->query('src');
        $file_path = $this->resolveDeletablePath($src);

        if ($file_path !== null && $file_path != 'assets/img/guru.png' && file_exists(public_path().'/'.$file_path)) {
            unlink(public_path().'/'.$file_path);
            $this->updateMasterData('master_guru', ['foto' => ''], 'id_guru', $id_guru);
            $this->saveAuditLog(3, 'Menghapus foto guru: '.$file_path);

            return $this->response->json(['status' => true]);
        }

        return $this->response->json(['status' => false]);
    }

    /**
     * Delete document
     */
    public function delete_dokumen(int $id_guru): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $src = $this->request->query('src');
        // Dokumen guru: path logis uploads/users/{id}/documents/{nama};
        // fisiknya bisa di disk private (baru) atau public_path (lama).
        $file_name = $this->logicalDokumenGuruPath(is_string($src) ? $src : null)
            ?? $this->resolveDeletablePath(is_string($src) ? $src : null);
        if ($file_name === null) {
            return $this->response->json(['status' => false, 'message' => 'Path file tidak valid']);
        }

        $guru = $this->masterModel->getGuruById(static::intVal($id_guru));
        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }
        $dokumen = json_decode($guru->dokumen ?? '{}', true);
        if (! is_array($dokumen)) {
            $dokumen = [];
        }

        // Identify category based on file name prefix
        $type = basename($file_name);
        $file_type = explode('_', $type)[0];
        if ($file_type == 'sert') {
            $file_type = 'sertifikat';
        }

        if (isset($dokumen[$file_type])) {
            if (is_array($dokumen[$file_type])) {
                $dokumen[$file_type] = array_values(array_filter($dokumen[$file_type], function ($item) use ($file_name) {
                    return $item !== $file_name;
                }));
            } else {
                unset($dokumen[$file_type]);
            }
        }

        $target = $this->resolveDokumenGuruPath($file_name) ?? public_path().'/'.$file_name;
        if (is_file($target)) {
            @unlink($target);
            $this->updateMasterData('master_guru', ['dokumen' => json_encode($dokumen)], 'id_guru', $id_guru);
            $this->saveAuditLog(3, 'Menghapus dokumen '.$file_type.' guru: '.$guru->nama_guru);
        }

        return $this->response->json([
            'status' => true,
            'message' => 'Dokumen berhasil dihapus',
            'dokumen' => $dokumen,
        ]);
    }
}

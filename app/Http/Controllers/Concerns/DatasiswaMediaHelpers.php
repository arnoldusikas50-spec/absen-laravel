<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper foto, unduh data, akun login, dan kartu RFID siswa.
 */
trait DatasiswaMediaHelpers
{
    /**
     * Photo Upload
     */
    public function uploadFile(int $id_siswa): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $file = $this->request->file('foto');
        if ($file && $file->isValid()) {
            $siswa = $this->masterModel->getSiswaById($id_siswa);
            if (! $siswa) {
                return $this->response->json(['status' => false, 'message' => 'Siswa tidak ditemukan']);
            }
            // Hanya gambar JPG/PNG ≤ 2MB (cegah upload skrip .php = RCE)
            // Cek MIME asli + is_image, bukan hanya ekstensi.
            if ($file->getSize() > 2 * 1024 * 1024) {
                return $this->response->json(['status' => false, 'message' => 'Ukuran foto maksimal 2MB']);
            }
            if (! in_array($file->getMimeType(), ['image/jpeg', 'image/png'], true)) {
                return $this->response->json(['status' => false, 'message' => 'Format foto harus JPG/PNG']);
            }
            if (! in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png'], true)) {
                return $this->response->json(['status' => false, 'message' => 'Format foto harus JPG/PNG']);
            }
            $safeNis = preg_replace('/[^0-9A-Za-z\-_]/', '', (string) ($siswa->nis ?? 'siswa'.$id_siswa));
            $newName = $safeNis.'.jpg';
            $file->move(public_path().'/'.'uploads/foto_siswa/', $newName);

            $this->updateMasterData('master_siswa', ['foto' => 'uploads/foto_siswa/'.$newName], 'id_siswa', $id_siswa);

            return $this->response->json([
                'status' => true,
                'src' => url('uploads/foto_siswa/'.$newName),
            ]);
        }

        return $this->respond(false, 'Gagal upload foto');
    }

    public function downloadData(int $id_kelas): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return $this->response->json(['status' => false, 'message' => 'TP/SMT aktif belum diset']);
        }

        $db = DB::connection();
        // Kolom eksplisit TANPA password/uid (dulu s.* membocorkan password plaintext)
        $siswas = $db->table('master_siswa as s')
            ->select('s.id_siswa', 's.nis', 's.nisn', 's.nama', 's.jenis_kelamin', 's.tempat_lahir', 's.tanggal_lahir', 's.agama', 's.alamat', 's.hp', 's.foto', 's.username', 'ks.id_kelas', 'c.nama_kelas')
            ->join('kelas_siswa as ks', 's.id_siswa', '=', 'ks.id_siswa')
            ->join('master_kelas as c', 'ks.id_kelas', '=', 'c.id_kelas')
            ->where('ks.id_tp', $tp->id_tp)
            ->where('ks.id_smt', $smt->id_smt)
            ->where('ks.id_kelas', static::intVal($id_kelas))
            ->get();

        foreach ($siswas as $ind => $siswa) {
            $siswa->no = ($ind + 1);
            $siswa->foto = ! empty($siswa->foto) && file_exists(public_path().'/'.$siswa->foto) ? url($siswa->foto) : url('assets/img/siswa_sm.png');
        }

        return $this->response->json(['status' => true, 'siswa' => $siswas]);
    }

    public function update_foto(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $input = $this->request->input('siswa');
        if (empty($input) || ! is_array($input)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada foto untuk diupdate']);
        }
        if (count($input) > 500) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 500 foto per batch']);
        }

        if (! is_dir(public_path().'/'.'uploads/foto_siswa/')) {
            mkdir(public_path().'/'.'uploads/foto_siswa/', 0755, true);
        }

        $db = DB::connection();
        $validIds = [];
        try {
            foreach ($db->table('master_siswa')->select('id_siswa')->get() as $r) {
                $validIds[static::intVal($r->id_siswa)] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[update_foto] preload: '.$e->getMessage());
        }

        $siswas = [];
        $skipped = 0;
        foreach ($input as $value) {
            if (! is_array($value) || empty($value['id_siswa']) || ! isset($validIds[static::intVal($value['id_siswa'])])) {
                $skipped++;

                continue;
            }
            $idSiswa = static::intVal($value['id_siswa']);
            $safeNis = preg_replace('/[^0-9A-Za-z\-_]/', '', trim(static::strVal($value['nis'] ?? 'siswa'.$idSiswa)));
            if ($safeNis === '') {
                $safeNis = 'siswa'.$idSiswa;
            }
            $fotoPath = 'uploads/foto_siswa/'.$safeNis.'.jpg';

            if (! empty($value['foto'])) {
                $ext = strtolower(trim(static::strVal($value['ext'] ?? 'jpg')));
                // Hanya jpg/png — ekstensi lain (mis. php) ditolak mentah-mentah
                if (! in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
                    $skipped++;

                    continue;
                }
                $raw = base64_decode(static::strVal($value['foto']), true);
                if ($raw === false || strlen(static::strVal($raw)) > 2 * 1024 * 1024) {
                    $skipped++;

                    continue;
                }
                // Pastikan benar file gambar (bukan skrip berekstensi gambar)
                $info = @getimagesizefromstring($raw);
                if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                    $skipped++;

                    continue;
                }
                $output_file = $safeNis.'.jpg';
                if (file_put_contents(public_path().'/'.'uploads/foto_siswa/'.$output_file, $raw) === false) {
                    $skipped++;

                    continue;
                }
                $fotoPath = 'uploads/foto_siswa/'.$output_file;
            }

            $siswas[] = [
                'id_siswa' => $idSiswa,
                'foto' => $fotoPath,
            ];
        }

        $tersimpan = 0;
        if (! empty($siswas)) {
            $tertulis = $this->masterModel->updateBatchData('master_siswa', $siswas, 'id_siswa');
            if ($tertulis === false) {
                Log::error('[Datasiswa::update_foto] updateBatch ditolak DB ('.count($siswas).' baris)');

                return $this->response->json([
                    'status' => false,
                    'message' => 'Foto gagal ditautkan ke data siswa. File gambarnya sudah tersimpan — ulangi menyimpan, dan bila berulang lapor ke pengembang.',
                ]);
            }
            $tersimpan = count($siswas);
        }

        return $this->response->json([
            'status' => $tersimpan > 0,
            'message' => $tersimpan > 0
                ? 'Berhasil memperbarui '.$tersimpan.' foto siswa'.($skipped > 0 ? " ({$skipped} dilewati)" : '')
                : 'Tidak ada foto yang tersimpan — semua baris dilewati ('.$skipped.' baris tidak valid).',
            'total' => $tersimpan,
        ]);
    }

    /**
     * Hapus foto profil siswa (kembalikan ke default gender).
     */
    public function delete_foto(int $id_siswa): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $siswa = $this->masterModel->getSiswaById(static::intVal($id_siswa));
        if (! $siswa) {
            return $this->response->json(['status' => false, 'message' => 'Siswa tidak ditemukan']);
        }

        if (! empty($siswa->foto)) {
            $rel = ltrim(static::strVal($siswa->foto), '/');
            // Hanya hapus file di dalam uploads/foto_siswa (jangan sentuh assets)
            if (strpos($rel, 'uploads/foto_siswa/') === 0 && strpos($rel, '..') === false && file_exists(public_path().'/'.$rel)) {
                @unlink(public_path().'/'.$rel);
            }
        }

        $this->updateMasterData('master_siswa', ['foto' => null], 'id_siswa', static::intVal($id_siswa));

        return $this->response->json(['status' => true, 'message' => 'Foto dihapus, kembali ke default']);
    }

    public function editLogin(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_siswa = static::intVal($this->request->input('id_siswa'));
        $password = static::strVal($this->request->input('password'));

        if (strlen(static::strVal($password)) < 6 || strlen(static::strVal($password)) > 72) {
            return $this->response->json(['status' => false, 'message' => 'Password 6–72 karakter']);
        }

        $siswa = $this->masterModel->getSiswaById($id_siswa);
        if (! $siswa) {
            return $this->response->json(['status' => false, 'message' => 'Siswa tidak ditemukan']);
        }

        // Password hanya disimpan sebagai hash di users; kolom legacy
        // master_siswa.password tidak lagi diisi.
        $db = DB::connection();
        $db->table('users')
            ->where('username', $siswa->username)
            ->update(['password' => Hash::make($password)]);

        return $this->response->json([
            'status' => true,
            'message' => 'Password berhasil diperbarui',
        ]);
    }

    public function data(): mixed
    {
        return $this->response->json(['data' => []]);
    }

    /**
     * Tautkan nomor kartu RFID ke siswa secara instan (Web NFC / USB RFID).
     */
    public function assignRfid(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $idSiswa = static::intVal($this->request->input('id_siswa'));
        $rfidRaw = trim(static::strVal($this->request->input('nomor_rfid')));
        $rfid = strtoupper(str_replace([':', ' ', '-'], '', $rfidRaw));

        if ($idSiswa <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Siswa tidak valid']);
        }

        $siswa = DB::table('master_siswa')->where('id_siswa', $idSiswa)->first();
        if (! $siswa) {
            return $this->response->json(['status' => false, 'message' => 'Data siswa tidak ditemukan']);
        }

        if ($rfid === '') {
            DB::table('master_siswa')->where('id_siswa', $idSiswa)->update(['nomor_rfid' => null]);

            return $this->response->json([
                'status' => true,
                'message' => 'Nomor kartu RFID siswa '.$siswa->nama.' berhasil dihapus',
                'nomor_rfid' => '',
                'id_siswa' => $idSiswa,
            ]);
        }

        // Cek duplikasi nomor_rfid pada siswa lain
        $duplicateSiswa = DB::table('master_siswa')
            ->where('id_siswa', '!=', $idSiswa)
            ->where(function ($q) use ($rfid, $rfidRaw) {
                $q->where('nomor_rfid', $rfid)
                    ->orWhere('nomor_rfid', $rfidRaw)
                    ->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [strtolower(static::strVal($rfid))]);
            })
            ->first();

        if ($duplicateSiswa) {
            return $this->response->json([
                'status' => false,
                'message' => 'Kartu RFID ini ('.$rfid.') sudah terdaftar atas nama siswa: '.$duplicateSiswa->nama.' (NIS: '.$duplicateSiswa->nis.')',
            ]);
        }

        // Cek duplikasi pada data guru/GTK
        if (Schema::hasTable('master_guru') && Schema::hasColumn('master_guru', 'nomor_rfid')) {
            $duplicateGuru = DB::table('master_guru')
                ->where(function ($q) use ($rfid, $rfidRaw) {
                    $q->where('nomor_rfid', $rfid)
                        ->orWhere('nomor_rfid', $rfidRaw)
                        ->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [strtolower(static::strVal($rfid))]);
                })
                ->first();

            if ($duplicateGuru) {
                return $this->response->json([
                    'status' => false,
                    'message' => 'Kartu RFID ini ('.$rfid.') sudah terdaftar atas nama Guru/GTK: '.$duplicateGuru->nama_guru,
                ]);
            }
        }

        DB::table('master_siswa')->where('id_siswa', $idSiswa)->update(['nomor_rfid' => $rfid]);

        return $this->response->json([
            'status' => true,
            'message' => 'Kartu RFID '.$rfid.' berhasil disimpan untuk '.$siswa->nama,
            'nomor_rfid' => $rfid,
            'id_siswa' => $idSiswa,
            'nama' => $siswa->nama,
        ]);
    }

    /**
     * Ambil daftar siswa berdasarkan kelas (untuk modal Scan NFC Cepat).
     */
    public function getSiswaByKelas(?int $idKelas = null): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        if (! $tp || ! $smt) {
            return $this->response->json(['status' => false, 'lists' => []]);
        }

        $idKelas = static::intVal($idKelas);
        $db = DB::connection();

        $query = $db->table('master_siswa as a')
            ->select('a.id_siswa', 'a.nama', 'a.nis', 'a.nisn', 'a.nomor_rfid', 'f.nama_kelas', 'a.foto')
            ->leftJoin('kelas_siswa as d', function ($join) use ($tp, $smt) {
                $join->on('d.id_siswa', '=', 'a.id_siswa')
                    ->where('d.id_tp', '=', static::intVal($tp->id_tp))
                    ->where('d.id_smt', '=', static::intVal($smt->id_smt));
            })
            ->leftJoin('master_kelas as f', 'f.id_kelas', '=', 'd.id_kelas')
            ->orderBy('a.nama', 'asc');

        if ($idKelas > 0) {
            $query->where('d.id_kelas', $idKelas);
        }

        $lists = $query->get()->all();

        foreach ($lists as $item) {
            $item->foto = $item->foto && file_exists(public_path().'/'.$item->foto)
                ? url($item->foto)
                : url('assets/img/siswa_sm.png');
        }

        return $this->response->json([
            'status' => true,
            'lists' => $lists,
        ]);
    }
}

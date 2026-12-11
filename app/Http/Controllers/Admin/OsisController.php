<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\OsisModel;
use App\Services\KartuSiswaFormatter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Controller modul Kartu Anggota OSIS.
 *
 * Mengelola:
 * - Periode bakti OSIS (masa kepengurusan)
 * - Struktur jabatan OSIS (Ketua, Wakil, Sekretaris, Bendahara, dll.)
 * - Anggota OSIS (pilih dari data siswa)
 * - Cetak kartu anggota OSIS
 */
class OsisController extends BaseController
{
    /**
     * Halaman utama: kelola anggota OSIS + navigasi ke pengaturan lainnya.
     */
    public function index(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth')->with('error', 'Silakan login terlebih dahulu');
        }

        $user = $this->getUser();
        $setting = $this->getSettingRow();
        $tpSmt = $this->getTpSmt();

        $idPeriode = (int) ($this->request->query('id_periode') ?? 0);
        $idJabatan = (int) ($this->request->query('id_jabatan') ?? 0);

        $periodeAktif = OsisModel::getPeriodeAktif();
        if ($idPeriode === 0 && $periodeAktif) {
            $idPeriode = static::intVal($periodeAktif->id_periode);
        }

        $anggotaList = OsisModel::getAnggotaList($idPeriode > 0 ? $idPeriode : null, $idJabatan > 0 ? $idJabatan : null);
        $jabatanList = OsisModel::getJabatanList();
        $periodeList = OsisModel::getPeriodeList();

        $data = [
            'judul' => 'Kartu Anggota OSIS',
            'user' => $user,
            'setting' => $setting,
            'tp_active' => $tpSmt->tp ?? null,
            'smt_active' => $tpSmt->smt ?? null,
            'anggota_list' => $anggotaList,
            'jabatan_list' => $jabatanList,
            'periode_list' => $periodeList,
            'periode_aktif' => $periodeAktif,
            'id_periode' => $idPeriode,
            'id_jabatan' => $idJabatan,
            'logo_url' => $this->resolveLogoUrl($setting),
            'stampel_url' => $this->resolveStampelUrl($setting),
        ];

        return $this->renderView('admin.presensi.osis.index', $data);
    }

    // ── ANGGOTA: CRUD ──────────────────────────────────────────────

    /**
     * Form tambah anggota (pilih siswa) — AJAX modal atau page.
     */
    public function createAnggota(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth')->with('error', 'Silakan login terlebih dahulu');
        }

        $setting = $this->getSettingRow();
        $tpSmt = $this->getTpSmt();
        $periodeAktif = OsisModel::getPeriodeAktif();
        $jabatanList = OsisModel::getJabatanList();
        $periodeList = OsisModel::getPeriodeList();

        // Ambil daftar siswa untuk dipilih
        $siswaList = $this->getSiswaForDropdown();

        $data = [
            'judul' => 'Tambah Anggota OSIS',
            'user' => $this->getUser(),
            'setting' => $setting,
            'tp_active' => $tpSmt->tp ?? null,
            'smt_active' => $tpSmt->smt ?? null,
            'siswa_list' => $siswaList,
            'jabatan_list' => $jabatanList,
            'periode_list' => $periodeList,
            'periode_aktif' => $periodeAktif,
            'logo_url' => $this->resolveLogoUrl($setting),
        ];

        return $this->renderView('admin.presensi.osis.anggota_form', $data);
    }

    /**
     * Simpan anggota baru.
     */
    public function storeAnggota(): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $idSiswa = (int) $this->request->post('id_siswa');
        $idJabatan = (int) $this->request->post('id_jabatan');
        $idPeriode = (int) $this->request->post('id_periode');
        $status = $this->request->post('status') ?? 'aktif';
        $tanggalBergabung = $this->request->post('tanggal_bergabung') ?: now()->toDateString();
        $catatan = $this->request->post('catatan');
        $namaTampilan = trim((string) $this->request->post('nama_tampilan'));

        if ($idSiswa <= 0) {
            return $this->respond(false, 'Pilih siswa terlebih dahulu.', null, null, 422);
        }

        if (mb_strlen(static::strVal($namaTampilan)) > 100) {
            return $this->respond(false, 'Nama tampilan kartu maksimal 100 karakter.', null, null, 422);
        }

        // Cek duplikasi (siswa yang sudah ada di periode yang sama)
        if (OsisModel::isSiswaAnggota($idSiswa, $idPeriode > 0 ? $idPeriode : null)) {
            return $this->respond(false, 'Siswa ini sudah terdaftar sebagai anggota pada periode tersebut.', null, null, 422);
        }

        // Foto profil khusus OSIS (opsional, terpisah dari foto siswa)
        $fotoProfil = null;
        $fileFoto = $this->request->file('foto_profil');
        if ($fileFoto) {
            $hasilFoto = $this->uploadFotoProfil($fileFoto, $idSiswa);
            if (! $hasilFoto['ok']) {
                return $this->respond(false, $hasilFoto['message'], null, null, 422);
            }
            $fotoProfil = $hasilFoto['path'];
        }

        $noAnggota = OsisModel::generateNoAnggota($idPeriode > 0 ? $idPeriode : (OsisModel::getPeriodeAktif()->id_periode ?? 0));

        $tpSmt = $this->getTpSmt();

        $id = OsisModel::saveAnggota([
            'id_siswa' => $idSiswa,
            'id_jabatan' => $idJabatan > 0 ? $idJabatan : null,
            'id_periode' => $idPeriode > 0 ? $idPeriode : (OsisModel::getPeriodeAktif()->id_periode ?? null),
            'id_tp' => $tpSmt->tp->id_tp ?? null,
            'id_smt' => $tpSmt->smt->id_smt ?? null,
            'no_anggota' => $noAnggota,
            'tanggal_bergabung' => $tanggalBergabung,
            'status' => $status,
            'catatan' => $catatan,
            'nama_tampilan' => $namaTampilan !== '' ? $namaTampilan : null,
            'foto_profil' => $fotoProfil,
        ]);

        if ($id > 0) {
            $this->saveAuditLog(1, "Tambah anggota OSIS (ID: {$id})");

            return $this->respond(true, 'Anggota OSIS berhasil ditambahkan.');
        }

        $this->hapusFileFotoProfil($fotoProfil);

        return $this->respond(false, 'Gagal menambah anggota OSIS.', null, null, 500);
    }

    /**
     * Form edit anggota.
     */
    public function editAnggota(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth')->with('error', 'Silakan login terlebih dahulu');
        }

        $anggota = OsisModel::getAnggotaById($id);
        if (! $anggota) {
            return $this->respond(false, 'Anggota tidak ditemukan.', null, null, 404);
        }

        $setting = $this->getSettingRow();
        $tpSmt = $this->getTpSmt();
        $jabatanList = OsisModel::getJabatanList();
        $periodeList = OsisModel::getPeriodeList();

        $data = [
            'judul' => 'Edit Anggota OSIS',
            'user' => $this->getUser(),
            'setting' => $setting,
            'tp_active' => $tpSmt->tp ?? null,
            'smt_active' => $tpSmt->smt ?? null,
            'anggota' => $anggota,
            'siswa_list' => [],
            'jabatan_list' => $jabatanList,
            'periode_list' => $periodeList,
            'logo_url' => $this->resolveLogoUrl($setting),
        ];

        return $this->renderView('admin.presensi.osis.anggota_form', $data);
    }

    /**
     * Update anggota.
     */
    public function updateAnggota(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $idJabatan = (int) $this->request->post('id_jabatan');
        $idPeriode = (int) $this->request->post('id_periode');
        $status = $this->request->post('status') ?? 'aktif';
        $tanggalBergabung = $this->request->post('tanggal_bergabung');
        $tanggalSelesai = $this->request->post('tanggal_selesai') ?: null;
        $noAnggota = $this->request->post('no_anggota');
        $catatan = $this->request->post('catatan');
        $namaTampilan = trim((string) $this->request->post('nama_tampilan'));

        if (mb_strlen(static::strVal($namaTampilan)) > 100) {
            return $this->respond(false, 'Nama tampilan kartu maksimal 100 karakter.', null, null, 422);
        }

        $anggotaLama = OsisModel::getAnggotaById($id);
        $fotoLama = $anggotaLama->foto_profil ?? null;

        $data = [
            'id_jabatan' => $idJabatan > 0 ? $idJabatan : null,
            'id_periode' => $idPeriode > 0 ? $idPeriode : null,
            'status' => $status,
            'tanggal_bergabung' => $tanggalBergabung,
            'tanggal_selesai' => $tanggalSelesai,
            'no_anggota' => $noAnggota,
            'catatan' => $catatan,
            'nama_tampilan' => $namaTampilan !== '' ? $namaTampilan : null,
        ];

        // Foto profil khusus: ganti dengan unggahan baru, atau hapus bila dicentang.
        $pathFotoBaru = null;
        $fileFoto = $this->request->file('foto_profil');
        if ($fileFoto) {
            $hasilFoto = $this->uploadFotoProfil($fileFoto, static::intVal($anggotaLama->id_siswa ?? 0));
            if (! $hasilFoto['ok']) {
                return $this->respond(false, $hasilFoto['message'], null, null, 422);
            }
            $pathFotoBaru = $hasilFoto['path'];
            $data['foto_profil'] = $pathFotoBaru;
        } elseif ((string) $this->request->post('hapus_foto_profil') === '1') {
            $data['foto_profil'] = null;
        }

        if (OsisModel::updateAnggota($id, $data)) {
            if ($pathFotoBaru !== null || array_key_exists('foto_profil', $data)) {
                $this->hapusFileFotoProfil($fotoLama);
            }
            $this->saveAuditLog(2, "Update anggota OSIS (ID: {$id})");

            return $this->respond(true, 'Anggota OSIS berhasil diperbarui.', null, null, 200);
        }

        $this->hapusFileFotoProfil($pathFotoBaru);

        return $this->respond(false, 'Gagal memperbarui anggota.', null, null, 500);
    }

    /**
     * Hapus anggota.
     */
    public function deleteAnggota(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $fotoProfilLama = OsisModel::getAnggotaById($id)->foto_profil ?? null;

        if (OsisModel::deleteAnggota($id)) {
            $this->hapusFileFotoProfil($fotoProfilLama);
            $this->saveAuditLog(3, "Hapus anggota OSIS (ID: {$id})");

            return $this->respond(true, 'Anggota OSIS berhasil dihapus.', null, null, 200);
        }

        return $this->respond(false, 'Gagal menghapus anggota.', null, null, 500);
    }

    // ── JABATAN: CRUD ──────────────────────────────────────────────

    public function jabatan(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth')->with('error', 'Silakan login terlebih dahulu');
        }

        $setting = $this->getSettingRow();
        $tpSmt = $this->getTpSmt();
        $jabatanList = OsisModel::getJabatanList();

        $data = [
            'judul' => 'Struktur Jabatan OSIS',
            'user' => $this->getUser(),
            'setting' => $setting,
            'tp_active' => $tpSmt->tp ?? null,
            'smt_active' => $tpSmt->smt ?? null,
            'jabatan_list' => $jabatanList,
            'logo_url' => $this->resolveLogoUrl($setting),
        ];

        return $this->renderView('admin.presensi.osis.jabatan', $data);
    }

    public function storeJabatan(): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $namaJabatan = trim((string) $this->request->post('nama_jabatan'));
        if ($namaJabatan === '') {
            return $this->respond(false, 'Nama jabatan wajib diisi.', null, null, 422);
        }

        $id = OsisModel::saveJabatan([
            'nama_jabatan' => $namaJabatan,
            'singkatan' => trim((string) $this->request->post('singkatan')) ?: null,
            'urutan' => (int) ($this->request->post('urutan') ?? 0),
            'deskripsi' => trim((string) $this->request->post('deskripsi')) ?: null,
        ]);

        if ($id > 0) {
            $this->saveAuditLog(1, "Tambah jabatan OSIS: {$namaJabatan}");

            return $this->respond(true, 'Jabatan berhasil ditambahkan.', null, null, 200);
        }

        return $this->respond(false, 'Gagal menambah jabatan.', null, null, 500);
    }

    public function updateJabatan(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $data = [
            'nama_jabatan' => trim((string) $this->request->post('nama_jabatan')),
            'singkatan' => trim((string) $this->request->post('singkatan')) ?: null,
            'urutan' => (int) ($this->request->post('urutan') ?? 0),
            'deskripsi' => trim((string) $this->request->post('deskripsi')) ?: null,
        ];

        if (OsisModel::updateJabatan($id, $data)) {
            return $this->respond(true, 'Jabatan berhasil diperbarui.', null, null, 200);
        }

        return $this->respond(false, 'Gagal memperbarui jabatan.', null, null, 500);
    }

    public function deleteJabatan(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        if (OsisModel::deleteJabatan($id)) {
            $this->saveAuditLog(3, "Hapus jabatan OSIS (ID: {$id})");

            return $this->respond(true, 'Jabatan berhasil dihapus.', null, null, 200);
        }

        return $this->respond(false, 'Tidak dapat menghapus jabatan yang masih digunakan oleh anggota.', null, null, 422);
    }

    // ── PERIODE: CRUD ──────────────────────────────────────────────

    public function periode(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth')->with('error', 'Silakan login terlebih dahulu');
        }

        $setting = $this->getSettingRow();
        $tpSmt = $this->getTpSmt();
        $periodeList = OsisModel::getPeriodeList();

        $data = [
            'judul' => 'Masa Bakti OSIS',
            'user' => $this->getUser(),
            'setting' => $setting,
            'tp_active' => $tpSmt->tp ?? null,
            'smt_active' => $tpSmt->smt ?? null,
            'periode_list' => $periodeList,
            'logo_url' => $this->resolveLogoUrl($setting),
        ];

        return $this->renderView('admin.presensi.osis.periode', $data);
    }

    public function storePeriode(): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $data = [
            'nama_periode' => trim((string) $this->request->post('nama_periode')) ?: null,
            'tahun_mulai' => trim((string) $this->request->post('tahun_mulai')) ?: null,
            'tahun_selesai' => trim((string) $this->request->post('tahun_selesai')) ?: null,
            'tanggal_mulai' => $this->request->post('tanggal_mulai') ?: null,
            'tanggal_selesai' => $this->request->post('tanggal_selesai') ?: null,
            'pembina' => trim((string) $this->request->post('pembina')) ?: null,
            'nip_pembina' => trim((string) $this->request->post('nip_pembina')) ?: null,
            'ketua_umum' => trim((string) $this->request->post('ketua_umum')) ?: null,
            'motto' => trim((string) $this->request->post('motto')) ?: null,
            'status' => $this->request->post('status') ?? 'aktif',
        ];

        $id = OsisModel::savePeriode($data);

        if ($id > 0) {
            // Jika status aktif, nonaktifkan periode lain
            if ($data['status'] === 'aktif') {
                OsisModel::setPeriodeAktif($id);
            }
            $this->saveAuditLog(1, "Tambah periode OSIS (ID: {$id})");

            return $this->respond(true, 'Periode bakti berhasil ditambahkan.', null, null, 200);
        }

        return $this->respond(false, 'Gagal menambah periode.', null, null, 500);
    }

    public function updatePeriode(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $data = [
            'nama_periode' => trim((string) $this->request->post('nama_periode')) ?: null,
            'tahun_mulai' => trim((string) $this->request->post('tahun_mulai')) ?: null,
            'tahun_selesai' => trim((string) $this->request->post('tahun_selesai')) ?: null,
            'tanggal_mulai' => $this->request->post('tanggal_mulai') ?: null,
            'tanggal_selesai' => $this->request->post('tanggal_selesai') ?: null,
            'pembina' => trim((string) $this->request->post('pembina')) ?: null,
            'nip_pembina' => trim((string) $this->request->post('nip_pembina')) ?: null,
            'ketua_umum' => trim((string) $this->request->post('ketua_umum')) ?: null,
            'motto' => trim((string) $this->request->post('motto')) ?: null,
            'status' => $this->request->post('status') ?? 'aktif',
        ];

        if (OsisModel::updatePeriode($id, $data)) {
            if ($data['status'] === 'aktif') {
                OsisModel::setPeriodeAktif($id);
            }

            return $this->respond(true, 'Periode bakti berhasil diperbarui.', null, null, 200);
        }

        return $this->respond(false, 'Gagal memperbarui periode.', null, null, 500);
    }

    public function deletePeriode(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        if (OsisModel::deletePeriode($id)) {
            $this->saveAuditLog(3, "Hapus periode OSIS (ID: {$id})");

            return $this->respond(true, 'Periode bakti berhasil dihapus.', null, null, 200);
        }

        return $this->respond(false, 'Tidak dapat menghapus periode yang masih memiliki anggota.', null, null, 422);
    }

    // ── CETAK KARTU ────────────────────────────────────────────────

    /**
     * Halaman cetak kartu anggota OSIS.
     */
    public function cetak(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth')->with('error', 'Silakan login terlebih dahulu');
        }

        $setting = $this->getSettingRow();
        $tpSmt = $this->getTpSmt();

        $idPeriode = (int) ($this->request->query('id_periode') ?? 0);
        $idJabatan = (int) ($this->request->query('id_jabatan') ?? 0);

        $periodeAktif = OsisModel::getPeriodeAktif();
        if ($idPeriode === 0 && $periodeAktif) {
            $idPeriode = static::intVal($periodeAktif->id_periode);
        }

        $anggotaList = OsisModel::getAnggotaList($idPeriode > 0 ? $idPeriode : null, $idJabatan > 0 ? $idJabatan : null);

        // Bangun data kartu untuk setiap anggota
        $kartuList = [];
        foreach ($anggotaList as $a) {
            if (! isset($a->nama)) {
                continue;
            }

            $siswa = (object) [
                'id_siswa' => $a->id_siswa,
                'nama' => OsisModel::namaKartu($a),
                'nis' => $a->nis,
                'nisn' => $a->nisn,
                'jenis_kelamin' => $a->jenis_kelamin,
                'tempat_lahir' => $a->tempat_lahir,
                'tanggal_lahir' => $a->tanggal_lahir,
                'alamat' => $a->alamat,
                'foto' => $a->foto,
                'foto_url' => OsisModel::resolveFotoProfilUrl($a),
                // QR absen di sisi belakang: nomor yang sama dengan kartu
                // siswa (RFID → NIS → NISN → id_siswa) supaya pemindaian di
                // scanner presensi mengenali siswa yang sama.
                'qr_value' => KartuSiswaController::nomorKartuSiswa($a),
                // Barcode di samping QR tetap No. Anggota OSIS (identitas
                // keanggotaan), bukan nomor absen.
                'barcode_value' => $a->no_anggota ?? ($a->nis ?? $a->nisn ?? static::strVal($a->id_siswa)),
            ];

            $kartuList[] = (object) [
                'anggota' => $a,
                'siswa' => $siswa,
                'ttl' => KartuSiswaFormatter::ttl($siswa),
                'nomor_siswa' => KartuSiswaFormatter::nomorSiswa($siswa),
                'no_anggota' => $a->no_anggota ?? '-',
                'jabatan' => $a->nama_jabatan ?? 'Anggota',
                'singkatan' => $a->singkatan ?? '',
                'periode_nama' => $a->nama_periode ?? ($a->tahun_mulai && $a->tahun_selesai ? $a->tahun_mulai.'/'.$a->tahun_selesai : ''),
                'motto' => $periodeAktif->motto ?? null,
            ];
        }

        $data = [
            'judul' => 'Cetak Kartu Anggota OSIS',
            'setting' => $setting,
            'tp_active' => $tpSmt->tp ?? null,
            'smt_active' => $tpSmt->smt ?? null,
            'kartu_list' => $kartuList,
            'periode_aktif' => $periodeAktif,
            'id_periode' => $idPeriode,
            'id_jabatan' => $idJabatan,
            'logo_url' => $this->resolveLogoUrl($setting),
            'stampel_url' => $this->resolveStampelUrl($setting),
        ];

        return $this->renderView('admin.presensi.osis.cetak', $data);
    }

    // ── HELPER ─────────────────────────────────────────────────────

    /**
     * Simpan foto profil khusus OSIS ke uploads/osis_profil/.
     * Validasi mengikuti pola upload foto siswa: JPG/PNG ≤ 2MB (MIME asli).
     *
     * @return array{ok: bool, path: ?string, message: string}
     */
    private function uploadFotoProfil(?UploadedFile $file, int $idSiswa): array
    {
        if (! $file || ! $file->isValid()) {
            return ['ok' => false, 'path' => null, 'message' => 'File foto tidak valid.'];
        }

        if ($file->getSize() > 2 * 1024 * 1024) {
            return ['ok' => false, 'path' => null, 'message' => 'Ukuran foto profil maksimal 2MB.'];
        }

        if (! in_array($file->getMimeType(), ['image/jpeg', 'image/png'], true)) {
            return ['ok' => false, 'path' => null, 'message' => 'Format foto profil harus JPG/PNG.'];
        }

        if (! in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png'], true)) {
            return ['ok' => false, 'path' => null, 'message' => 'Format foto profil harus JPG/PNG.'];
        }

        $ext = $file->getMimeType() === 'image/png' ? 'png' : 'jpg';
        $namaFile = 'osis_'.$idSiswa.'_'.date('YmdHis').'_'.substr(md5(uniqid('', true)), 0, 6).'.'.$ext;
        $dir = public_path('uploads/osis_profil');

        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return ['ok' => false, 'path' => null, 'message' => 'Folder upload foto tidak dapat dibuat.'];
        }

        try {
            $file->move($dir, $namaFile);
        } catch (\Throwable $e) {
            return ['ok' => false, 'path' => null, 'message' => 'File foto profil gagal disimpan ke server.'];
        }

        return ['ok' => true, 'path' => 'uploads/osis_profil/'.$namaFile, 'message' => ''];
    }

    /**
     * Hapus berkas foto profil khusus (hanya di dalam uploads/osis_profil/).
     */
    private function hapusFileFotoProfil(?string $rel): void
    {
        $rel = trim(static::strVal($rel));

        if ($rel === '' || ! str_starts_with($rel, 'uploads/osis_profil/') || str_contains($rel, '..')) {
            return;
        }

        $path = public_path($rel);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Ambil daftar siswa untuk dropdown pilihan anggota.
     *
     * @return array<int, \stdClass>
     */
    private function getSiswaForDropdown(): array
    {
        try {
            if (! Schema::hasTable('master_siswa')) {
                return [];
            }

            return DB::table('master_siswa')
                ->select('id_siswa', 'nis', 'nisn', 'nama', 'jenis_kelamin')
                ->whereNull('deleted_at')
                ->orderBy('nama')
                ->get()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function resolveLogoUrl(?object $setting): string
    {
        return KartuSiswaController::resolveLogoUrl($setting);
    }

    private function resolveStampelUrl(?object $setting): ?string
    {
        return KartuSiswaController::resolveStampelUrl($setting);
    }
}

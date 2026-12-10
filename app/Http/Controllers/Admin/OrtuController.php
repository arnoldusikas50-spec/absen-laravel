<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AuditLogModel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin: akun orang tua (role 'ortu'), tautan ke anak, dan persetujuan
 * pengajuan izin/sakit siswa dari portal orang tua.
 */
class OrtuController extends BaseController
{
    public function index(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $users = [];
        $pengajuan = [];
        $tautan = [];

        try {
            if (Schema::hasTable('users') && Schema::hasTable('users_groups') && Schema::hasTable('groups')) {
                $users = $db->table('users as u')
                    ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                    ->join('groups as g', 'g.id', '=', 'ug.group_id')
                    ->leftJoin('ortu_anak as oa', 'oa.user_id', '=', 'u.id')
                    ->select('u.id', 'u.username', 'u.first_name', 'u.last_name', 'u.email', 'u.active', DB::raw('COUNT(oa.id) as jumlah_anak'))
                    ->where('g.name', 'ortu')
                    ->groupBy('u.id', 'u.username', 'u.first_name', 'u.last_name', 'u.email', 'u.active')
                    ->orderBy('u.username')
                    ->get()
                    ->all();
            }

            if (Schema::hasTable('ortu_anak') && Schema::hasTable('master_siswa')) {
                $tautan = $db->table('ortu_anak as oa')
                    ->join('master_siswa as s', 's.id_siswa', '=', 'oa.id_siswa')
                    ->select('oa.user_id', 'oa.id_siswa', 'oa.hubungan', 's.nama as nama_siswa', 's.nis')
                    ->orderBy('s.nama')
                    ->get()
                    ->all();
            }

            if (Schema::hasTable('izin_siswa_pengajuan') && Schema::hasTable('master_siswa')) {
                $pengajuan = $db->table('izin_siswa_pengajuan as p')
                    ->join('master_siswa as s', 's.id_siswa', '=', 'p.id_siswa')
                    ->leftJoin('users as u', 'u.id', '=', 'p.user_ortu_id')
                    ->select('p.*', 's.nama as nama_siswa', 'u.username as username_ortu')
                    ->orderByDesc('p.created_at')
                    ->limit(50)
                    ->get()
                    ->all();
            }
        } catch (\Throwable $e) {
            Log::error('[AdminOrtu] muat daftar gagal: '.$e->getMessage());
        }

        return view('admin.presensi.ortu', [
            'users' => $users,
            'pengajuan' => $pengajuan,
            'tautan' => $tautan,
            'judul' => 'Akun Orang Tua',
            'subjudul' => 'Portal orang tua/wali dan persetujuan izin siswa',
            'user' => $this->getUser(),
            'setting' => $this->getSettingRow(),
        ]);
    }

    /**
     * Buat akun ortu baru + tautkan anak berdasarkan daftar NIS/NISN.
     * Password awal ditetapkan admin; akun ditandai wajib ganti
     * (must_change_password) sehingga wajib diganti saat login pertama.
     */
    public function store(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $balik = static fn (string $pesan, bool $error = true) => redirect()->to('admin/ortu')->with($error ? 'error' : 'success', $pesan);

        $username = trim(static::strVal($this->request->input('username')));
        $password = static::strVal($this->request->input('password'));
        $nama = mb_substr(trim(static::strVal($this->request->input('nama'))), 0, 100);
        $email = strtolower(trim(static::strVal($this->request->input('email'))));
        $hubungan = mb_substr(trim(static::strVal($this->request->input('hubungan'))), 0, 30);

        if (preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username) !== 1) {
            return $balik('Username 3-50 karakter, hanya huruf, angka, titik, garis bawah, atau tanda hubung.');
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            return $balik('Password awal minimal 8 karakter.');
        }

        $db = DB::connection();
        if ($db->table('users')->where('username', $username)->count() > 0) {
            return $balik('Username sudah dipakai akun lain.');
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $balik('Format email tidak valid.');
        }

        $anakIds = $this->idSiswaDariDaftarNis(static::strVal($this->request->input('nis_list')));
        if ($anakIds === []) {
            return $balik('Tidak ada NIS/NISN anak yang cocok di daftar. Akun tidak dibuat — periksa kembali nomornya.');
        }

        try {
            DB::beginTransaction();

            $groupId = $this->pastikanGrupOrtu($db);
            $namaParts = preg_split('/\s+/', $nama, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            $insertUser = $this->flagWajibGanti([
                'username' => $username,
                'password' => Hash::make($password),
                'first_name' => $namaParts[0] ?? $username,
                'last_name' => count($namaParts) > 1 ? implode(' ', array_slice($namaParts, 1)) : '',
                'email' => $email !== '' ? $email : null,
                'active' => 1,
                'ip_address' => (string) ($this->request->ip() ?? ''),
                'created_on' => time(),
            ]);
            $db->table('users')->insert($insertUser);
            $userId = (int) DB::getPdo()->lastInsertId();

            $db->table('users_groups')->insert(['user_id' => $userId, 'group_id' => $groupId]);

            foreach ($anakIds as $idSiswa) {
                $db->table('ortu_anak')->insertOrIgnore([
                    'user_id' => $userId,
                    'id_siswa' => $idSiswa,
                    'hubungan' => $hubungan !== '' ? $hubungan : null,
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[AdminOrtu] buat akun gagal: '.$e->getMessage());

            return $balik('Gagal membuat akun orang tua. Periksa log aplikasi.');
        }

        try {
            (new AuditLogModel)->log('users', $userId, 'CREATE_ORTU', $userId, $this->getUserId(), null,
                ['username' => $username, 'jumlah_anak' => count($anakIds)], 'Admin membuat akun orang tua');
        } catch (\Throwable $e) {
            Log::error('[AdminOrtu] audit gagal: '.$e->getMessage());
        }

        return $balik('Akun orang tua "'.$username.'" dibuat dan tertaut ke '.count($anakIds).' anak. Sampaikan password awalnya secara aman — pemilik akun wajib menggantinya saat login pertama.', false);
    }

    /** Tambahkan satu tautan anak (berdasarkan NIS/NISN) ke akun ortu. */
    public function tambahAnak(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        if (! $this->akunAdalahOrtu($db, $id)) {
            return redirect()->to('admin/ortu')->with('error', 'Akun tersebut bukan akun orang tua.');
        }

        $anakIds = $this->idSiswaDariDaftarNis(static::strVal($this->request->input('nis')));
        if ($anakIds === []) {
            return redirect()->to('admin/ortu')->with('error', 'NIS/NISN anak tidak ditemukan.');
        }

        $hubungan = mb_substr(trim(static::strVal($this->request->input('hubungan'))), 0, 30);
        foreach ($anakIds as $idSiswa) {
            $db->table('ortu_anak')->insertOrIgnore([
                'user_id' => $id,
                'id_siswa' => $idSiswa,
                'hubungan' => $hubungan !== '' ? $hubungan : null,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return redirect()->to('admin/ortu')->with('success', 'Tautan anak ditambahkan.');
    }

    /** Cabut satu tautan anak dari akun ortu. */
    public function hapusAnak(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        DB::table('ortu_anak')
            ->where('user_id', $id)
            ->where('id_siswa', static::intVal($this->request->input('id_siswa')))
            ->delete();

        return redirect()->to('admin/ortu')->with('success', 'Tautan anak dicabut.');
    }

    /**
     * Setujui pengajuan: status atomik pending→approved, lalu tulis status
     * IZIN/SAKIT ke presensi_siswa untuk tanggal yang belum punya jam masuk
     * (scan asli tidak pernah ditimpa).
     */
    public function approvePengajuan(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        try {
            $hasil = DB::transaction(function () use ($id): array {
                $db = DB::connection();
                $pengajuan = $db->table('izin_siswa_pengajuan')->where('id', $id)->first();
                if ($pengajuan === null) {
                    throw new \RuntimeException('Pengajuan tidak ditemukan.');
                }

                $affected = $db->table('izin_siswa_pengajuan')
                    ->where('id', $id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'approved',
                        'processed_by' => (int) $this->getUserId(),
                        'processed_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                if ($affected !== 1) {
                    throw new \RuntimeException('Pengajuan sudah diproses. Muat ulang halaman.');
                }

                $idSiswa = static::intVal($pengajuan->id_siswa);
                $statusPresensi = strtoupper(static::strVal($pengajuan->jenis)) === 'SAKIT' ? 'SAKIT' : 'IZIN';
                $keterangan = 'Izin/Sakit via portal orang tua: '.static::strVal($pengajuan->keterangan ?? '');
                $idKelas = $this->idKelasAktifSiswa($db, $idSiswa);

                $ditulis = 0;
                $dilewati = 0;
                $cursor = strtotime(static::strVal($pengajuan->tgl_mulai));
                $akhir = strtotime(static::strVal($pengajuan->tgl_selesai));
                while ($cursor !== false && $akhir !== false && $cursor <= $akhir) {
                    $tgl = date('Y-m-d', $cursor);
                    $existing = $db->table('presensi_siswa')
                        ->where('id_siswa', $idSiswa)
                        ->where('tgl', $tgl)
                        ->first();

                    if ($existing !== null && ! empty($existing->jam_masuk)) {
                        $dilewati++;
                    } elseif ($existing !== null) {
                        $db->table('presensi_siswa')->where('id', $existing->id)->update([
                            'status' => $statusPresensi,
                            'keterangan' => $keterangan,
                            'updated_at' => date('Y-m-d H:i:s'),
                        ]);
                        $ditulis++;
                    } elseif ($idKelas !== null) {
                        $insert = [
                            'id_kelas' => $idKelas,
                            'id_siswa' => $idSiswa,
                            'tgl' => $tgl,
                            'status' => $statusPresensi,
                            'keterangan' => $keterangan,
                            'created_at' => date('Y-m-d H:i:s'),
                            'updated_at' => date('Y-m-d H:i:s'),
                        ];
                        if (Schema::hasColumn('presensi_siswa', 'sumber_masuk')) {
                            $insert['sumber_masuk'] = 'izin_ortu';
                        }
                        $db->table('presensi_siswa')->insert($insert);
                        $ditulis++;
                    } else {
                        $dilewati++;
                    }

                    $cursor = strtotime('+1 day', $cursor);
                }

                (new AuditLogModel)->log('izin_siswa_pengajuan', $id, 'APPROVE', $idSiswa, $this->getUserId(), null,
                    ['ditulis' => $ditulis, 'dilewati' => $dilewati], 'Admin menyetujui izin siswa dari portal ortu');

                return ['ditulis' => $ditulis, 'dilewati' => $dilewati];
            });
        } catch (\Throwable $e) {
            Log::error('[AdminOrtu] approve pengajuan gagal: '.$e->getMessage());

            return redirect()->to('admin/ortu')->with('error', $e->getMessage());
        }

        $pesan = 'Pengajuan disetujui. Presensi diperbarui untuk '.$hasil['ditulis'].' hari';
        if ($hasil['dilewati'] > 0) {
            $pesan .= ' ('.$hasil['dilewati'].' hari dilewati karena sudah tercatat hadir / kelas aktif tidak ditemukan)';
        }

        return redirect()->to('admin/ortu')->with('success', $pesan.'.');
    }

    public function rejectPengajuan(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $note = mb_substr(trim(static::strVal($this->request->input('admin_note'))), 0, 500);
        $affected = DB::table('izin_siswa_pengajuan')
            ->where('id', $id)
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'admin_note' => $note !== '' ? $note : null,
                'processed_by' => (int) $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        if ($affected !== 1) {
            return redirect()->to('admin/ortu')->with('error', 'Pengajuan sudah diproses atau tidak ditemukan.');
        }

        try {
            (new AuditLogModel)->log('izin_siswa_pengajuan', $id, 'REJECT', null, $this->getUserId(), null,
                ['admin_note' => $note], 'Admin menolak izin siswa dari portal ortu');
        } catch (\Throwable $e) {
            Log::error('[AdminOrtu] audit reject gagal: '.$e->getMessage());
        }

        return redirect()->to('admin/ortu')->with('success', 'Pengajuan ditolak.');
    }

    /** @param Connection $db */
    private function pastikanGrupOrtu($db): int
    {
        $groupId = $db->table('groups')->where('name', 'ortu')->value('id');
        if ($groupId === null) {
            $db->table('groups')->insert([
                'name' => 'ortu',
                'description' => 'Orang Tua/Wali Siswa',
            ]);
            $groupId = static::intVal($db->table('groups')->where('name', 'ortu')->value('id'));
        }

        return static::intVal($groupId);
    }

    /** @param Connection $db */
    private function akunAdalahOrtu($db, int $userId): bool
    {
        return $db->table('users_groups as ug')
            ->join('groups as g', 'g.id', '=', 'ug.group_id')
            ->where('ug.user_id', $userId)
            ->where('g.name', 'ortu')
            ->exists();
    }

    /**
     * Daftar NIS/NISN (dipisah koma/spasi/baris baru) → id_siswa yang cocok.
     *
     * @return list<int>
     */
    private function idSiswaDariDaftarNis(string $daftar): array
    {
        $tokens = array_values(array_filter(array_map(
            static fn (string $t): string => trim($t),
            preg_split('/[\s,;]+/', $daftar) ?: []
        ), static fn (string $t): bool => $t !== ''));

        if ($tokens === [] || ! Schema::hasTable('master_siswa')) {
            return [];
        }

        $rows = DB::table('master_siswa')
            ->select('id_siswa')
            ->where(function ($q) use ($tokens): void {
                $q->whereIn('nis', $tokens)->orWhereIn('nisn', $tokens);
            })
            ->get();

        return array_values(array_unique(array_map(
            static fn ($r): int => static::intVal($r->id_siswa),
            $rows->all()
        )));
    }

    /** @param Connection $db */
    private function idKelasAktifSiswa($db, int $idSiswa): ?int
    {
        if ($idSiswa <= 0 || ! Schema::hasTable('kelas_siswa')) {
            return null;
        }

        $tp = Schema::hasTable('master_tp') ? $db->table('master_tp')->where('active', 1)->first() : null;
        $smt = Schema::hasTable('master_smt') ? $db->table('master_smt')->where('active', 1)->first() : null;

        $query = $db->table('kelas_siswa')->select('id_kelas')->where('id_siswa', $idSiswa);
        if ($tp && Schema::hasColumn('kelas_siswa', 'id_tp')) {
            $query->where('id_tp', static::intVal($tp->id_tp));
        }
        if ($smt && Schema::hasColumn('kelas_siswa', 'id_smt')) {
            $query->where('id_smt', static::intVal($smt->id_smt));
        }

        $row = $query->first();
        $idKelas = $row ? static::intVal($row->id_kelas) : 0;

        return $idKelas > 0 ? $idKelas : null;
    }
}

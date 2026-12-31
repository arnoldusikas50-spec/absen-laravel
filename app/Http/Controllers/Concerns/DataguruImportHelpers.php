<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Alur impor data guru untuk DataguruController: halaman tambah,
 * proses impor, dan unduh format contoh.
 */
trait DataguruImportHelpers
{
    /**
     * Import setup
     */
    public function add(): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Guru',
            'subjudul' => 'Tambah Data Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
        ];

        return view('master.guru.add', $data);
    }

    /**
     * Process Excel Import (kolom: 1=No, 2=Nama, 3=NIP, 4=Kode Guru, 5=Username, 6=Password)
     * Validasi per baris + cek duplikat (dalam file & database) + insert grup guru + transaksi.
     */
    public function do_import(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        $input = $this->request->input('guru');
        if (empty($input) || ! is_array($input)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data untuk diimport']);
        }
        if (count($input) > 1000) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 1000 baris per import']);
        }

        $db = DB::connection();

        // Snapshot existing untuk cek duplikat (sekali query, bukan per baris)
        $usedUsernames = [];
        foreach ($db->table('users')->select('username')->get() as $u) {
            $usedUsernames[strtolower(trim(static::strVal($u->username)))] = 'users';
        }
        foreach ($db->table('master_guru')->select('username')->get() as $g) {
            $un = strtolower(trim(static::strVal($g->username ?? '')));
            if ($un !== '') {
                $usedUsernames[$un] = 'master_guru';
            }
        }
        $usedNips = [];
        foreach ($db->table('master_guru')->select('nip')->get() as $g) {
            $nip = trim(static::strVal($g->nip ?? ''));
            if ($nip !== '') {
                $usedNips[$nip] = true;
            }
        }

        $valid = [];
        $errors = [];
        $seenUser = [];
        $seenNip = [];
        $rowNo = 0;

        foreach ($input as $guru) {
            $rowNo++;
            if (! is_array($guru)) {
                continue;
            }
            $nama_guru = trim(static::strVal($guru['2'] ?? ''));
            $nip = trim(static::strVal($guru['3'] ?? ''));
            $kode = trim(static::strVal($guru['4'] ?? ''));
            $username = trim(static::strVal($guru['5'] ?? ''));
            $password = trim(static::strVal($guru['6'] ?? ''));

            // Lewati baris kosong total
            if ($nama_guru === '' && $username === '' && $password === '' && $nip === '' && $kode === '') {
                continue;
            }
            $label = $nama_guru !== '' ? "Baris {$rowNo} ({$nama_guru})" : "Baris {$rowNo}";

            if ($nama_guru === '') {
                $errors[] = "{$label}: nama wajib diisi";

                continue;
            }
            if (strlen(static::strVal($username)) < 4 || strlen(static::strVal($username)) > 30 || ! preg_match('/^[A-Za-z0-9_.-]+$/', $username)) {
                $errors[] = "{$label}: username 4–30 karakter (huruf/angka/titik/strip/underscore)";

                continue;
            }
            $lowUser = strtolower(static::strVal($username));
            if (isset($seenUser[$lowUser])) {
                $errors[] = "{$label}: username ganda dalam file (baris {$seenUser[$lowUser]})";

                continue;
            }
            if (isset($usedUsernames[$lowUser])) {
                $errors[] = "{$label}: username sudah dipakai";

                continue;
            }
            if ($password === '') {
                $password = '123456'; // default bila kosong
            } elseif (strlen(static::strVal($password)) < 5) {
                $errors[] = "{$label}: password minimal 5 karakter";

                continue;
            }
            if ($nip !== '') {
                if (! ctype_digit($nip)) {
                    $errors[] = "{$label}: NIP harus angka";

                    continue;
                }
                if (isset($seenNip[$nip]) || isset($usedNips[$nip])) {
                    $errors[] = "{$label}: NIP sudah terdaftar";

                    continue;
                }
            }

            $seenUser[$lowUser] = $rowNo;
            if ($nip !== '') {
                $seenNip[$nip] = $rowNo;
            }
            $valid[] = [
                'nama_guru' => strtoupper(mb_substr($nama_guru, 0, 100)),
                'nip' => $nip,
                'kode_guru' => mb_substr($kode, 0, 30),
                'username' => $username,
                'password' => $password,
            ];
        }

        if (empty($valid)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada baris valid untuk diimport',
                'imported' => 0,
                'skipped' => count($errors),
                'errors' => array_slice($errors, 0, 50),
            ]);
        }

        $imported = 0;
        DB::beginTransaction();
        try {
            foreach ($valid as $v) {
                $namaArr = preg_split('/\s+/', $v['nama_guru'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $db->table('users')->insert($this->flagWajibGanti([
                    'username' => $v['username'],
                    'password' => Hash::make($v['password']),
                    'first_name' => $namaArr[0] ?? $v['username'],
                    'last_name' => count($namaArr) > 1 ? end($namaArr) : '',
                    'active' => 1,
                    'ip_address' => (string) ($this->request->ip() ?? ''),
                    'created_on' => time(),
                ]));
                $id_user = DB::getPdo()->lastInsertId();
                // Wajib: masukkan ke grup guru (id=2) agar bisa login sebagai guru
                $db->table('users_groups')->insert(['user_id' => $id_user, 'group_id' => 2]);
                $db->table('master_guru')->insert([
                    'id_user' => $id_user,
                    'nama_guru' => $v['nama_guru'],
                    'nip' => $v['nip'],
                    'kode_guru' => $v['kode_guru'],
                    'username' => $v['username'],
                    'foto' => null,
                ]);
                $imported++;
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[Dataguru::do_import] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan ke database — periksa log aplikasi.']);
        }

        try {
            $this->saveAuditLog(1, 'Mengimpor data guru sebanyak: '.$imported);
        } catch (\Throwable $e) {
        }

        return $this->response->json([
            'status' => true,
            'message' => "Berhasil mengimport {$imported} guru".($errors ? ' ('.count($errors).' baris dilewati)' : ''),
            'total' => $imported,
            'imported' => $imported,
            'skipped' => count($errors),
            'errors' => array_slice($errors, 0, 50),
        ]);
    }

    /**
     * Unduh format import guru (CSV kompatibel Excel, dibuka & disimpan
     * sebagai .xlsx bila perlu). Kolom: No | Nama | NIP | Kode Guru | Username | Password
     */
    public function downloadFormat(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $rows = [
            ['No', 'Nama', 'NIP', 'Kode Guru', 'Username', 'Password'],
            ['1', 'Contoh Nama Guru, S.Pd', '199001012015031001', 'GR001', 'contoh.guru', '123456'],
            ['2', '', '', '', '', ''],
        ];

        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new \RuntimeException('Gagal membuat stream CSV sementara');
        }
        // BOM agar Excel Windows membaca UTF-8 dengan benar
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($out, $r, ';');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $this->response
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="format_guru.csv"')
            ->body($csv);
    }
}

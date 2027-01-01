<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Helper impor dan pembaruan massal data siswa.
 */
trait DatasiswaImportHelpers
{
    /**
     * Import logic (Ported/Simplified)
     */
    public function do_import(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        // Handle JSON input to avoid max_input_vars limit
        $contentType = $this->request->header('Content-Type');
        if (strpos(static::strVal($contentType), 'application/json') !== false) {
            $jsonInput = json_decode($this->request->getContent(), true);
            if (! is_array($jsonInput)) {
                $jsonInput = [];
            }
            $id_kelas = static::intVal($jsonInput['id_kelas'] ?? 0);
            $input = $jsonInput['siswa'] ?? [];
        } else {
            $id_kelas = static::intVal($this->request->input('id_kelas') ?? 0);
            $input = $this->request->input('siswa'); // Expecting array of student data
        }

        if (empty($input) || ! is_array($input)) {
            return $this->respond(false, 'No data to import');
        }
        if (count($input) > 2000) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 2.000 baris per import']);
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $db = DB::connection();

        // Validasi kelas tujuan bila dikirim
        if ($id_kelas > 0) {
            $kelasOk = $tp && $smt && $db->table('master_kelas')
                ->where('id_kelas', $id_kelas)->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt)
                ->count() > 0;
            if (! $kelasOk) {
                return $this->response->json(['status' => false, 'message' => 'Kelas tujuan tidak valid']);
            }
        }

        // Ambil semua kelas untuk mapping kode_kelas ke id_kelas
        $kelasMapping = [];
        if ($tp && $smt) {
            $allKelas = $this->kelasModel->getNamaKelasByNama($tp->id_tp, $smt->id_smt);

            // Ambil juga kode_kelas untuk mapping lebih akurat
            $kelasWithKode = $db->table('master_kelas')
                ->select('id_kelas', 'kode_kelas', 'nama_kelas')
                ->where('id_tp', $tp->id_tp)
                ->where('id_smt', $smt->id_smt)
                ->get();

            foreach ($kelasWithKode as $k) {
                // Mapping berdasarkan kode_kelas dan juga nama_kelas untuk fleksibilitas
                if (! empty($k->kode_kelas)) {
                    $kelasMapping[strtoupper(trim(static::strVal($k->kode_kelas)))] = $k->id_kelas;
                }
                // Juga mapping nama_kelas sebagai fallback
                $kelasMapping[strtoupper(trim(static::strVal($k->nama_kelas)))] = $k->id_kelas;
            }
        }

        // Ambil NIS/NISN/username yang sudah ada (1 query, bukan per baris)
        $existNis = $existNisn = $existUser = [];
        try {
            foreach ($db->table('master_siswa')->select('nis', 'nisn', 'username')->get() as $r) {
                if ($r->nis !== null && $r->nis !== '') {
                    $existNis[trim(static::strVal($r->nis))] = true;
                }
                if ($r->nisn !== null && $r->nisn !== '') {
                    $existNisn[trim(static::strVal($r->nisn))] = true;
                }
                if ($r->username !== null && $r->username !== '') {
                    $existUser[trim(static::strVal($r->username))] = true;
                }
            }
            foreach ($db->table('users')->select('username')->get() as $r) {
                if ($r->username !== null && $r->username !== '') {
                    $existUser[trim(static::strVal($r->username))] = true;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[do_import] preload: '.$e->getMessage());
        }

        $clean = [];
        $skipped = 0;
        $errorRows = [];
        $batchNis = $batchNisn = $batchUser = [];
        $rowNo = 0;

        foreach ($input as $value) {
            $rowNo++;
            if (! is_array($value)) {
                $skipped++;

                continue;
            }
            $nama = mb_substr(trim(static::strVal($value['nama'] ?? '')), 0, 100);
            $nis = trim(static::strVal($value['nis'] ?? ''));
            $nisn = trim(static::strVal($value['nisn'] ?? ''));
            $username = mb_substr(trim(static::strVal($value['username'] ?? $nis)), 0, 30);
            $password = static::strVal($value['password'] ?? $nis);
            $jk = strtoupper(trim(static::strVal($value['jenis_kelamin'] ?? '')));
            $label = $nama !== '' ? "Baris {$rowNo} ({$nama})" : "Baris {$rowNo}";

            // Lewati baris kosong total tanpa pesan
            if ($nama === '' && $nis === '' && $nisn === '' && $username === '' && trim(static::strVal($password)) === '') {
                continue;
            }
            if ($nama === '' || mb_strlen(static::strVal($nama)) < 3) {
                $skipped++;
                if (count($errorRows) < 50) {
                    $errorRows[] = "{$label}: nama minimal 3 karakter";
                }

                continue;
            }
            if ($nis === '' || ! ctype_digit($nis)) {
                $skipped++;
                if (count($errorRows) < 50) {
                    $errorRows[] = "{$label}: NIS wajib angka";
                }

                continue;
            }
            if (isset($existNis[$nis]) || isset($batchNis[$nis])) {
                $skipped++;
                if (count($errorRows) < 50) {
                    $errorRows[] = "{$label}: NIS sudah terdaftar";
                }

                continue;
            }
            if ($nisn !== '' && (isset($existNisn[$nisn]) || isset($batchNisn[$nisn]))) {
                $skipped++;
                if (count($errorRows) < 50) {
                    $errorRows[] = "{$label}: NISN sudah terdaftar";
                }

                continue;
            }
            if ($username === '' || isset($existUser[$username]) || isset($batchUser[$username])) {
                $skipped++;
                if (count($errorRows) < 50) {
                    $errorRows[] = "{$label}: username kosong / sudah dipakai";
                }

                continue;
            }

            $batchNis[$nis] = true;
            if ($nisn !== '') {
                $batchNisn[$nisn] = true;
            }
            $batchUser[$username] = true;

            $kelas_awal = mb_substr(trim(static::strVal($value['kelas_awal'] ?? '')), 0, 50);

            $clean[] = [
                'uid' => bin2hex(random_bytes(16)),
                'nama' => strtoupper(static::strVal($nama)),
                'nis' => $nis,
                'nisn' => $nisn !== '' ? $nisn : null,
                'jenis_kelamin' => in_array($jk, ['L', 'P'], true) ? $jk : null,
                'username' => $username,
                'password' => mb_substr($password !== '' ? $password : $nis, 0, 72),
                // Kolom integer: teks seperti "Kelas 10" dari Excel tidak boleh
                // langsung masuk (MySQL strict menolak), jadi simpan NULL.
                'kelas_awal' => ctype_digit($kelas_awal) ? static::intVal($kelas_awal) : null,
                'tahun_masuk' => self::normalisasiTanggalTerima(static::strVal($value['tahun_masuk'] ?? '')),
                'foto' => null,
                // NOT NULL tanpa default: nik & warga_negara wajib ada.
                'nik' => '0',
                'warga_negara' => 'Indonesia',
                'target_kelas' => $kelas_awal, // Simpan untuk mapping kelas
            ];
        }

        if (empty($clean)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada baris valid (semua duplikat / tidak lengkap)',
                'imported' => 0,
                'skipped' => $skipped,
                'errors' => $errorRows,
            ]);
        }

        DB::beginTransaction();
        try {
            // Hapus field yang bukan kolom master_siswa: target_kelas hanya
            // untuk mapping, password hanya untuk hash akun users.
            $cleanForInsert = [];
            foreach ($clean as $c) {
                $insertData = $c;
                unset($insertData['target_kelas'], $insertData['password']);
                $cleanForInsert[] = $insertData;
            }

            $this->masterModel->insertBatchData('master_siswa', $cleanForInsert);

            $usernames = array_column($clean, 'username');
            $insertedSiswa = $this->masterModel->getSiswaByUsernames($usernames);

            $induk = [];
            $kelasSiswa = [];
            $usersBatch = [];
            $mapByUsername = [];
            foreach ($clean as $c) {
                $mapByUsername[$c['username']] = $c;
            } // Tetap gunakan $clean untuk mapping karena target_kelas ada di sini

            $pkDasarKelasSiswa = $this->masterModel->generateKelasSiswaId();

            foreach ($insertedSiswa as $s) {
                $induk[] = [
                    'id_siswa' => $s->id_siswa,
                    'uid' => bin2hex(random_bytes(16)),
                    'status' => 1,
                ];

                // Logika mapping kelas: prioritaskan kelas_awal dari Excel, fallback ke id_kelas yang dipilih
                $targetKelasId = null;
                $src = $mapByUsername[$s->username] ?? null;

                if ($src && ! empty($src['target_kelas']) && $tp && $smt) {
                    // Cek apakah kelas_awal cocok dengan kelas yang ada di database
                    $kelasKey = strtoupper(trim(static::strVal($src['target_kelas'])));
                    if (isset($kelasMapping[$kelasKey])) {
                        $targetKelasId = $kelasMapping[$kelasKey];
                    }
                }

                // Jika tidak ada mapping dari kelas_awal, gunakan id_kelas yang dipilih secara manual
                if ($targetKelasId === null && $id_kelas > 0) {
                    $targetKelasId = $id_kelas;
                }

                // Masukkan ke kelas_siswa jika ada target kelas
                if ($targetKelasId !== null) {
                    $kelasSiswa[] = [
                        // kelas_siswa tidak auto_increment dan concat(tp,smt,siswa)
                        // ambigu antar nilai multi-digit, jadi pakai urut di atas
                        // nilai maksimum yang ada.
                        'id_kelas_siswa' => $pkDasarKelasSiswa + count($kelasSiswa),
                        'id_tp' => $tp->id_tp,
                        'id_smt' => $smt->id_smt,
                        'id_kelas' => $targetKelasId,
                        'id_siswa' => $s->id_siswa,
                    ];
                }

                if ($src) {
                    $parts = preg_split('/\s+/', $src['nama'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $usersBatch[] = [
                        'username' => $src['username'],
                        'password' => Hash::make($src['password']),
                        'first_name' => $parts[0] ?? $src['nama'],
                        'last_name' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
                        'active' => 1,
                        'ip_address' => (string) ($this->request->ip() ?? ''),
                        'created_on' => time(),
                    ];
                }
            }

            if (! empty($induk)) {
                $this->masterModel->insertBatchData('buku_induk', $induk);
            }
            if (! empty($kelasSiswa)) {
                $this->masterModel->insertBatchData('kelas_siswa', $kelasSiswa);
            }
            if (! empty($usersBatch)) {
                $db->table('users')->insert($usersBatch);
                // Ambil ulang ID berdasarkan username (aman dari asumsi auto-increment berurutan)
                $createdUsers = $db->table('users')
                    ->select('id')
                    ->whereIn('username', array_column($usersBatch, 'username'))
                    ->get();
                $ugBatch = [];
                foreach ($createdUsers as $cu) {
                    $ugBatch[] = ['user_id' => $cu->id, 'group_id' => 3];
                }
                if ($ugBatch) {
                    $db->table('users_groups')->insert($ugBatch);
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[do_import] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal import (duplikat / kesalahan database)']);
        }

        $this->saveAuditLog(1, 'Import siswa: '.count($clean).' berhasil, '.$skipped.' dilewati');

        // Hitung jumlah siswa yang berhasil dimasukkan ke kelas
        $assignedToKelas = count($kelasSiswa);
        $kelasInfo = $assignedToKelas > 0 ? " ({$assignedToKelas} siswa dimasukkan ke kelas)" : '';

        return $this->response->json([
            'status' => true,
            'total' => count($clean),
            'imported' => count($clean),
            'assigned_to_kelas' => $assignedToKelas,
            'skipped' => $skipped,
            'errors' => $errorRows,
            'message' => 'Import berhasil: '.count($clean).' siswa'.$kelasInfo.($skipped > 0 ? " ({$skipped} baris dilewati: duplikat/tak lengkap)" : ''),
        ]);
    }

    public function updateAll(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $input = $this->request->input('siswa'); // Array of student data

        if (empty($input) || ! is_array($input)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data untuk diupdate']);
        }
        if (count($input) > 2000) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 2.000 baris per update']);
        }

        // Whitelist field bulk (blokir timpa username/password/foto/uid)
        $allowed = ['nis' => 20, 'nisn' => 20, 'nama' => 100];
        $db = DB::connection();
        $clean = [];
        $skipped = 0;

        // Peta nis/nisn milik baris lain untuk cek duplikat
        $allRows = [];
        try {
            foreach ($db->table('master_siswa')->select('id_siswa', 'nis', 'nisn')->get() as $r) {
                $allRows[static::intVal($r->id_siswa)] = ['nis' => trim(static::strVal($r->nis)), 'nisn' => trim(static::strVal($r->nisn))];
            }
        } catch (\Throwable $e) {
            Log::error('[updateAll] preload: '.$e->getMessage());
        }

        foreach ($input as $row) {
            if (! is_array($row) || empty($row['id_siswa'])) {
                $skipped++;

                continue;
            }
            $idSiswa = static::intVal($row['id_siswa']);
            if (! isset($allRows[$idSiswa])) {
                $skipped++;

                continue;
            }
            $entry = ['id_siswa' => $idSiswa];
            $valid = true;
            foreach ($allowed as $field => $maxLen) {
                if (array_key_exists($field, $row)) {
                    $val = trim(static::strVal($row[$field]));
                    if ($field === 'nama' && ($val === '' || mb_strlen(static::strVal($val)) < 3)) {
                        $valid = false;
                        break;
                    }
                    if (in_array($field, ['nis', 'nisn'], true) && ($val === '' || ! ctype_digit($val))) {
                        $valid = false;
                        break;
                    }
                    if (mb_strlen(static::strVal($val)) > $maxLen) {
                        $valid = false;
                        break;
                    }
                    // Cek duplikat terhadap baris lain — hanya untuk penanda
                    // unik. Nama tidak di-dup-check: preload di atas hanya
                    // memetakan nis/nisn, dan di satu sekolah nama yang sama
                    // itu wajar, jadi memaksa uniknya hanya membuat baris
                    // sah dilewati diam-diam.
                    if (in_array($field, ['nis', 'nisn'], true)) {
                        foreach ($allRows as $otherId => $other) {
                            if ($otherId !== $idSiswa && $other[$field] !== '' && $other[$field] === $val) {
                                $valid = false;
                                break 2;
                            }
                        }
                    }
                    $entry[$field] = $val;
                    $allRows[$idSiswa][$field] = $val; // update peta untuk baris berikutnya
                }
            }
            if (! $valid) {
                $skipped++;

                continue;
            }
            $clean[] = $entry;
        }

        if (empty($clean)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada baris valid (semua dilewati)']);
        }

        $tertulis = $this->masterModel->updateBatchData('master_siswa', $clean, 'id_siswa');
        if ($tertulis === false) {
            Log::error('[Datasiswa::updateAll] updateBatch master_siswa ditolak DB ('.count($clean).' baris)');

            return $this->response->json([
                'status' => false,
                'message' => 'Perubahan siswa gagal disimpan. Data belum berubah — coba lagi, dan bila berulang lapor ke pengembang.',
            ]);
        }

        return $this->response->json([
            'status' => true,
            'message' => 'Berhasil memperbarui '.count($clean).' siswa'.($skipped > 0 ? " ({$skipped} dilewati)" : ''),
            'siswa' => count($clean),
        ]);
    }
}

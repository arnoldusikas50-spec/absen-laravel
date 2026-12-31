<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ElearningModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper jabatan, login, dan pembaruan massal data guru.
 */
trait DataguruJabatanHelpers
{
    /**
     * Job assignment page
     */
    public function editJabatan(int $id): mixed
    {
        if (! $this->isLoggedIn()) {
            return redirect()->to('auth');
        }
        if (! $this->isAdmin()) {
            return redirect()->to('dashboard')->with('error', 'Akses ditolak');
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return redirect()->to('dataguru')->with('error', 'ID guru tidak valid');
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return redirect()->to('dataguru')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }
        $guru = $this->masterModel->getJabatanGuru($id, ($tp->id_tp ?? 0), ($smt->id_smt ?? 0));

        if (! $guru) {
            // Fallback if not found in jabatan_guru, get from master_guru
            $guruRaw = $this->masterModel->getGuruById($id);
            if (! $guruRaw) {
                return redirect()->to('dataguru')->with('error', 'Guru tidak ditemukan');
            }
            $guru = (object) [
                'id_guru' => $id,
                'nama_guru' => $guruRaw->nama_guru,
                'mapel_kelas' => '[]',
                'ekstra_kelas' => '[]',
                'id_level' => null,
                'id_kelas' => null,
            ];
        }

        $guru->mapel_kelas = $this->maybe_unserialize($guru->mapel_kelas ?? '[]');
        if (! is_array($guru->mapel_kelas)) {
            $guru->mapel_kelas = [];
        }
        $guru->ekstra_kelas = $this->maybe_unserialize($guru->ekstra_kelas ?? '[]');
        if (! is_array($guru->ekstra_kelas)) {
            $guru->ekstra_kelas = [];
        }

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Jabatan Guru',
            'subjudul' => 'Edit Jabatan Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'guru' => $guru,
            'kelass' => $this->dropdownModel->getAllKelas(($tp->id_tp ?? 0), ($smt->id_smt ?? 0)),
            'mapels' => $this->dropdownModel->getAllMapel(),
            'levels' => $this->dropdownModel->getAllLevelGuru(),
            'ekskul' => $this->dropdownModel->getAllEkskul(),
        ];

        return view('master.guru.editmapel', $data);
    }

    /**
     * Save job assignment
     */
    public function saveJabatan(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $id_level = trim(static::strVal($this->request->input('level') ?? ''));
        $kelas_wali = static::intVal($this->request->input('kelas_wali') ?? 0);

        if ($id_guru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID guru tidak valid']);
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();
        if (! $tp || ! $smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $db = DB::connection();

        // Guru harus ada
        if (! $db->table('master_guru')->where('id_guru', $id_guru)->count()) {
            return $this->response->json(['status' => false, 'message' => 'Guru tidak ditemukan']);
        }

        // Level jabatan harus terdaftar (boleh kosong = tanpa jabatan)
        if ($id_level !== '') {
            $levelOk = $db->table('level_guru')->where('id_level', $id_level)->count() > 0;
            if (! $levelOk) {
                return $this->response->json(['status' => false, 'message' => 'Jabatan tidak valid']);
            }
        }

        // Peta validasi: mapel/ekstra/kelas yang sah pada TP/SMT aktif
        $validMapel = [];
        foreach ($db->table('master_mapel')->select('id_mapel', 'nama_mapel')->where('status', '1')->get() as $m) {
            $validMapel[static::intVal($m->id_mapel)] = $m->nama_mapel;
        }
        $validEkstra = [];
        if (Schema::hasTable('master_ekstra')) {
            foreach ($db->table('master_ekstra')->select('id_ekstra', 'nama_ekstra')->get() as $e) {
                $validEkstra[static::intVal($e->id_ekstra)] = $e->nama_ekstra;
            }
        }
        $validKelas = [];
        foreach ($db->table('master_kelas')->select('id_kelas')->where('id_tp', ($tp->id_tp ?? 0))->where('id_smt', ($smt->id_smt ?? 0))->get() as $k) {
            $validKelas[static::intVal($k->id_kelas)] = true;
        }

        // Wali kelas harus kelas valid pada TP/SMT aktif
        if ($kelas_wali > 0 && ! isset($validKelas[$kelas_wali])) {
            return $this->response->json(['status' => false, 'message' => 'Kelas wali tidak valid pada TP/SMT aktif']);
        }
        // Hanya level 4 (Wali Kelas) yang boleh punya kelas wali
        if ($id_level !== '4') {
            $kelas_wali = 0;
        }

        $mapels = [];
        $postedMapels = $this->request->input('mapel');
        if (is_array($postedMapels)) {
            $seenMapel = [];
            foreach ($postedMapels as $mapelId) {
                $mapelId = static::intVal($mapelId);
                if (! isset($validMapel[$mapelId])) {
                    continue;
                } // tolak mapel ngawur
                if (isset($seenMapel[$mapelId])) {
                    continue;
                }
                $seenMapel[$mapelId] = true;

                $kelasmapel = $this->request->input('kelasmapel'.$mapelId);

                if (is_array($kelasmapel) && $kelasmapel) {
                    $selectedKelas = [];
                    foreach ($kelasmapel as $kls) {
                        $kls = static::intVal($kls);
                        if (isset($validKelas[$kls])) {
                            $selectedKelas[$kls] = ['kelas' => $kls];
                        }
                    }
                    if ($selectedKelas) {
                        $mapels[] = [
                            'id_mapel' => $mapelId,
                            'nama_mapel' => $validMapel[$mapelId], // nama otoritatif dari master
                            'kelas_mapel' => array_values($selectedKelas),
                        ];
                    }
                }
            }
        }

        $ekstras = [];
        $postedEkstras = $this->request->input('ekstra');
        if (is_array($postedEkstras)) {
            foreach ($postedEkstras as $exId) {
                $exId = static::intVal($exId);
                if (! isset($validEkstra[$exId])) {
                    continue;
                }
                $kelasekstra = $this->request->input('kelasekstra'.$exId);
                if (is_array($kelasekstra) && $kelasekstra) {
                    $selectedKelas = [];
                    foreach ($kelasekstra as $kls) {
                        $kls = static::intVal($kls);
                        if (isset($validKelas[$kls])) {
                            $selectedKelas[] = ['kelas' => $kls];
                        }
                    }
                    if ($selectedKelas) {
                        $ekstras[] = [
                            'id_ekstra' => $exId,
                            'nama_ekstra' => $validEkstra[$exId],
                            'kelas_ekstra' => $selectedKelas,
                        ];
                    }
                }
            }
        }

        // Relasi guru-mapel dijaga tetap sinkron dengan jadwal: pasangan
        // kelas:mapel yang masih punya slot tidak boleh dilepas begitu saja,
        // karena slot akan kehilangan guru pengajar dan hilang dari quick-pick.
        $existingRow = $this->jabatanModel->findForGuru($id_guru, static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0));

        $assignmentModel = new ElearningModel;
        $oldPairs = [];
        if ($existingRow) {
            foreach ($assignmentModel->decodeMapelKelasAssignments($existingRow->mapel_kelas) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $oldMapelId = static::intVal($item['id_mapel'] ?? 0);
                if ($oldMapelId <= 0) {
                    continue;
                }

                foreach ((is_array($item['kelas_mapel'] ?? null) ? $item['kelas_mapel'] : []) as $km) {
                    $oldKelasId = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($oldKelasId > 0) {
                        $oldPairs[$oldKelasId.':'.$oldMapelId] = ['kelas' => $oldKelasId, 'mapel' => $oldMapelId];
                    }
                }
            }
        }

        $newPairs = [];
        foreach ($mapels as $m) {
            foreach ($m['kelas_mapel'] as $km) {
                $newPairs[$km['kelas'].':'.$m['id_mapel']] = ['kelas' => static::intVal($km['kelas']), 'mapel' => static::intVal($m['id_mapel'])];
            }
        }

        $removedPairs = array_diff_key($oldPairs, $newPairs);
        if ($removedPairs) {
            // Pasangan yang masih dipegang guru lain (data ganda lama) tetap
            // aman dilepas karena slot jadwal masih punya pengajar.
            $coveredElsewhere = [];
            foreach ($db->table('jabatan_guru')->select('mapel_kelas')
                ->where('id_tp', ($tp->id_tp ?? 0))
                ->where('id_smt', ($smt->id_smt ?? 0))
                ->where('id_guru', '!=', $id_guru)
                ->get() as $other) {
                foreach ($assignmentModel->decodeMapelKelasAssignments($other->mapel_kelas) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $otherMapelId = static::intVal($item['id_mapel'] ?? 0);
                    if ($otherMapelId <= 0) {
                        continue;
                    }
                    foreach ((is_array($item['kelas_mapel'] ?? null) ? $item['kelas_mapel'] : []) as $km) {
                        $otherKelasId = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                        $otherKey = $otherKelasId.':'.$otherMapelId;
                        if (isset($removedPairs[$otherKey])) {
                            $coveredElsewhere[$otherKey] = true;
                        }
                    }
                }
            }

            $scheduledRows = $db->table('kelas_jadwal_mapel')
                ->select('id_kelas', 'id_mapel')
                ->where('id_tp', ($tp->id_tp ?? 0))
                ->where('id_smt', ($smt->id_smt ?? 0))
                ->where('id_mapel', '>', 0)
                ->whereIn('id_kelas', array_unique(array_column($removedPairs, 'kelas')))
                ->whereIn('id_mapel', array_unique(array_column($removedPairs, 'mapel')))
                ->get();

            $blocked = [];
            foreach ($scheduledRows as $s) {
                $key = static::intVal($s->id_kelas).':'.static::intVal($s->id_mapel);
                if (isset($removedPairs[$key]) && ! isset($coveredElsewhere[$key])) {
                    $blocked[$key] = $removedPairs[$key];
                }
            }

            if ($blocked) {
                $kelasNames = [];
                foreach ($db->table('master_kelas')->select('id_kelas', 'nama_kelas')
                    ->whereIn('id_kelas', array_unique(array_column($blocked, 'kelas')))
                    ->get() as $k) {
                    $kelasNames[static::intVal($k->id_kelas)] = $k->nama_kelas;
                }
                $mapelNames = [];
                foreach ($db->table('master_mapel')->select('id_mapel', 'nama_mapel')
                    ->whereIn('id_mapel', array_unique(array_column($blocked, 'mapel')))
                    ->get() as $m) {
                    $mapelNames[static::intVal($m->id_mapel)] = $m->nama_mapel;
                }

                $labels = [];
                foreach ($blocked as $pair) {
                    $labels[] = ($mapelNames[$pair['mapel']] ?? ('Mapel #'.$pair['mapel']))
                        .' - '.($kelasNames[$pair['kelas']] ?? ('Kelas #'.$pair['kelas']));
                }
                $labelText = implode(', ', array_slice($labels, 0, 3));
                if (count($labels) > 3) {
                    $labelText .= ' dan '.(count($labels) - 3).' lainnya';
                }

                return $this->response->json([
                    'status' => false,
                    'message' => 'Tidak bisa melepas '.$labelText
                        .' karena masih terpasang di jadwal. Tugaskan guru pengganti lewat halaman Edit Jabatan guru baru, atau hapus slot jadwalnya terlebih dahulu.',
                ]);
            }
        }

        $data = [
            'id_jabatan' => $id_level ?: '',
            'id_kelas' => $kelas_wali ?: 0,
            'mapel_kelas' => json_encode($mapels),
            'ekstra_kelas' => json_encode($ekstras),
        ];

        DB::beginTransaction();
        try {
            // Jika guru ini jadi Wali Kelas, copot wali lama di kelas yang sama
            if ($id_level === '4' && $kelas_wali > 0) {
                $this->jabatanModel->releaseWaliKelas(static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0), $kelas_wali, $id_guru);
            }

            if (! $this->jabatanModel->upsert($id_guru, static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0), $data)) {
                throw new \RuntimeException('Query simpan jabatan gagal');
            }

            // master_kelas.guru_id adalah sumber kedua wali kelas; samakan
            // agar dashboard dan scoping presensi tidak melihat wali berbeda.
            $this->jabatanModel->syncWaliToMasterKelas(
                $id_guru,
                static::intVal($tp->id_tp ?? 0),
                static::intVal($smt->id_smt ?? 0),
                ($id_level === '4' && $kelas_wali > 0) ? $kelas_wali : 0
            );

            // Satu pasangan kelas:mapel hanya diampu satu guru. Lepaskan
            // pasangan yang baru disimpan ini dari guru lain agar jadwal,
            // quick-pick jurnal, dan monitoring tidak menampilkan sesi ganda.
            $this->removePairsFromOtherTeachers(static::intVal($tp->id_tp ?? 0), static::intVal($smt->id_smt ?? 0), $newPairs, $id_guru);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[saveJabatan] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan data']);
        }

        $this->saveAuditLog(2, "Mengedit jabatan guru ID: $id_guru pada TP: ($tp->id_tp ?? 0) SMT: ($smt->id_smt ?? 0)");

        return $this->response->json(['status' => true, 'message' => 'Data berhasil disimpan']);
    }

    /**
     * Lepas pasangan kelas:mapel yang baru dipegang guru ini dari guru lain
     * pada periode aktif, sehingga satu kelas-mapel tidak punya dua pengampu.
     *
     * @param  array<string, array{kelas:int, mapel:int}>  $pairs
     */
    private function removePairsFromOtherTeachers(int $idTp, int $idSmt, array $pairs, int $keepGuru): void
    {
        if (empty($pairs)) {
            return;
        }

        $db = DB::connection();
        $assignmentModel = new ElearningModel;
        $rows = $db->table('jabatan_guru')
            ->select('id_jabatan_guru', 'mapel_kelas')
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->where('id_guru', '!=', $keepGuru)
            ->get();

        foreach ($rows as $row) {
            $mapels = array_map(static fn ($v) => is_array($v) ? $v : [], $assignmentModel->decodeMapelKelasAssignments($row->mapel_kelas));
            $changed = false;

            foreach ($mapels as $i => $item) {
                $idMapel = static::intVal($item['id_mapel'] ?? 0);
                if ($idMapel <= 0) {
                    continue;
                }

                $kelasList = isset($item['kelas_mapel']) && is_array($item['kelas_mapel']) ? $item['kelas_mapel'] : [];
                $sisa = [];
                $itemChanged = false;

                foreach ($kelasList as $km) {
                    $idKelas = static::intVal(is_array($km) ? ($km['kelas'] ?? 0) : 0);
                    if ($idKelas > 0 && isset($pairs[$idKelas.':'.$idMapel])) {
                        $itemChanged = true;

                        continue;
                    }
                    $sisa[] = $km;
                }

                if (! $itemChanged) {
                    continue;
                }

                $changed = true;
                if (empty($sisa)) {
                    unset($mapels[$i]);
                } else {
                    $mapels[$i]['kelas_mapel'] = $sisa;
                }
            }

            if ($changed) {
                $db->table('jabatan_guru')
                    ->where('id_jabatan_guru', $row->id_jabatan_guru)
                    ->update(['mapel_kelas' => json_encode(array_values($mapels))]);
            }
        }
    }

    /**
     * Edit login credentials
     */
    public function editLogin(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $id_guru = static::intVal($this->request->input('id_guru'));
        $username = trim(static::strVal($this->request->input('username')));
        $password = static::strVal($this->request->input('new'));
        $passwordConfirm = static::strVal($this->request->input('new_confirm'));

        // Username selalu wajib; password opsional (kosong = tidak diganti, sesuai label form)
        $rules = ['username' => 'required|string|min:4|max:30|alpha_dash'];
        if ($password !== '' || $passwordConfirm !== '') {
            $rules['new'] = 'required|string|min:8|max:72';
            $rules['new_confirm'] = 'required|same:new';
        }

        if (! $this->validate($rules)) {
            return $this->response->json([
                'status' => false,
                'errors' => $this->validation()->getErrors(),
            ]);
        }

        $db = DB::connection();
        $guru = $db->table('master_guru')->where('id_guru', $id_guru)->first();

        if (! $guru) {
            return $this->response->json(['status' => false, 'text' => 'Guru tidak ditemukan']);
        }
        if (! $guru->id_user) {
            return $this->response->json(['status' => false, 'text' => 'Akun user guru belum ada']);
        }

        // Username harus unik (kecuali milik sendiri)
        $dupe = $db->table('users')->where('username', $username)->where('id', '!=', $guru->id_user)->count();
        if ($dupe > 0) {
            return $this->response->json(['status' => false, 'errors' => ['username' => 'Username sudah dipakai akun lain']]);
        }

        // Update identity
        $userUpdate = ['username' => $username];
        $guruUpdate = ['username' => $username];
        $changedPassword = false;
        if ($password !== '') {
            $userUpdate['password'] = Hash::make($password);
            $changedPassword = true;
        }
        $db->table('users')->where('id', $guru->id_user)->update($userUpdate);

        // Update master_guru for compatibility
        $db->table('master_guru')->where('id_guru', $id_guru)->update($guruUpdate);

        $this->saveAuditLog(2, 'Mengubah login guru: '.$guru->nama_guru);

        return $this->response->json([
            'status' => true,
            'text' => $changedPassword ? 'Berhasil mengganti username & password' : 'Username berhasil diperbarui (password tidak diubah)',
        ]);
    }

    /**
     * Update Data Guru page
     */
    public function update(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $data = [
            'user' => $this->getUser(),
            'judul' => 'Update Data Guru',
            'subjudul' => 'Update Data & Foto Guru',
            'setting' => $this->getSettingRow(),
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tp' => DB::table('master_tp')->orderBy('id_tp', 'desc')->get(),
            'smt' => DB::table('master_smt')->get(),
            'gurus' => $this->masterModel->getAllDataGuru(($tp->id_tp ?? 0), ($smt->id_smt ?? 0)),
        ];

        return view('master.guru.update', $data);
    }

    /**
     * Download data for update
     */
    public function downloadData(): mixed
    {
        if ($deny = $this->requireRole('admin')) {
            return $deny;
        }
        $db = DB::connection();
        $result = $db->table('master_guru')
            ->select('id_guru', 'nama_guru', 'jenis_kelamin', 'foto', 'username', 'nip')
            ->get();

        foreach ($result as $ind => $guru) {
            $guru->no = ($ind + 1);
            $guru->foto = (! empty($guru->foto) && file_exists(public_path().'/'.$guru->foto)) ? url($guru->foto) : url('assets/img/guru.png');
            $guru->jenis_kelamin = $guru->jenis_kelamin ?? '';
        }

        return $this->response->json(['status' => true, 'guru' => $result]);
    }

    /**
     * Update all teachers from Excel
     */
    public function update_all(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false]);
        }

        $update_guru = $this->request->input('guru');
        if (empty($update_guru) || ! is_array($update_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data untuk diupdate']);
        }
        if (count($update_guru) > 1000) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 1.000 baris per update']);
        }

        // Hanya kolom yang memang boleh ditimpa dari lembar Excel. Sheet selalu
        // mengirim "no" (nomor baris) yang bukan kolom master_guru, jadi
        // seluruh batch pernah ditolak DB tanpa hasilnya pernah diperiksa:
        // UI melaporkan "Berhasil" padahal tidak ada satu baris pun berubah.
        $boleh = ['nip' => 30, 'nama_guru' => 50, 'jenis_kelamin' => 10, 'username' => 50];

        $db = DB::connection();

        $lama = [];
        foreach ($db->table('master_guru')->select('id_guru', 'id_user', 'username')->get()->map(fn ($r) => (array) $r)->all() as $r) {
            $lama[static::intVal($r['id_guru'])] = $r;
        }
        $idUserByUsername = [];
        foreach ($db->table('users')->select('id', 'username')->get()->map(fn ($r) => (array) $r)->all() as $u) {
            $idUserByUsername[strtolower(trim(static::strVal($u['username'])))] = static::intVal($u['id']);
        }

        $clean = [];
        $gantiPassword = [];
        $gantiUsername = [];
        $alasan = [];
        $nipTerpakai = [];
        $usernameBatch = [];
        $nomor = 0;

        foreach ($update_guru as $baris) {
            $nomor++;
            if (! is_array($baris) || empty($baris['id_guru'])) {
                $alasan[] = "baris {$nomor}: id_guru kosong";

                continue;
            }
            $idGuru = static::intVal($baris['id_guru']);
            if (! isset($lama[$idGuru])) {
                $alasan[] = "baris {$nomor}: guru tidak ditemukan (mungkin sudah dihapus)";

                continue;
            }

            $entry = ['id_guru' => $idGuru];
            $username = null;
            $valid = true;

            foreach ($boleh as $kolom => $maks) {
                if (! array_key_exists($kolom, $baris)) {
                    continue;
                }
                $val = trim(static::strVal($baris[$kolom]));

                if ($kolom === 'nama_guru') {
                    if ($val === '' || mb_strlen(static::strVal($val)) > $maks) {
                        $alasan[] = "baris {$nomor}: nama wajib diisi, maksimal {$maks} karakter";
                        $valid = false;
                        break;
                    }
                } elseif ($kolom === 'nip') {
                    if ($val === '' || ! ctype_digit($val) || strlen(static::strVal($val)) > $maks) {
                        $alasan[] = "baris {$nomor}: NIP harus angka (maks {$maks} digit)";
                        $valid = false;
                        break;
                    }
                    if (isset($nipTerpakai[$val])) {
                        $alasan[] = "baris {$nomor}: NIP {$val} dipakai lebih dari satu baris di file ini";
                        $valid = false;
                        break;
                    }
                    $nipTerpakai[$val] = $nomor;
                } elseif ($kolom === 'jenis_kelamin') {
                    $val = strtoupper(static::strVal($val));
                    if (! in_array($val, ['L', 'P'], true)) {
                        $alasan[] = "baris {$nomor}: jenis kelamin isi L atau P";
                        $valid = false;
                        break;
                    }
                } else { // username
                    if (! preg_match('/^[A-Za-z0-9_.\-]{4,50}$/', $val)) {
                        $alasan[] = "baris {$nomor}: username 4-50 karakter (huruf/angka/titik/strip/underscore)";
                        $valid = false;
                        break;
                    }
                    $pemilik = $idUserByUsername[strtolower(static::strVal($val))] ?? null;
                    if ($pemilik !== null && $pemilik !== static::intVal($lama[$idGuru]['id_user'])) {
                        $alasan[] = "baris {$nomor}: username {$val} sudah dipakai akun lain";
                        $valid = false;
                        break;
                    }
                    if (($usernameBatch[strtolower(static::strVal($val))] ?? 0) > 0 && $usernameBatch[strtolower(static::strVal($val))] !== $idGuru) {
                        $alasan[] = "baris {$nomor}: username {$val} dipakai lebih dari satu baris di file ini";
                        $valid = false;
                        break;
                    }
                    $usernameBatch[strtolower(static::strVal($val))] = $idGuru;
                    $username = $val;
                }

                $entry[$kolom] = $val;
            }

            if (! $valid) {
                continue;
            }

            // Password hanya sentuh bila lembar benar-benar mengisinya. Dulu
            // semua baris di-hash ulang dari master_guru.password walau kolomnya
            // kosong, sehingga guru yang sudah mengganti sandi sendiri tiba-tiba
            // kembali ke sandi lama saat admin menjalankan update massal.
            $passwordBaru = trim(static::strVal($baris['password'] ?? ''));
            if ($passwordBaru !== '') {
                if (mb_strlen(static::strVal($passwordBaru)) < 5 || mb_strlen(static::strVal($passwordBaru)) > 72) {
                    $alasan[] = "baris {$nomor}: password minimal 5 dan maksimal 72 karakter";

                    continue;
                }
                $entry['password'] = $passwordBaru;
                $idUser = static::intVal($lama[$idGuru]['id_user']);
                if ($idUser > 0) {
                    $gantiPassword[$idUser] = $passwordBaru;
                }
            }

            if ($username !== null && $username !== trim(static::strVal($lama[$idGuru]['username']))) {
                $idUser = static::intVal($lama[$idGuru]['id_user']);
                if ($idUser > 0) {
                    $gantiUsername[$idUser] = $username;
                }
            }

            if (count($entry) > 1) {
                $clean[] = $entry;
            }
        }

        if ($clean === []) {
            $petikan = $alasan === [] ? '' : ' — '.implode('; ', array_slice($alasan, 0, 8));

            return $this->response->json([
                'status' => false,
                'message' => 'Tidak ada baris yang bisa disimpan, jadi tidak ada data yang berubah.'.$petikan,
            ]);
        }

        DB::beginTransaction();
        try {
            foreach ($clean as $row) {
                // Password tetap dipakai untuk menghitung baris berubah dan
                // di-hash ke users di bawah, tetapi kolom legacy master_guru
                // tidak lagi diisi.
                unset($row['password']);
                if (count($row) > 1) {
                    $db->table('master_guru')->where('id_guru', $row['id_guru'])->update($row);
                }
            }

            foreach ($gantiPassword as $idUser => $plain) {
                try {
                    $db->table('users')->where('id', $idUser)->update($this->flagWajibGanti(['password' => Hash::make($plain)]));
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error('[Dataguru::update_all] update users.password gagal untuk id_user '.$idUser.': '.$e->getMessage());

                    return $this->response->json([
                        'status' => false,
                        'message' => 'Sandi guru gagal disimpan. Tidak ada data yang diubah — coba lagi.',
                    ]);
                }
            }

            foreach ($gantiUsername as $idUser => $baru) {
                try {
                    $db->table('users')->where('id', $idUser)->update(['username' => $baru]);
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error('[Dataguru::update_all] update users.username gagal untuk id_user '.$idUser.': '.$e->getMessage());

                    return $this->response->json([
                        'status' => false,
                        'message' => 'Perubahan username gagal disimpan. Tidak ada data yang diubah — coba lagi.',
                    ]);
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[Dataguru::update_all] '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'message' => 'Data guru gagal disimpan. Tidak ada yang diubah — coba lagi, dan bila berulang lapor ke pengembang.',
            ]);
        }

        $kurang = count($update_guru) - count($clean);
        $this->saveAuditLog(2, 'Mengupdate data '.count($clean).' guru');

        return $this->response->json([
            'status' => true,
            'user' => count($clean),
            'message' => 'Berhasil memperbarui '.count($clean).' guru'
                .($kurang > 0 ? ' ('.$kurang.' baris dilewati — periksa ulang file Anda)' : ''),
        ]);
    }

    /**
     * Update photos from Word
     */
    public function update_foto(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false]);
        }

        $input = $this->request->input('guru');
        if (empty($input) || ! is_array($input)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada foto untuk diupdate']);
        }
        if (count($input) > 500) {
            return $this->response->json(['status' => false, 'message' => 'Maksimal 500 foto per batch']);
        }

        $db = DB::connection();

        // Hanya id_guru yang benar-benar ada; tanpa ini payload bisa menuliskan
        // path foto ke baris mana pun (termasuk milik guru lain).
        $validIds = [];
        try {
            foreach ($db->table('master_guru')->select('id_guru')->get() as $r) {
                $validIds[static::intVal($r->id_guru)] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[Dataguru::update_foto] preload: '.$e->getMessage());
        }

        $dir = 'uploads/profile_guru/';
        if (! is_dir(public_path().'/'.$dir)) {
            mkdir(public_path().'/'.$dir, 0755, true);
        }

        $siswas = [];
        $skipped = 0;
        foreach ($input as $value) {
            if (! is_array($value) || empty($value['id_guru']) || ! isset($validIds[static::intVal($value['id_guru'])])) {
                $skipped++;

                continue;
            }
            if (empty($value['foto'])) {
                $skipped++;

                continue;
            }

            $ext = strtolower(trim(static::strVal($value['ext'] ?? 'jpg')));
            // Hanya jpg/png — ekstensi lain (mis. php) ditolak mentah-mentah.
            if (! in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
                $skipped++;

                continue;
            }
            $raw = base64_decode(static::strVal($value['foto']), true);
            if ($raw === false || strlen(static::strVal($raw)) > 2 * 1024 * 1024) {
                $skipped++;

                continue;
            }
            // Pastikan benar file gambar (bukan skrip berekstensi gambar).
            $info = @getimagesizefromstring($raw);
            if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                $skipped++;

                continue;
            }

            $idGuru = static::intVal($value['id_guru']);
            $safeNama = preg_replace('/[^0-9A-Za-z\-_]/', '', trim(static::strVal($value['nip'] ?? 'guru'.$idGuru)));
            if ($safeNama === '') {
                $safeNama = 'guru'.$idGuru;
            }
            $file_path = $dir.$safeNama.'.jpg';
            if (file_put_contents(public_path().'/'.$file_path, $raw) === false) {
                $skipped++;

                continue;
            }

            $siswas[] = [
                'id_guru' => $idGuru,
                'foto' => $file_path,
            ];
        }

        $tersimpan = 0;
        if (! empty($siswas)) {
            try {
                foreach ($siswas as $row) {
                    $db->table('master_guru')->where('id_guru', $row['id_guru'])->update($row);
                }
            } catch (\Throwable $e) {
                Log::error('[Dataguru::update_foto] update master_guru ditolak DB ('.count($siswas).' baris): '.$e->getMessage());

                return $this->response->json([
                    'status' => false,
                    'message' => 'Foto gagal ditautkan ke data guru. File gambarnya sudah tersimpan — ulangi menyimpan, dan bila berulang lapor ke pengembang.',
                ]);
            }
            $tersimpan = count($siswas);
            $this->saveAuditLog(2, 'Mengupdate foto '.$tersimpan.' guru');
        }

        return $this->response->json([
            'status' => $tersimpan > 0,
            'user' => $tersimpan,
            'message' => $tersimpan > 0
                ? 'Berhasil memperbarui '.$tersimpan.' foto guru'.($skipped > 0 ? " ({$skipped} dilewati)" : '')
                : 'Tidak ada foto yang tersimpan — semua baris dilewati ('.$skipped.' baris tidak valid).',
        ]);
    }

    /**
     * Tautkan kartu RFID/NFC ke Guru via AJAX (Scan Cepat NFC).
     */
    public function assignRfid(): mixed
    {
        if (! $this->isLoggedIn() || ! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $idGuru = static::intVal($this->request->input('id_guru'));
        $rfidRaw = trim(static::strVal($this->request->input('nomor_rfid')));
        $rfid = strtoupper(str_replace([':', ' ', '-'], '', $rfidRaw));

        if ($idGuru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID Guru tidak valid']);
        }

        $guru = DB::table('master_guru')->where('id_guru', $idGuru)->first();
        if (! $guru) {
            return $this->response->json(['status' => false, 'message' => 'Data Guru tidak ditemukan']);
        }

        // Hapus tautan jika dikirim kosong
        if ($rfid === '') {
            DB::table('master_guru')->where('id_guru', $idGuru)->update(['nomor_rfid' => null]);

            return $this->response->json([
                'status' => true,
                'message' => 'Kartu RFID guru '.$guru->nama_guru.' berhasil dihapus/dilepas',
                'nomor_rfid' => '',
                'id_guru' => $idGuru,
            ]);
        }

        // Cek duplikasi nomor_rfid pada guru lain
        $duplicateGuru = DB::table('master_guru')
            ->where('id_guru', '!=', $idGuru)
            ->where(function ($q) use ($rfid, $rfidRaw) {
                $q->where('nomor_rfid', $rfid)
                    ->orWhere('nomor_rfid', $rfidRaw)
                    ->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [strtolower(static::strVal($rfid))]);
            })
            ->first();

        if ($duplicateGuru) {
            return $this->response->json([
                'status' => false,
                'message' => 'Kartu RFID ini ('.$rfid.') sudah terdaftar atas nama guru lain: '.$duplicateGuru->nama_guru,
            ]);
        }

        // Cek duplikasi pada data siswa
        if (Schema::hasTable('master_siswa') && Schema::hasColumn('master_siswa', 'nomor_rfid')) {
            $duplicateSiswa = DB::table('master_siswa')
                ->where(function ($q) use ($rfid, $rfidRaw) {
                    $q->where('nomor_rfid', $rfid)
                        ->orWhere('nomor_rfid', $rfidRaw)
                        ->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [strtolower(static::strVal($rfid))]);
                })
                ->first();

            if ($duplicateSiswa) {
                return $this->response->json([
                    'status' => false,
                    'message' => 'Kartu RFID ini ('.$rfid.') sudah terdaftar atas nama Siswa: '.$duplicateSiswa->nama.' (NIS: '.$duplicateSiswa->nis.')',
                ]);
            }
        }

        DB::table('master_guru')->where('id_guru', $idGuru)->update(['nomor_rfid' => $rfid]);

        return $this->response->json([
            'status' => true,
            'message' => 'Kartu RFID '.$rfid.' berhasil disimpan untuk '.$guru->nama_guru,
            'nomor_rfid' => $rfid,
            'id_guru' => $idGuru,
            'nama_guru' => $guru->nama_guru,
        ]);
    }
}

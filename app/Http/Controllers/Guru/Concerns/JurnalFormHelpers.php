<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\SiswaPresensiModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Helper jurnal untuk JurnalController (JurnalFormHelpers).
 */
trait JurnalFormHelpers
{
    /**
     * Halaman Utama Jurnal Mengajar Guru
     */
    public function index(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan. Harap hubungi admin.');
        }

        $idGuru = static::intVal($guru->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        // Filter periode + kelas/mapel/kata kunci.
        $f = $this->filterPeriode();

        // Riwayat bulan terpilih, sudah dilengkapi ringkasan absen siswa.
        $jurnals = $this->jurnalModel->getRiwayatBulan(
            $idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai'],
            ['id_kelas' => $f['id_kelas'], 'id_mapel' => $f['id_mapel'], 'q' => $f['q']]
        );
        $this->jurnalModel->lampirkanRingkasanAbsen($jurnals);

        // Statistik bulan ini, jurnal hari ini, dan aktivitas 7 hari terakhir
        // digabung dalam satu query agar tidak tiga kali memindai tabel.
        $stat = $this->jurnalModel->getStatistik($idGuru, $idTp, $idSmt, $f['mulai'], $f['selesai']);

        $jadwalHariIni = $this->statusJadwalHariIni($idGuru, $idTp, $idSmt);
        $jadwalHariIniTerisi = count(array_filter($jadwalHariIni, static fn (array $row): bool => $row['sudah']));

        $mapelOptions = array_map(static fn ($v): string => static::strVal($v), $this->elearningModel->getMapelArray() ?: []);
        asort($mapelOptions, SORT_NATURAL | SORT_FLAG_CASE);

        // Opsi kelas mengikuti TP/SMT aktif agar kelas tahun lalu tidak muncul.
        $kelases = $this->kelasOptions($idTp, $idSmt);

        $data = [
            'title' => 'Jurnal Mengajar',
            'judul' => 'Jurnal Mengajar Guru',
            'subjudul' => 'Catatan Pelaksanaan Pembelajaran Mandiri',
            'user' => $tData['user'],
            'guru' => $guru,
            'setting' => $this->getSettingRow(),
            'tp_active' => $tData['tp'],
            'smt_active' => $tData['smt'],
            'jurnals' => $jurnals,
            'total_jurnal' => static::intVal($stat->total_bulan ?? 0),
            'jurnal_hari_ini' => static::intVal($stat->jurnal_hari_ini ?? 0),
            'total_minggu_ini' => static::intVal($stat->minggu_ini ?? 0),
            'jadwal_hari_ini' => $jadwalHariIni,
            'jadwal_hari_ini_terisi' => $jadwalHariIniTerisi,
            'bulan_pilih' => $f['bulan'],
            'tahun_pilih' => $f['tahun'],
            'id_kelas_pilih' => $f['id_kelas'],
            'id_mapel_pilih' => $f['id_mapel'],
            'search_pilih' => $f['q'],
            'kelases' => $kelases,
            'mapels' => $mapelOptions,
        ];

        return view('guru.jurnal.index', $data);
    }

    /**
     * Data prefill saat menyalin jurnal lain sebagai rancangan baru.
     *
     * @return array<string, mixed>
     */
    private function prefillDariSalin(object $sumber): array
    {
        $prefill = [];
        foreach ([
            'id_kelas', 'id_mapel', 'jam_ke', 'materi_pokok', 'tujuan_pembelajaran',
            'model_belajar', 'kegiatan_belajar', 'jenis_asesmen', 'media_alat',
            'refleksi', 'tindak_lanjut', 'catatan_khusus',
        ] as $field) {
            $prefill[$field] = $sumber->{$field} ?? '';
        }

        // Tanggal, tautan jadwal, dan kehadiran siswa selalu dikosongkan.
        $prefill['tanggal'] = date('Y-m-d');
        $prefill['id_jadwal'] = '';
        $prefill['siswa_absent'] = '';

        return $prefill;
    }

    /**
     * Form Buat / Edit Jurnal Mengajar
     */
    public function form(?int $id = null): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return redirect()->to('auth');
        }

        $guru = $tData['guru'];
        if (! $guru) {
            return redirect()->to('dashboard')->with('error', 'Profil Guru tidak ditemukan.');
        }

        $idGuru = static::intVal($guru->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        // Mode "Edit": jurnal harus milik guru yang login.
        $jurnal = null;
        if (static::intVal($id) > 0) {
            $jurnal = $this->jurnalModel->findMilikGuru(static::intVal($id), $idGuru);
            if (! $jurnal) {
                return redirect()->to('guru/jurnal')->with('error', 'Jurnal tidak ditemukan atau Anda tidak memiliki akses.');
            }
        }

        // Salin jurnal periode aktif sebagai titik awal (tanggal & kehadiran siswa dikosongkan).
        $copySource = null;
        $prefillData = [];
        $copyId = (int) ($this->request->query('copy') ?? 0);
        if (! $jurnal && $copyId > 0) {
            $copySource = $this->jurnalModel->findSumberSalin($copyId, $idGuru, $idTp, $idSmt);
            if (! $copySource) {
                return redirect()->to('guru/jurnal/create')
                    ->with('error', 'Jurnal sumber tidak ditemukan pada periode aktif.');
            }
            $prefillData = $this->prefillDariSalin($copySource);
        }

        // Penugasan guru pada periode aktif: sumber quick-pick & batas kelas:mapel jurnal.
        $assignedPairs = $this->elearningModel->getGuruAssignedPairs($idGuru, $idTp, $idSmt);

        // Jadwal KBM hari ini untuk pilihan cepat (Minggu memakai jadwal Senin).
        $hariIni = (int) date('N');
        if ($hariIni === 7) {
            $hariIni = 1;
        }
        $jadwalHariIni = $this->elearningModel->getJadwalKbmGuruHariIni($idGuru, $hariIni, $idTp, $idSmt) ?: [];

        // Opsi kelas & mapel; jurnal periode lama tetap mendapat relasinya sebagai arsip.
        $kelases = $this->kelasOptions($idTp, $idSmt, $jurnal);
        $mapels = $this->elearningModel->getMapelArray() ?: [];
        if ($jurnal && ! isset($mapels[static::intVal($jurnal->id_mapel)])) {
            $mapels[static::intVal($jurnal->id_mapel)] = 'Mapel #'.static::intVal($jurnal->id_mapel).' (arsip)';
        }

        // Prefill dari tautan, mis. kartu jadwal: ?id_jadwal=..&kelas=..&mapel=..
        $prefillKelas = (int) ($this->request->query('kelas') ?? $this->request->query('id_kelas') ?? 0);
        $prefillMapel = (int) ($this->request->query('mapel') ?? $this->request->query('id_mapel') ?? 0);
        $prefillJadwal = 0;
        $prefillJam = '';

        if ($copySource) {
            if ($prefillKelas === 0) {
                $prefillKelas = static::intVal($copySource->id_kelas);
            }
            if ($prefillMapel === 0) {
                $prefillMapel = static::intVal($copySource->id_mapel);
            }
        }

        // Prefill slot jadwal: hanya bila slot ada di periode aktif dan diampu guru ini.
        $prefillJadwalId = (int) ($this->request->query('id_jadwal') ?? 0);
        if (! $jurnal && ! $copySource && $prefillJadwalId > 0) {
            $db = DB::connection();
            $slot = $db->table('kelas_jadwal_mapel')
                ->where('id_jadwal', $prefillJadwalId)
                ->where('id_tp', $idTp)
                ->where('id_smt', $idSmt)
                ->first();
            if ($slot && isset($assignedPairs[static::intVal($slot->id_kelas).':'.static::intVal($slot->id_mapel)])) {
                $prefillJadwal = static::intVal($slot->id_jadwal);
                $prefillJam = static::strVal($slot->jam_ke ?? '');
                if ($prefillKelas === 0) {
                    $prefillKelas = static::intVal($slot->id_kelas);
                }
                if ($prefillMapel === 0) {
                    $prefillMapel = static::intVal($slot->id_mapel);
                }
            }
        }

        // Dimensi Profil Pancasila terpilih (centang awal saat edit/salin).
        $profilSource = $jurnal ?: $copySource;
        $selectedProfil = [];
        if ($profilSource && ! empty($profilSource->profil_pancasila)) {
            $selectedProfil = json_decode(static::strVal($profilSource->profil_pancasila), true) ?: [];
        }

        // Tombol "salin jurnal terakhir" hanya ditawarkan pada mode tulis baru.
        $lastJurnal = (! $jurnal && ! $copySource)
            ? $this->jurnalModel->jurnalTerakhir($idGuru, $idTp, $idSmt)
            : null;

        $mode = $jurnal ? 'Edit' : ($copySource ? 'Salin' : 'Tulis');

        // Daftar guru lain untuk opsi mengajar sebagai pengganti (inval).
        $guruList = [];
        try {
            $gb = DB::table('master_guru')
                ->select('id_guru', 'nama_guru')
                ->where('id_guru', '!=', $idGuru);
            if (Schema::hasColumn('master_guru', 'deleted_at')) {
                $gb->whereRaw('deleted_at IS NULL');
            }
            $guruList = $gb->orderBy('nama_guru')->get()->all();
        } catch (\Throwable $e) {
            $guruList = [];
        }

        $data = [
            'title' => $mode.' Jurnal Mengajar',
            'judul' => $mode.' Jurnal Mengajar',
            'subjudul' => $copySource ? 'Salin dari jurnal sebelumnya' : 'Agenda Harian Pembelajaran',
            'user' => $tData['user'],
            'guru' => $guru,
            'setting' => $this->getSettingRow(),
            'tp_active' => $tData['tp'],
            'smt_active' => $tData['smt'],
            'jurnal' => $jurnal,
            'copy_source' => $copySource,
            'prefill_data' => $prefillData,
            'last_jurnal' => $lastJurnal,
            'jadwal_hari_ini' => $jadwalHariIni,
            'tanpa_penugasan' => empty($assignedPairs),
            'kelases' => $kelases,
            'mapels' => $mapels,
            'guru_list' => $guruList,
            'profil_options' => self::profilPancasilaOptions(),
            'model_options' => self::modelBelajarOptions(),
            'selected_profil' => $selectedProfil,
            'prefill_kelas' => $prefillKelas,
            'prefill_mapel' => $prefillMapel,
            'prefill_jadwal' => $prefillJadwal,
            'prefill_jam' => $prefillJam,
            // Konteks kembali: tautan dari gerbang absen pulang mengirim
            // kembali=absen agar setelah simpan guru langsung ke halaman absen.
            'kembali' => $this->request->query('kembali') === 'absen' ? 'absen' : '',
            'hideBottomNav' => true,
        ];

        return view('guru.jurnal.form', $data);
    }

    /**
     * Daftar siswa aktif pada kelas terpilih untuk pemilihan "Siswa Tidak
     * Hadir". Gate-nya sama seperti dropdown kelas di form: kelas harus ada
     * pada periode aktif — bukan sekadar kelas diampu, karena dropdown itu
     * sendiri memuat semua kelas periode ini.
     */
    public function siswa(int $idKelas): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
        }

        $idKelas = static::intVal($idKelas);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        $db = DB::connection();
        $kelas = $db->table('master_kelas')
            ->where('id_kelas', $idKelas)
            ->where('id_tp', $idTp)
            ->where('id_smt', $idSmt)
            ->first();
        if (! $kelas) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak ditemukan pada periode aktif.']);
        }

        $tanggal = trim((string) ($this->request->query('tanggal') ?? $this->request->query('tgl') ?? date('Y-m-d')));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            $tanggal = date('Y-m-d');
        }

        $siswaList = (new SiswaPresensiModel)->getSiswaByKelas($idKelas, $idTp, $idSmt);
        $siswaIds = array_map(static fn ($s) => static::intVal($s->id_siswa), $siswaList);

        $presensiMap = [];
        if (! empty($siswaIds)) {
            $presensiRows = $db->table('presensi_siswa')
                ->whereIn('id_siswa', $siswaIds)
                ->where('tgl', $tanggal)
                ->select('id_siswa', 'status', 'jam_masuk', 'jam')
                ->get();
            foreach ($presensiRows as $p) {
                $presensiMap[static::intVal($p->id_siswa)] = static::strVal($p->status);
            }
        }

        $rows = [];
        $totalHadir = 0;
        $totalTidakHadir = 0;

        foreach ($siswaList as $s) {
            $rawStatus = $presensiMap[static::intVal($s->id_siswa)] ?? null;
            $status = 'TIDAK_ABSEN';
            $label = 'Tidak Absen';
            $isHadir = false;

            if ($rawStatus !== null) {
                $upper = strtoupper(trim(static::strVal($rawStatus)));
                if ($upper === 'HADIR') {
                    $status = 'HADIR';
                    $label = 'Hadir';
                    $isHadir = true;
                } elseif ($upper === 'SAKIT') {
                    $status = 'SAKIT';
                    $label = 'Sakit';
                } elseif ($upper === 'IZIN') {
                    $status = 'IZIN';
                    $label = 'Izin';
                } elseif ($upper === 'ALPA') {
                    $status = 'ALPA';
                    $label = 'Alpa';
                } elseif ($upper === 'BDR') {
                    $status = 'BDR';
                    $label = 'BDR';
                } else {
                    $status = 'TANPA_KETERANGAN';
                    $label = 'Tidak Absen';
                }
            }

            if ($isHadir) {
                $totalHadir++;
            } else {
                $totalTidakHadir++;
            }

            $rows[] = [
                'id_siswa' => static::intVal($s->id_siswa),
                'nama' => static::strVal($s->nama),
                'status_presensi' => $status,
                'status_label' => $label,
                'is_hadir' => $isHadir,
            ];
        }

        return $this->response->json([
            'status' => true,
            'nama_kelas' => static::strVal($kelas->nama_kelas ?? ''),
            'tanggal' => $tanggal,
            'summary' => [
                'total' => count($rows),
                'hadir' => $totalHadir,
                'tidak_hadir' => $totalTidakHadir,
            ],
            'data' => $rows,
        ]);
    }

    /**
     * Normalisasi "siswa_absent": pilihan picker berupa JSON ID siswa —
     * saring agar hanya ID siswa aktif pada kelas terpilih yang tersimpan.
     * Teks bebas ("Nihil" atau nama manual) dipertahankan apa adanya.
     */
    private function normalisasiSiswaAbsent(string $raw, int $idKelas, int $idTp, int $idSmt): string
    {
        $trimmed = trim(static::strVal($raw));
        if ($trimmed === '' || $trimmed === '[]') {
            return '';
        }
        if (! str_starts_with($trimmed, '[')) {
            return $trimmed; // teks bebas legacy dari form lama
        }

        $ids = json_decode($trimmed, true);
        if (! is_array($ids)) {
            return ''; // JSON rusak → kosongkan
        }

        $diKelas = [];
        foreach ((new SiswaPresensiModel)->getSiswaByKelas($idKelas, $idTp, $idSmt) as $s) {
            $diKelas[static::intVal($s->id_siswa)] = true;
        }
        $ids = array_values(array_filter(array_map(static fn ($v): int => static::intVal($v), $ids),
            static fn ($id): bool => isset($diKelas[$id])
        ));

        return ! empty($ids) ? (string) json_encode(array_values(array_unique($ids))) : '';
    }
}

<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\JurnalGuruModel;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use App\Services\WajibJurnalPulangService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper jurnal untuk JurnalController (JurnalSimpanHelpers).
 */
trait JurnalSimpanHelpers
{
    /**
     * Kumpulkan & bersihkan seluruh input POST sesuai struktur payload jurnal.
     *
     * @return array<string, mixed>
     */
    /**
     * @return array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}
     */
    private function inputJurnal(): array
    {
        $post = fn (string $name): string => trim(static::strVal($this->request->input($name) ?? ''));

        return [
            'id_jurnal' => static::intVal($this->request->input('id_jurnal')),
            'tanggal' => $post('tanggal'),
            'id_kelas' => static::intVal($this->request->input('id_kelas')),
            'id_mapel' => static::intVal($this->request->input('id_mapel')),
            'jam_ke' => $post('jam_ke'),
            'id_jadwal' => static::intVal($this->request->input('id_jadwal')),
            'materi_pokok' => $post('materi_pokok'),
            'tujuan_pembelajaran' => $post('tujuan_pembelajaran'),
            'model_belajar' => $post('model_belajar'),
            'kegiatan_belajar' => $post('kegiatan_belajar'),
            'profil_pancasila' => array_values(array_map(static fn ($v): string => static::strVal($v), (array) $this->request->input('profil_pancasila'))),
            'jenis_asesmen' => $post('jenis_asesmen'),
            'refleksi' => $post('refleksi'),
            'media_alat' => $post('media_alat'),
            'siswa_absent' => $post('siswa_absent'),
            'tindak_lanjut' => $post('tindak_lanjut'),
            'catatan_khusus' => $post('catatan_khusus'),
            'is_pengganti' => (int) ($this->request->input('is_pengganti') ?? 0) === 1 ? 1 : 0,
            'id_guru_asli' => static::intVal($this->request->input('id_guru_asli') ?? 0),
        ];
    }

    /**
     * Validasi dasar input (tanggal, wajib, panjang field).
     * Mengembalikan pesan kesalahan, atau null bila lolos. jam_ke kosong
     * diisi '-' (nilai legacy kolom).
     *
     * @param  array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}  $in
     */
    private function validasiInputJurnal(array &$in): ?string
    {
        // ── Tanggal: format Y-m-d, tanggal nyata, tidak di masa depan.
        if ($in['tanggal'] === '') {
            return 'Tanggal jurnal wajib diisi.';
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $in['tanggal']);
        if (! $d || $d->format('Y-m-d') !== $in['tanggal']) {
            return 'Format tanggal tidak valid.';
        }
        if ($in['tanggal'] > date('Y-m-d')) {
            return 'Tanggal jurnal tidak boleh melebihi hari ini.';
        }

        // ── Wajib.
        if (! $in['id_kelas'] || ! $in['id_mapel'] || $in['materi_pokok'] === '') {
            return 'Harap lengkapi Kelas, Mata Pelajaran, dan Materi Pokok.';
        }

        // ── Panjang mengikuti kolom DB (nilai legacy tetap tersimpan apa adanya).
        if ($in['jam_ke'] === '') {
            $in['jam_ke'] = '-';
        } elseif (mb_strlen(static::strVal($in['jam_ke'])) > 20) {
            return 'Jam ke terlalu panjang (maksimal 20 karakter).';
        }
        if (mb_strlen(static::strVal($in['model_belajar'])) > 100) {
            return 'Model belajar terlalu panjang (maksimal 100 karakter).';
        }
        if (mb_strlen(static::strVal($in['jenis_asesmen'])) > 50) {
            return 'Jenis asesmen terlalu panjang (maksimal 50 karakter).';
        }

        return null;
    }

    /**
     * Saring pilihan Profil Pancasila ke daftar opsi sah + nilai lama,
     * agar dimensi yang sudah tersimpan tidak hilang saat edit.
     *
     * @param  array<array-key, string>  $profil
     * @return list<string>
     */
    private function saringProfilPancasila(array $profil, ?object $existing): array
    {
        $allowedProfil = self::profilPancasilaOptions();
        if ($existing && ! empty($existing->profil_pancasila)) {
            $legacyProfil = json_decode(static::strVal($existing->profil_pancasila), true);
            if (is_array($legacyProfil)) {
                $legacyProfil = array_map(static fn ($v): string => static::strVal($v), $legacyProfil);
                $allowedProfil = array_values(array_unique(array_merge($allowedProfil, $legacyProfil)));
            }
        }

        return array_values(array_intersect($profil, $allowedProfil));
    }

    /**
     * Kelas dan mapel harus ada pada periode jurnal. Relasi lama yang sudah
     * terhapus tetap dipertahankan saat edit selama nilai kelas/mapel tidak diubah.
     */
    private function validasiRelasi(int $idKelas, int $idMapel, ?JurnalGuruModel $existing, int $ownerTp, int $ownerSmt): ?string
    {
        $db = DB::connection();

        $kelasBuilder = $db->table('master_kelas')->where('id_kelas', $idKelas);
        if (Schema::hasColumn('master_kelas', 'id_tp')) {
            $kelasBuilder->where('id_tp', $ownerTp);
        }
        if (Schema::hasColumn('master_kelas', 'id_smt')) {
            $kelasBuilder->where('id_smt', $ownerSmt);
        }
        if (! $kelasBuilder->first() && ! ($existing && static::intVal($existing->id_kelas) === $idKelas)) {
            return 'Kelas yang dipilih tidak ditemukan pada tahun pelajaran jurnal.';
        }

        $mapel = $db->table('master_mapel')->where('id_mapel', $idMapel)->first();
        if (! $mapel && ! ($existing && static::intVal($existing->id_mapel) === $idMapel)) {
            return 'Mata pelajaran yang dipilih tidak ditemukan.';
        }

        return null;
    }

    /** Nama kelas & mapel untuk pesan kesalahan penugasan. */
    private function labelKelasMapel(int $idKelas, int $idMapel): string
    {
        $db = DB::connection();
        $kelas = $db->table('master_kelas')->where('id_kelas', $idKelas)->first();
        $mapel = $db->table('master_mapel')->where('id_mapel', $idMapel)->first();
        $kelasLabel = trim((string) ($kelas->nama_kelas ?? ('Kelas #'.$idKelas)));
        $mapelLabel = trim((string) ($mapel->nama_mapel ?? ('Mapel #'.$idMapel)));

        return $kelasLabel.' - '.$mapelLabel;
    }

    /**
     * Ikat slot jadwal: slot eksplisit dipakai hanya bila cocok kelas, mapel,
     * periode, dan hari tanggal jurnal. Jurnal baru tanpa slot diikat otomatis
     * bila hanya ada satu slot yang cocok, sehingga gerbang pulang tidak
     * perlu menebak pasangan kelas:mapel saat ada beberapa sesi sehari.
     *
     * @param  array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}  $in
     */
    private function ikatSlotJadwal(array $in, int $ownerGuruId, int $ownerTp, int $ownerSmt): int
    {
        $hariTanggal = (int) date('N', (strtotime(static::strVal($in['tanggal'])) ?: time()));
        if ($hariTanggal === 7) {
            // Samakan dengan quick-pick form: Minggu memakai jadwal Senin.
            $hariTanggal = 1;
        }

        $db = DB::connection();
        $idJadwal = $in['id_jadwal'];

        if ($idJadwal > 0) {
            $jadwalRow = Schema::hasTable('kelas_jadwal_mapel')
                ? $db->table('kelas_jadwal_mapel')->where('id_jadwal', $idJadwal)->first()
                : null;
            $slotCocok = $jadwalRow
                && static::intVal($jadwalRow->id_kelas ?? 0) === $in['id_kelas']
                && static::intVal($jadwalRow->id_mapel ?? 0) === $in['id_mapel']
                && static::intVal($jadwalRow->id_tp ?? 0) === $ownerTp
                && static::intVal($jadwalRow->id_smt ?? 0) === $ownerSmt
                && static::intVal($jadwalRow->id_hari ?? 0) === $hariTanggal;
            if (! $slotCocok) {
                $idJadwal = 0;
            }
        }

        // Jurnal baru tanpa slot eksplisit: ikat otomatis bila jelas.
        // (Edit tidak pernah diikat ulang otomatis agar relasi lama aman.)
        if ($idJadwal <= 0 && $in['id_jurnal'] <= 0 && $ownerGuruId > 0) {
            $slots = $this->elearningModel->getJadwalKbmGuruHariIni($ownerGuruId, $hariTanggal, $ownerTp, $ownerSmt);

            $samePair = [];
            foreach ($slots as $slot) {
                if (static::intVal($slot->id_kelas ?? 0) === $in['id_kelas']
                    && static::intVal($slot->id_mapel ?? 0) === $in['id_mapel']) {
                    $samePair[] = $slot;
                }
            }

            if (count($samePair) === 1) {
                return static::intVal($samePair[0]->id_jadwal ?? 0);
            }

            // Beberapa slot pasangan sama: dibedakan lewat jam ke bila unik.
            $jamCari = JurnalGuruModel::normalizeJamKe($in['jam_ke']);
            if ($jamCari !== '') {
                $sameJam = [];
                foreach ($samePair as $slot) {
                    if (JurnalGuruModel::normalizeJamKe($slot->jam_ke ?? '') === $jamCari) {
                        $sameJam[] = $slot;
                    }
                }
                if (count($sameJam) === 1) {
                    return static::intVal($sameJam[0]->id_jadwal ?? 0);
                }
            }
        }

        return $idJadwal;
    }

    /**
     * Simpan Jurnal (Insert / Update)
     */
    public function save(): mixed
    {
        $tData = $this->getTeacherData();
        if (! $tData) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Sesi berakhir']);
            }

            return redirect()->to('auth');
        }

        if (! $tData['guru']) {
            return $this->failSave('Profil Guru tidak ditemukan. Harap hubungi admin.');
        }

        $idGuru = static::intVal($tData['guru']->id_guru);
        $idTp = static::intVal($tData['tp']->id_tp ?? 1);
        $idSmt = static::intVal($tData['smt']->id_smt ?? 1);

        $in = $this->inputJurnal();

        // ── 1. Validasi dasar input.
        if ($err = $this->validasiInputJurnal($in)) {
            return $this->failSave($err);
        }

        // ── 2. Kepemilikan saat edit: jurnal milik guru (atau admin).
        $existing = null;
        if ($in['id_jurnal'] > 0) {
            $existing = $this->jurnalModel->find(static::intVal($in['id_jurnal']));
            if (! $existing || (static::intVal($existing->id_guru) !== $idGuru && auth()->user()?->role != '1')) {
                return $this->failSave('Akses ditolak untuk mengedit jurnal ini.');
            }
        }

        // ── 3. Periode: jurnal lama tetap pada TP/SMT asal agar edit tidak memindahkan periode.
        $ownerGuruId = $existing ? static::intVal($existing->id_guru) : $idGuru;
        $ownerTp = $existing ? (int) ($existing->id_tp ?: $idTp) : $idTp;
        $ownerSmt = $existing ? (int) ($existing->id_smt ?: $idSmt) : $idSmt;

        // ── 4. Profil Pancasila: hanya dimensi yang sah, nilai lama dipertahankan.
        $profil = $this->saringProfilPancasila($in['profil_pancasila'], $existing);

        // ── 5. Kelas & mapel harus ada pada periode jurnal.
        if ($err = $this->validasiRelasi($in['id_kelas'], $in['id_mapel'], $existing, $ownerTp, $ownerSmt)) {
            return $this->failSave($err);
        }

        // ── 6. Penugasan: pasangan kelas:mapel adalah sumber sesi jadwal,
        //      quick-pick, dan gerbang wajib jurnal. Jurnal baru hanya untuk
        //      pasangan yang diampu guru (atau guru yang digantikan saat inval);
        //      jurnal lama yang sudah tidak ditugaskan tetap bisa diedit selama
        //      kelas/mapelnya tidak diubah.
        $flagPengganti = (int) ($in['is_pengganti'] ?? 0) === 1;
        $idGuruAsliInput = (int) ($in['id_guru_asli'] ?? 0);
        if ($flagPengganti && $idGuruAsliInput <= 0) {
            return $this->failSave('Pilih guru yang digantikan untuk mode guru pengganti (inval).');
        }
        $isPengganti = $flagPengganti && $idGuruAsliInput > 0;
        $idGuruAsli = $isPengganti ? $idGuruAsliInput : 0;
        if ($isPengganti && $idGuruAsli === $ownerGuruId) {
            $isPengganti = false;
            $idGuruAsli = 0;
        }
        $targetGuruPenugasan = $isPengganti ? $idGuruAsli : $ownerGuruId;

        $pairTetap = $existing
            && static::intVal($existing->id_kelas) === $in['id_kelas']
            && static::intVal($existing->id_mapel) === $in['id_mapel'];
        $pairs = $this->elearningModel->getGuruAssignedPairs($targetGuruPenugasan, $ownerTp, $ownerSmt);
        if (! $pairTetap && ! isset($pairs[$in['id_kelas'].':'.$in['id_mapel']])) {
            return $this->failSave(
                $isPengganti
                    ? 'Guru yang digantikan tidak ditugaskan mengajar '.$this->labelKelasMapel($in['id_kelas'], $in['id_mapel']).' pada periode ini.'
                    : 'Anda tidak ditugaskan mengajar '.$this->labelKelasMapel($in['id_kelas'], $in['id_mapel'])
                        .' pada tahun pelajaran/semester jurnal ini. Pilih kelas dan mapel yang sesuai atau minta admin memperbarui penugasan.'
            );
        }

        // ── 7. Slot jadwal rujukan (untuk inval, tautkan ke slot guru yang digantikan).
        $idJadwal = $this->ikatSlotJadwal($in, $targetGuruPenugasan, $ownerTp, $ownerSmt);

        // ── 8. Siswa tidak hadir: ID picker disaring ke siswa kelas terpilih.
        $in['siswa_absent'] = $this->normalisasiSiswaAbsent($in['siswa_absent'], $in['id_kelas'], $ownerTp, $ownerSmt);

        // ── 9. Cegah jurnal ganda guru+periode+tanggal+jam+kelas+mapel.
        if ($this->jurnalModel->adaJurnalGanda(
            $ownerGuruId, $ownerTp, $ownerSmt,
            $in['tanggal'], $in['jam_ke'], $in['id_kelas'], $in['id_mapel'],
            $in['id_jurnal'],
            $idGuruAsli
        )) {
            return $this->failSave('Jurnal untuk kelas, mapel, dan jam tersebut pada tanggal '
                .date('d/m/Y', (strtotime(static::strVal($in['tanggal'])) ?: time())).' sudah ada.');
        }

        $payload = [
            'id_guru' => $ownerGuruId,
            'id_jadwal' => $idJadwal ?: null,
            'id_kelas' => $in['id_kelas'],
            'id_mapel' => $in['id_mapel'],
            'id_tp' => $ownerTp,
            'id_smt' => $ownerSmt,
            'tanggal' => $in['tanggal'],
            'jam_ke' => $in['jam_ke'],
            'materi_pokok' => $in['materi_pokok'],
            'tujuan_pembelajaran' => $in['tujuan_pembelajaran'],
            'model_belajar' => $in['model_belajar'],
            'kegiatan_belajar' => $in['kegiatan_belajar'],
            'profil_pancasila' => ! empty($profil) ? json_encode($profil) : null,
            'jenis_asesmen' => $in['jenis_asesmen'],
            'refleksi' => $in['refleksi'],
            'media_alat' => $in['media_alat'],
            'siswa_absent' => $in['siswa_absent'],
            'tindak_lanjut' => $in['tindak_lanjut'],
            'catatan_khusus' => $in['catatan_khusus'],
        ];
        if (Schema::hasColumn('guru_jurnal', 'is_pengganti')) {
            $payload['is_pengganti'] = $isPengganti ? 1 : 0;
        }
        if (Schema::hasColumn('guru_jurnal', 'id_guru_asli')) {
            $payload['id_guru_asli'] = $isPengganti ? $idGuruAsli : null;
        }

        try {
            if ($in['id_jurnal'] > 0) {
                $this->jurnalModel->newQuery()->where('id_jurnal', $in['id_jurnal'])->update($payload);
                $idJurnal = $in['id_jurnal'];

                // Isi berubah → persetujuan/penolakan lama tidak boleh melekat
                // pada teks yang berbeda. Jurnal kembali ke antrean validasi.
                $sudahDinilai = $existing && in_array(
                    static::strVal($existing->validasi_status ?? ''),
                    [JurnalGuruModel::VALIDASI_APPROVED, JurnalGuruModel::VALIDASI_REJECTED],
                    true
                );
                if ($sudahDinilai) {
                    $this->jurnalModel->resetValidasi(static::intVal($idJurnal));
                }

                $this->kabariPiketValidasi($ownerGuruId, $in, $sudahDinilai);

                $msg = 'Jurnal mengajar berhasil diperbarui.';
                if ($sudahDinilai) {
                    $msg .= ' Isi berubah — jurnal masuk antrean validasi ulang.';
                }
            } else {
                $idJurnal = $this->jurnalModel->newQuery()->insertGetId($payload);
                if (! $idJurnal) {
                    throw new \RuntimeException('insert gagal');
                }
                $this->kabariPiketValidasi($ownerGuruId, $in, false);
                $msg = 'Jurnal mengajar berhasil disimpan.';
            }

            // ── Peringatan ringan bila guru belum absen masuk pada hari ini
            if ($in['tanggal'] === date('Y-m-d') && Schema::hasTable('absensi_harian')) {
                $userIdLogin = static::intVal(auth()->id() ?? 0);
                if ($userIdLogin > 0) {
                    $sudahMasuk = DB::table('absensi_harian')
                        ->where('user_id', $userIdLogin)
                        ->where('tgl', $in['tanggal'])
                        ->whereNotNull('jam_masuk')
                        ->exists();
                    if (! $sudahMasuk) {
                        $msg .= ' (Catatan: Anda belum tercatat absen masuk hari ini.)';
                    }
                }
            }

            // ── Tujuan akhir sesuai konteks asal guru.
            $redirect = $this->redirectSetelahSimpan(static::strVal($this->request->input('after')), $idJurnal, $in);
            if ($redirect['lanjut']) {
                // "Simpan & tulis lagi" membuka form baru untuk kelas/mapel yang sama.
                $msg .= ' Lanjutkan jurnal berikutnya.';
            } elseif ($redirect['absen']) {
                $msg .= ' Silakan lanjutkan absen pulang.';
            }

            if ($this->request->ajax()) {
                return $this->response->json([
                    'status' => true,
                    'message' => $msg,
                    'id_jurnal' => $idJurnal,
                    'redirect' => url($redirect['url']),
                ]);
            }

            return redirect()->to($redirect['url'])->with('success', $msg);
        } catch (\Throwable $e) {
            Log::error('[guru/jurnal/save] '.$e->getMessage());

            return $this->failSave('Gagal menyimpan jurnal. Silakan coba lagi.');
        }
    }

    /**
     * Beri tahu guru piket yang bertugas hari ini bahwa ada jurnal masuk
     * antrean validasi — tanpa ini jurnal menunggu tanpa ada yang tahu.
     *
     * Hanya jalan saat mode ketat aktif: di luar itu sekolah tidak menagih
     * validasi sebelum absen pulang, jadi pesannya hanya menjadi spam.
     * Sekali per guru per tanggal (sehari bisa 5–6 sesi dan piketnya bisa
     * belasan orang), dan isinya menyebut jumlah sesi yang menunggu supaya
     * petugas tetap tahu sisanya.
     *
     * Kegagalan kirim tidak boleh menggagalkan penyimpanan jurnal.
     *
     * @param  array<string, mixed>  $in
     */
    private function kabariPiketValidasi(int $ownerGuruId, array $in, bool $validasiUlang): void
    {
        try {
            if (! WajibJurnalPulangService::butuhValidasi(AttendancePolicy::setting())) {
                return;
            }

            $tanggal = static::strVal($in['tanggal']);
            if ($tanggal === '') {
                return;
            }

            $akun = WajibJurnalPulangService::akunPetugasValidasi(date('Y-m-d'));
            if (empty($akun)) {
                return;
            }

            $db = DB::connection();
            $menunggu = (int) $db->table('guru_jurnal')
                ->where('id_guru', $ownerGuruId)
                ->where('tanggal', $tanggal)
                ->where(function ($q) {
                    $q->where('validasi_status', null)->orWhere('validasi_status', '!=', JurnalGuruModel::VALIDASI_APPROVED);
                })
                ->count();
            if ($menunggu <= 0) {
                return;
            }

            // Satu kabar per guru per tanggal per hari.
            $kunci = 'jurnal-validasi-notif|'.$ownerGuruId.'|'.$tanggal.'|'.date('Y-m-d');
            if (cache($kunci) !== null) {
                return;
            }

            $guru = $db->table('master_guru')
                ->select('nama_guru')->where('id_guru', $ownerGuruId)->first();

            (new NotificationService)->notifyJurnalMenungguValidasi(
                (string) ($guru->nama_guru ?? ('Guru #'.$ownerGuruId)),
                $tanggal,
                $menunggu,
                $akun,
                $validasiUlang
            );

            Cache::put($kunci, 1, max(60, strtotime(date('Y-m-d 23:59:59')) - time()));
        } catch (\Throwable $e) {
            Log::error('[guru/jurnal] notifikasi antrean validasi gagal: '.$e->getMessage());
        }
    }

    /**
     * URL tujuan setelah simpan: tulis lagi (mode baru), balik ke absen
     * (tautan gerbang absen pulang), atau riwayat pada bulan jurnal agar
     * entri langsung terlihat.
     *
     * @param  array{id_jurnal: int, tanggal: string, id_kelas: int, id_mapel: int, jam_ke: string, id_jadwal: int, materi_pokok: string, tujuan_pembelajaran: string, model_belajar: string, kegiatan_belajar: string, profil_pancasila: list<string>, jenis_asesmen: string, refleksi: string, media_alat: string, siswa_absent: string, tindak_lanjut: string, catatan_khusus: string}  $in
     * @return array{url:string, lanjut:bool, absen:bool}
     */
    private function redirectSetelahSimpan(string $after, int $idJurnal, array $in): array
    {
        $kembaliAbsen = $this->request->input('kembali') === 'absen';

        if ($after === 'again' && $idJurnal > 0 && $in['id_jurnal'] <= 0) {
            return [
                'url' => 'guru/jurnal/create?kelas='.$in['id_kelas'].'&mapel='.$in['id_mapel'],
                'lanjut' => true,
                'absen' => false,
            ];
        }
        if ($kembaliAbsen) {
            return ['url' => 'presensi', 'lanjut' => false, 'absen' => true];
        }

        return [
            'url' => 'guru/jurnal?bulan='.date('m', (strtotime(static::strVal($in['tanggal'])) ?: time()))
                .'&tahun='.date('Y', (strtotime(static::strVal($in['tanggal'])) ?: time())),
            'lanjut' => false,
            'absen' => false,
        ];
    }

    /** Respons gagal simpan: JSON untuk AJAX, kembali ke form dengan input terisi. */
    private function failSave(string $message): mixed
    {
        if ($this->request->ajax()) {
            return $this->response->json(['status' => false, 'message' => $message]);
        }

        $idJurnal = static::intVal($this->request->input('id_jurnal'));
        $target = $idJurnal > 0 ? 'guru/jurnal/edit/'.$idJurnal : 'guru/jurnal/create';
        if ($this->request->input('kembali') === 'absen') {
            $target .= '?kembali=absen';
        }

        return redirect()->to($target)->withInput()->with('error', $message);
    }
}

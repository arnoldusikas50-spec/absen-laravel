<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\AuditLogModel;
use App\Models\JurnalGuruModel;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;

/**
 * Helper piket untuk PiketController (PiketLaporanHelpers).
 */
trait PiketInputLaporanHelpers
{
    public function inputLaporan(): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $data = $this->getCommonData('Input Kehadiran Guru (Piket)');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $filterKelas = (int) ($this->request->query('kelas') ?? 0);
        $data['tanggal'] = $tanggal;
        $data['filter_kelas'] = $filterKelas;

        // Deep link filter temuan dari dashboard piket (?issue=...)
        $issue = (string) ($this->request->query('issue') ?? '');
        $data['issue_filter'] = in_array($issue, ['tanpa_jurnal', 'tanpa_scan', 'pengganti', 'mismatch', 'belum', 'absen_siswa', 'perlu_validasi', 'jurnal_valid', 'jurnal_perlu_perbaikan'], true)
            ? $issue : '';

        // Guru piket yang ikut mengajar tidak menilai jurnalnya sendiri — sama
        // seperti larangan di validasiJurnal(). UI memakai angka ini untuk
        // menyembunyikan tombolnya, bukan hanya mengandalkan penolakan server.
        $data['val_guru_sendiri'] = ($this->isKepsek() || $this->isAdminPiket() || empty($this->guru->id_guru))
            ? 0
            : static::intVal($this->guru->id_guru);

        // Assignments & Names (satu sumber via helper)
        [$teacherMap, $guruNames] = $this->resolveTeacherMap();

        // Schedule
        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);

        // Manual Input — kunci per (kelas, jam, mapel); '*' = fallback baris lama
        // sebelum migrasi unique per mapel.
        $manuals = $this->piketModel->getPresensiGuru($tanggal);
        $manualMap = [];
        foreach ($manuals as $m) {
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)][is_numeric($m->id_mapel ?? null) ? (int) $m->id_mapel : '*'] = $m;
            $manualMap[static::intVal($m->id_kelas)][static::strVal($m->jam_ke)]['*'] ??= $m;
        }

        // Sumber monitoring KBM: jurnal mengajar + check-in guru.
        // Kehadiran siswa per jam hanya bisa diturunkan dari jurnal
        // (kolom siswa_absent) karena presensi siswa tidak disimpan per jam.
        [$journalMap, $jurnalInfo, $duplikatJurnal, $journalByJadwal] = $this->loadJurnalMap($tanggal);
        $absensiMap = $this->loadAbsensiMap($tanggal);
        // Nama penanda tangan validasi, satu query untuk semua jurnal hari itu.
        $namaValidator = $this->loadValidatorNames($jurnalInfo);

        // Summary Counters
        $statSummary = [
            'total_slot' => 0,
            'sudah_dicek' => 0,
            'belum_dicek' => 0,
            'hadir' => 0,
            'sakit' => 0,
            'izin' => 0,
            'alpa' => 0,
            'jurnal_isi' => 0,
            'jurnal_kosong' => 0,
            'pengganti' => 0,
            'hadir_tanpa_jurnal' => 0,
            'tanpa_scan' => 0,
            'scan_guru' => 0,
            'siswa_absen_jurnal' => 0,
            'siswa_hadir_jurnal' => 0,
            'duplikat_jurnal' => $duplikatJurnal,
            'perlu_validasi' => 0,
            'jurnal_valid' => 0,
            'jurnal_perlu_perbaikan' => 0,
        ];
        $scanGuruIds = [];

        $report = [];
        $classList = $this->elearningModel->getAllKelasSort(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));
        $data['kelas_list'] = $classList;

        foreach ($classList as $idKls => $namaKls) {
            if (! isset($schedules[$idKls])) {
                continue;
            }

            // Ringkasan mengikuti filter kelas yang tampil (dulu dihitung
            // sebelum filter sehingga angka tak cocok dengan daftar).
            if ($filterKelas > 0 && static::intVal($idKls) !== $filterKelas) {
                continue;
            }

            // Pembagi kehadiran per jam: siswa AKTIF di kelas ini.
            $jumlahSiswa = 0;
            try {
                $jumlahSiswa = $this->piketModel->countSiswaAktifKelas(static::intVal($idKls), static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0));
            } catch (\Throwable $e) {
                Log::error('[Piket::inputLaporan] countSiswaAktifKelas: '.$e->getMessage());
            }

            $slots = [];
            foreach ($schedules[$idKls] as $s) {
                $guruId = $teacherMap[$idKls][static::intVal($s->id_mapel)] ?? null;
                // Slot tanpa guru pengampu belum "di-set" dan tidak bisa
                // diisi piket. Jangan tampilkan sebagai baris jurnal.
                if (empty($guruId)) {
                    continue;
                }
                $manualEntry = $manualMap[$idKls][static::strVal($s->jam_ke)][static::intVal($s->id_mapel)]
                    ?? $manualMap[$idKls][static::strVal($s->jam_ke)]['*']
                    ?? null;

                // Jurnal hanya ditampilkan bila sudah di-set ke slot jadwal
                // ini. Jangan fallback ke kelas/mapel/jam: jurnal lama yang
                // belum tertaut bisa muncul di slot yang bukan miliknya.
                $idJadwalSlot = static::intVal($s->id_jadwal ?? 0);
                $jurnalId = $idJadwalSlot > 0 ? static::intVal($journalByJadwal[$idJadwalSlot] ?? 0) : 0;
                $jurnalRow = $jurnalId > 0 ? ($jurnalInfo[$jurnalId] ?? null) : null;
                $jurnalGuruId = static::intVal($jurnalRow->id_guru ?? 0);

                // Status validasi dinormalkan: jurnal warisan (kolom baru
                // belum terisi) dianggap PENDING, bukan ditampilkan kosong.
                $validasiStatus = '';
                if ($jurnalRow) {
                    $validasiStatus = static::strVal($jurnalRow->validasi_status ?? '');
                    if (! in_array($validasiStatus, JurnalGuruModel::validasiStatusList(), true)) {
                        $validasiStatus = JurnalGuruModel::VALIDASI_PENDING;
                    }
                }
                $pengganti = false;
                if ($jurnalRow) {
                    $pengganti = $jurnalGuruId !== static::intVal($guruId);
                }

                $absensiGuru = $absensiMap[static::intVal($guruId)] ?? null;
                $absensiJurnal = $absensiMap[$jurnalGuruId] ?? null;

                $scanMasuk = ! empty($absensiGuru->jam_masuk);
                $penggantiScanMasuk = $pengganti && ! empty($absensiJurnal->jam_masuk);

                $siswaAbsen = $jurnalRow
                    ? $this->piketModel->infoAbsenJurnal($jurnalRow)
                    : ['jumlah' => 0, 'nama' => [], 'ada' => false];
                $siswaHadir = $jurnalRow ? max(0, $jumlahSiswa - static::intVal($siswaAbsen['jumlah'])) : null;

                $statSummary['total_slot']++;
                if ($manualEntry) {
                    $statSummary['sudah_dicek']++;
                    if ($manualEntry->status === 'H') {
                        $statSummary['hadir']++;
                    } elseif ($manualEntry->status === 'S') {
                        $statSummary['sakit']++;
                    } elseif ($manualEntry->status === 'I') {
                        $statSummary['izin']++;
                    } elseif ($manualEntry->status === 'A') {
                        $statSummary['alpa']++;
                    }
                } else {
                    $statSummary['belum_dicek']++;
                }
                if ($jurnalRow) {
                    $statSummary['jurnal_isi']++;
                    $statSummary['siswa_absen_jurnal'] += static::intVal($siswaAbsen['jumlah']);
                    $statSummary['siswa_hadir_jurnal'] += static::intVal($siswaHadir);
                    if ($pengganti) {
                        $statSummary['pengganti']++;
                    }
                    if (! ($pengganti ? $penggantiScanMasuk : $scanMasuk)) {
                        $statSummary['tanpa_scan']++;
                    }
                    if ($validasiStatus === JurnalGuruModel::VALIDASI_PENDING) {
                        $statSummary['perlu_validasi']++;
                    } elseif ($validasiStatus === JurnalGuruModel::VALIDASI_APPROVED) {
                        $statSummary['jurnal_valid']++;
                    } elseif ($validasiStatus === JurnalGuruModel::VALIDASI_REJECTED) {
                        $statSummary['jurnal_perlu_perbaikan']++;
                    }
                } else {
                    $statSummary['jurnal_kosong']++;
                    if ($manualEntry && $manualEntry->status === 'H') {
                        $statSummary['hadir_tanpa_jurnal']++;
                    }
                }
                if ($scanMasuk) {
                    $scanGuruIds[static::intVal($guruId)] = true;
                }

                $slots[] = [
                    'jam_ke' => $s->jam_ke,
                    'id_mapel' => $s->id_mapel,
                    'nama_mapel' => $s->nama_mapel,
                    'id_guru' => $guruId,
                    'nama_guru' => $guruNames[static::intVal($guruId)] ?? 'Guru Tidak Ditemukan',
                    'manual' => $manualEntry,
                    'jurnal' => $jurnalRow,
                    'jurnal_id' => $jurnalRow ? static::intVal($jurnalId) : null,
                    // Pemilik jurnal — BEDA dari 'id_guru' (guru yang terjadwal),
                    // dipakai untuk melarang piket menilai jurnalnya sendiri.
                    'jurnal_id_guru' => $jurnalGuruId,
                    'jurnal_guru_nama' => $jurnalRow ? trim(static::strVal($jurnalRow->nama_guru ?? '')) : '',
                    'pengganti' => $pengganti,
                    'pengganti_scan_masuk' => $penggantiScanMasuk,
                    'pengganti_scan_jam' => $penggantiScanMasuk ? substr(static::strVal($absensiJurnal->jam_masuk), 0, 5) : '',
                    'materi' => $jurnalRow ? trim(static::strVal($jurnalRow->materi_pokok ?? '')) : '',
                    'siswa_total' => $jumlahSiswa,
                    'siswa_hadir' => $siswaHadir,
                    'siswa_absen_jumlah' => static::intVal($siswaAbsen['jumlah']),
                    'siswa_absen_nama' => $siswaAbsen['nama'],
                    'absensi' => $absensiGuru,
                    'scan_masuk' => $scanMasuk,
                    'scan_jam' => $scanMasuk ? substr(static::strVal($absensiGuru->jam_masuk), 0, 5) : '',
                    // Piket menyatakan Hadir padahal jurnal kosong, atau sebaliknya.
                    'piket_mismatch' => $manualEntry
                        ? (($manualEntry->status === 'H' && ! $jurnalRow) || ($manualEntry->status !== 'H' && $jurnalRow))
                        : false,
                    'validasi_status' => $validasiStatus,
                    'validasi_catatan' => $jurnalRow ? trim(static::strVal($jurnalRow->validasi_catatan ?? '')) : '',
                    'validasi_pada' => $jurnalRow ? static::strVal($jurnalRow->validasi_pada ?? '') : '',
                    'validasi_nama' => $jurnalRow ? ($namaValidator[static::intVal($jurnalRow->validasi_oleh ?? 0)] ?? '') : '',
                ];
            }

            if (! empty($slots)) {
                $report[$idKls] = [
                    'nama_kelas' => $namaKls,
                    'jumlah_siswa' => $jumlahSiswa,
                    'slots' => $slots,
                ];
            }
        }

        $statSummary['scan_guru'] = count($scanGuruIds);
        $data['summary'] = $statSummary;
        $data['report'] = $report;

        return view('members.guru.piket_input_laporan_mobile', $data);
    }

    public function saveLaporanGuru(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $idKelas = static::intVal($this->request->input('id_kelas'));
        $jamKe = static::intVal($this->request->input('jam_ke'));
        $idMapel = static::intVal($this->request->input('id_mapel'));
        $status = trim(static::strVal($this->request->input('status')));
        $keterangan = mb_substr(trim(static::strVal($this->request->input('keterangan'))), 0, 500);
        if ($keterangan === '') {
            $keterangan = null;
        }

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (format YYYY-MM-DD, bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
        }
        if ($idKelas <= 0 || $jamKe <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Data kelas dan jam pelajaran harus valid']);
        }
        $allowedStatus = ['H', 'S', 'I', 'A'];
        if (! in_array($status, $allowedStatus, true)) {
            return $this->response->json(['status' => false, 'message' => 'Status tidak valid']);
        }

        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0), $idHari);
        $slotFound = null;
        if (isset($schedules[$idKelas])) {
            foreach ($schedules[$idKelas] as $s) {
                if (static::intVal($s->jam_ke) === $jamKe) {
                    $slotFound = $s;
                    break;
                }
            }
        }

        // Slot wajib ada di jadwal — cegah baris yatim untuk jam tak terjadwal
        if (! $slotFound) {
            return $this->response->json(['status' => false, 'message' => 'Slot jam ke-'.$jamKe.' tidak ada di jadwal kelas ini']);
        }

        // Mapel & guru bersifat otoritatif dari jadwal + penugasan (abaikan kiriman client bila beda)
        $idMapelSlot = static::intVal($slotFound->id_mapel);
        if ($idMapel > 0 && $idMapel !== $idMapelSlot) {
            return $this->response->json(['status' => false, 'message' => 'Mapel tidak sesuai jadwal jam ini']);
        }
        $idMapel = $idMapelSlot;

        [$teacherMap] = $this->resolveTeacherMap();
        $idGuru = static::intVal($teacherMap[$idKelas][$idMapel] ?? 0);
        if ($idGuru <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Guru pengampu mapel ini belum diset. Hubungi admin/kurikulum.']);
        }

        $pencatat = static::intVal($this->user->id ?? 0);
        $data = [
            'tanggal' => $tanggal,
            'id_kelas' => $idKelas,
            'jam_ke' => $jamKe,
            'id_mapel' => $idMapel,
            'id_guru' => $idGuru,
            'status' => $status,
            'keterangan' => $keterangan,
            'is_auto' => 0,
            'updated_by' => $pencatat > 0 ? $pencatat : null,
        ];

        try {
            if ($this->piketModel->savePresensiGuru($data)) {
                $this->catatAksiPiket($tanggal, 'Cek kehadiran guru');

                return $this->response->json(['status' => true, 'message' => 'Data kehadiran berhasil disimpan']);
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveLaporanGuru] '.$e->getMessage());
        }

        return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan data ke database']);
    }

    /**
     * Validasi isian jurnal mengajar — guru piket hari itu, kepala sekolah,
     * atau admin.
     *
     * Menolak jurnal berarti "perbaiki isinya", bukan hukuman: catatan
     * perbaikan wajib diisi, hasilnya diarsip ke audit trail, dan guru
     * pemilik jurnal diberitahu lewat kanal personalnya (bukan grup, supaya
     * nilai satu guru tidak disiarkan ke seluruh sekolah).
     */
    public function validasiJurnal(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->response->statusCode(405)->json(['status' => false, 'message' => 'Metode tidak diizinkan']);
        }

        $idJurnal = static::intVal($this->request->input('id_jurnal'));
        $aksi = strtolower(trim(static::strVal($this->request->input('aksi'))));
        $catatan = mb_substr(trim(static::strVal($this->request->input('catatan'))), 0, 500);

        $statusBaru = [
            'setujui' => JurnalGuruModel::VALIDASI_APPROVED,
            'tolak' => JurnalGuruModel::VALIDASI_REJECTED,
            'batalkan' => JurnalGuruModel::VALIDASI_PENDING,
        ][$aksi] ?? null;

        if ($statusBaru === null) {
            return $this->gagalValidasi('Aksi tidak dikenal. Gunakan setujui, tolak, atau batalkan.');
        }
        if ($idJurnal <= 0) {
            return $this->gagalValidasi('Jurnal tidak ditemukan.');
        }
        if ($aksi === 'tolak' && $catatan === '') {
            return $this->gagalValidasi('Tulis dulu catatan perbaikannya — guru perlu tahu apa yang harus diubah.');
        }

        $jurnalModel = new JurnalGuruModel;
        $jurnal = $this->piketModel->getJurnalById($idJurnal);
        if (! $jurnal) {
            return $this->gagalValidasi('Jurnal tidak ditemukan.');
        }

        $tanggal = static::strVal($jurnal->tanggal ?? '');
        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->gagalValidasi('Tanggal jurnal tidak valid.');
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->gagalValidasi('Validasi historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.');
        }

        // Guru piket yang ikut mengajar tidak menilai jurnalnya sendiri —
        // sama seperti larangan menyetujui izin/dinas milik sendiri.
        $idGuruPemilik = static::intVal($jurnal->id_guru ?? 0);
        if (! $this->isAdminPiket() && $this->guru && $idGuruPemilik === static::intVal($this->guru->id_guru ?? 0)) {
            return $this->gagalValidasi('Anda tidak dapat memvalidasi jurnal Anda sendiri.');
        }

        $lama = static::strVal($jurnal->validasi_status ?? '');
        if (! in_array($lama, JurnalGuruModel::validasiStatusList(), true)) {
            $lama = JurnalGuruModel::VALIDASI_PENDING;
        }
        if ($lama === $statusBaru) {
            return $this->response->json([
                'status' => true,
                'message' => $this->labelValidasi($statusBaru).' sudah tercatat.',
                'validasi_status' => $statusBaru,
            ]);
        }

        $actorId = static::intVal($this->user->id ?? 0);
        $catatanSimpan = $catatan !== '' ? $catatan : null;

        try {
            $hasil = $jurnalModel->setValidasi($idJurnal, $statusBaru, $actorId, $catatanSimpan, [$lama]);
        } catch (\Throwable $e) {
            Log::error('[Piket::validasiJurnal] '.$e->getMessage());

            return $this->gagalValidasi('Validasi gagal tersimpan. Coba lagi sebentar.');
        }

        if ($hasil['kode'] === 'hilang') {
            return $this->gagalValidasi('Jurnal tidak ditemukan lagi.');
        }
        if ($hasil['kode'] === 'berubah') {
            return $this->gagalValidasi(
                'Status jurnal baru saja diubah validator lain. Muat ulang halaman untuk melihat kondisi terakhir.',
                ['validasi_status' => $hasil['status']]
            );
        }

        $labelKelasMapel = trim(static::strVal($jurnal->nama_kelas ?? '')).' · '.trim(static::strVal($jurnal->nama_mapel ?? ''));

        try {
            $idUserGuru = $this->idUserGuru($idGuruPemilik);
            (new AuditLogModel)->log(
                'guru_jurnal',
                $idJurnal,
                'JURNAL_'.strtoupper(static::strVal($aksi)),
                $idUserGuru ?: null,
                $actorId,
                ['validasi_status' => $lama],
                ['validasi_status' => $statusBaru, 'validasi_catatan' => $catatanSimpan],
                'Validasi jurnal '.$labelKelasMapel.' ('.$tanggal.', jam ke-'.$jurnal->jam_ke.')'
            );
        } catch (\Throwable $e) {
            Log::error('[Piket::validasiJurnal] audit gagal: '.$e->getMessage());
        }

        // Beri tahu guru pemiliknya. Notifikasi tidak boleh membatalkan
        // keputusan yang sudah tersimpan, jadi kegagalan hanya dicatat.
        if ($aksi !== 'batalkan') {
            try {
                $idUserGuru = $this->idUserGuru($idGuruPemilik);
                if ($idUserGuru > 0) {
                    $pengesah = $this->pengesahValidasi();
                    $namaPenerima = trim(static::strVal($jurnal->nama_guru ?? ''));
                    $sapaan = $namaPenerima !== ''
                        ? 'Yth. Bapak/Ibu <b>'.htmlspecialchars($namaPenerima, ENT_QUOTES, 'UTF-8').'</b>,'
                        : 'Yth. Bapak/Ibu Guru,';
                    $pesan = "<b>VALIDASI JURNAL MENGAJAR</b>\n\n"
                        .$sapaan."\n\n"
                        .'Jurnal mengajar Bapak/Ibu pada tanggal <b>'.date('d/m/Y', (strtotime(static::strVal($tanggal)) ?: time())).'</b>, jam ke-<b>'.$jurnal->jam_ke.'</b> ('.$labelKelasMapel.') telah '
                        .($aksi === 'setujui' ? '<b>divalidasi dan dinyatakan valid</b>' : '<b>dikembalikan untuk diperbaiki</b>')
                        .' oleh '.$pengesah.'.';
                    if ($catatanSimpan !== null) {
                        $pesan .= "\n\nCatatan: ".$catatanSimpan;
                    }
                    $pesan .= "\n\n".($aksi === 'setujui' ? 'Terima kasih atas pelaksanaan pembelajaran yang telah tercatat dengan baik.' : 'Mohon Bapak/Ibu memeriksa kembali jurnal tersebut melalui aplikasi.')
                        ."\n\nDikirim pada ".date('d/m/Y H:i');
                    $pushTitle = 'Validasi Jurnal Mengajar';
                    $pushBody = 'Jurnal '.$labelKelasMapel.' tanggal '.date('d/m/Y', (strtotime(static::strVal($tanggal)) ?: time())).' telah '
                        .($aksi === 'setujui' ? 'divalidasi.' : 'dikembalikan untuk diperbaiki.');
                    (new NotificationService)->notifyUser($idUserGuru, $pesan, $pushTitle, $pushBody, '', false);
                }
            } catch (\Throwable $e) {
                Log::error('[Piket::validasiJurnal] notifikasi gagal: '.$e->getMessage());
            }
        }

        $this->catatAksiPiket($tanggal, 'Validasi jurnal');

        return $this->response->json([
            'status' => true,
            'message' => $this->labelValidasi($statusBaru)
                .($catatanSimpan !== null ? ' — '.$catatanSimpan : ''),
            'validasi_status' => $statusBaru,
            'validasi_catatan' => $catatanSimpan,
            'validasi_pada' => date('Y-m-d H:i:s'),
            'validasi_nama' => $this->namaAktor(),
        ]);
    }

    /** @param array<string, mixed> $extra */

    /** Nama penanda tangan untuk balasan AJAX (users tidak punya kolom `name`). */

    /** users.id milik seorang guru (0 bila tidak bertaut akun). */
    public function autofillPresensiGuru(): mixed
    {
        if (! $this->initUser()) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
            }

            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (! $this->tp || ! $this->smt) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => 'Tahun Pelajaran / Semester aktif belum diset']);
            }

            return redirect()->to('dashboard')->with('error', 'Tahun Pelajaran / Semester aktif belum diset');
        }

        $tanggal = $this->tanggalLaporanAktif(
            static::strVal($this->request->input('tanggal') ?? $this->request->query('tanggal'))
        );
        if (! $this->bolehEditTanggal($tanggal)) {
            $msg = 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.';
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => $msg]);
            }

            return redirect()->back()->with('error', $msg);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            if ($this->request->ajax()) {
                return $this->response->json(['status' => false, 'message' => $libur]);
            }

            return redirect()->back()->with('error', $libur);
        }
        $filterKelas = static::intVal($this->request->input('kelas') ?? $this->request->query('kelas') ?? 0);
        $filterMapel = static::intVal($this->request->input('mapel') ?? $this->request->query('mapel') ?? 0);

        $idHari = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $schedules = $this->elearningModel->getJadwalHarian(static::intVal($this->tp->id_tp ?? 0), static::intVal($this->smt->id_smt ?? 0), $idHari);

        [$teacherMapAuto] = $this->resolveTeacherMap();
        $pencatatAuto = static::intVal($this->user->id ?? 0);
        $scheduleSlotMap = [];
        foreach ($schedules as $idKls => $slots) {
            foreach ($slots as $s) {
                // Kunci per (jam, mapel) agar jadwal paralel tak saling menimpa
                $scheduleSlotMap[static::intVal($idKls)][static::intVal($s->jam_ke)][static::intVal($s->id_mapel)] = $s;
                $scheduleSlotMap[static::intVal($idKls)][static::intVal($s->jam_ke)]['*'] ??= $s;
            }
        }

        $journals = $this->piketModel->getJurnalHarian($tanggal, [
            'id_tp' => static::intVal($this->tp->id_tp ?? 0),
            'id_smt' => static::intVal($this->smt->id_smt ?? 0),
            'id_kelas' => $filterKelas,
            'id_mapel' => $filterMapel,
        ]);

        $absensiRows = $this->piketModel->getAbsensiGuruHarian($tanggal);
        $absensiMap = [];
        foreach ($absensiRows as $a) {
            if (! empty($a->jam_masuk)) {
                $absensiMap[static::intVal($a->id_guru)] = $a;
            }
        }

        $existingMap = $this->piketModel->getPresensiGuruMap($tanggal);

        $result = [
            'inserted' => 0,
            'updated' => 0,
            'skipped_manual' => 0,
            'skipped_no_checkin' => 0,
            'skipped_no_schedule' => 0,
            'skipped_mismatch_schedule' => 0,
        ];

        foreach ($journals as $j) {
            $idKelas = static::intVal($j->id_kelas ?? 0);
            $jamKe = static::intVal($j->jam_ke ?? 0);
            $idMapel = static::intVal($j->id_mapel ?? 0);
            $idGuru = static::intVal($j->id_guru ?? 0);
            if ($idKelas <= 0 || $jamKe <= 0 || $idMapel <= 0 || $idGuru <= 0) {
                continue;
            }
            if ($filterKelas > 0 && $idKelas !== $filterKelas) {
                continue;
            }
            if ($filterMapel > 0 && $idMapel !== $filterMapel) {
                continue;
            }

            if (! isset($absensiMap[$idGuru])) {
                $result['skipped_no_checkin']++;

                continue;
            }

            $slot = $scheduleSlotMap[$idKelas][$jamKe][$idMapel]
                ?? $scheduleSlotMap[$idKelas][$jamKe]['*']
                ?? null;
            if (! $slot) {
                $result['skipped_no_schedule']++;

                continue;
            }
            if (static::intVal($slot->id_mapel) !== $idMapel) {
                $result['skipped_mismatch_schedule']++;

                continue;
            }

            $existing = $existingMap[$idKelas][$jamKe][$idMapel]
                ?? $existingMap[$idKelas][$jamKe]['*']
                ?? null;
            if ($existing && static::intVal($existing->is_auto ?? 0) === 0) {
                $result['skipped_manual']++;

                continue;
            }

            // Atribusi: bila penulis jurnal ≠ pengampu jadwal, catat sebagai
            // pengganti agar tak dikira pengampu yang hadir.
            $pengampu = static::intVal($teacherMapAuto[$idKelas][$idMapel] ?? 0);
            $ket = 'Auto: jurnal + absensi masuk';
            if ($pengampu > 0 && $pengampu !== $idGuru) {
                $ket = 'Auto: jurnal pengganti + absensi masuk';
            }

            $payload = [
                'tanggal' => $tanggal,
                'id_kelas' => $idKelas,
                'jam_ke' => $jamKe,
                'id_mapel' => $idMapel,
                'id_guru' => $idGuru,
                'status' => 'H',
                'keterangan' => $ket,
                'is_auto' => 1,
                'updated_by' => $pencatatAuto > 0 ? $pencatatAuto : null,
            ];

            $ok = $this->piketModel->savePresensiGuru($payload);
            if ($ok) {
                if ($existing) {
                    $result['updated']++;
                } else {
                    $result['inserted']++;
                }
                $existingMap[$idKelas][$jamKe][$idMapel] = (object) array_merge((array) ($existing ?? []), $payload);
                $existingMap[$idKelas][$jamKe]['*'] ??= $existingMap[$idKelas][$jamKe][$idMapel];
            }
        }

        $message = "Auto-fill selesai. Insert: {$result['inserted']}, Update: {$result['updated']}, Skip manual: {$result['skipped_manual']}.";
        if ($this->request->ajax()) {
            return $this->response->json(['status' => true, 'message' => $message, 'result' => $result]);
        }

        return redirect()->to(url('guru/piket/laporan').'?tanggal='.urlencode($tanggal).'&kelas='.$filterKelas.'&mapel='.$filterMapel)
            ->with('success', $message);
    }

    // --- IZIN PULANG AWAL GURU (PETUGAS PIKET) ---
}

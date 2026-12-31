<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\JurnalGuruModel;
use App\Models\PiketModel;
use App\Services\SiswaPoinService;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Alur absensi piket untuk PiketController: daftar absensi, simpan jam,
 * selaras divergensi, dan detail/PDF jurnal guru.
 */
trait PiketAbsensiHelpers
{
    public function absensi(): mixed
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

        $data = $this->getCommonData('Rekap Absensi Siswa');
        $tanggal = $this->tanggalLaporanAktif($this->request->query('tanggal'));
        $id_kelas = (int) ($this->request->query('kelas') ?? 0); // Selected Class

        $data['tanggal'] = $tanggal;
        $data['kelas_selected'] = $id_kelas;

        // Get Classes
        $data['kelas_list'] = $this->elearningModel->getAllKelas(($this->tp->id_tp ?? 0), ($this->smt->id_smt ?? 0));

        $data['siswa_absensi'] = [];
        if ($id_kelas > 0) {
            // Get Students in Class (lingkup TP/SMT aktif)
            $db = DB::connection();
            $qb = $db->table('kelas_siswa as ks')
                ->select('s.id_siswa', 's.nama', 's.nis')
                ->join('master_siswa as s', 's.id_siswa', '=', 'ks.id_siswa')
                ->where('ks.id_kelas', $id_kelas);
            try {
                if (Schema::hasColumn('kelas_siswa', 'id_tp')) {
                    $qb->where('ks.id_tp', ($this->tp->id_tp ?? 0));
                }
                if (Schema::hasColumn('kelas_siswa', 'id_smt')) {
                    $qb->where('ks.id_smt', ($this->smt->id_smt ?? 0));
                }
            } catch (\Throwable $e) {
            }
            // Hanya siswa AKTIF (buku_induk.status = '1').
            try {
                if (Schema::hasTable('buku_induk')) {
                    $qb->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ks.id_siswa')
                        ->where(function ($q) {
                            $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                        });
                }
            } catch (\Throwable $e) {
            }
            $students = $qb->orderBy('s.nama', 'asc')->get()->all();

            // Backfill best-effort: siswa yang scan telat otomatis tercatat
            // 'T' bila piket belum mengisinya. Kegagalan tak menggagalkan halaman.
            try {
                $this->piketModel->syncTelatOtomatis($tanggal, $id_kelas);
            } catch (\Throwable $e) {
                Log::error('[Piket::absensi] sync telat: '.$e->getMessage());
            }
            // Backfill best-effort: yang belum scan otomatis 'A' bila tanggal
            // sudah layak (lampau, atau hari ini setelah jam pulang). Isian
            // manual tak pernah ditimpa; yang baru dibuat diteruskan ke formal.
            try {
                $syncA = $this->piketModel->syncAlphaOtomatis($tanggal, $id_kelas);
                if (! empty($syncA['batch'])) {
                    $this->piketModel->syncPiketKeFormal($syncA['batch'], $tanggal);
                }
            } catch (\Throwable $e) {
                Log::error('[Piket::absensi] sync alpha: '.$e->getMessage());
            }

            // Get Existing Attendance (sanitasi: status korup → default H)
            $attendance = $this->piketModel->getAbsensiByKelas($tanggal, $id_kelas);
            $attMap = [];
            foreach ($attendance as $att) {
                $st = strtoupper(trim(static::strVal($att->status ?? '')));
                $attMap[static::intVal($att->id_siswa)] = in_array($st, self::ABSENSI_STATUS_VALID, true) ? $st : 'H';
            }

            // Relasi read-only ke kehadiran REAL (presensi_siswa hasil scan QR):
            // jam masuk/pulang + status formal per siswa, agar piket tahu
            // kondisi sebenarnya. Tak mengubah arsip piket maupun formal.
            $realMap = $this->piketModel->getRealSiswaMap(
                $tanggal,
                array_map(static fn ($s) => static::intVal($s->id_siswa ?? 0), $students)
            );
            // Ambang telat = rumus baku rekap & poin (jam_masuk + grace).
            $poinSvc = new SiswaPoinService;
            $realMasuk = 0;
            $realPulang = 0;
            $realKonflik = 0;
            $realTelat = 0;

            foreach ($students as $s) {
                $s->status = $attMap[static::intVal($s->id_siswa)] ?? 'H'; // Default Hadir
                $real = $realMap[static::intVal($s->id_siswa)] ?? null;
                $s->real_masuk = ($real && ! empty($real->jam_masuk)) ? substr(static::strVal($real->jam_masuk), 0, 5) : null;
                // Kolom pulang HANYA jam_keluar. Kolom legasi `jam` selalu
                // berisi jam masuk (ditulis scan saat check-in) — memakainya
                // sebagai pulang memalsukan data (0 baris 30 hari terakhir
                // yang jam-nya beda dari jam_masuk).
                $s->real_pulang = ($real && ! empty($real->jam_keluar)) ? substr(static::strVal($real->jam_keluar), 0, 5) : null;
                $s->real_status = $real ? strtoupper(trim(static::strVal($real->status ?? ''))) : null;
                $s->real_sumber_masuk = $real->sumber_masuk ?? null;
                $s->real_sumber_keluar = $real->sumber_keluar ?? null;
                $s->real_telat = $real ? $poinSvc->menitTerlambat($real->jam_masuk ?? null, $real->status ?? null, $real->tgl ?? $tanggal) : 0;
                // Konflik hanya bila baris formal ADA (tanpa baris = belum scan,
                // bukan konflik — selaras keputusan getDivergensi()).
                $s->real_konflik = ($real !== null)
                    ? PiketModel::konflikKehadiran($s->status, $s->real_status, $s->real_masuk !== null)
                    : null;
                if ($s->real_masuk !== null) {
                    $realMasuk++;
                }
                if ($s->real_pulang !== null) {
                    $realPulang++;
                }
                if ($s->real_konflik !== null) {
                    $realKonflik++;
                }
                if ($s->real_telat > 0) {
                    $realTelat++;
                }
                $data['siswa_absensi'][] = $s;
            }
            $data['real_ringkasan'] = (object) [
                'masuk' => $realMasuk,
                'pulang' => $realPulang,
                'konflik' => $realKonflik,
                'telat' => $realTelat,
                'total' => count($students),
            ];
            // Tanpa absen pulang: masuk tapi jam pulang kosong. Label "bolos"
            // hanya bila sudah lewat jam pulang; sebelumnya "belum pulang".
            $data['tanpa_pulang'] = [];
            $data['bolos_resmi'] = false;
            try {
                $data['tanpa_pulang'] = $this->piketModel->getSiswaTanpaPulang($tanggal, $id_kelas);
                $data['bolos_resmi'] = $this->piketModel->sudahLewatJamPulang($tanggal);
            } catch (\Throwable $e) {
                Log::error('[Piket::absensi] tanpa pulang: '.$e->getMessage());
            }
        }

        return view('members.guru.piket_absensi_mobile', $data);
    }

    public function saveAbsensi(): mixed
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
        $id_kelas = static::intVal($this->request->input('id_kelas'));
        $absensi = $this->request->input('absensi'); // Array of [id_siswa => status]

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (format YYYY-MM-DD, bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
        }
        if ($id_kelas <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak valid']);
        }
        if (! $absensi || ! is_array($absensi)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data yang diubah']);
        }
        if (count($absensi) > 500) {
            return $this->response->json(['status' => false, 'message' => 'Batch terlalu besar (maks 500 siswa)']);
        }

        // Sanitasi + whitelist status; kunci id ke integer
        $clean = [];
        foreach ($absensi as $id_siswa => $status) {
            $id = static::intVal($id_siswa);
            $st = strtoupper(trim(static::strVal($status)));
            if ($id <= 0) {
                continue;
            }
            if (! in_array($st, self::ABSENSI_STATUS_VALID, true)) {
                return $this->response->json(['status' => false, 'message' => 'Status tidak valid untuk siswa ID '.$id]);
            }
            $clean[$id] = $st;
        }
        if (empty($clean)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data yang valid']);
        }

        // Keanggotaan: semua id harus anggota kelas ini (TP/SMT aktif)
        try {
            $db = DB::connection();
            $qb = $db->table('kelas_siswa')->select('id_siswa')
                ->where('id_kelas', $id_kelas)
                ->whereIn('id_siswa', array_keys($clean));
            try {
                if (Schema::hasColumn('kelas_siswa', 'id_tp')) {
                    $qb->where('id_tp', ($this->tp->id_tp ?? 0));
                }
                if (Schema::hasColumn('kelas_siswa', 'id_smt')) {
                    $qb->where('id_smt', ($this->smt->id_smt ?? 0));
                }
            } catch (\Throwable $e) {
            }
            $anggota = [];
            foreach ($qb->get() as $r) {
                $anggota[static::intVal($r->id_siswa)] = true;
            }
            foreach (array_keys($clean) as $id) {
                if (! isset($anggota[$id])) {
                    return $this->response->json(['status' => false, 'message' => 'Siswa ID '.$id.' bukan anggota kelas ini']);
                }
            }
            // Tolak siswa non-AKTIF (LULUS/PINDAH/KELUAR).
            try {
                if (Schema::hasTable('buku_induk')) {
                    $stRows = $db->table('buku_induk')->select('id_siswa', 'status')
                        ->whereIn('id_siswa', array_keys($clean))->get();
                    foreach ($stRows as $sr) {
                        if (static::strVal($sr->status ?? '1') !== '1') {
                            unset($clean[static::intVal($sr->id_siswa)]);
                        }
                    }
                    if (empty($clean)) {
                        return $this->response->json(['status' => false, 'message' => 'Seluruh siswa yang dikirim sudah tidak aktif (lulus/pindah/keluar)']);
                    }
                }
            } catch (\Throwable $e2) {
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveAbsensi] cek anggota: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal memverifikasi data siswa']);
        }

        $pencatat = static::intVal($this->user->id ?? 0);
        $batch = [];
        foreach ($clean as $id => $st) {
            $batch[] = [
                'tanggal' => $tanggal,
                'id_kelas' => $id_kelas,
                'id_siswa' => $id,
                'status' => $st,
                'updated_by' => $pencatat > 0 ? $pencatat : null,
            ];
        }

        try {
            if (! $this->piketModel->saveAbsensiBatch($batch)) {
                return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan absensi']);
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveAbsensi] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan absensi']);
        }
        // Isian piket = patokan: S/I/A menimpa status formal (jam scan
        // dipertahankan). Best-effort — kegagalan sync tak menggagalkan simpan utama.
        $syncMsg = '';
        try {
            $sync = $this->piketModel->syncPiketKeFormal($batch, $tanggal);
            $n = static::intVal($sync['dibuat']) + static::intVal($sync['diupdate']);
            if ($n > 0) {
                $syncMsg = " + {$n} diselaraskan ke presensi formal (patokan piket)";
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveAbsensi] sync formal: '.$e->getMessage());
        }

        $this->catatAksiPiket($tanggal, 'Simpan absensi siswa');

        return $this->response->json(['status' => true, 'message' => 'Absensi '.count($batch).' siswa disimpan'.$syncMsg]);
    }

    /**
     * Simpan jam MASUK/PULANG manual siswa oleh piket (bulk maupun per orang).
     * POST: tanggal, id_kelas, jam[id_siswa][masuk|pulang] (HH:MM).
     * Aturan main di PiketModel::saveJamManual (cermin scan QR, authorship 'piket'):
     * scan tak pernah ditimpa, SAKIT/IZIN ditolak, pulang butuh masuk.
     */
    public function saveJam(): mixed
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
        $id_kelas = static::intVal($this->request->input('id_kelas'));
        $jam = $this->request->input('jam'); // Array [id_siswa => ['masuk' => ?, 'pulang' => ?]]

        if (! $this->validTanggalLaporan($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Tanggal tidak valid (format YYYY-MM-DD, bukan masa depan)']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin untuk koreksi lebih lama.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
        }
        if ($id_kelas <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Kelas tidak valid']);
        }
        if (! $jam || ! is_array($jam)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada jam yang diubah']);
        }
        if (count($jam) > 500) {
            return $this->response->json(['status' => false, 'message' => 'Batch terlalu besar (maks 500 siswa)']);
        }

        // Normalisasi per sisi; sisi kosong = jangan sentuh, format ngawur = tolak.
        $rows = [];
        foreach ($jam as $id_siswa => $sisi) {
            $id = static::intVal($id_siswa);
            if ($id <= 0 || ! is_array($sisi)) {
                continue;
            }
            $masukRaw = isset($sisi['masuk']) ? trim(static::strVal($sisi['masuk'])) : '';
            $pulangRaw = isset($sisi['pulang']) ? trim(static::strVal($sisi['pulang'])) : '';
            $masuk = $masukRaw !== '' ? PiketModel::normalisasiJam($masukRaw) : null;
            $pulang = $pulangRaw !== '' ? PiketModel::normalisasiJam($pulangRaw) : null;
            if ($masukRaw !== '' && $masuk === null) {
                return $this->response->json(['status' => false, 'message' => 'Format jam masuk tidak valid untuk siswa ID '.$id.' (HH:MM)']);
            }
            if ($pulangRaw !== '' && $pulang === null) {
                return $this->response->json(['status' => false, 'message' => 'Format jam pulang tidak valid untuk siswa ID '.$id.' (HH:MM)']);
            }
            if ($masuk === null && $pulang === null) {
                continue;
            }
            $rows[] = ['id_siswa' => $id, 'masuk' => $masuk, 'pulang' => $pulang];
        }
        if (empty($rows)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada jam yang valid']);
        }

        Log::info('[Piket::saveJam] masuk: tanggal='.$tanggal.' kelas='.$id_kelas
            .' entri='.count($jam).' valid='.count($rows)
            .' user='.static::intVal($this->user->id ?? 0));

        // Keanggotaan: semua id harus anggota kelas ini (TP/SMT aktif)
        try {
            $db = DB::connection();
            $qb = $db->table('kelas_siswa')->select('id_siswa')
                ->where('id_kelas', $id_kelas)
                ->whereIn('id_siswa', array_column($rows, 'id_siswa'));
            try {
                if (Schema::hasColumn('kelas_siswa', 'id_tp')) {
                    $qb->where('id_tp', ($this->tp->id_tp ?? 0));
                }
                if (Schema::hasColumn('kelas_siswa', 'id_smt')) {
                    $qb->where('id_smt', ($this->smt->id_smt ?? 0));
                }
            } catch (\Throwable $e) {
            }
            $anggota = [];
            foreach ($qb->get() as $r) {
                $anggota[static::intVal($r->id_siswa)] = true;
            }
            foreach ($rows as $r) {
                if (! isset($anggota[static::intVal($r['id_siswa'])])) {
                    return $this->response->json(['status' => false, 'message' => 'Siswa ID '.static::intVal($r['id_siswa']).' bukan anggota kelas ini']);
                }
            }
            // Tolak siswa non-AKTIF (LULUS/PINDAH/KELUAR): keluarkan dari batch.
            try {
                if (Schema::hasTable('buku_induk')) {
                    $ids = array_values(array_unique(array_map(static fn ($r) => static::intVal($r['id_siswa']), $rows)));
                    $buang = [];
                    foreach (array_chunk($ids, 500) as $chunk) {
                        foreach ($db->table('buku_induk')->select('id_siswa', 'status')->whereIn('id_siswa', $chunk)->get() as $sr) {
                            if (static::strVal($sr->status ?? '1') !== '1') {
                                $buang[static::intVal($sr->id_siswa)] = true;
                            }
                        }
                    }
                    if (! empty($buang)) {
                        $rows = array_values(array_filter($rows, static fn ($r) => ! isset($buang[static::intVal($r['id_siswa'])])));
                        if (empty($rows)) {
                            return $this->response->json(['status' => false, 'message' => 'Seluruh siswa yang dikirim sudah tidak aktif (lulus/pindah/keluar)']);
                        }
                    }
                }
            } catch (\Throwable $e2) {
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::saveJam] cek anggota: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal memverifikasi data siswa']);
        }

        $pencatat = (! empty($this->guru) && ! empty($this->guru->id_guru)) ? static::intVal($this->guru->id_guru) : null;
        try {
            $ip = (string) $this->request->ip();
        } catch (\Throwable $e) {
            $ip = null;
        }
        try {
            $hasil = $this->piketModel->saveJamManual($rows, $tanggal, $id_kelas, $pencatat, $ip);
        } catch (\Throwable $e) {
            Log::error('[Piket::saveJam] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan jam']);
        }

        $n = count($hasil['disimpan']);
        if (! empty($hasil['gagal_total'])) {
            Log::error('[Piket::saveJam] transaksi dibatalkan: tanggal='.$tanggal.' kelas='.$id_kelas);

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan jam (transaksi dibatalkan). Coba lagi, bila berlanjut hubungi admin.']);
        }
        Log::info('[Piket::saveJam] hasil: tanggal='.$tanggal.' kelas='.$id_kelas
            .' disimpan='.$n.' dibuat='.static::intVal($hasil['dibuat'])
            .' diupdate='.static::intVal($hasil['diupdate'])
            .' dilewati='.count($hasil['dilewati']));
        if ($n === 0) {
            $alasan = isset($hasil['dilewati'][0]['alasan']) ? static::strVal($hasil['dilewati'][0]['alasan']) : '';

            return $this->response->json(['status' => false, 'message' => 'Tidak ada jam tersimpan'.($alasan !== '' ? ': '.$alasan : '')]);
        }
        $msg = 'Jam '.$n.' siswa disimpan';
        if (! empty($hasil['dilewati'])) {
            $msg .= ' ('.count($hasil['dilewati']).' dilewati)';
        }
        if (! empty($hasil['peringatan'])) {
            $msg .= ' — sebagian hanya mengisi 1 sisi';
        }

        return $this->response->json([
            'status' => true,
            'message' => $msg,
            'disimpan' => $n,
            'dilewati' => $hasil['dilewati'],
        ]);
    }

    /**
     * Resolusi satu konflik divergensi. Arah mengikuti status piket:
     * S/I/A piket = patokan → formal (presensi_siswa) yang diselaraskan
     * (jam scan dipertahankan); H/T tak mengalir ke formal sehingga untuk
     * kasus itu piket yang mengikuti sistem.
     * POST: tanggal, id_siswa.
     */
    public function selarasDivergensi(): mixed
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
        $idSiswa = static::intVal($this->request->input('id_siswa'));
        if (! $this->validTanggalLaporan($tanggal) || $idSiswa <= 0) {
            return $this->response->json(['status' => false, 'message' => 'Parameter tidak valid']);
        }
        if (! $this->bolehEditTanggal($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Edit historis dibatasi H-7. Hubungi admin.']);
        }
        if (($libur = $this->isHariLiburPiket($tanggal)) !== null) {
            return $this->response->json(['status' => false, 'message' => $libur]);
        }

        try {
            $db = DB::connection();
            $piket = $db->table('piket_absensi')
                ->where('tanggal', $tanggal)->where('id_siswa', $idSiswa)->first();
            if (! $piket) {
                return $this->response->json(['status' => false, 'message' => 'Data piket tidak ditemukan']);
            }
            $formal = $db->table('presensi_siswa')
                ->where('id_siswa', $idSiswa)->where('tgl', $tanggal)->first();
            $piketSt = strtoupper(trim(static::strVal($piket->status ?? '')));
            // S/I/A piket = patokan → formal yang mengikuti (jam dipertahankan).
            if (in_array($piketSt, ['S', 'I', 'A'], true)) {
                $targetFormal = PiketModel::piketKeFormal($piketSt);
                if ($targetFormal === null) {
                    return $this->response->json(['status' => false, 'message' => 'Status piket tidak valid']);
                }
                if ($formal !== null && strtoupper(trim(static::strVal($formal->status ?? ''))) === $targetFormal) {
                    return $this->response->json(['status' => true, 'message' => 'Sudah selaras']);
                }
                $sync = $this->piketModel->syncPiketKeFormal([[
                    'tanggal' => $tanggal,
                    'id_kelas' => static::intVal($piket->id_kelas),
                    'id_siswa' => $idSiswa,
                    'status' => $piketSt,
                ]], $tanggal);
                if (static::intVal($sync['dibuat']) + static::intVal($sync['diupdate']) <= 0) {
                    return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
                }

                return $this->response->json(['status' => true, 'message' => 'Diselaraskan mengikuti piket ('.$targetFormal.')']);
            }
            // H/T tak mengalir ke formal → piket yang mengikuti sistem.
            $target = PiketModel::formalKePiket(
                $formal->status ?? null, ! empty($formal->jam_masuk)
            );
            // Formal tercatat hadir TAPI scan-nya telat → selaraskan ke 'T',
            // bukan 'H', memakai ambang baku yang sama (jam_masuk + grace).
            if ($target === 'H' && $formal !== null) {
                try {
                    $telat = (new SiswaPoinService)->menitTerlambat(
                        $formal->jam_masuk ?? null, $formal->status ?? null, $formal->tgl ?? $tanggal
                    );
                    if ($telat > 0) {
                        $target = 'T';
                    }
                } catch (\Throwable $e) {
                }
            }
            if ($target === null) {
                return $this->response->json(['status' => false, 'message' => 'Sistem belum mencatat siswa ini — selaraskan via halaman Absensi']);
            }
            if (strtoupper(trim(static::strVal($piket->status ?? ''))) === $target) {
                return $this->response->json(['status' => true, 'message' => 'Sudah selaras']);
            }
            $pencatat = static::intVal($this->user->id ?? 0);
            $ok = $this->piketModel->saveAbsensiBatch([[
                'tanggal' => $tanggal,
                'id_kelas' => static::intVal($piket->id_kelas),
                'id_siswa' => $idSiswa,
                'status' => $target,
                'updated_by' => $pencatat > 0 ? $pencatat : null,
            ]]);
            if (! $ok) {
                return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
            }
        } catch (\Throwable $e) {
            Log::error('[Piket::selarasDivergensi] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyelaraskan']);
        }

        return $this->response->json(['status' => true, 'message' => 'Diselaraskan mengikuti sistem ('.$target.')']);
    }

    public function jurnalDetail(int $id): mixed
    {
        if (! $this->initUser()) {
            return $this->response->json(['status' => false, 'message' => 'Unauthorized']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->response->json(['status' => false, 'message' => 'ID tidak valid']);
        }

        $j = $this->piketModel->getJurnalById($id);
        if (! $j) {
            return $this->response->json(['status' => false, 'message' => 'Jurnal tidak ditemukan']);
        }

        $infoAbsen = $this->piketModel->infoAbsenJurnal($j);

        $totalSiswa = $this->piketModel->countSiswaKelas(static::intVal($j->id_kelas), isset($j->id_tp) ? static::intVal($j->id_tp) : null, isset($j->id_smt) ? static::intVal($j->id_smt) : null);
        $countAbsent = static::intVal($infoAbsen['jumlah']);
        $countHadir = max(0, $totalSiswa - $countAbsent);
        $absentNames = $infoAbsen['nama'];

        return $this->response->json([
            'status' => true,
            'data' => [
                'id_jurnal' => static::intVal($j->id_jurnal),
                'id_guru' => static::intVal($j->id_guru ?? 0),
                'nama_guru' => $j->nama_guru ?? '',
                'nama_mapel' => $j->nama_mapel ?? '',
                'nama_kelas' => $j->nama_kelas ?? '',
                'tanggal' => $j->tanggal ?? '',
                'jam_ke' => $j->jam_ke ?? '',
                'jam_mulai' => $j->jam_mulai_slot ?? null,
                'jam_selesai' => $j->jam_selesai_slot ?? null,
                'materi_pokok' => $j->materi_pokok ?? '',
                'tujuan_pembelajaran' => $j->tujuan_pembelajaran ?? '',
                'model_belajar' => $j->model_belajar ?? '',
                'media_alat' => $j->media_alat ?? '',
                'profil_pancasila' => $j->profil_pancasila ?? '[]',
                'kegiatan_belajar' => $j->kegiatan_belajar ?? '',
                'jenis_asesmen' => $j->jenis_asesmen ?? '',
                'refleksi' => $j->refleksi ?? '',
                'tindak_lanjut' => $j->tindak_lanjut ?? '',
                'catatan_khusus' => $j->catatan_khusus ?? '',
                'validasi_status' => (string) ($j->validasi_status ?? JurnalGuruModel::VALIDASI_PENDING) ?: JurnalGuruModel::VALIDASI_PENDING,
                'validasi_catatan' => static::strVal($j->validasi_catatan ?? ''),
                'validasi_pada' => static::strVal($j->validasi_pada ?? ''),
                'jumlah_siswa_total' => $totalSiswa,
                'jumlah_hadir' => $countHadir,
                'jumlah_tidak_hadir' => $countAbsent,
                'siswa_tidak_hadir' => $absentNames,
            ],
        ]);
    }

    public function jurnalPdf(int $id): mixed
    {
        if (! $this->initUser()) {
            return redirect()->to('auth');
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return redirect()->back()->with('error', 'ID tidak valid');
        }

        $j = $this->piketModel->getJurnalById($id);
        if (! $j) {
            return redirect()->back()->with('error', 'Jurnal tidak ditemukan');
        }

        $infoAbsen = $this->piketModel->infoAbsenJurnal($j);

        $totalSiswa = $this->piketModel->countSiswaKelas(static::intVal($j->id_kelas), isset($j->id_tp) ? static::intVal($j->id_tp) : null, isset($j->id_smt) ? static::intVal($j->id_smt) : null);
        $countAbsent = static::intVal($infoAbsen['jumlah']);
        $countHadir = max(0, $totalSiswa - $countAbsent);
        $absentNames = $infoAbsen['nama'];

        $html = view('members.guru.piket_jurnal_detail_pdf', [
            'j' => $j,
            'total_siswa' => $totalSiswa,
            'jumlah_hadir' => $countHadir,
            'jumlah_tidak_hadir' => $countAbsent,
            'siswa_tidak_hadir' => $absentNames,
            'tp_active' => $this->tp,
            'smt_active' => $this->smt,
        ]);

        $download = (int) ($this->request->query('download') ?? 0) === 1;
        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $safeGuru = preg_replace('/[^a-zA-Z0-9_-]+/', '_', static::strVal($j->nama_guru ?? 'Guru'));
        $safeTanggal = preg_replace('/[^0-9-]+/', '', (string) ($j->tanggal ?? date('Y-m-d')));
        $safeJam = preg_replace('/[^a-zA-Z0-9_-]+/', '_', static::strVal($j->jam_ke ?? ''));
        $filename = "Detail_Jurnal_{$safeGuru}_{$safeTanggal}_Jam_{$safeJam}.pdf";

        $dompdf->stream($filename, ['Attachment' => $download]);
        exit;
    }
}

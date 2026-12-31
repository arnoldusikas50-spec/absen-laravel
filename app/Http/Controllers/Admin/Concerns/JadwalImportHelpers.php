<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Services\JadwalBentrokService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Reader\Xml as XmlReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

trait JadwalImportHelpers
{
    // ══════════════════════════════════════════════════════════════
    // EXPORT TEMPLATE EXCEL JADWAL PELAJARAN
    // ══════════════════════════════════════════════════════════════

    /** Nama worksheet template pada file impor. */
    private const IMPORT_SHEET_NAME = 'Template Import Jadwal';

    /**
     * Export template Excel (.xlsx) untuk import jadwal pelajaran.
     * File dibangun dengan PhpSpreadsheet sehingga selalu valid di Excel.
     */
    public function export_template_jadwal(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $tpSmt = $this->getTpSmt();
        $tp = $tpSmt->tp;
        $smt = $tpSmt->smt;

        if (! $tp || ! $smt) {
            return redirect()->back()->with('error', 'Tahun pelajaran/semester aktif belum diset');
        }

        $kelas = $this->elearningModel->getAllKelas($tp->id_tp, $smt->id_smt);
        $mapels = $this->elearningModel->getAllMapel();
        $gurus = $this->elearningModel->getAllGuru();

        try {
            $spreadsheet = $this->buildTemplateSpreadsheet($kelas, $mapels, $gurus);
        } catch (\Throwable $e) {
            Log::error('[export_template_jadwal] '.$e->getMessage());

            return redirect()->back()->with('error', 'Gagal membuat template Excel');
        }

        $filename = 'template_jadwal_'.($tp->tahun ?? 'tp').'_smt'.($smt->smt ?? '0').'.xlsx';

        $tmpFile = tempnam(sys_get_temp_dir(), 'jadwal_template_');
        try {
            (new XlsxWriter($spreadsheet))->save($tmpFile);
            $content = file_get_contents($tmpFile);
        } catch (\Throwable $e) {
            Log::error('[export_template_jadwal] '.$e->getMessage());

            return redirect()->back()->with('error', 'Gagal membuat template Excel');
        } finally {
            if ($tmpFile !== false && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
            $spreadsheet->disconnectWorksheets();
        }

        if ($content === false || $content === '') {
            return redirect()->back()->with('error', 'Gagal membuat template Excel');
        }

        return $this->response
            ->contentType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->header('Cache-Control', 'no-cache, must-revalidate')
            ->body($content);
    }

    /**
     * Susun workbook template: sheet isian + dua sheet referensi.
     *
     * @param  array<array-key, \stdClass>  $kelas
     * @param  array<array-key, \stdClass>  $mapels
     * @param  array<array-key, \stdClass>  $gurus
     */
    private function buildTemplateSpreadsheet(array $kelas, array $mapels, array $gurus): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator('Sistem Presensi Ikasmedia')
            ->setTitle('Template Import Jadwal Pelajaran');

        // Sheet 1: template isian.
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::IMPORT_SHEET_NAME);
        $sheet->fromArray(
            ['Kode Kelas', 'Nama Kelas', 'Hari', 'Mata Pelajaran', 'Kode Guru', 'Jam Mulai', 'Jam Selesai'],
            null,
            'A1'
        );

        $contoh = [];
        $kelasContoh = $kelas[0] ?? null;
        $mapelContoh = $mapels[0] ?? null;
        $guruContoh = $gurus[0] ?? null;
        if ($kelasContoh && $mapelContoh && $guruContoh) {
            $contoh[] = [
                static::strVal($kelasContoh->kode_kelas ?? ''),
                static::strVal($kelasContoh->nama_kelas ?? ''),
                'Senin',
                static::strVal($mapelContoh->nama_mapel ?? ''),
                static::strVal($guruContoh->kode_guru ?? ''),
                '07:00',
                '07:45',
            ];
            $sheet->fromArray($contoh, null, 'A2');
            $sheet->getStyle('A2:G2')->applyFromArray([
                'font' => ['color' => ['rgb' => '666666']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFF7E6']],
            ]);
        }

        $sheet->getStyle('A1:G1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4338CA']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        foreach (['A' => 14, 'B' => 22, 'C' => 11, 'D' => 30, 'E' => 14, 'F' => 12, 'G' => 12] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->freezePane('A2');

        // Sheet 2: referensi kelas.
        $refKelas = $spreadsheet->createSheet();
        $refKelas->setTitle('Data Kelas');
        $rowsKelas = [['Kode Kelas', 'Nama Kelas']];
        foreach ($kelas as $k) {
            $rowsKelas[] = [static::strVal($k->kode_kelas ?? ''), static::strVal($k->nama_kelas ?? '')];
        }
        $refKelas->fromArray($rowsKelas, null, 'A1');
        $this->styleImportReferenceSheet($refKelas, ['A' => 16, 'B' => 24]);

        // Sheet 3: referensi mapel & guru.
        $refMapel = $spreadsheet->createSheet();
        $refMapel->setTitle('Data Mapel & Guru');
        $mapelArr = $mapels;
        $guruArr = $gurus;
        $rowsRef = [['Kode Mapel', 'Nama Mapel', 'Kode Guru', 'Nama Guru']];
        $maxRow = max(count($mapelArr), count($guruArr));
        for ($i = 0; $i < $maxRow; $i++) {
            $rowsRef[] = [
                static::strVal($mapelArr[$i]->kode ?? ''),
                static::strVal($mapelArr[$i]->nama_mapel ?? ''),
                static::strVal($guruArr[$i]->kode_guru ?? ''),
                static::strVal($guruArr[$i]->nama_guru ?? ''),
            ];
        }
        $refMapel->fromArray($rowsRef, null, 'A1');
        $this->styleImportReferenceSheet($refMapel, ['A' => 14, 'B' => 30, 'C' => 14, 'D' => 30]);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Header + lebar kolom untuk sheet referensi pada template impor.
     *
     * @param  array<string, int>  $widths
     */
    private function styleImportReferenceSheet(Worksheet $sheet, array $widths): void
    {
        $lastColumn = Coordinate::stringFromColumnIndex(count($widths));
        $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4338CA']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->freezePane('A2');
    }

    // ══════════════════════════════════════════════════════════════
    // IMPORT EXCEL JADWAL PELAJARAN
    // ══════════════════════════════════════════════════════════════

    /**
     * Import jadwal dari file .xlsx, .xls, Excel XML Spreadsheet 2003, atau CSV.
     */
    public function import_jadwal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tpSmt = $this->getTpSmt();
        $tp = $tpSmt->tp;
        $smt = $tpSmt->smt;

        if (! $tp || ! $smt) {
            return $this->response->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }
        $tpId = static::intVal($tp->id_tp);
        $smtId = static::intVal($smt->id_smt);

        $file = $this->request->file('jadwal_file');
        if (! $file || ! $file->isValid()) {
            return $this->response->json(['status' => false, 'message' => 'File tidak valid atau tidak diunggah']);
        }

        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls', 'xml', 'csv'], true)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Format file tidak didukung. Gunakan .xlsx, .xls, .xml (Excel 2003) atau .csv',
            ]);
        }

        try {
            $rows = $this->readImportRows($file->getPathname(), $ext);
        } catch (\Throwable $e) {
            Log::error('[import_jadwal] baca file gagal: '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'message' => 'Gagal membaca file. Pastikan isinya benar-benar .xlsx, .xls, .xml (Excel 2003) atau .csv',
            ]);
        }

        if (empty($rows)) {
            return $this->response->json(['status' => false, 'message' => 'Tidak ada data valid yang ditemukan dalam file']);
        }

        // Baris judul template bukan data jadwal — jangan dilaporkan gagal.
        $firstRowNo = array_key_first($rows);
        if ($this->isImportHeaderRow($rows[$firstRowNo])) {
            unset($rows[$firstRowNo]);
        }

        // Lookup maps
        $kelasMap = [];  // kode_kelas => id_kelas
        foreach ($this->elearningModel->getAllKelas($tpId, $smtId) as $k) {
            $kelasMap[strtoupper(trim(static::strVal($k->kode_kelas ?? '')))] = static::intVal($k->id_kelas);
            $kelasMap[strtoupper(trim(static::strVal($k->nama_kelas ?? '')))] = static::intVal($k->id_kelas);
        }

        $mapelMap = []; // nama_mapel => id_mapel
        foreach ($this->elearningModel->getMapelArray() as $id => $nama) {
            $mapelMap[strtoupper(trim(static::strVal($nama)))] = static::intVal($id);
        }

        $guruMap = []; // kode_guru => id_guru
        foreach ($this->elearningModel->getAllGuru() as $g) {
            $guruMap[strtoupper(trim(static::strVal($g->kode_guru ?? '')))] = static::intVal($g->id_guru);
            $guruMap[strtoupper(trim(static::strVal($g->nama_guru ?? '')))] = static::intVal($g->id_guru);
        }

        $hariMap = [
            'SENIN' => 1, 'SELASA' => 2, 'RABU' => 3, 'KAMIS' => 4,
            'JUMAT' => 5, 'SABTU' => 6, 'MINGGU' => 7,
            '1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7,
        ];

        $db = DB::connection();
        $insert = [];
        $rowMeta = [];
        $errorRows = [];
        $success = 0;

        // Preload penugasan guru satu kali agar import tidak melakukan N+1 query.
        $assignmentMap = $this->elearningModel->getGuruAssignmentMap($tpId, $smtId);
        $guruPairsMap = [];
        foreach ($assignmentMap as $pairKey => $teachers) {
            foreach (array_keys($teachers) as $gid) {
                $guruPairsMap[static::intVal($gid)][$pairKey] = true;
            }
        }

        foreach ($rows as $lineNo => $r) {
            $kodeKelas = strtoupper(trim(static::strVal($r[0] ?? '')));
            $namaKelas = strtoupper(trim(static::strVal($r[1] ?? '')));
            $hari = strtoupper(trim(static::strVal($r[2] ?? '')));
            $namaMapel = strtoupper(trim(static::strVal($r[3] ?? '')));
            $kodeGuru = strtoupper(trim(static::strVal($r[4] ?? '')));
            $jamMulai = trim(static::strVal($r[5] ?? ''));
            $jamSelesai = trim(static::strVal($r[6] ?? ''));

            // Validasi kolom wajib
            if ($kodeKelas === '' && $namaKelas === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Kelas kosong'];

                continue;
            }
            if ($hari === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Hari kosong'];

                continue;
            }
            if ($namaMapel === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Mata pelajaran kosong'];

                continue;
            }
            if ($jamMulai === '' || $jamSelesai === '') {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Jam masuk/keluar kosong'];

                continue;
            }

            // Resolve ID kelas
            $idKelas = $kelasMap[$kodeKelas] ?? $kelasMap[$namaKelas] ?? null;
            if (! $idKelas) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Kelas tidak ditemukan: '.($kodeKelas ?: $namaKelas)];

                continue;
            }

            // Resolve ID mapel
            $idMapel = $mapelMap[$namaMapel] ?? null;
            if (! $idMapel) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Mata pelajaran tidak ditemukan: '.$namaMapel];

                continue;
            }

            // Resolve ID guru (opsional)
            $idGuru = $guruMap[$kodeGuru] ?? null;
            if ($kodeGuru !== '' && ! $idGuru) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Guru tidak ditemukan: '.$kodeGuru];

                continue;
            }

            // Resolve hari
            $idHari = $hariMap[$hari] ?? null;
            if ($idHari === null) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Hari tidak valid: '.$hari];

                continue;
            }

            // Validasi waktu
            if (! preg_match('/^(\d{1,2}):(\d{2})$/', $jamMulai, $m1) ||
                ! preg_match('/^(\d{1,2}):(\d{2})$/', $jamSelesai, $m2)) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Format jam tidak valid (HH:MM)'];

                continue;
            }
            $jamMulaiNorm = sprintf('%02d:%02d', static::intVal($m1[1]), static::intVal($m1[2]));
            $jamSelesaiNorm = sprintf('%02d:%02d', static::intVal($m2[1]), static::intVal($m2[2]));
            if ($jamMulaiNorm >= $jamSelesaiNorm) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Jam mulai harus lebih awal dari jam selesai'];

                continue;
            }

            // Cek bentrok terhadap baris lain di file impor yang sama (anti self-conflict).
            $batchConflict = JadwalBentrokService::adaBentrokDiBatch(
                $rowMeta,
                $idHari,
                $idKelas,
                static::intVal($idGuru ?? 0),
                $jamMulaiNorm,
                $jamSelesaiNorm
            );
            if ($batchConflict !== null) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => $batchConflict];

                continue;
            }

            // Cek bentrok kelas pada hari yang sama di database.
            $conflict = $db->table('kelas_jadwal_mapel')
                ->where('id_tp', $tpId)
                ->where('id_smt', $smtId)
                ->where('id_kelas', $idKelas)
                ->where('id_hari', $idHari)
                ->where('id_mapel', '!=', 0)
                ->where('dari', '<', $jamSelesaiNorm)
                ->where('sampai', '>', $jamMulaiNorm)
                ->first();
            if ($conflict) {
                $errorRows[] = ['baris' => $lineNo, 'pesan' => 'Bentrok jadwal kelas pada '.substr(static::strVal($conflict->dari), 0, 5).'-'.substr(static::strVal($conflict->sampai), 0, 5)];

                continue;
            }

            // Cek bentrok guru HANYA terhadap guru baris ini ($idGuru).
            $idGuruRow = static::intVal($idGuru ?? 0);
            if ($idGuruRow > 0) {
                $pairsGuru = $guruPairsMap[$idGuruRow] ?? [];
                $pairsGuru[$idKelas.':'.$idMapel] = true;

                $teacherConflict = $db->table('kelas_jadwal_mapel as jm')
                    ->select('jm.id_jadwal', 'jm.id_kelas', 'jm.id_mapel', 'jm.dari', 'jm.sampai', 'k.nama_kelas')
                    ->leftJoin('master_kelas as k', 'k.id_kelas', '=', 'jm.id_kelas')
                    ->where('jm.id_tp', $tpId)
                    ->where('jm.id_smt', $smtId)
                    ->where('jm.id_hari', $idHari)
                    ->where('jm.id_mapel', '>', 0)
                    ->where('jm.dari', '<', $jamSelesaiNorm)
                    ->where('jm.sampai', '>', $jamMulaiNorm)
                    ->get();

                foreach ($teacherConflict as $tc) {
                    $pairKey = static::intVal($tc->id_kelas).':'.static::intVal($tc->id_mapel);
                    if (isset($pairsGuru[$pairKey])) {
                        $namaKlsBentrok = static::strVal($tc->nama_kelas ?? ('kelas #'.$tc->id_kelas));
                        $errorRows[] = [
                            'baris' => $lineNo,
                            'pesan' => 'Bentrok guru: sudah mengajar di '.$namaKlsBentrok.' pada '.substr(static::strVal($tc->dari), 0, 5).'-'.substr(static::strVal($tc->sampai), 0, 5),
                        ];

                        continue 2;
                    }
                }
            }

            $insert[] = [
                'id_tp' => $tpId,
                'id_smt' => $smtId,
                'id_kelas' => $idKelas,
                'id_hari' => $idHari,
                'id_mapel' => $idMapel,
                'dari' => $jamMulaiNorm,
                'sampai' => $jamSelesaiNorm,
                'jam_ke' => 0,
            ];
            $rowMeta[] = [
                'id_kelas' => $idKelas,
                'id_hari' => $idHari,
                'id_mapel' => $idMapel,
                'id_guru' => $idGuruRow,
                'dari' => $jamMulaiNorm,
                'sampai' => $jamSelesaiNorm,
            ];
            if ($idGuruRow > 0) {
                $guruPairsMap[$idGuruRow][$idKelas.':'.$idMapel] = true;
            }
            $success++;
        }

        if (empty($insert) && ! empty($errorRows)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Semua baris gagal diimpor',
                'errors' => $errorRows,
            ]);
        }

        DB::beginTransaction();
        try {
            if (! empty($insert)) {
                $db->table('kelas_jadwal_mapel')->insert($insert);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[import_jadwal] '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mengimpor jadwal']);
        }

        // Reindex jam_ke untuk semua kelas yang terpengaruh
        $touchedKelas = array_unique(array_column($insert, 'id_kelas'));
        $touchedHari = array_unique(array_column($insert, 'id_hari'));
        foreach ($touchedKelas as $k) {
            foreach ($touchedHari as $h) {
                $this->reindexJamKe($tpId, $smtId, static::intVal($k), static::intVal($h));
            }
        }

        // Sync penugasan guru (kelas:mapel) sesuai guru masing-masing baris (bukan guru baris terakhir).
        foreach ($rowMeta as $meta) {
            if (static::intVal($meta['id_mapel']) > 0 && static::intVal($meta['id_guru']) > 0) {
                $this->removePairFromOtherTeachers($tpId, $smtId, static::intVal($meta['id_kelas']), static::intVal($meta['id_mapel']), static::intVal($meta['id_guru']));
                $this->assignTeacherPair($tpId, $smtId, static::intVal($meta['id_guru']), static::intVal($meta['id_kelas']), static::intVal($meta['id_mapel']));
            }
        }

        $pesan = 'Berhasil mengimpor '.$success.' jadwal pelajaran';
        if (! empty($errorRows)) {
            $pesan .= ' ('.count($errorRows).' baris gagal)';
        }

        return $this->response->json([
            'status' => true,
            'message' => $pesan,
            'inserted' => $success,
            'errors' => $errorRows,
        ]);
    }

    // ══════════════════════════════════════════════════════════════
    // PARSING HELPERS
    // ══════════════════════════════════════════════════════════════

    /**
     * AJAX: Audit menyeluruh anti-bentrok jadwal pelajaran periode aktif.
     * GET/POST /admin/jadwal/cek-bentrok
     */
    public function cek_bentrok(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tpSmt = $this->getTpSmt();
        if (! $tpSmt->tp || ! $tpSmt->smt) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tahun pelajaran/semester aktif belum diset']);
        }

        $audit = (new JadwalBentrokService)->audit(
            static::intVal($tpSmt->tp->id_tp),
            static::intVal($tpSmt->smt->id_smt)
        );

        return $this->response->json([
            'status' => true,
            'message' => $audit['clean']
                ? 'Jadwal bersih — tidak ditemukan bentrok.'
                : 'Ditemukan '.$audit['total'].' potensi bentrok/anomali pada jadwal.',
            'data' => $audit,
        ]);
    }

    /**
     * Baca file impor menjadi baris [A..G => teks] dengan nomor baris aslinya.
     * Nilai dibaca per sel, sehingga sel kosong tidak menggeser kolom.
     *
     * @return array<int, list<string>>
     */
    private function readImportRows(string $path, string $ext): array
    {
        $spreadsheet = null;
        $lastError = null;

        foreach ($this->importReaders($ext) as $reader) {
            if ($reader instanceof CsvReader) {
                $reader->setInputEncoding('UTF-8');
                $reader->setDelimiter($this->detectCsvDelimiter($path));
            }
            try {
                $spreadsheet = $reader->load($path);
                break;
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        if ($spreadsheet === null) {
            throw new \RuntimeException($lastError ? $lastError->getMessage() : 'Reader tidak tersedia');
        }

        // Utamakan sheet template; file tanpa sheet itu dibaca dari sheet pertama.
        $sheet = $spreadsheet->getSheetByName(self::IMPORT_SHEET_NAME) ?: $spreadsheet->getSheet(0);

        $rows = [];
        $lastRow = $sheet->getHighestDataRow();
        for ($row = 1; $row <= $lastRow; $row++) {
            $cells = [];
            for ($col = 1; $col <= 7; $col++) {
                $coordinate = Coordinate::stringFromColumnIndex($col).$row;
                // Kolom F & G berisi jam.
                $cells[] = $this->importCellText($sheet->getCell($coordinate), $col >= 6);
            }
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[$row] = $cells;
        }

        $spreadsheet->disconnectWorksheets();

        return $rows;
    }

    /**
     * Reader yang dicoba sesuai ekstensi, termasuk file yang salah ekstensi.
     *
     * @return list<CsvReader|XlsReader|XmlReader|XlsxReader>
     */
    private function importReaders(string $ext): array
    {
        return match ($ext) {
            'xlsx' => [new XlsxReader, new XlsReader, new XmlReader],
            'xls' => [new XlsReader, new XmlReader, new XlsxReader],
            'xml' => [new XmlReader, new XlsxReader],
            'csv' => [new CsvReader],
            default => [],
        };
    }

    /** Teks satu sel impor; jam berbentuk pecahan Excel dikonversi ke HH:MM. */
    private function importCellText(Cell $cell, bool $isTime): string
    {
        $value = $cell->getValue();

        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $isTime ? $value->format('H:i') : $value->format('Y-m-d');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_numeric($value)) {
            $number = static::floatVal($value);
            if ($isTime && $number > 0 && $number < 1) {
                $minutes = (int) round($number * 1440) % 1440;

                return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
            }

            return trim((string) $cell->getFormattedValue());
        }

        return trim((string) $cell->getFormattedValue());
    }

    /** Deteksi pemisah CSV (koma, titik koma, atau tab) dari baris pertama. */
    private function detectCsvDelimiter(string $path): string
    {
        $handle = @fopen($path, 'r');
        if (! $handle) {
            return ',';
        }
        $line = (string) fgets($handle, 4096);
        fclose($handle);

        $counts = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
        ];
        arsort($counts);
        $best = (string) array_key_first($counts);

        return $counts[$best] > 0 ? $best : ',';
    }

    /**
     * True bila baris dianggap judul kolom template.
     *
     * @param  array<array-key, mixed>  $cells
     */
    private function isImportHeaderRow(array $cells): bool
    {
        $text = strtoupper(static::strVal(preg_replace('/\s+/', '', implode('', array_map(static fn ($v): string => static::strVal($v), $cells)))));

        return str_contains($text, 'KODEKELAS')
            || str_contains($text, 'NAMAKELAS')
            || str_contains($text, 'MATAPELAJARAN');
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\DashboardModel;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk hari libur (jalur presensi). Kalender akademik tetap di KalenderController.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class LiburController extends BaseController
{
    protected $attendanceModel;

    protected $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Holiday Management (Hari Libur)
     */
    public function holidays()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiLiburTable();

        $db = DB::connection();
        $holidays = $db->table('absensi_hari_libur')->orderBy('tanggal', 'DESC')->get();

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.holidays', [
            'title' => 'Hari Libur Absensi',
            'judul' => 'Hari Libur',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'holidays' => $holidays,
        ]);
    }

    public function saveHoliday()
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $db = DB::connection();
        $id = $this->request->input('id');
        $isRange = $this->request->input('is_range') == '1';
        $keterangan = trim($this->request->input('keterangan') ?? '');

        if (empty($keterangan)) {
            return $this->respond(false, 'Keterangan hari libur wajib diisi');
        }

        if ($id) {
            $tanggal = $this->request->input('tanggal');
            if (empty($tanggal)) {
                return $this->respond(false, 'Tanggal hari libur wajib diisi');
            }
            $db->table('absensi_hari_libur')->where('id', $id)->update([
                'tanggal' => $tanggal,
                'keterangan' => $keterangan,
            ]);

            return $this->respond(true, 'Data hari libur berhasil diperbarui');
        }

        if ($isRange) {
            $tglMulai = $this->request->input('tanggal_mulai');
            $tglSelesai = $this->request->input('tanggal_selesai');

            if (empty($tglMulai) || empty($tglSelesai)) {
                return $this->respond(false, 'Tanggal mulai dan tanggal selesai wajib diisi');
            }

            $start = strtotime($tglMulai);
            $end = strtotime($tglSelesai);

            if ($start > $end) {
                return $this->respond(false, 'Tanggal mulai tidak boleh lebih besar dari tanggal selesai');
            }

            $inserted = 0;
            $current = $start;
            while ($current <= $end) {
                $curDate = date('Y-m-d', $current);
                $exists = $db->table('absensi_hari_libur')->where('tanggal', $curDate)->count();
                if ($exists == 0) {
                    $db->table('absensi_hari_libur')->insert([
                        'tanggal' => $curDate,
                        'keterangan' => $keterangan,
                    ]);
                    $inserted++;
                } else {
                    $db->table('absensi_hari_libur')->where('tanggal', $curDate)->update([
                        'keterangan' => $keterangan,
                    ]);
                    $inserted++;
                }
                $current = strtotime('+1 day', $current);
            }

            return $this->respond(true, "Berhasil menyimpan {$inserted} hari libur untuk rentang tanggal.");
        } else {
            $tanggal = $this->request->input('tanggal');
            if (empty($tanggal)) {
                return $this->respond(false, 'Tanggal hari libur wajib diisi');
            }

            $exists = $db->table('absensi_hari_libur')->where('tanggal', $tanggal)->count();
            if ($exists > 0) {
                $db->table('absensi_hari_libur')->where('tanggal', $tanggal)->update([
                    'keterangan' => $keterangan,
                ]);
            } else {
                $db->table('absensi_hari_libur')->insert([
                    'tanggal' => $tanggal,
                    'keterangan' => $keterangan,
                ]);
            }

            return $this->respond(true, 'Data hari libur berhasil disimpan');
        }
    }

    public function deleteHoliday()
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = $this->request->input('id');
        $db = DB::connection();
        $db->table('absensi_hari_libur')->where('id', $id)->delete();

        return $this->respond(true, 'Data hari libur berhasil dihapus');
    }

    public function syncHolidays()
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        // '0' dan '' sama-sama falsy: pakai ?: membuat year=0 diam-diam jatuh ke
        // tahun ini lalu menarik data dari internet.
        $tahunDiminta = trim((string) ($this->request->input('year') ?? ''));
        $year = $tahunDiminta === '' ? (int) date('Y') : (int) $tahunDiminta;
        $tahunMin = (int) date('Y') - 1;
        $tahunMaks = (int) date('Y') + 5;
        if ($year < $tahunMin || $year > $tahunMaks) {
            return $this->respond(false, 'Tahun tidak valid. Pilih antara '.$tahunMin.' dan '.$tahunMaks.'.');
        }

        $json = null;

        // Try primary API
        $apis = [
            "https://dayoffapi.vercel.app/api?year={$year}",
            "https://api-harilibur.vercel.app/api?year={$year}",
        ];

        foreach ($apis as $apiUrl) {
            try {
                $response = Http::timeout(8)->get($apiUrl);
                if ($response->status() === 200) {
                    $data = json_decode($response->body());
                    if (is_array($data) && count($data) > 0) {
                        $json = $data;
                        break;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Failed fetching from {$apiUrl}: ".$e->getMessage());
            }
        }

        if (empty($json) || ! is_array($json)) {
            return $this->respond(false, "Gagal mengambil data hari libur nasional untuk tahun {$year}. Pastikan koneksi internet server aktif.");
        }

        try {
            $db = DB::connection();
            DB::beginTransaction();

            $addedCount = 0;
            $updatedCount = 0;
            $dilewati = 0;

            foreach ($json as $holiday) {
                if (! is_object($holiday) && ! is_array($holiday)) {
                    $dilewati++;

                    continue;
                }
                $item = (array) $holiday;

                // Support variations in field names across API versions
                $tanggal = trim((string) ($item['tanggal'] ?? $item['holiday_date'] ?? ''));
                $keterangan = trim((string) ($item['keterangan'] ?? $item['holiday_name'] ?? ''));
                $isCuti = ! empty($item['is_cuti']);

                // Payload API pihak ketiga bukan sumber terpercaya: kolomnya
                // DATE NOT NULL + VARCHAR(255), jadi bentuknya wajib benar dan
                // tahunnya harus sama dengan yang diminta.
                if ($tanggal === '' || $keterangan === ''
                    || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tanggal, $m)
                    || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                    || (int) $m[1] !== $year) {
                    $dilewati++;

                    continue;
                }

                $keterangan = trim(preg_replace('/\s+/u', ' ', $keterangan));
                $ketFinal = $keterangan.($isCuti && stripos($keterangan, 'cuti') === false ? ' (Cuti Bersama)' : '');
                $ketFinal = substr($ketFinal, 0, 255);

                $existing = $db->table('absensi_hari_libur')
                    ->where('tanggal', $tanggal)
                    ->get()->map(fn ($r) => (array) $r)->first();

                if (! $existing) {
                    $tertulis = $db->table('absensi_hari_libur')->insert([
                        'tanggal' => $tanggal,
                        'keterangan' => $ketFinal,
                    ]);
                } else {
                    $tertulis = $db->table('absensi_hari_libur')
                        ->where('id', (int) $existing['id'])
                        ->update(['keterangan' => $ketFinal]);
                }

                if ($tertulis === false) {
                    $dilewati++;
                    Log::error('[syncHolidays] simpan '.$tanggal.' gagal: '.json_encode(['code' => 0, 'message' => '']));

                    continue;
                }

                if ($existing) {
                    $updatedCount++;
                } else {
                    $addedCount++;
                }
            }

            if ($addedCount + $updatedCount === 0) {
                DB::rollBack();

                return $this->respond(false, "Tidak ada hari libur tahun {$year} yang bisa disimpan dari sumber. {$dilewati} entri dilewati.");
            }

            DB::commit();

            $msg = "Sinkronisasi libur nasional tahun {$year} selesai. Ditambahkan: {$addedCount}, Diperbarui: {$updatedCount}.";
            if ($dilewati > 0) {
                $msg .= " {$dilewati} entri dilewati karena formatnya tidak dikenali.";
            }

            return $this->respond($dilewati === 0, $msg);
        } catch (\Throwable $e) {
            if (isset($db)) {
                DB::rollBack();
            }
            Log::error('[syncHolidays] '.$e->getMessage().' @ '.$e->file().':'.$e->getLine());

            return $this->respond(false, 'Terjadi kesalahan saat menyimpan data hari libur. Detail ada di log aplikasi.');
        }
    }

    private function patchAbsensiLiburTable()
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_hari_libur')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'tanggal' => ['type' => 'DATE'],
                'keterangan' => ['type' => 'VARCHAR', 'constraint' => 255],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_hari_libur', true);
        }
    }
}

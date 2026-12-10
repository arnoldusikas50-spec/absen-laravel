<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\KalenderModel;
use Illuminate\Support\Facades\DB;

class KalenderController extends BaseController
{
    protected KalenderModel $kalenderModel;

    public function __construct()
    {
        parent::__construct();
        $this->kalenderModel = new KalenderModel;
        $this->db = DB::connection();
    }

    public function index(): mixed
    {
        // Grup rute hanya 'auth' (semua peran) — halaman ini milik guru.
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $user = $this->getUser();
        if (! $user) {
            return redirect()->to('auth');
        }

        [$bulan, $tahun] = $this->bulanTahunValid();

        $events = $this->kalenderModel->getEvents($bulan, $tahun);
        $holidays = $this->kalenderModel->getHolidays($bulan, $tahun);

        $dashboardModel = new DashboardModel;
        $setting = $this->getSettingRow();

        return view('members.guru.kalender_mobile', [
            'title' => 'Kalender Akademik',
            'events' => $events,
            'holidays' => $holidays,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'setting' => $setting,
        ]);
    }

    public function getEvents(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->response->statusCode(403)->json(['error' => 'Akses ditolak']);
        }

        [$bulan, $tahun] = $this->bulanTahunValid();

        $events = $this->kalenderModel->getEvents($bulan, $tahun);
        $holidays = $this->kalenderModel->getHolidays($bulan, $tahun);

        $result = [];
        $existingKeys = [];

        foreach ($events as $e) {
            $key = ($e->tgl_mulai).'_'.strtolower(trim(static::strVal($e->judul)));
            $existingKeys[$key] = true;

            $result[] = [
                'id' => $e->id,
                'title' => $e->judul,
                'start' => $e->tgl_mulai,
                'end' => $e->tgl_selesai ?: $e->tgl_mulai,
                'end_exclusive' => $e->tgl_selesai ? date('Y-m-d', (strtotime($e->tgl_selesai.' +1 day') ?: time())) : $e->tgl_mulai,
                'description' => $e->deskripsi ?? '',
                'color' => $e->warna ?: '#6366f1',
                'tipe' => strtoupper($e->tipe ?: 'EVENT'),
            ];
        }

        foreach ($holidays as $h) {
            $key = ($h->tgl).'_'.strtolower(trim(static::strVal($h->judul)));
            if (isset($existingKeys[$key])) {
                continue; // Prevent duplicate entries
            }

            $result[] = [
                'id' => 'libur_'.$h->tgl,
                'title' => $h->judul,
                'start' => $h->tgl,
                'end' => $h->tgl,
                'end_exclusive' => $h->tgl,
                'description' => 'Hari Libur '.($h->sumber === 'ABSENSI' ? 'Resmi Sekolah / Nasional' : 'Kalender Akademik'),
                'color' => '#ef4444',
                'tipe' => 'LIBUR',
                'sumber' => $h->sumber,
            ];
        }

        return $this->response->json($result);
    }

    /**
     * bulan/tahun dari query string hanya untuk memilih tampilan — paksa
     * integer dalam rentang wajar agar string liar tidak masuk ke rentang
     * tanggal yang dibangun model.
     *
     * @return array{0:string,1:string} bulan '01'-'12', tahun 4 digit
     */
    private function bulanTahunValid(): array
    {
        $bulan = (int) ($this->request->query('bulan') ?: date('m'));
        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));
        if ($bulan < 1 || $bulan > 12) {
            $bulan = (int) date('m');
        }
        $minTahun = 2000;
        $maxTahun = (int) date('Y') + 1;
        if ($tahun < $minTahun || $tahun > $maxTahun) {
            $tahun = (int) date('Y');
        }

        return [str_pad(static::strVal($bulan), 2, '0', STR_PAD_LEFT), static::strVal($tahun)];
    }
}

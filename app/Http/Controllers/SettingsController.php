<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SettingsBackupHelpers;
use App\Http\Controllers\Concerns\SettingsMediaHelpers;
use App\Http\Controllers\Concerns\SettingsUmumHelpers;

class SettingsController extends BaseController
{
    /**
     * Header dump yang dihasilkan aplikasi ini. restore() menolak file tanpa
     * header ini, supaya file SQL arbitrer tidak bisa diselundupkan sebagai
     * "backup" dan dijalankan penuh terhadap database.
     */
    private const DUMP_HEADER = '-- ABSEN-DB-BACKUP v2';

    /** Penanda di akhir dump yang dibuat lengkap. */
    private const DUMP_MARK_LENGKAP = '-- ABSEN-BACKUP-LENGKAP';

    /** Penanda dump tidak lengkap (ditulis di baris pertama file). */
    private const DUMP_MARK_TIDAK_LENGKAP = '# absen:backup-tidak-lengkap';

    /** Awalan nama file yang dikelola halaman ini; file lain (arsip cron, index.html, .htaccess) dilindungi. */
    private const BACKUP_PREFIXES = ['db_backup_', 'files_backup_', 'pre_restore_'];

    /** Field media yang boleh diunggah/dihapus via endpoint ini. */
    private const MEDIA_FIELDS = [
        'logo_kanan',
        'logo_kiri',
        'stampel',
        'tanda_tangan',
        'ttdproktor',
        'kodescan',
        'kopsekolah',
        'banner1',
        'banner2',
        'banner3',
        'kartu_bg_depan',
        'kartu_bg_belakang',
    ];

    use SettingsBackupHelpers;
    use SettingsMediaHelpers;
    use SettingsUmumHelpers;

    public function __construct()
    {
        parent::__construct();
    }
}

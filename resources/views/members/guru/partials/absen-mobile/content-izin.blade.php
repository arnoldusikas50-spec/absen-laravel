        <!-- Tab: Izin -->
        <div id="content-izin" class="tab-content-tw px-4 pb-5" x-show="tab === 'izin'" x-cloak :class="tab === 'izin' ? 'fade-in-up' : ''">
            <?php
            // Badge status mengikuti pengajuan hari ini, bukan label statis.
            $izinBadgeText  = 'Siap Diisi';
            $izinBadgeClass = 'bg-slate-100 text-slate-600';
            if ($todayPermit && $permitStatus === 'pending') {
                $izinBadgeText  = 'Menunggu';
                $izinBadgeClass = 'bg-amber-100 text-amber-700';
            } elseif ($todayPermit && $permitStatus === 'approved') {
                $izinBadgeText  = 'Disetujui';
                $izinBadgeClass = 'bg-green-100 text-green-700';
            }
            ?>
            <div class="flex items-center justify-between mb-3 gap-2">
                <div class="flex items-center gap-2 min-w-0">
                    <button type="button" class="{{ $btnKembali }}" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                        <i class="bi bi-arrow-left text-lg" aria-hidden="true"></i>
                    </button>
                    <h5 class="font-bold mb-0 truncate">Pengajuan Izin</h5>
                </div>
                <span class="{{ $badgeDasar }} {{ $izinBadgeClass }} shrink-0" style="font-size: 10px;">{{ $izinBadgeText }}</span>
            </div>

            <div class="mb-4 flex gap-3 rounded-2xl border border-emerald-100 bg-emerald-50 p-3 text-emerald-900" role="note">
                <i class="bi bi-shield-fill-check text-xl opacity-50 shrink-0"></i>
                <div class="text-[13px] leading-snug">
                    Silakan unggah dokumen pendukung (Surat Dokter/Cuti) untuk mempercepat proses persetujuan oleh Kepala Sekolah.
                </div>
            </div>

            <div class="m3-card m3-card-elevated">
                 <form id="formIzin">
                    <div class="mb-3">
                        <label class="{{ $labelForm }}">Kategori Izin</label>
                        <select class="m3-input" name="jenis" id="jenisIzin" required onchange="updateLampiranLabel(); updateSisaKuota(); updateKategoriCuti(); updateBatasTanggalIzin()">
                            <option value="">Pilih Kategori...</option>
                            <option value="cuti">Cuti</option>
                            <option value="ijin">Izin Keperluan</option>
                            <option value="sakit">Sakit / Kesehatan</option>
                            <option value="dinas">Dinas Luar</option>
                        </select>
                        <div id="sisaKuota" class="mt-1.5 text-[11px] font-semibold text-slate-500">
                            Memuat sisa kuota&hellip;
                        </div>
                    </div>

                    <?php
                        // Kategori cuti mengikuti hak cuti PNS/PPPK
                        // (CutiKategoriService): opsi yang tidak berlaku untuk
                        // status kepegawaian/jenis kelamin pegawai ini tidak
                        // ditampilkan sama sekali.
                        $opsiKategoriCuti = \App\Services\CutiKategoriService::opsiUntukUser((int) (auth()->id() ?? 0));
                    ?>
                    <div class="mb-3 hidden" id="wrapKategoriCuti">
                        <label class="{{ $labelForm }}">Jenis Cuti</label>
                        <select class="m3-input" name="kategori_cuti" id="kategoriCuti" onchange="updateKetentuanCuti(); updateBatasTanggalIzin()">
                            <option value="">Pilih Jenis Cuti...</option>
                            <?php foreach ($opsiKategoriCuti as $optKat): ?>
                                <option value="{{ $optKat['kode'] }}" data-ketentuan="{{ $optKat['ketentuan'] }}">{{ $optKat['label'] }}</option>
                            <?php endforeach; ?>
                        </select>
                        <div id="ketentuanCuti" class="mt-1.5 text-[11px] text-slate-500 leading-snug hidden"></div>
                    </div>
                    <?php if (empty($opsiKategoriCuti)): ?>
                        <div class="mb-3 text-[11px] text-slate-400 leading-snug">
                            Cuti Anda mengikuti kuota cuti tahunan umum. Kategori cuti resmi (Tahunan, Besar, Melahirkan, Karena Alasan Penting) hanya tersedia bagi pegawai ASN.
                        </div>
                    <?php endif; ?>

                    <?php
                        // Batas bawah tanggal = "hari ini" versi aplikasi (appTimezone),
                        // bukan jam browser: JS membacanya dari atribut ini supaya
                        // perangkat dengan jam/tanggal berbeda tidak bisa menembus.
                        $hariMajuCuti = \App\Services\CutiKategoriService::HARI_MAJU_PENGAJUAN;
                        $minTglIzin   = date('Y-m-d');
                        $minTglCuti   = date('Y-m-d', strtotime('+' . $hariMajuCuti . ' days'));
                    ?>
                    <div class="grid grid-cols-2 gap-2 mb-1.5" id="izinTanggal"
                         data-min-dasar="{{ $minTglIzin }}" data-min-cuti="{{ $minTglCuti }}"
                         data-kategori-bebas-maju="{{ implode(' ', \App\Services\CutiKategoriService::KATEGORI_BEBAS_HARI_MAJU) }}">
                        <div>
                            <label class="{{ $labelForm }}">Mulai Tanggal</label>
                            <input type="date" class="m3-input" name="tgl_mulai" id="izinTglMulai" min="{{ $minTglIzin }}" required>
                        </div>
                        <div>
                            <label class="{{ $labelForm }}">Sampai Tanggal</label>
                            <input type="date" class="m3-input" name="tgl_selesai" id="izinTglSelesai" min="{{ $minTglIzin }}" required>
                        </div>
                    </div>
                    <div class="mb-3 text-[11px] text-slate-400 leading-snug" id="izinTanggalHint">
                        Tanggal pengajuan tidak boleh mundur: mulai {{ date('d/m/Y') }} dan seterusnya.
                    </div>

                    <div class="mb-3">
                        <label class="{{ $labelForm }}">Alasan Lengkap</label>
                        <textarea class="m3-input" name="keterangan" rows="3" placeholder="Berikan alasan yang jelas..." required></textarea>
                    </div>

                    <div class="mb-4">
                        <label class="{{ $labelForm }}" id="lampiranLabel">Dokumen Pendukung (Foto/PDF)</label>
                        <label class="block w-full cursor-pointer rounded-2xl border-2 border-dashed border-slate-200 bg-slate-50 p-3 text-center">
                            <i class="bi bi-cloud-arrow-up text-3xl text-blue-500 opacity-50"></i>
                            <div class="mt-1 text-[13px] text-slate-500">Ketuk untuk pilih file</div>
                            <input type="file" class="m3-input hidden" name="bukti" accept="image/*,application/pdf">
                        </label>
                    </div>

                    <button type="button" class="btn-submit-mobile w-full py-3.5 px-4 rounded-2xl font-bold text-white bg-gradient-to-r from-brand-600 via-brand-500 to-brand-400 hover:from-brand-700 hover:to-brand-500 shadow-md transition-all flex items-center justify-center gap-2" onclick="submitIzin()">
                        <i class="bi bi-check2-circle text-lg"></i>
                        <span>Kirim Pengajuan Izin</span>
                    </button>
                 </form>
            </div>

            <div class="mt-4">
                <h6 class="font-bold mb-2.5 text-xs uppercase tracking-wider text-slate-400 px-1">Ketentuan Umum</h6>
                <div class="p-3.5 rounded-2xl bg-white border border-slate-100 shadow-xs">
                    <div class="text-sm font-bold text-slate-800">Batas Waktu Pengajuan</div>
                    <div class="text-xs text-slate-400 mt-0.5 leading-relaxed">
                        <?php
                            // Label kategori yang dikecualikan dari aturan hari
                            // maju ikut dibaca dari CutiKategoriService, supaya
                            // teks ini tidak tertinggal saat pengecualian berubah.
                            $labelBebasMaju = array_map(
                                static fn ($k) => \App\Services\CutiKategoriService::label($k),
                                \App\Services\CutiKategoriService::KATEGORI_BEBAS_HARI_MAJU
                            );
                        ?>
                        Cuti diajukan minimal {{ $hariMajuCuti }} hari sebelum tanggal mulai (paling cepat
                        {{ date('d/m/Y', strtotime('+' . $hariMajuCuti . ' days')) }}). Dikecualikan:
                        {{ implode(' dan ', $labelBebasMaju) }} — kejadiannya memang tidak bisa direncanakan,
                        jadi boleh dimulai hari ini. Izin, sakit, dan dinas juga boleh mulai hari ini.
                        Tidak ada jenis yang boleh memakai tanggal yang sudah lewat; gunakan tab Koreksi.
                    </div>
                </div>
            </div>
        </div>

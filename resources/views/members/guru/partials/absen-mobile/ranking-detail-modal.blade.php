<!-- Modal Detail Ranking (Bottom Sheet Tailwind) -->
<div class="tw-modal" id="rankingDetailModal" tabindex="-1" aria-hidden="true">
    <div class="tw-modal-box">
        <div class="max-h-[92vh] overflow-y-auto no-scrollbar">
            <div class="flex justify-center pt-2">
                <div class="h-1 w-10 rounded-full bg-slate-200"></div>
            </div>
            <div class="p-4">
                <div class="flex items-center gap-3 mb-4">
                    <div id="rd-avatar-container" class="shrink-0">
                        <template x-if="detail.avatar">
                            <img :src="detail.avatar" :alt="detail.nama" class="foto-orang foto-orang-lg shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                        </template>
                    </div>
                    <div class="grow min-w-0">
                        <h5 class="font-bold mb-0 truncate" id="rd-name" x-text="detail.nama">---</h5>
                        <p class="text-[13px] text-slate-400 mb-0 truncate" id="rd-username" x-text="'@' + detail.username">@---</p>
                    </div>
                    <div class="text-right shrink-0">
                        <div class="font-bold text-xl text-brand-600 mb-0" id="rd-score" x-text="detail.score">0.0</div>
                        <div class="text-slate-400 uppercase" style="font-size: 9.5px; letter-spacing: .3px;">TOTAL SKOR</div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3 mb-4">
                    <div class="col-span-2 sm:col-span-1">
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">KEHADIRAN</div>
                            <div class="font-bold text-base"><span id="rd-hadir" x-text="detail.hadir">0</span> Hari</div>
                            <div class="text-[13px] text-slate-400 mt-1" style="font-size: 10px; line-height: 1.2;">
                                Hadir <span id="rd-hadir-reguler" class="font-bold text-slate-800" x-text="detail.hadirReguler">0</span> / Dinas <span id="rd-hadir-dinas" class="font-bold text-brand-600" x-text="detail.hadirDinas">0</span>
                            </div>
                        </div>
                    </div>
                    <div>
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">TEPAT WAKTU</div>
                            <div class="font-bold text-base text-emerald-600"><span id="rd-ontime" x-text="detail.ontime">0</span> Hari</div>
                        </div>
                    </div>
                    <div>
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">TERLAMBAT</div>
                            <div class="font-bold text-base text-amber-500"><span id="rd-late" x-text="detail.late">0</span> Kali</div>
                        </div>
                    </div>
                    <div>
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">MENIT TELAT</div>
                            <div class="font-bold text-base text-red-600"><span id="rd-menit" x-text="detail.menit">0</span> Menit</div>
                        </div>
                    </div>
                    <div class="col-span-2">
                        <div class="p-3 rounded-2xl bg-red-50">
                            <div class="text-red-600 text-[13px] mb-2 font-bold" style="font-size: 10px;">DETAIL DENDA</div>

                            <div class="flex justify-between items-center mb-1">
                                <span class="text-[13px] text-red-600 opacity-75" style="font-size: 11px;">Denda Bulan Ini</span>
                                <span class="font-bold text-red-600">Rp <span id="rd-denda-bulan-ini" x-text="denda.bulanIni">0</span></span>
                            </div>
                            <div class="flex justify-between items-center mb-1">
                                <span class="text-[13px] text-red-600 opacity-75" style="font-size: 11px;">Total Denda</span>
                                <span class="font-bold text-red-600">Rp <span id="rd-denda-total" x-text="denda.total">0</span></span>
                            </div>
                            <div class="flex justify-between items-center mb-1">
                                <span class="text-[13px] text-emerald-600 opacity-75" style="font-size: 11px;">Total Dibayar</span>
                                <span class="font-bold text-emerald-600">Rp <span id="rd-denda-dibayar" x-text="denda.dibayar">0</span></span>
                            </div>
                            <div class="bg-white/75 rounded-xl p-2 my-1 border border-red-200" style="font-size: 10.5px;">
                                <div class="flex justify-between items-center mb-1">
                                    <span class="text-slate-400"><i class="bi bi-cash-stack mr-1 text-emerald-600"></i>Bayar Cash</span>
                                    <span class="font-bold text-slate-800">Rp <span id="rd-denda-cash" x-text="denda.cash">0</span></span>
                                </div>
                                <div class="flex justify-between items-center">
                                    <span class="text-slate-400"><i class="bi bi-star-fill mr-1 text-amber-500"></i>Bayar dari Point</span>
                                    <span class="font-bold text-brand-600">Rp <span id="rd-denda-poin" x-text="denda.poin">0</span></span>
                                </div>
                                <div class="flex justify-between items-center mt-1" id="box-rd-denda-saldo" x-show="denda.saldoRaw > 0" x-cloak>
                                    <span class="text-slate-400"><i class="bi bi-wallet2 mr-1 text-sky-600"></i>Potong Saldo Denda</span>
                                    <span class="font-bold text-sky-600">Rp <span id="rd-denda-saldo" x-text="denda.saldo">0</span></span>
                                </div>
                            </div>
                            <hr class="border-red-200 opacity-25 my-2">
                            <div class="flex justify-between items-center">
                                <span class="text-[13px] text-red-600 font-bold" style="font-size: 12px;">Sisa Denda</span>
                                <button type="button" id="rd-denda-btn" class="font-bold text-red-600 text-xl no-underline" style="padding:8px 4px;margin:-8px -4px;" title="Lihat detail denda" @click="window.showDendaDetail(detail.user_id)">Rp <span id="rd-denda" x-text="denda.sisa">0</span></button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-4 p-3 rounded-2xl bg-blue-50">
                    <div class="flex items-center gap-2 mb-2">
                        <i class="bi bi-info-circle-fill text-blue-600"></i>
                        <h6 class="mb-0 font-bold text-[13px] text-blue-600">Informasi Tambahan</h6>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div class="text-[13px] opacity-75">Datang Awal: <span id="rd-awal" x-text="detail.awal">0</span>m</div>
                        <div class="text-[13px] opacity-75">Pulang Akhir: <span id="rd-akhir" x-text="detail.akhir">0</span>m</div>
                    </div>
                </div>

                <button type="button" class="{{ $btnDasar }} bg-slate-600 text-white border-slate-600 w-full" data-tw-dismiss="modal">Tutup Detail</button>
            </div>
        </div>
    </div>
</div>

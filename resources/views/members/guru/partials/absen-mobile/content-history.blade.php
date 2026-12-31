        <!-- Tab: History -->
        <div id="content-history" class="tab-content-tw px-4 pb-5" x-show="tab === 'history'" x-cloak :class="tab === 'history' ? 'fade-in-up' : ''">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-2.5">
                    <button type="button" class="{{ $btnKembali }} shadow-2xs" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                        <i class="bi bi-arrow-left text-lg" aria-hidden="true"></i>
                    </button>
                    <div>
                        <h5 class="font-bold mb-0 text-slate-800">Statistik Personal</h5>
                        <p class="text-xs text-slate-400 mb-0">Performa & Kehadiran Saya</p>
                    </div>
                </div>
                <div class="bg-brand-50 text-brand-600 rounded-2xl px-3 py-1.5 text-center border border-brand-100/60 shadow-2xs">
                    <div class="font-black text-sm">{{ date('M') }}</div>
                    <div class="text-[9px] uppercase font-bold tracking-wider opacity-75">{{ date('Y') }}</div>
                </div>
            </div>
            <div id="history-loading" class="text-center py-5">
                <div class="inline-block h-8 w-8 animate-spin rounded-full border-4 border-brand-200 border-t-brand-600"></div>
            </div>
            <div id="history-data" class="hidden">
                <div id="history-stats"></div>
                <div class="bg-white rounded-2xl p-4 border border-slate-100 shadow-sm my-4">
                     <div class="flex items-center justify-between mb-3">
                         <h6 class="font-bold mb-0 text-sm text-slate-800 flex items-center gap-2">
                             <span class="w-7 h-7 rounded-lg bg-rose-50 text-rose-600 flex items-center justify-center text-xs">
                                 <i class="bi bi-calendar3"></i>
                             </span>
                             Kalender Kehadiran
                         </h6>
                         <span class="text-[11px] font-bold text-slate-500 bg-slate-50 px-2.5 py-1 rounded-full border border-slate-100">{{ date('F Y') }}</span>
                     </div>
                     <div id="history-calendar" class="calendar-grid"></div>
                     <div class="flex flex-wrap gap-3 mt-4 pt-3 border-t border-slate-100">
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:#10b981" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Hadir</span>
                         </div>
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:#f59e0b" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Telat</span>
                         </div>
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:#ef4444" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Alpa</span>
                         </div>
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:var(--primary-500)" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Izin/Dinas</span>
                         </div>
                     </div>
                </div>
                <div id="history-list"></div>
            </div>
        </div>

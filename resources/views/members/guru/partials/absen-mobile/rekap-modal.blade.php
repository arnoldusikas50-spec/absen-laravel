<!-- ══ Modal Unduh Rekap Bulanan (PDF) ══ -->
<div id="rekap-modal" class="fixed top-0 left-0 w-full h-full items-center justify-center" style="display:none;opacity:0;z-index:9999;background:rgba(2,6,23,.92);padding:16px;overflow-y:auto;overscroll-behavior:contain;">
    <div id="rekap-modal-card" class="bg-white w-full relative" style="max-width:24rem;border-radius:28px;padding:24px;transform:translateY(24px);border:1px solid #f1f5f9;box-shadow:0 25px 60px rgba(2,6,23,.35);transition:transform .3s ease;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);overflow-y:auto;overscroll-behavior:contain;">
        <button type="button" onclick="closeRekapModal()" class="absolute items-center justify-center rounded-full bg-slate-100 hover:bg-slate-200 text-slate-500" style="display:flex;top:16px;right:16px;width:42px;height:42px;z-index:20;border:none;cursor:pointer;" aria-label="Tutup">
            <i class="bi bi-x-lg"></i>
        </button>

        <div class="mb-4" style="padding-right:36px;">
            <div class="inline-flex items-center gap-1.5 px-3 py-1 bg-rose-50 text-rose-700 rounded-full text-[11px] font-bold mb-2">
                <i class="bi bi-file-earmark-pdf-fill"></i> Rekap Bulanan
            </div>
            <h3 class="text-base font-extrabold text-slate-900 m-0">Unduh Rekap PDF</h3>
            <p class="text-xs text-slate-500 mt-1 mb-0">Pilih bulan, lalu unduh rekap absensi siswa atau guru dalam format PDF.</p>
        </div>

        <label for="rekapMonth" class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Bulan</label>
        <input type="month" id="rekapMonth" value="{{ date('Y-m') }}" class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm font-semibold text-slate-800 outline-none focus:border-rose-400 focus:bg-white transition-all mb-3" style="appearance:none;">

        <label for="rekapKelas" class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Kelas (rekap siswa)</label>
        <select id="rekapKelas" class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm font-semibold text-slate-800 outline-none focus:border-rose-400 focus:bg-white transition-all">
            <option value="">Kelas default</option>
        </select>

        <div class="grid grid-cols-1 gap-2.5 mt-4">
            <a id="btnRekapSiswa" href="#" target="_blank" rel="noopener" class="w-full py-3 px-4 bg-emerald-600 hover:bg-emerald-700 active:scale-[0.98] text-white rounded-xl text-xs font-extrabold shadow-md flex items-center justify-center gap-2 transition-all no-underline">
                <i class="bi bi-people-fill text-sm"></i>
                <span>Rekap Siswa (PDF)</span>
            </a>
            <a id="btnRekapGuru" href="#" target="_blank" rel="noopener" class="w-full py-3 px-4 bg-indigo-600 hover:bg-indigo-700 active:scale-[0.98] text-white rounded-xl text-xs font-extrabold shadow-md flex items-center justify-center gap-2 transition-all no-underline">
                <i class="bi bi-person-badge-fill text-sm"></i>
                <span>Rekap Guru (PDF)</span>
            </a>
        </div>
    </div>
</div>

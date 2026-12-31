<!-- ══ FaceScan biometric modal ══ -->
<div id="facescan-modal" data-state="idle" class="group hidden fixed inset-0 z-[3600] w-full h-full items-center justify-center overflow-y-auto overscroll-contain bg-slate-950/[.86] p-4 pt-[calc(16px+env(safe-area-inset-top,0px))] pb-[calc(16px+env(safe-area-inset-bottom,0px))] opacity-0 transition-opacity duration-300" role="dialog" aria-modal="true" aria-labelledby="facescan-title">
    <div id="facescan-modal-card" class="relative w-full max-w-[25rem] translate-y-6 bg-white rounded-[26px] p-[18px] border border-slate-100 shadow-[0_25px_60px_rgba(2,6,23,.35)] max-h-[calc(100dvh-32px)] overflow-y-auto overscroll-contain transition-transform duration-300">
        <!-- Judul tetap ada untuk aria-labelledby, tanpa tampilan di layar. -->
        <h4 id="facescan-title" class="sr-only">Verifikasi Wajah</h4>

        <!-- Camera viewport -->
        <div id="facescan-viewport" class="relative w-full h-[clamp(236px,38vh,300px)] [@media(max-height:680px)]:h-[clamp(210px,32vh,240px)] flex items-center justify-center overflow-hidden rounded-[20px] border border-slate-900 bg-[#020617] shadow-[inset_0_0_0_1px_rgba(255,255,255,.04)]">
            <video id="facescan-video" class="w-full h-full hidden object-cover -scale-x-100" autoplay playsinline muted></video>
            <div id="facescan-fallback" class="absolute inset-0 z-[2] flex flex-col items-center justify-center gap-[7px] px-[22px] pt-[42px] pb-[54px] text-center bg-[radial-gradient(80%_65%_at_50%_42%,#1e293b_0%,#0b1220_78%)]">
                <div class="w-[54px] h-[54px] shrink-0 flex items-center justify-center rounded-[18px] border border-slate-400/[.14] bg-slate-400/[.08] text-slate-500 text-2xl transition-[color,border-color,background-color] duration-300 [@media(max-height:680px)]:w-[46px] [@media(max-height:680px)]:h-[46px] [@media(max-height:680px)]:text-[21px] group-data-[state=error]:text-red-400 group-data-[state=error]:border-red-400/30 group-data-[state=error]:bg-red-400/10 group-data-[state=warn]:text-amber-400 group-data-[state=warn]:border-amber-400/30 group-data-[state=warn]:bg-amber-400/10 group-data-[state=info]:text-blue-400 group-data-[state=info]:border-blue-400/30 group-data-[state=info]:bg-blue-400/10"><i id="facescan-fallback-icon" class="bi bi-camera-video-off"></i></div>
                <p id="facescan-fallback-title" class="m-0 text-[12.5px] font-extrabold text-slate-300 group-data-[state=warn]:text-slate-200 group-data-[state=info]:text-slate-200">Kamera belum aktif</p>
                <p id="facescan-fallback-sub" class="m-0 max-w-[15rem] text-[10.5px] leading-[1.45] text-slate-500 [@media(max-height:680px)]:hidden">Pemindaian dimulai otomatis</p>
            </div>
            <canvas id="facescan-canvas" class="hidden"></canvas>

            <!-- Target ring + laser: satu bingkai tipis, tanpa mesh/radar -->
            <div id="facescan-ring" class="pointer-events-none absolute flex aspect-square w-[min(170px,58%)] items-center justify-center rounded-full border-[1.5px] border-teal-300/55 opacity-0 transition-[opacity,border-color,box-shadow] duration-300 group-data-[state=scanning]:opacity-100 data-[state=ok]:border-teal-300/95 data-[state=ok]:shadow-[0_0_28px_rgba(45,212,191,.45)]">
                <div class="absolute w-full h-[2px] bg-[linear-gradient(90deg,transparent,rgba(45,212,191,.9),transparent)] shadow-[0_0_10px_rgba(45,212,191,.55)] animate-[facescanLaser_2.2s_cubic-bezier(.4,0,.2,1)_infinite] motion-reduce:animate-none"></div>
                <div class="absolute -top-[3px] -left-[3px] w-[18px] h-[18px] border-t-2 border-l-2 border-teal-300/75 rounded-tl-[7px]"></div>
                <div class="absolute -top-[3px] -right-[3px] w-[18px] h-[18px] border-t-2 border-r-2 border-teal-300/75 rounded-tr-[7px]"></div>
                <div class="absolute -bottom-[3px] -left-[3px] w-[18px] h-[18px] border-b-2 border-l-2 border-teal-300/75 rounded-bl-[7px]"></div>
                <div class="absolute -bottom-[3px] -right-[3px] w-[18px] h-[18px] border-b-2 border-r-2 border-teal-300/75 rounded-br-[7px]"></div>
            </div>

            <!-- Step capsule -->
            <div id="facescan-steppill" class="absolute top-2.5 left-2.5 z-[9] inline-flex items-center gap-1.5 max-w-[calc(100%-160px)] rounded-full border border-white/[.14] bg-slate-950/[.72] px-2.5 py-1.5 text-[10px] text-white">
                <span class="inline-block w-[7px] h-[7px] shrink-0 rounded-full bg-emerald-500 animate-pulse motion-reduce:animate-none"></span>
                <span id="facescan-step-text" class="min-w-0 overflow-hidden whitespace-nowrap text-ellipsis font-bold facescan-mono">Menyiapkan...</span>
            </div>

            <!-- Target chip + kontrol suara, menyatu dengan kanvas kamera -->
            <div id="facescan-vactions" class="absolute top-2.5 right-2.5 z-[9] flex items-center gap-1.5">
                <span id="facescan-target-badge" data-state="neutral" class="inline-flex items-center whitespace-nowrap rounded-full border px-2.5 py-1.5 text-[9.5px] font-extrabold uppercase tracking-[.4px] data-[state=neutral]:border-white/[.16] data-[state=neutral]:bg-slate-900/[.72] data-[state=neutral]:text-slate-300 data-[state=masuk]:border-emerald-400/45 data-[state=masuk]:bg-emerald-900/[.78] data-[state=masuk]:text-emerald-300 data-[state=pulang]:border-rose-400/45 data-[state=pulang]:bg-rose-950/[.78] data-[state=pulang]:text-rose-300">Menyiapkan</span>
                <button type="button" id="facescan-sound" class="w-[29px] h-[29px] shrink-0 inline-flex items-center justify-center rounded-full border border-white/[.16] bg-slate-900/[.72] text-[13px] text-slate-300 cursor-pointer transition-[background-color,color,border-color] duration-150 hover:bg-slate-800/[.9] hover:text-white active:scale-[.94] aria-[pressed=false]:text-rose-300 aria-[pressed=false]:border-rose-400/40 aria-[pressed=false]:bg-rose-950/[.72]" onclick="FaceScan.toggleSound()" aria-pressed="true" aria-label="Suara notifikasi aktif" title="Suara notifikasi">
                    <i class="bi bi-volume-up-fill"></i>
                </button>
            </div>

            <!-- GPS bar -->
            <div id="facescan-gpsbar" class="absolute bottom-2.5 left-2.5 right-2.5 z-[9] flex items-center justify-between gap-2 rounded-[13px] border border-white/10 bg-slate-900/[.92] px-2.5 py-[7px] text-[10.5px] text-white group-data-[state=error]:opacity-[0.45]">
                <span class="font-semibold truncate flex items-center gap-1 min-w-0">
                    <i class="bi bi-geo-alt-fill text-rose-500"></i><span id="facescan-loc-name" class="truncate">Mendeteksi GPS...</span>
                </span>
                <span id="facescan-loc-dist" data-tone="" class="font-bold facescan-mono shrink-0 whitespace-nowrap rounded-full border border-white/[.12] bg-white/[.08] px-2 py-0.5 text-[9.5px] tracking-[.2px] data-[tone=ok]:text-teal-400 data-[tone=far]:text-red-400">—</span>
            </div>

            <!-- Success overlay: struk singkat hasil absen -->
            <div id="facescan-success" class="hidden absolute top-0 left-0 w-full h-full z-30 text-white bg-[radial-gradient(120%_100%_at_50%_0%,#0b3d2e_0%,#052e22_55%,#021a13_100%)]">
                <div class="w-full h-full flex flex-col items-center justify-center gap-[7px] px-[18px]">
                    <div id="facescan-success-icon" class="rounded-full bg-emerald-500 flex items-center justify-center text-white text-[25px] w-[54px] h-[54px] shadow-[0_8px_22px_-6px_rgba(16,185,129,.55)] animate-[facescanPop_.4s_cubic-bezier(.34,1.56,.64,1)_forwards] motion-reduce:animate-none">
                        <i class="bi bi-check-lg"></i>
                    </div>
                    <h4 id="facescan-success-title" class="font-extrabold m-0 text-[16px] tracking-[-.2px]">Presensi Berhasil</h4>
                    <span id="facescan-success-pill" data-state="ok" class="inline-flex items-center gap-[5px] rounded-full border px-[11px] py-1 text-[10px] font-extrabold uppercase tracking-[.3px] data-[state=ok]:bg-emerald-500/[.18] data-[state=ok]:border-emerald-400/50 data-[state=ok]:text-emerald-300 data-[state=warn]:bg-amber-500/[.18] data-[state=warn]:border-amber-400/50 data-[state=warn]:text-amber-300 data-[state=info]:bg-blue-500/[.18] data-[state=info]:border-blue-300/50 data-[state=info]:text-blue-200"><i class="bi bi-check-circle-fill"></i><span>Tepat Waktu</span></span>
                    <p id="facescan-success-note" class="m-0 max-w-[19rem] text-[11.5px] leading-[1.45] text-slate-300 text-center"></p>
                    <div id="facescan-success-meta" class="flex flex-col gap-[3px] mt-[3px] text-[10.5px] text-slate-400 text-center [&_b]:text-slate-200 [&_b]:font-bold"></div>
                    <button type="button" id="facescan-success-close" class="mt-3 h-10 px-[22px] inline-flex items-center justify-center gap-1.5 rounded-full border border-white/25 bg-white/[.12] text-xs font-extrabold text-white cursor-pointer active:scale-[.97]" onclick="FaceScan.selesai()">
                        <i class="bi bi-check2-all"></i> Selesai
                    </button>
                </div>
            </div>
        </div>

        <!-- Progress panel -->
        <div id="facescan-panel" class="mt-3 rounded-[18px] border border-[#eef2f7] bg-slate-50 px-3.5 py-3 [@media(max-height:680px)]:px-3 [@media(max-height:680px)]:py-2.5">
            <div class="flex items-start justify-between gap-2.5" aria-live="polite" aria-atomic="true">
                <span class="flex items-start gap-[7px] min-w-0 text-xs font-extrabold leading-[1.35] text-slate-900">
                    <i id="facescan-status-icon" class="bi bi-arrow-repeat animate-spin motion-reduce:animate-none text-slate-400 shrink-0 mt-px"></i>
                    <span id="facescan-status-label">Menyiapkan pemindai...</span>
                </span>
                <span id="facescan-progress-pct" class="text-slate-400 facescan-mono shrink-0 text-[11.5px] font-bold">0%</span>
            </div>
            <div class="h-1.5 mt-2 overflow-hidden rounded-full bg-white border border-slate-200" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="facescan-progress">
                <div id="facescan-progress-bar" class="h-full w-0 rounded-full bg-[linear-gradient(90deg,var(--brand-500),#f59e0b,#22c55e)] transition-[width] duration-300"></div>
            </div>
            <div class="flex items-start gap-1.5 mt-[9px] pt-[9px] border-t border-[#e8eef6] text-[10.5px] leading-[1.45] text-slate-500">
                <i class="bi bi-info-circle shrink-0 mt-px text-slate-400"></i>
                <span><span class="shrink-0 font-bold text-slate-600">Panduan:</span> <span id="facescan-explainer" class="facescan-mono font-bold text-slate-700">Posisikan wajah &amp; tatap kamera</span></span>
            </div>
        </div>

        <!-- Error box -->
        <div id="facescan-error" data-state="error" class="hidden mt-2.5 items-start gap-[7px] rounded-2xl border px-3 py-2.5 text-[11.5px] font-semibold leading-[1.45] data-[state=error]:bg-red-50 data-[state=error]:border-red-200 data-[state=error]:text-rose-700 data-[state=warn]:bg-amber-50 data-[state=warn]:border-amber-200 data-[state=warn]:text-amber-700 data-[state=info]:bg-blue-50 data-[state=info]:border-blue-200 data-[state=info]:text-blue-700" role="alert" aria-live="assertive">
            <i class="bi bi-exclamation-triangle-fill shrink-0 mt-px"></i><span id="facescan-error-text"></span>
        </div>

        <!-- Opsi dinas / WFH — satu panel untuk absen biasa maupun dinas -->
        <details class="group/details mt-3.5 w-full overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 transition-[border-color,background-color] duration-300 has-[input:checked]:border-green-200 has-[input:checked]:bg-green-50" id="fsModePanel">
            <summary class="list-none cursor-pointer flex items-center justify-between gap-2.5 px-[13px] py-[11px] text-xs font-extrabold text-slate-700 transition-colors duration-200 active:text-slate-900 focus-visible:outline-2 focus-visible:outline-brand-500 focus-visible:-outline-offset-2 [&::-webkit-details-marker]:hidden group-open/details:text-slate-900 group-open/details:border-b group-open/details:border-slate-200">
                <span class="inline-flex items-center gap-2"><i class="bi bi-sliders2"></i> <span id="fsModePanelTitle">Opsi dinas / WFH</span></span>
                <i class="bi bi-chevron-down text-[11px] transition-transform duration-300 group-open/details:rotate-180"></i>
            </summary>
            <div class="px-2 pt-1.5 pb-2">
                <div id="dinasRow">
                    <label class="{{ $modeRow }}" for="dinasCheck">
                        <input type="checkbox" id="dinasCheck" class="peer sr-only">
                        <span class="{{ $modeSwitch }}" aria-hidden="true"></span>
                        <span class="{{ $modeIcon }} bg-amber-100 text-amber-700"><i class="bi bi-briefcase"></i></span>
                        <span class="flex-1 min-w-0 text-left">
                            <span class="{{ $modeTitle }}">Mode Dinas</span>
                            <span class="{{ $modeSub }}">Tugas luar — tanpa batas radius</span>
                        </span>
                    </label>
                </div>
                <div class="mt-1.5 pt-1.5 border-t border-slate-200" id="wfhCheckContainer">
                    <label class="{{ $modeRow }}" for="wfhCheck">
                        <input type="checkbox" id="wfhCheck" class="peer sr-only">
                        <span class="{{ $modeSwitch }}" aria-hidden="true"></span>
                        <span class="{{ $modeIcon }} bg-sky-100 text-sky-700"><i class="bi bi-house-door"></i></span>
                        <span class="flex-1 min-w-0 text-left">
                            <span class="{{ $modeTitle }}">WFH</span>
                            <span id="wfhQuotaText" class="{{ $modeSub }}">Work from home sesuai kuota</span>
                        </span>
                    </label>
                </div>
                <div class="mt-1.5 pt-1.5 border-t border-slate-200" id="izinPulangContainer">
                    {{-- Satu jalur saja: tombol Pulang Awal membuka modal alasan, tanpa sakelar ganda di panel. --}}
                    <input type="checkbox" id="izinPulangAwalCheck" class="hidden" tabindex="-1" aria-hidden="true">
                    <input type="text" id="izinPulangKeterangan" class="hidden" maxlength="200" autocomplete="off" tabindex="-1" aria-hidden="true">
                    <div class="flex items-center gap-[11px] rounded-xl bg-slate-100 p-[9px]">
                        <span class="{{ $modeIcon }} bg-rose-100 text-rose-700"><i class="bi bi-box-arrow-right"></i></span>
                        <span class="flex-1 min-w-0 text-left">
                            <span class="{{ $modeTitle }}">Pulang Awal</span>
                            <span class="{{ $modeSub }}">Sakit / berhalangan — tekan tombol Pulang Awal, alasan diisi di konfirmasi</span>
                        </span>
                    </div>
                </div>
                <div id="dinasKetContainer" class="hidden px-0.5 pt-2.5 pb-0.5">
                    <label for="dinasKeterangan" class="block mb-1.5 text-[11px] font-extrabold text-slate-700">
                        Alasan tugas luar <span class="text-amber-700">(wajib)</span>
                    </label>
                    <input type="text" id="dinasKeterangan" maxlength="200" autocomplete="off"
                           placeholder="mis. Pendampingan lomba di Dinas Pendidikan"
                           class="w-full px-3 py-2.5 text-[13px] rounded-xl border border-slate-200 bg-slate-50 text-slate-900">
                </div>
            </div>
        </details>

        <!-- Footer -->
        <div id="facescan-actions" class="flex gap-2 mt-3">
            <button type="button" id="facescan-cancel" class="flex-1 h-[46px] inline-flex items-center justify-center gap-1.5 rounded-[15px] border-0 bg-slate-100 text-slate-600 text-[12.5px] font-extrabold tracking-[.1px] cursor-pointer transition-[transform,filter] duration-150 active:scale-[.97]" onclick="FaceScan.close()">Batalkan</button>
            <button type="button" id="facescan-retry" class="hidden flex-1 h-[46px] items-center justify-center gap-1.5 rounded-[15px] border-0 text-white text-[12.5px] font-extrabold tracking-[.1px] cursor-pointer transition-[transform,filter] duration-150 active:scale-[.97] active:brightness-[.94] bg-[linear-gradient(135deg,#1e293b_0%,#0f172a_100%)] shadow-[0_10px_22px_-14px_rgba(15,23,42,.9)]" onclick="FaceScan.restart()">
                <i class="bi bi-arrow-clockwise"></i> <span id="facescan-retry-label">Pindai Ulang</span>
            </button>
        </div>
        <p id="facescan-privacy" class="flex items-center justify-center gap-[5px] mt-2.5 text-[10px] font-semibold leading-[1.4] text-slate-400 text-center [@media(max-height:680px)]:hidden"><i class="bi bi-shield-lock-fill text-emerald-500 text-[11px]"></i> Foto hanya dipakai untuk verifikasi presensi.</p>
    </div>
</div>

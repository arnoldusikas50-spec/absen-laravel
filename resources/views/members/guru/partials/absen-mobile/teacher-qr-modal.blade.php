<!-- ══ Modal Kartu Presensi Digital Guru / GTK ══ -->
<?php $qrTeacherVal = !empty($user->nip) ? $user->nip : (!empty($user->kode_guru) ? $user->kode_guru : $user->username); ?>
<div id="teacher-qr-modal" class="fixed top-0 left-0 w-full h-full items-center justify-center" style="display:none;opacity:0;z-index:9999;background:rgba(2,6,23,.92);padding:16px;overflow-y:auto;overscroll-behavior:contain;">
    <div id="teacher-qr-card" class="bg-white w-full relative" style="max-width:24rem;border-radius:28px;padding:24px;transform:translateY(24px);border:1px solid #f1f5f9;box-shadow:0 25px 60px rgba(2,6,23,.35);transition:transform .3s ease;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);overflow-y:auto;overscroll-behavior:contain;">
        <button type="button" onclick="closeTeacherQrModal()" class="absolute items-center justify-center rounded-full bg-slate-100 hover:bg-slate-200 text-slate-500" style="display:flex;top:16px;right:16px;width:42px;height:42px;z-index:20;border:none;cursor:pointer;" aria-label="Tutup">
            <i class="bi bi-x-lg"></i>
        </button>

        <!-- Header Modal -->
        <div class="text-center mb-4" style="padding-right:24px;padding-left:24px;">
            <div class="inline-flex items-center gap-1.5 px-3 py-1 bg-purple-50 text-purple-700 rounded-full text-[11px] font-bold mb-2">
                <i class="bi bi-person-badge-fill"></i> Kartu Presensi Digital GTK
            </div>
            <h3 class="text-base font-extrabold text-slate-900 m-0 line-clamp-2">{{ $fullName ?? ($user->nama_guru ?? 'Guru') }}</h3>
            <p class="text-xs text-slate-500 font-mono mt-1 mb-0">NIP: {{ $qrTeacherVal }}</p>
            <span class="inline-block mt-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-purple-100 text-purple-800">
                {{ !empty($user->tgs_tambahan) ? $user->tgs_tambahan : (!empty($user->jenis_ptk) ? $user->jenis_ptk : 'Guru / GTK') }}
            </span>
        </div>

        <!-- QR Code Body -->
        <div class="p-4 bg-slate-50 rounded-2xl border border-slate-200/80 flex flex-col items-center justify-center">
            <div id="modalTeacherQr" class="p-2 bg-white rounded-xl shadow-xs border border-slate-200" style="width:196px;height:196px;display:flex;align-items:center;justify-content:center;"></div>
            <p class="text-[12px] font-extrabold text-slate-800 mt-2.5 font-mono mb-0">{{ $qrTeacherVal }}</p>
            <p class="text-[10px] text-purple-700 font-semibold mt-1 mb-0 text-center">
                <i class="bi bi-info-circle-fill mr-1"></i>Arahkan QR Code ini ke kamera Kiosk Scanner untuk absensi masuk &amp; pulang
            </p>
        </div>

        <!-- Action Buttons -->
        <div class="flex gap-2.5 mt-4">
            <button type="button" onclick="downloadTeacherCard('jpg')" class="flex-1 inline-flex items-center justify-center gap-2 py-2.5 px-4 bg-purple-600 hover:bg-purple-700 text-white rounded-xl text-xs font-bold transition-all border-0 cursor-pointer">
                <i class="bi bi-download"></i> Download Kartu
            </button>
            <button type="button" onclick="closeTeacherQrModal()" class="flex-1 py-2.5 px-4 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold transition-all border-0 cursor-pointer">
                Tutup
            </button>
        </div>
    </div>
</div>

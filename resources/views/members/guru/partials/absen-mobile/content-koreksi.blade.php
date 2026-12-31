        <!-- Tab: Koreksi -->
        <div id="content-koreksi" class="tab-content-tw px-4 pb-5" x-show="tab === 'koreksi'" x-cloak :class="tab === 'koreksi' ? 'fade-in-up' : ''">
             <div class="koreksi-head">
                 <button type="button" class="{{ $btnKembali }} koreksi-back" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                     <i class="bi bi-arrow-left" aria-hidden="true"></i>
                 </button>
                 <div class="min-w-0 grow">
                     <h5>Koreksi Absensi</h5>
                     <p>Perbaiki jam absensi yang keliru</p>
                 </div>
                 <span class="{{ $badgeDasar }} bg-brand-600/[0.08] text-brand-600 shrink-0" style="font-size: 10px;"><i class="bi bi-clock-history"></i>Review Admin</span>
             </div>

              <div class="koreksi-note" role="note">
                 <span class="koreksi-note-ic"><i class="bi bi-info-circle-fill" aria-hidden="true"></i></span>
                 <p>Gunakan fitur ini jika terdapat kesalahan pencatatan waktu atau sistem. Perubahan memerlukan persetujuan Admin.</p>
              </div>

             <div class="m3-card m3-card-elevated koreksi-card mb-4">
                <form id="formKoreksi">
                    <div class="mb-3">
                        <label class="{{ $labelKoreksi }}"><i class="bi bi-calendar-event text-[13px] text-slate-400" aria-hidden="true"></i> Pilih Tanggal Absensi</label>
                        <select class="m3-input" id="koreksiAttendanceId" required>
                            <option value="">Memuat data...</option>
                        </select>
                        <div id="koreksiMuatPesan" class="mt-1.5 text-[11px] text-slate-400 leading-snug hidden"></div>
                    </div>

                    <div class="grid grid-cols-2 gap-2 mb-3">
                        <div>
                            <label class="{{ $labelKoreksi }}">Jenis Koreksi</label>
                            <select class="m3-input" name="field_name" required>
                                <option value="jam_masuk">Jam Masuk</option>
                                <option value="jam_pulang">Jam Pulang</option>
                            </select>
                        </div>
                        <div>
                            <label class="{{ $labelKoreksi }}">Jam Baru</label>
                            <input type="time" class="m3-input" name="new_value" required>
                        </div>
                    </div>

                    <div id="koreksiNilaiLama" class="hidden mb-3 rounded-xl bg-slate-100 px-3 py-2 text-[12px] font-medium text-slate-500"></div>

                    <div class="mb-4">
                        <label class="{{ $labelKoreksi }}">Alasan Perubahan</label>
                        <textarea class="m3-input" name="reason" rows="3" maxlength="1000" placeholder="Jelaskan singkat penyebab kesalahan (min. 5 karakter)..." required></textarea>
                    </div>

                    <button type="button" id="btnSubmitKoreksi" class="btn-submit-mobile koreksi-submit w-full py-3.5 px-4 rounded-2xl font-bold text-white bg-gradient-to-r from-brand-600 via-brand-500 to-brand-400 hover:from-brand-700 hover:to-brand-500 shadow-md transition-all flex items-center justify-center gap-2" onclick="submitKoreksi()">
                        <i class="bi bi-send-fill" aria-hidden="true"></i>
                        <span>Ajukan Koreksi</span>
                    </button>
                </form>
             </div>

             <div class="koreksi-history-head"><i class="bi bi-clock-history" aria-hidden="true"></i> Riwayat Pengajuan</div>
             <div id="my-corrections-list"></div>
        </div>

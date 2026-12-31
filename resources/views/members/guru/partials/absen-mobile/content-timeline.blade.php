        <!-- Home / Timeline -->
        <div id="content-timeline" class="tab-content-tw px-4 pb-5" x-show="tab === 'home'" :class="tab === 'home' ? 'fade-in-up' : ''">
            <div class="section-header px-0">
                <h5>Timeline Hari Ini</h5>
                <a href="#" class="text-sm font-semibold text-brand-600 no-underline" style="padding:6px;margin:-6px;display:inline-flex;border-radius:9999px;" onclick="location.reload();return false;" aria-label="Muat ulang halaman" title="Muat ulang"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i></a>
            </div>
            
            <div class="timeline-container pb-0 px-0">
                <?php if ($attendance || $isSpecialLeave || $isPendingPermit): ?>
                    <!-- Jam Kerja (penuh satu baris; poin hari ini menempel di badge status) -->
                    <div class="mb-3 mx-0">
                          <div>
                              <?php
                              $namaHariPanjang = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'][(int)date('w')];
                              $jkMasuk = $jamKerja['masuk'] ?? substr((string)($setting->jam_masuk ?? '07:00'), 0, 5);
                              $jkPulang = $jamKerja['pulang'] ?? substr((string)($setting->jam_pulang ?? '15:00'), 0, 5);
                              // Durasi shift untuk label — sadar shift lintas tengah malam
                              $jkDurJam = 0;
                              try {
                                  $aMin = ((int)substr($jkMasuk, 0, 2)) * 60 + (int)substr($jkMasuk, 3, 2);
                                  $bMin = ((int)substr($jkPulang, 0, 2)) * 60 + (int)substr($jkPulang, 3, 2);
                                  $jkDurMenit = $bMin > $aMin ? ($bMin - $aMin) : ($bMin + 1440 - $aMin);
                                  $jkDurJam = (int) round($jkDurMenit / 60);
                              } catch (\Throwable $e) {}
                              $jkNormDt = function ($v) { $v = trim((string) $v); if ($v === '' || strpos($v, '0000-00-00') === 0) return null; return $v; };
                              $jkSudahMasuk = $attendance && $jkNormDt($attendance->jam_masuk) !== null;
                              $jkSudahPulang = $jkSudahMasuk && $jkNormDt($attendance->jam_pulang) !== null;
                              $jkLibur = !empty($is_holiday);
                              // Waktu kerja REAL user (HH:MM) — fondasi mode dinamis.
                              // Format DB: 'Y-m-d H:i:s' (atau 'H:i:s' / 'H:i').
                              $jkRealHM = function ($v) {
                                  $v = trim((string) $v);
                                  if (strlen($v) >= 16) return substr($v, 11, 5);
                                  return substr($v, 0, 5);
                              };
                              $jkMasukReal = $jkSudahMasuk ? $jkRealHM($jkNormDt($attendance->jam_masuk)) : '';
                              $jkPulangReal = $jkSudahPulang ? $jkRealHM($jkNormDt($attendance->jam_pulang)) : '';
                              $jkState = $jkLibur ? 'libur' : (!$jkSudahMasuk ? 'belum' : (!$jkSudahPulang ? 'bekerja' : 'selesai'));
                              // Poin hari ini (dahulu card tersendiri) — kini menempel di badge.
                              $jkPoinText = '';
                              $jkPoinColor = '#15803d';
                              if ($jkSudahMasuk) {
                                  if ($isDinas) {
                                      $jkPoinText = '+10.0 pts';
                                      $jkPoinColor = '#0284c7';
                                  } else {
                                      $jkPoin = 0.0;
                                      if ($attendance->status_masuk === 'ONTIME') {
                                          $jkPoin += 10.0;
                                      } elseif ($attendance->status_masuk === 'LATE') {
                                          $jkPoin -= 5.0;
                                          if (!empty($attendance->telat_menit)) {
                                              $jkPoin -= ($attendance->telat_menit * 0.1);
                                          }
                                      }
                                      if (!empty($attendance->datang_awal_menit)) {
                                          $jkPoin += ($attendance->datang_awal_menit * 0.05);
                                      }
                                      if (!empty($attendance->pulang_akhir_menit)) {
                                          $jkPoin += ($attendance->pulang_akhir_menit * 0.05);
                                      }
                                      if (!empty($attendance->pulang_cepat_menit)) {
                                          $jkPoin -= ($attendance->pulang_cepat_menit * 0.1);
                                      }
                                      $jkPoinText = ($jkPoin > 0 ? '+' : '') . number_format($jkPoin, 1) . ' pts';
                                      $jkPoinColor = $jkPoin >= 0 ? '#15803d' : '#b91c1c';
                                  }
                              }
                              $jkPoinChip = $jkPoinText !== '' ? '<span class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-[10px] font-extrabold bg-emerald-50 border border-emerald-100" style="color:' . $jkPoinColor . ';" title="Poin hari ini"><i class="bi bi-award-fill text-[10px]"></i>' . $jkPoinText . '</span>' : '';
                              if ($jkLibur) {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-slate-100 text-slate-500"><i class="bi bi-moon-stars text-[10px]"></i>Libur</span>';
                              } elseif (!$jkSudahMasuk) {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-slate-100 text-slate-500">Belum Absen</span>';
                              } elseif (!$jkSudahPulang) {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700"><span class="pulse-dot text-emerald-500" style="width:6px;height:6px;"></span>' . ($isDinas ? 'Bertugas' : 'Bekerja') . '</span>';
                              } else {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700"><i class="bi bi-check-circle-fill text-[10px]"></i>Selesai</span>';
                              }
                              ?>

                              <div class="p-3.5 rounded-2xl border bg-white shadow-sm" id="jk-card" style="border-color: #eef2f7 !important;"
                                  data-masuk="{{ $jkMasuk }}" data-pulang="{{ $jkPulang }}"
                                  data-real-masuk="{{ $jkMasukReal }}" data-real-pulang="{{ $jkPulangReal }}"
                                  data-state="{{ $jkState }}">
                                  <div class="flex items-center gap-2.5">
                                      <div class="w-10 h-10 rounded-xl flex items-center justify-center shrink-0" style="background:#ffedd5;color:#f97316;">
                                          <i class="bi bi-briefcase-fill text-lg"></i>
                                      </div>
                                      <div class="min-w-0 grow">
                                          <div class="font-extrabold text-slate-800 truncate" style="font-size:13.5px;">{{ $namaHariPanjang }}</div>
                                          <div class="text-xs text-slate-400 font-semibold truncate">{{ $jkMasuk }} - {{ $jkPulang }} WITA{{ $jkDurJam > 0 ? ' (' . $jkDurJam . ' jam)' : '' }}</div>
                                      </div>
                                       <div class="shrink-0 flex flex-wrap items-center justify-end gap-1.5">{!! $jkBadge !!}{!! $jkPoinChip !!}</div>
                                  </div>
                                  <?php if (!$jkLibur): ?>
                                  <div class="mt-3 h-2 bg-slate-100 rounded-full overflow-hidden">
                                      <div id="jk-progress" class="h-full rounded-full" role="progressbar" aria-label="Progres jam kerja" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" style="width:0%;background:linear-gradient(90deg,var(--brand-500) 0%,#f59e0b 55%,#22c55e 100%);transition:width .6s;"></div>
                                  </div>
                                  <div class="mt-1.5 flex items-center justify-between font-bold" style="font-size:10px;color:#94a3b8;">
                                      <span>{{ $jkMasuk }} WITA</span>
                                      <span id="jk-sisa" style="color:#16a34a;">…</span>
                                      <span>{{ $jkPulang }} WITA</span>
                                 </div>
                                  <script>
                                  (function () {
                                      // Progres jam kerja DINAMIS: jadwal kantor (A→B) x waktu real user.
                                      // state: belum (belum absen) · bekerja (sudah masuk) · selesai (sudah pulang)
                                      var card = document.getElementById('jk-card');
                                      var bar = document.getElementById('jk-progress');
                                      var lbl = document.getElementById('jk-sisa');
                                      if (!card || !bar || !lbl) return;
                                      function toMin(s) {
                                          if (!s) return null;
                                          var a = String(s).split(':');
                                          if (a.length < 2 || isNaN(+a[0]) || isNaN(+a[1])) return null;
                                          return (+a[0]) * 60 + (+a[1]);
                                      }
                                      function fmt(m) {
                                          m = Math.max(0, Math.round(m));
                                          var j = Math.floor(m / 60), s = m % 60;
                                          return j > 0 ? (s > 0 ? j + 'j ' + s + 'm' : j + ' jam') : m + 'm';
                                      }
                                      var A = toMin(card.dataset.masuk), B = toMin(card.dataset.pulang);
                                      var rM = toMin(card.dataset.realMasuk), rP = toMin(card.dataset.realPulang);
                                      var state = card.dataset.state || 'belum';
                                      if (A == null || B == null) { lbl.textContent = 'Jadwal belum disetting'; return; }
                                      // Normalisasi shift lintas tengah malam (mis. 22:00–06:00)
                                      var cross = B <= A;
                                      if (cross) B += 1440;
                                      if (rM != null && cross && rM < A) rM += 1440;
                                      if (rP != null && cross && rP < A) rP += 1440;
                                      var target = Math.max(1, B - A);
                                      var GRAD = 'linear-gradient(90deg,var(--brand-500) 0%,#f59e0b 55%,#22c55e 100%)';
                                      var DONE = 'linear-gradient(90deg,#34d399,#10b981)';
                                      var IDLE = 'linear-gradient(90deg,#cbd5e1,#94a3b8)';
                                      function paint(pct, bg, col, txt) {
                                          pct = Math.min(100, Math.max(0, pct));
                                          bar.style.width = pct + '%';
                                          if (bg) bar.style.background = bg;
                                          bar.setAttribute('aria-valuenow', Math.round(pct));
                                          lbl.style.color = col;
                                          lbl.textContent = txt;
                                      }
                                      function tick() {
                                          var now = witaNow();
                                          var cur = now.getHours() * 60 + now.getMinutes();
                                          if (cross && cur < A) cur += 1440; // ekor shift kemarin dini hari
                                          if (state === 'bekerja' && rM != null) {
                                              var worked = Math.max(0, cur - rM);
                                              if (cur >= B) {
                                                  paint(100, GRAD, '#16a34a', 'Sudah ' + fmt(worked) + ' • waktunya pulang');
                                              } else {
                                                  paint((cur - A) / target * 100, GRAD, '#16a34a',
                                                      'Sudah ' + fmt(worked) + ' • Sisa ' + fmt(B - cur));
                                              }
                                          } else if (state === 'bekerja') {
                                              // Fallback bila jam masuk real tak terbaca: ikut jadwal
                                              if (cur >= B) paint(100, GRAD, '#16a34a', '100% • waktunya pulang');
                                              else if (cur <= A) paint(0, GRAD, '#94a3b8', 'Shift segera mulai');
                                              else paint((cur - A) / target * 100, GRAD, '#16a34a',
                                                  Math.round((cur - A) / target * 100) + '% • Sisa ' + fmt(B - cur));
                                          } else if (state === 'selesai' && rM != null && rP != null) {
                                              // Bekukan di durasi real vs target — tidak ikut jam berjalan
                                              var tot = Math.max(0, rP - rM);
                                              paint(Math.min(100, tot / target * 100), DONE, '#059669',
                                                  'Total ' + fmt(tot) + ' dari target ' + fmt(target));
                                          } else if (state === 'selesai') {
                                              paint(100, DONE, '#059669', 'Selesai • 100% terpenuhi');
                                          } else { // belum absen
                                              if (cur <= A) {
                                                  var d = A - cur;
                                                  paint(0, GRAD, '#94a3b8', d <= 0 ? 'Mulai sekarang' : 'Mulai ' + fmt(d) + ' lagi');
                                              } else if (cur < B) {
                                                  paint((cur - A) / target * 100, GRAD, '#d97706',
                                                      Math.round((cur - A) / target * 100) + '% • shift berjalan, segera absen');
                                              } else {
                                                  paint(100, IDLE, '#94a3b8', 'Shift berakhir • belum absen');
                                              }
                                          }
                                      }
                                      tick();
                                      setInterval(tick, 30000);
                                  })();
                                  </script>
                                  <?php else: ?>
                                  <div class="mt-2 text-[11px] font-semibold text-slate-400 truncate">{{ $holiday_reason ?? 'Hari libur' }}</div>
                                  <?php endif; ?>
                              </div>
                          </div>
                    </div>

                    <!-- Hero Card Khusus jika Izin / Sakit / Cuti (Atau Dinas tanpa scan masuk) -->
                    <?php if ($isSpecialLeave && (!$attendance || !$attendance->jam_masuk)): ?>
                    <div class="attendance-card mb-3" style="--accent: {{ $specialColor }};">
                        <div class="attendance-card-head">
                            <div class="attendance-card-icon" style="background: {{ $specialBg }}; color: {{ $specialColor }};">
                                <i class="bi {{ $specialIcon }}"></i>
                            </div>
                            <div class="grow">
                                <div class="attendance-card-title">{{ $specialTitle }}</div>
                                <div class="attendance-card-subtitle">{{ \App\Support\Attendance\IndonesianDate::buatTanggal(date('l, d F Y')) }}</div>
                            </div>
                            <div class="text-right">
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-extrabold" style="background: {{ $specialBg }}; color: {{ $specialColor }}; border: 1px solid {{ $specialBorder }};">
                                    <i class="bi bi-check-circle-fill text-[11px]"></i>
                                    <span>{{ $specialBadge }}</span>
                                </span>
                            </div>
                        </div>

                        <div class="p-3.5 bg-slate-50/70 border border-slate-100 rounded-xl space-y-2.5 mt-2">
                            <!-- Keterangan / Alasan -->
                            <div>
                                <div class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">
                                    Keterangan / Alasan
                                </div>
                                <div class="text-xs font-semibold text-slate-700 bg-white p-2.5 rounded-lg border border-slate-200/80 leading-relaxed italic">
                                    "{{ $specialReason ?: 'Tercatat dispensasi resmi dari sistem.' }}"
                                </div>
                            </div>

                            <!-- Rentang Tanggal jika dari todayPermit -->
                            <?php if ($todayPermit && !empty($todayPermit->tgl_mulai) && !empty($todayPermit->tgl_selesai)): ?>
                            <div class="flex items-center justify-between text-xs text-slate-600 pt-0.5">
                                <span class="text-[11px] font-semibold text-slate-400 flex items-center gap-1">
                                    <i class="bi bi-calendar-range text-slate-400"></i>
                                    Periode:
                                </span>
                                <span class="font-bold text-slate-700">
                                    {{ date('d M Y', strtotime($todayPermit->tgl_mulai)) }} – {{ date('d M Y', strtotime($todayPermit->tgl_selesai)) }}
                                </span>
                            </div>
                            <?php endif; ?>

                            <!-- Status Chips -->
                            <div class="flex flex-wrap items-center gap-1.5 pt-1 border-t border-slate-200/60">
                                <span class="chip chip-success">
                                    <i class="bi bi-shield-check mr-1"></i>Bebas Denda
                                </span>
                                <span class="chip chip-solid">
                                    <i class="bi bi-check2-all mr-1"></i>Tercatat Resmi
                                </span>
                                <?php if ($isDinas): ?>
                                <span class="chip chip-primary">
                                    <i class="bi bi-award-fill mr-1"></i>Poin Hadir Penuh
                                </span>
                                <?php endif; ?>
                                <?php if ($todayPermit && !empty($todayPermit->bukti)): ?>
                                    <?php
                                    $buktiPath = $todayPermit->bukti;
                                    $buktiUrl = (strpos($buktiPath, 'uploads/') !== false) ? url($buktiPath) : url('uploads/bukti/' . $buktiPath);
                                    ?>
                                    <a href="{{ $buktiUrl }}" target="_blank" class="chip chip-warning no-underline font-bold text-amber-800 hover:bg-amber-100 transition-colors">
                                        <i class="bi bi-paperclip mr-1"></i>Lihat Dokumen
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php elseif ($isPendingPermit && (!$attendance || !$attendance->jam_masuk)): ?>
                    <div class="bg-amber-50 border border-amber-200/80 rounded-2xl p-4 text-center space-y-2 mb-3 shadow-2xs">
                        <div class="w-11 h-11 rounded-xl bg-amber-500 text-white flex items-center justify-center mx-auto text-lg shadow-xs">
                            <i class="bi bi-hourglass-split animate-spin-slow"></i>
                        </div>
                        <h6 class="text-xs font-extrabold text-amber-950 m-0">Pengajuan {{ ucfirst($permitJenis) }} Menunggu Verifikasi</h6>
                        <p class="text-[11px] text-amber-800/90 max-w-xs mx-auto m-0 leading-relaxed font-medium">
                            Pengajuan Anda untuk hari ini masih dalam proses peninjauan oleh kepala sekolah / admin.
                        </p>
                        <?php if ($todayPermit && !empty($todayPermit->keterangan)): ?>
                        <div class="text-xs italic bg-white/80 p-2 rounded-lg border border-amber-200 text-amber-900 max-w-sm mx-auto">
                            "{{ $todayPermit->keterangan }}"
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Entry Section -->
                    <!-- Entry Section -->
                    <?php if ($attendance && $attendance->jam_masuk): ?>
                    <?php
                    $devIn   = strtolower((string) ($attendance->device_info ?? ''));
                    $ketIn   = strtolower((string) ($attendance->keterangan ?? ''));
                    $fotoIn  = $attendance->foto_masuk ?? null;
                    if ($fotoIn && strpos($fotoIn, 'uploads/') === false) $fotoIn = 'uploads/absen/' . $fotoIn;
                    $hasFotoIn = !empty($fotoIn) && file_exists(public_path() . '/' . $fotoIn);

                    $isEntryDinas = ($isDinas || strpos($attendance->status_masuk ?? '', 'DINAS') !== false);
                    $isManualIn   = (strpos($devIn, 'manual') !== false || strpos($ketIn, 'manual') !== false || strpos($ketIn, 'admin') !== false || (!empty($attendance->approved_by) && !$hasFotoIn));
                    $isQrIn       = !$isManualIn && (strpos($devIn, 'kiosk') !== false || strpos($devIn, 'qr') !== false || strpos($ketIn, 'kiosk') !== false || strpos($ketIn, 'qr') !== false);
                    $isWfhIn      = !$isManualIn && !$isQrIn && (($attendance->is_wfh ?? 0) == 1 || ($attendance->status_masuk ?? '') === 'WFH');

                    $entryAccent = $isEntryDinas ? '#0284c7' : '#10b981';
                    $entryTitle  = $isEntryDinas ? 'Absen Masuk (Dinas Luar)' : 'Absen Masuk';
                    $entryIcon   = $isEntryDinas ? 'bi-briefcase-fill' : 'bi-box-arrow-in-right';
                    ?>
                    <div class="attendance-card mb-3" style="--accent: {{ $entryAccent }};">
                        <div class="attendance-card-head">
                            <div class="attendance-card-icon" style="{{ $isEntryDinas ? 'background: #f0f9ff; color: #0284c7;' : '' }}">
                                <i class="bi {{ $entryIcon }}"></i>
                            </div>
                            <div class="grow">
                                <div class="attendance-card-title">{{ $entryTitle }}</div>
                                <div class="attendance-card-subtitle">{{ \App\Support\Attendance\IndonesianDate::buatTanggal(date('l, d F Y', strtotime($attendance->tgl))) }}</div>
                            </div>
                            <div class="attendance-time">
                                <?php // Jam korup ('0000-00-00 ...' / epoch 1970) tidak ditampilkan sebagai jam sah. ?>
<?php $tsMasukAman = (!empty($attendance->jam_masuk) && !str_starts_with((string) $attendance->jam_masuk, '0000-00-00')) ? strtotime((string) $attendance->jam_masuk) : 0; ?>
<div class="attendance-time-main" style="{{ $isEntryDinas ? 'color: #0284c7;' : '' }}">{{ ($tsMasukAman > 0 && date('Y', $tsMasukAman) !== '1970') ? date('H:i', $tsMasukAman) : '--:--' }}</div>
                                <div class="attendance-time-sub">WITA</div>
                            </div>
                        </div>

                        <div class="grid grid-cols-4 gap-3">
                            <div>
                                <div class="attendance-photo">
                                    <?php if ($hasFotoIn): ?>
                                        <img src="{{ url($fotoIn) }}?v={{ filemtime(public_path() . '/' . $fotoIn) }}" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <?php elseif ($isManualIn): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-amber-50/70 text-amber-500 rounded-2xl">
                                            <i class="bi bi-person-gear text-2xl"></i>
                                        </div>
                                    <?php elseif ($isQrIn): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-indigo-50/70 text-indigo-500 rounded-2xl">
                                            <i class="bi bi-qr-code-scan text-2xl"></i>
                                        </div>
                                    <?php elseif ($isWfhIn): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-sky-50/70 text-sky-500 rounded-2xl">
                                            <i class="bi bi-house-door-fill text-2xl"></i>
                                        </div>
                                    <?php elseif ($isEntryDinas): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-sky-50/70 text-sky-500 rounded-2xl">
                                            <i class="bi bi-briefcase-fill text-2xl"></i>
                                        </div>
                                    <?php else: ?>
                                        <div class="w-full h-full flex items-center justify-center bg-slate-50 text-slate-300 rounded-2xl">
                                            <i class="bi bi-person text-2xl"></i>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="col-span-3">
                                <div class="mb-2">
                                    <?php if ($isManualIn): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-shield-check text-amber-500 mr-1"></i>Input Manual Admin
                                        </div>
                                        <?php if (!empty($attendance->keterangan) && strtolower(trim($attendance->keterangan)) !== 'absen manual oleh admin'): ?>
                                            <div class="attendance-meta text-slate-500">
                                                <i class="bi bi-chat-left-text text-[10px]"></i>
                                                <span class="truncate italic">{{ $attendance->keterangan }}</span>
                                            </div>
                                        <?php endif; ?>
                                    <?php elseif ($isQrIn): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-qr-code text-indigo-500 mr-1"></i>Scan QR Kiosk
                                        </div>
                                        <div class="attendance-meta text-slate-500">
                                            <i class="bi bi-display text-[10px]"></i>
                                            <span>{{ $attendance->nama_lokasi_masuk ?? 'Kiosk Scanner' }}</span>
                                        </div>
                                    <?php elseif ($isWfhIn): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-house-door text-sky-500 mr-1"></i>Work From Home
                                        </div>
                                    <?php elseif ($isEntryDinas): ?>
                                        <div class="attendance-label">Titik Lokasi Tugas Dinas</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-sky-600 mr-1"></i>{{ $attendance->nama_lokasi_masuk ?? 'Lokasi Luar Sekolah' }}</div>
                                    <?php else: ?>
                                        <div class="attendance-label">Titik Lokasi</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-red-600 mr-1"></i>{{ $attendance->nama_lokasi_masuk ?? '-' }}</div>
                                        <div class="attendance-meta">
                                            <i class="bi bi-radar"></i>
                                            <span>Akurasi {{ isset($attendance->jarak_masuk) ? round($attendance->jarak_masuk) . 'm' : '-' }}</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="flex flex-wrap gap-1 pt-1">
                                    <?php if ($isEntryDinas): ?>
                                        <span class="chip chip-primary" style="background:#e0f2fe; color:#0369a1;"><i class="bi bi-briefcase-fill mr-1"></i>Tugas Luar</span>
                                        <?php if ($attendance->status_masuk === 'DINAS_PENDING'): ?>
                                            <span class="chip chip-warning"><i class="bi bi-hourglass-split mr-1"></i>Menunggu Approval</span>
                                        <?php else: ?>
                                            <span class="chip chip-success"><i class="bi bi-check-circle-fill mr-1"></i>Disetujui</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?php if (($attendance->status_masuk ?? '') === 'LATE'): ?>
                                            <span class="chip chip-danger"><i class="bi bi-exclamation-triangle-fill"></i>Telat {{ $attendance->telat_menit ?? 0 }}m</span>
                                        <?php elseif (isset($attendance->datang_awal_menit) && $attendance->datang_awal_menit > 0): ?>
                                            <span class="chip chip-success"><i class="bi bi-arrow-up-right"></i>Hadir Awal {{ $attendance->datang_awal_menit }}m</span>
                                        <?php else: ?>
                                            <span class="chip chip-solid"><i class="bi bi-check-circle-fill"></i>Tepat Waktu</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Exit Section -->
                    <?php if ($attendance && $attendance->jam_pulang): ?>
                    <?php
                    // $devIn/$ketIn didefinisikan di blok Entry Section, yang
                    // hanya jalan bila jam_masuk terisi. Baris approve dinas
                    // bisa punya jam_pulang tanpa jam_masuk, jadi di sini
                    // dihitung ulang dengan default kosong agar tidak
                    // triggering "Undefined variable".
                    $devOut  = isset($devIn) ? $devIn : strtolower((string) ($attendance->device_info ?? ''));
                    $ketOut  = isset($ketIn) ? $ketIn : strtolower((string) ($attendance->keterangan ?? ''));

                    $fotoOut  = $attendance->foto_pulang ?? null;
                    if ($fotoOut && strpos($fotoOut, 'uploads/') === false) $fotoOut = 'uploads/absen/' . $fotoOut;
                    $hasFotoOut = !empty($fotoOut) && file_exists(public_path() . '/' . $fotoOut);

                    $isExitDinas = ($isDinas || strpos($attendance->status_pulang ?? '', 'DINAS') !== false);
                    $isManualOut = (strpos($devOut, 'manual') !== false || strpos($ketOut, 'manual') !== false || strpos($ketOut, 'admin') !== false || (!empty($attendance->approved_by) && !$hasFotoOut));
                    $isQrOut     = !$isManualOut && (strpos($devOut, 'kiosk') !== false || strpos($devOut, 'qr') !== false || strpos($ketOut, 'kiosk') !== false || strpos($ketOut, 'qr') !== false);

                    $exitAccent = '#ef4444';
                    $exitTitle  = $isExitDinas ? 'Absen Pulang (Dinas Luar)' : 'Absen Pulang';
                    $exitIcon   = $isExitDinas ? 'bi-briefcase-fill' : 'bi-box-arrow-right';
                    ?>
                    <div class="attendance-card mb-3" style="--accent: {{ $exitAccent }};">
                        <div class="attendance-card-head">
                            <div class="attendance-card-icon">
                                <i class="bi {{ $exitIcon }}"></i>
                            </div>
                            <div class="grow">
                                <div class="attendance-card-title">{{ $exitTitle }}</div>
                                <div class="attendance-card-subtitle">{{ \App\Support\Attendance\IndonesianDate::buatTanggal(date('l, d F Y', strtotime($attendance->tgl))) }}</div>
                            </div>
                            <div class="attendance-time">
                                <?php $tsPulangAman = (!empty($attendance->jam_pulang) && !str_starts_with((string) $attendance->jam_pulang, '0000-00-00')) ? strtotime((string) $attendance->jam_pulang) : 0; ?>
<div class="attendance-time-main">{{ ($tsPulangAman > 0 && date('Y', $tsPulangAman) !== '1970') ? date('H:i', $tsPulangAman) : '--:--' }}</div>
                                <div class="attendance-time-sub">WITA</div>
                            </div>
                        </div>

                        <div class="grid grid-cols-4 gap-3">
                            <div>
                                <div class="attendance-photo">
                                    <?php if ($hasFotoOut): ?>
                                        <img src="{{ url($fotoOut) }}?v={{ filemtime(public_path() . '/' . $fotoOut) }}" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <?php elseif ($isManualOut): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-amber-50/70 text-amber-500 rounded-2xl">
                                            <i class="bi bi-person-gear text-2xl"></i>
                                        </div>
                                    <?php elseif ($isQrOut): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-indigo-50/70 text-indigo-500 rounded-2xl">
                                            <i class="bi bi-qr-code-scan text-2xl"></i>
                                        </div>
                                    <?php elseif ($isExitDinas): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-sky-50/70 text-sky-500 rounded-2xl">
                                            <i class="bi bi-briefcase-fill text-2xl"></i>
                                        </div>
                                    <?php else: ?>
                                        <div class="w-full h-full flex items-center justify-center bg-slate-50 text-slate-300 rounded-2xl">
                                            <i class="bi bi-person text-2xl"></i>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="col-span-3">
                                <div class="mb-2">
                                    <?php if ($isManualOut): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-shield-check text-amber-500 mr-1"></i>Input Manual Admin
                                        </div>
                                    <?php elseif ($isQrOut): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-qr-code text-indigo-500 mr-1"></i>Scan QR Kiosk
                                        </div>
                                        <div class="attendance-meta text-slate-500">
                                            <i class="bi bi-display text-[10px]"></i>
                                            <span>{{ $attendance->nama_lokasi_pulang ?? 'Kiosk Scanner' }}</span>
                                        </div>
                                    <?php elseif ($isExitDinas): ?>
                                        <div class="attendance-label">Lokasi Kepulangan Dinas</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-sky-600 mr-1"></i>{{ $attendance->nama_lokasi_pulang ?? 'Lokasi Luar Sekolah' }}</div>
                                    <?php else: ?>
                                        <div class="attendance-label">Lokasi Kepulangan</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-red-600 mr-1"></i>{{ $attendance->nama_lokasi_pulang ?? '-' }}</div>
                                        <div class="attendance-meta">
                                            <i class="bi bi-radar"></i>
                                            <span>Jarak {{ isset($attendance->jarak_pulang) ? round($attendance->jarak_pulang) . 'm' : '-' }}</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="flex flex-wrap gap-1 pt-1">
                                    <?php if (isset($attendance->pulang_akhir_menit) && $attendance->pulang_akhir_menit > 0): ?>
                                        <?php
                                        $lMenit = (int) $attendance->pulang_akhir_menit;
                                        $lJam = floor($lMenit / 60);
                                        $lSisa = $lMenit % 60;
                                        $lText = $lJam > 0 ? ($lSisa > 0 ? "{$lJam}j {$lSisa}m" : "{$lJam} Jam") : "{$lMenit}m";
                                        ?>
                                        <span class="chip chip-primary"><i class="bi bi-clock-history"></i>Lembur {{ $lText }}</span>
                                    <?php endif; ?>
                                    <?php if (($attendance->status_pulang ?? '') === 'EARLY'): ?>
                                        <?php
                                        $jadwalPulang = $attendance->jadwal_pulang ?? ($setting->jam_pulang ?? ($setting->jadwal_pulang ?? '15:00:00'));
                                        $pulangAwalMenit = 0;
                                        $tglPulang = $attendance->tgl ?? date('Y-m-d');
                                        $tsAktual = !empty($attendance->jam_pulang) ? strtotime($tglPulang . ' ' . $attendance->jam_pulang) : false;
                                        $tsJadwal = !empty($jadwalPulang) ? strtotime($tglPulang . ' ' . $jadwalPulang) : false;
                                        if ($tsAktual !== false && $tsJadwal !== false) {
                                             $pulangAwalMenit = (int) (($tsJadwal - $tsAktual) / 60);
                                        }
                                        ?>
                                        <span class="chip chip-warning"><i class="bi bi-exclamation-circle-fill"></i>Pulang Awal {{ $pulangAwalMenit }}m</span>
                                    <?php elseif (($attendance->status_pulang ?? '') === 'ONTIME' || $isExitDinas): ?>
                                        <span class="chip chip-success"><i class="bi bi-check-circle-fill"></i>Tepat Waktu</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                <?php else: ?>
                    <div class="empty-state">
                        <i class="bi bi-calendar-x"></i>
                        <h6>Belum ada aktivitas</h6>
                        <p class="text-sm text-slate-400">Selamat berjuang untuk hari ini!</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Absen via QR Section (event QR hari ini) -->
            <div id="qr-event-card" class="m3-card m3-card-elevated mt-3 mx-0" x-show="qrEvents.length > 0" x-cloak>
                <div class="flex items-center justify-between mb-2">
                    <h6 class="font-bold mb-0 text-slate-800" style="font-size: 14px; letter-spacing: -0.2px;">
                        <i class="bi bi-qr-code-scan mr-2 text-brand-600"></i>Absen via QR
                    </h6>
                    <span class="{{ $badgeDasar }} bg-brand-600/[0.08] text-brand-600" style="font-size: 10px; font-weight: 600;">Hari ini</span>
                </div>
                <p class="text-slate-400 mb-2" style="font-size: 11px;">Ketuk acara untuk absen — tercatat sebagai absen masuk harian bila dalam jam &amp; area.</p>
                <div id="qr-event-list" class="space-y-2">
                    <template x-for="(ev, idx) in qrEvents" :key="ev.current_token || idx">
                        <a :href="qrEventUrl(ev)" class="flex items-center gap-3 rounded-2xl border border-slate-100 bg-slate-50/60 px-3 py-2.5 no-underline hover:border-blue-200 hover:bg-blue-50/50 transition-colors">
                            <span class="w-10 h-10 rounded-xl bg-blue-600 text-white flex items-center justify-center text-base shrink-0"><i class="bi bi-qr-code-scan"></i></span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-[13px] font-extrabold text-slate-800 truncate" x-text="ev.nama_acara || 'Acara'"></span>
                                <span class="block text-[11px] text-slate-400" x-text="qrEventMeta(ev)"></span>
                            </span>
                            <i class="bi bi-chevron-right text-slate-300"></i>
                        </a>
                    </template>
                </div>
            </div>

            <!-- Aktivitas Rekan Section -->
            <?php if (!empty($others)): ?>
                <div class="m3-card m3-card-elevated mt-3 mx-0">
                    <div class="flex items-center justify-between mb-3">
                        <h6 class="font-bold mb-0 text-slate-800" style="font-size: 14px; letter-spacing: -0.2px;">
                            <i class="bi bi-people-fill mr-2 text-brand-600"></i>Aktivitas Rekan
                        </h6>
                        <span class="{{ $badgeDasar }} bg-brand-600/[0.08] text-brand-600" style="font-size: 10px; font-weight: 600;">Terbaru</span>
                    </div>
                    
                    <div>
                        <?php foreach ($others as $idx => $o): 
                             $oName = !empty($o->nama_guru) ? trim($o->nama_guru) : trim(($o->first_name ?? '') . ' ' . ($o->last_name ?? ''));
                             if ($oName === '') $oName = $o->username ?? 'Guru';
                             
                             $statusMasuk = strtoupper($o->status_masuk ?? '');
                             $statusPulang = strtoupper($o->status_pulang ?? '');
                             $keterangan  = $o->keterangan ?? '';   // alasan dinas
                             $izinAlasan  = $o->izin_alasan ?? '';  // alasan izin/sakit/cuti
                             $izinJenis   = strtoupper($o->izin_jenis ?? '');

                             // Determine effective status label & colour
                             $isDinas  = (strpos($statusMasuk, 'DINAS') !== false);
                             $isWfh    = ($statusMasuk === 'WFH' || ($o->is_wfh ?? 0) == 1);
                             $isIjin   = ($statusMasuk === 'IJIN'  || $izinJenis === 'IJIN');
                             $isSakit  = ($statusMasuk === 'SAKIT' || $izinJenis === 'SAKIT');
                             $isCuti   = ($statusMasuk === 'CUTI'  || $izinJenis === 'CUTI');
                             $isLate   = ($statusMasuk === 'LATE');
                             $isAlpha  = ($statusMasuk === 'ALPHA');
                             $isPulang = (!empty($o->jam_pulang));
                             $rawTime  = $isPulang ? $o->jam_pulang : $o->jam_masuk;
                             $isLeave  = ($isIjin || $isSakit || $isCuti);
                             // Jam korup ('0000-00-00 ...) atau epoch jam 1970
                             // tidak boleh tampil sebagai jam absen sah.
                             $tsAkt = ($rawTime && !str_starts_with((string) $rawTime, '0000-00-00'))
                                 ? strtotime((string) $rawTime) : 0;
                             if ($tsAkt > 0 && date('Y', $tsAkt) !== '1970') {
                                 $actionTime = date('H:i', $tsAkt) . ' WITA';
                             } else {
                                 $actionTime = $isLeave ? 'Disetujui' : ($isAlpha ? '—' : '--:-- WITA');
                             }

                             // Resolve reason text
                             $reasonText = '';
                             if ($isAlpha) {
                                 $reasonText = $keterangan ?: '';
                             } elseif ($isDinas) {
                                 $reasonText = $keterangan ?: '';
                             } elseif ($isLeave) {
                                 $reasonText = $o->izin_keterangan ?? $o->izin_alasan ?? $keterangan ?? '';
                             } elseif ($isWfh) {
                                 $reasonText = $keterangan ?: '';
                             }

                             // Lateness in minutes
                             $telatMnt = $o->telat_menit ?? 0;

                             // Ikon status (lebih hidup dari foto/inisial) — warna mengikuti jenis aktivitas.
                             if ($isDinas)            { $oIcon = ['bi-briefcase-fill', '#fef3c7', '#92400e']; }
                             elseif ($isWfh)          { $oIcon = ['bi-house-fill', '#ede9fe', '#5b21b6']; }
                             elseif ($isIjin)         { $oIcon = ['bi-file-earmark-text-fill', '#fce7f3', '#9d174d']; }
                             elseif ($isSakit)        { $oIcon = ['bi-thermometer-half', '#fee2e2', '#991b1b']; }
                             elseif ($isCuti)         { $oIcon = ['bi-calendar-check-fill', '#e0f2fe', '#075985']; }
                             elseif ($isAlpha)        { $oIcon = ['bi-x-circle-fill', '#fee2e2', '#991b1b']; }
                             elseif ($isLate)         { $oIcon = ['bi-alarm-fill', '#fef3c7', '#b45309']; }
                             elseif ($isPulang)       { $oIcon = ['bi-box-arrow-right', '#e0f2fe', '#0369a1']; }
                             else                     { $oIcon = ['bi-check-lg', '#dcfce7', '#15803d']; }
                        ?>
                        <div class="flex items-start py-2">
                            <div class="relative mr-3 flex-shrink-0">
                                <div class="flex items-center justify-center shadow-sm" style="width:42px;height:42px;border-radius:14px;background:{{ $oIcon[1] }};color:{{ $oIcon[2] }};font-size:19px;"><i class="bi {{ $oIcon[0] }}"></i></div>
                            </div>
                            <div class="grow min-w-0">
                                <div class="flex justify-between items-center mb-1">
                                    <div class="font-bold text-slate-800 truncate pr-2" style="font-size: 13.5px;">{{ $oName }}</div>
                                    <div class="text-slate-400 whitespace-nowrap" style="font-size: 11px; font-weight: 600;">{{ $actionTime }}</div>
                                </div>
                                <div class="flex flex-wrap items-center gap-1">
                                    <?php if ($isDinas): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fef3c7; color: #92400e;">
                                            <i class="bi bi-briefcase-fill mr-1"></i>DINAS
                                        </span>
                                        <?php if ($statusMasuk === 'DINAS_PENDING'): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 600; background: #fff3cd; color: #856404;">Menunggu Persetujuan</span>
                                        <?php elseif ($statusMasuk === 'DINAS_APPROVED'): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 600; background: #d1fae5; color: #065f46;">Disetujui</span>
                                        <?php endif; ?>
                                    <?php elseif ($isWfh): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: var(--accent-100); color: var(--accent-800);">
                                            <i class="bi bi-house-fill mr-1"></i>WFH
                                        </span>
                                        <span class="text-slate-400" style="font-size: 10px;">Dari Rumah</span>
                                    <?php elseif ($isIjin): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fce7f3; color: #9d174d;">
                                            <i class="bi bi-file-earmark-text-fill mr-1"></i>IZIN
                                        </span>
                                    <?php elseif ($isSakit): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fee2e2; color: #991b1b;">
                                            <i class="bi bi-thermometer-half mr-1"></i>SAKIT
                                        </span>
                                    <?php elseif ($isCuti): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #e0f2fe; color: #075985;">
                                            <i class="bi bi-calendar-check-fill mr-1"></i>CUTI
                                        </span>
                                    <?php elseif ($isAlpha): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fee2e2; color: #991b1b;">
                                            <i class="bi bi-x-circle-fill mr-1"></i>Alpha
                                        </span>
                                    <?php else: ?>
                                        <span class="{{ $badgeDasar }} {{ $isPulang ? 'bg-sky-50 text-sky-600' : 'bg-emerald-50 text-emerald-600' }}" style="font-size: 10px; font-weight: 600;">
                                            Absen {{ $isPulang ? 'Pulang' : 'Masuk' }}
                                        </span>
                                        <?php 
                                        $oDev = strtolower((string)($o->device_info ?? ''));
                                        $oKet = strtolower((string)($o->keterangan ?? ''));
                                        if (strpos($oDev, 'manual') !== false || strpos($oKet, 'manual') !== false || strpos($oKet, 'admin') !== false): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 700; background: #fef3c7; color: #92400e;">
                                                <i class="bi bi-person-gear mr-0.5"></i>Manual
                                            </span>
                                        <?php elseif (strpos($oDev, 'kiosk') !== false || strpos($oDev, 'qr') !== false || strpos($oKet, 'kiosk') !== false || strpos($oKet, 'qr') !== false): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 700; background: var(--accent-100); color: var(--accent-800);">
                                                <i class="bi bi-qr-code mr-0.5"></i>QR
                                            </span>
                                        <?php endif; ?>
                                        <span class="text-slate-400" style="font-size: 10px;">•</span>
                                        <span style="font-size: 11px;">
                                            <?php if ($isLate): ?>
                                                <span class="text-amber-500 font-semibold">Terlambat{{ $telatMnt > 0 ? " {$telatMnt}m" : '' }}</span>
                                            <?php else: ?>
                                                <span class="text-slate-400">Tepat Waktu</span>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($reasonText !== ''): ?>
                                    <div class="text-slate-400 mt-1" style="font-size: 10.5px; font-style: italic; line-height: 1.3; word-break: break-word;">
                                        <i class="bi bi-chat-left-quote mr-1" style="font-size: 9px;"></i>{{ $reasonText }}
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($idx < count($others) - 1 && $idx < 4): ?>
                            <hr class="my-1" style="border-top: 1px solid #f1f5f9; opacity: 1;">
                        <?php endif; ?>
                        <?php if ($idx >= 4) break; // Limit to 5 for clean UI ?>
                        <?php endforeach; ?>

                    </div>
                </div>
            <?php endif; ?>

                <!-- Rekan & Ranking in Card style -->
                <?php if (!empty($disciplineRanking)): ?>
                    <div class="m3-card m3-card-elevated mt-4 mx-0">
                        <div class="flex items-center justify-between mb-3">
                            <h6 class="font-bold mb-0 text-slate-800" style="font-size: 14px; letter-spacing: -0.2px;">
                                <i class="bi bi-award-fill mr-2 text-brand-600"></i>Leaderboard Kedisiplinan
                            </h6>
                            <span class="{{ $badgeDasar }} bg-slate-100 text-slate-600" style="font-size: 10px; font-weight: 600;">{{ date('M Y') }}</span>
                        </div>
                        
                        <div>
                            <?php foreach ($disciplineRanking as $idx => $r):
                                 $rName = \App\Services\AvatarService::namaUtama($r);

                                 $rank = $idx + 1;
                                 
                                 // Medals and Rank styling
                                 $rankBadgeBg = '#f1f5f9';
                                 $rankBadgeColor = '#64748b';
                                 $rankBorder = 'border: 1px solid #f1f5f9;';
                                  if ($rank === 1) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #fef3c7 0%, #fde68a 100%)';
                                      $rankBadgeColor = '#b45309';
                                      $rankBorder = 'border: 1px solid #fde68a; background: linear-gradient(90deg, rgba(254, 243, 199, 0.25) 0%, #ffffff 100%);';
                                  } else if ($rank === 2) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #f1f5f9 0%, #e2e8f0 100%)';
                                      $rankBadgeColor = '#475569';
                                      $rankBorder = 'border: 1px solid #e2e8f0; background: linear-gradient(90deg, rgba(241, 245, 249, 0.35) 0%, #ffffff 100%);';
                                  } else if ($rank === 3) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #ffedd5 0%, #fed7aa 100%)';
                                      $rankBadgeColor = '#c2410c';
                                      $rankBorder = 'border: 1px solid #fed7aa; background: linear-gradient(90deg, rgba(255, 237, 213, 0.35) 0%, #ffffff 100%);';
                                  }
                            ?>
                            <div class="flex items-center py-2 px-2 rounded-xl mb-2" style="{{ $rankBorder }}">
                                <div class="relative mr-3 shrink-0">
                                    <img src="{{ $r->avatar }}" alt="{{ $rName }}" class="foto-orang shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <div class="absolute bottom-0 end-0 rounded-full shadow-sm flex items-center justify-center" style="width: 20px; height: 20px; margin-bottom: -4px; margin-right: -4px; background: {{ $rankBadgeBg }}; color: {{ $rankBadgeColor }}; font-weight: 800; font-size: 10px; border: 1.5px solid #fff;">
                                        {{ $rank }}
                                    </div>
                                </div>
                                <div class="grow min-w-0">
                                    <div class="flex justify-between items-start">
                                        <div class="min-w-0 pr-2">
                                            <div class="font-bold text-slate-800 truncate" style="font-size: 13.5px;">{{ $rName }}</div>
                                            <div class="flex items-center text-slate-400 mt-1" style="font-size: 11px;">
                                                <i class="bi bi-patch-check-fill text-emerald-600 mr-1"></i>
                                                <span>{{ $r->ontime }} Hari Tepat Waktu</span>
                                            </div>
                                        </div>
                                        <div class="text-right whitespace-nowrap shrink-0 pl-1">
                                            <div class="font-bold text-brand-600" style="font-size: 15px; letter-spacing: -0.3px;">{{ number_format($r->score, 1) }}</div>
                                            <div class="text-slate-400" style="font-size: 10px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase;">Skor</div>
                                            <?php if (($r->total_denda ?? 0) > 0): ?>
                                                <button type="button" class="score-denda" onclick="window.showDendaDetail({{ (int)($r->user_id ?? 0) }}, '{{ date('Y-m') }}')">Rp{{ number_format($r->total_denda, 0, ',', '.') }}</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php if ($idx < count($disciplineRanking) - 1): ?>
                                <hr class="my-1" style="border-top: 1px dashed #e2e8f0; opacity: 1;">
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        
                        <div class="mt-3 pt-2 border-t text-center" style="border-color: #f1f5f9 !important;">
                            <button class="{{ $btnSm }} bg-slate-50 text-slate-700 border-slate-200" onclick="showTab('ranking')">
                                <span>Lihat Selengkapnya</span>
                                <i class="bi bi-chevron-right" style="font-size: 11px;"></i>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Guru Perlu Perhatian / Perlu Pendampingan -->
                <?php if (!empty($lazyRanking)): ?>
                    <div class="m3-card m3-card-elevated mt-3 mx-0" style="border-color: #fee2e2; box-shadow: 0 4px 16px rgba(239, 68, 68, 0.05);">
                        <div class="flex items-center justify-between mb-3">
                            <div>
                                <h6 class="font-bold mb-0 text-red-600" style="font-size: 14px; letter-spacing: -0.2px;">
                                    <i class="bi bi-exclamation-octagon-fill mr-2 text-red-600"></i>Perlu Perhatian!
                                </h6>
                                <div class="text-slate-400" style="font-size: 10.5px; margin-top: 2px;">Mari saling memotivasi untuk meningkatkan kedisiplinan</div>
                            </div>
                        </div>
                        
                        <div>
                            <?php foreach ($lazyRanking as $idx => $r):
                                 $rName = \App\Services\AvatarService::namaUtama($r);

                                 $rank = $idx + 1;
                                 
                                  // Rank styling with warning/danger gradients
                                  if ($rank === 1) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #fee2e2 0%, #fca5a5 100%)';
                                      $rankBadgeColor = '#991b1b';
                                      $rankBorder = 'background: linear-gradient(90deg, rgba(254, 202, 202, 0.25) 0%, #ffffff 100%); border: 1px solid #fee2e2;';
                                  } else if ($rank === 2) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #ffedd5 0%, #fed7aa 100%)';
                                      $rankBadgeColor = '#c2410c';
                                      $rankBorder = 'background: linear-gradient(90deg, rgba(255, 237, 213, 0.25) 0%, #ffffff 100%); border: 1px solid #ffedd5;';
                                  } else {
                                      $rankBadgeBg = 'linear-gradient(135deg, #fef3c7 0%, #fde68a 100%)';
                                      $rankBadgeColor = '#b45309';
                                      $rankBorder = 'background: linear-gradient(90deg, rgba(254, 243, 199, 0.25) 0%, #ffffff 100%); border: 1px solid #fef3c7;';
                                  }
                            ?>
                            <div class="flex items-center py-2 px-2 rounded-xl mb-2" style="{{ $rankBorder }}">
                                <div class="relative mr-3 shrink-0">
                                    <img src="{{ $r->avatar }}" alt="{{ $rName }}" class="foto-orang shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <div class="absolute bottom-0 end-0 rounded-full shadow-sm flex items-center justify-center" style="width: 20px; height: 20px; margin-bottom: -4px; margin-right: -4px; background: {{ $rankBadgeBg }}; color: {{ $rankBadgeColor }}; font-weight: 800; font-size: 10px; border: 1.5px solid #fff;">
                                        {{ $rank }}
                                    </div>
                                </div>
                                <div class="grow min-w-0">
                                    <div class="flex justify-between items-start">
                                        <div class="min-w-0 pr-2">
                                            <div class="font-bold text-slate-800 truncate" style="font-size: 13.5px;">{{ $rName }}</div>
                                            <div class="flex flex-wrap items-center text-slate-400 mt-1 gap-1" style="font-size: 11px;">
                                                <?php if (($r->alpha ?? 0) > 0): ?>
                                                    <span class="text-red-600 font-semibold">
                                                        <i class="bi bi-x-circle-fill mr-1"></i>{{ $r->alpha }}x Alpha
                                                    </span>
                                                    <?php if (($r->late ?? 0) > 0): ?>
                                                        <span class="text-slate-400">•</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if (($r->late ?? 0) > 0): ?>
                                                    <span class="text-amber-600 font-semibold">
                                                        <i class="bi bi-alarm-fill mr-1"></i>{{ $r->late }}x Telat ({{ $r->total_telat_menit ?? 0 }}m)
                                                    </span>
                                                <?php endif; ?>
                                                <?php if (($r->alpha ?? 0) === 0 && ($r->late ?? 0) === 0): ?>
                                                    <span class="text-slate-400">-</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="text-right whitespace-nowrap shrink-0 pl-1">
                                            <div class="font-bold text-red-600" style="font-size: 15px; letter-spacing: -0.3px;">{{ number_format($r->score, 1) }}</div>
                                            <div class="text-slate-400" style="font-size: 10px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase;">Skor</div>
                                            <?php if (($r->total_denda ?? 0) > 0): ?>
                                                <button type="button" class="score-denda" onclick="window.showDendaDetail({{ (int)($r->user_id ?? 0) }}, '{{ date('Y-m') }}')">Rp{{ number_format($r->total_denda, 0, ',', '.') }}</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php if ($idx < count($lazyRanking) - 1): ?>
                                <hr class="my-1" style="border-top: 1px dashed #fecaca; opacity: 1;">
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

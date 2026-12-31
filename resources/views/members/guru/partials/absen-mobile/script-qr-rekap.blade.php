<script>
    // Digital Teacher QR Modal handlers
    let teacherQrGenerated = false;
    window.openTeacherQrModal = function() {
        const modal = document.getElementById('teacher-qr-modal');
        const card  = document.getElementById('teacher-qr-card');
        if (!modal) {
            console.error('Modal teacher-qr-modal not found');
            return;
        }
        modal.style.display = 'flex';
        requestAnimationFrame(() => {
            modal.style.opacity = '1';
            if (card) card.style.transform = 'translateY(0)';
        });

        if (!teacherQrGenerated) {
            const qrEl = document.getElementById('modalTeacherQr');
            const qrText = {!! \Illuminate\Support\Js::from((string) ($qrTeacherVal ?? '')) !!};
            if (qrEl) {
                if (window.QRCode) {
                    try {
                        qrEl.innerHTML = '';
                        new QRCode(qrEl, {
                            text: qrText,
                            width: 180,
                            height: 180,
                            colorDark: "#1e1b4b",
                            colorLight: "#ffffff",
                            correctLevel: QRCode.CorrectLevel.M
                        });
                        teacherQrGenerated = true;
                    } catch (e) {
                        console.error('Error generating teacher QR with QRCode.js:', e);
                        renderQrFallback(qrEl, qrText);
                    }
                } else {
                    renderQrFallback(qrEl, qrText);
                }
            }
        }
    };

    function renderQrFallback(el, text) {
        if (!el) return;
        el.innerHTML = '';
        const fallback = document.createElement('div');
        fallback.className = 'flex h-[180px] w-[180px] items-center justify-center rounded-lg bg-slate-50 p-3 text-center font-mono text-[11px] break-all text-slate-600';
        fallback.textContent = text;
        el.appendChild(fallback);
        teacherQrGenerated = true;
    }

    window.closeTeacherQrModal = function() {
        const modal = document.getElementById('teacher-qr-modal');
        const card  = document.getElementById('teacher-qr-card');
        if (!modal) return;
        modal.style.opacity = '0';
        if (card) card.style.transform = 'translateY(24px)';
        setTimeout(() => { modal.style.display = 'none'; }, 300);
    };

    // ── Modal Unduh Rekap Bulanan (PDF) ─────────────────────────
    (function () {
        const URL_SISWA = {!! \Illuminate\Support\Js::from(url('guru/presensi-siswa/rekap/pdf')) !!};
        const URL_GURU  = {!! \Illuminate\Support\Js::from(url('presensi/rekap-guru/pdf')) !!};
        const URL_KELAS = {!! \Illuminate\Support\Js::from(url('guru/presensi-siswa/rekap/kelas')) !!};
        let kelasLoaded = false;

        function parseMonth() {
            const v = document.getElementById('rekapMonth')?.value || '';
            const m = v.match(/^(\d{4})-(\d{2})$/);
            return m ? { bulan: m[2], tahun: m[1] } : { bulan: '{{ date('m') }}', tahun: '{{ date('Y') }}' };
        }

        function refreshRekapLinks() {
            const { bulan, tahun } = parseMonth();
            const kelas = document.getElementById('rekapKelas')?.value || '';
            const q = `?bulan=${encodeURIComponent(bulan)}&tahun=${encodeURIComponent(tahun)}`;
            const siswa = document.getElementById('btnRekapSiswa');
            const guru  = document.getElementById('btnRekapGuru');
            if (siswa) siswa.href = URL_SISWA + q + (kelas ? '&id_kelas=' + encodeURIComponent(kelas) : '') + '&download=1';
            if (guru)  guru.href  = URL_GURU + q + '&download=1';
        }

        function loadKelas() {
            if (kelasLoaded) return;
            kelasLoaded = true;
            fetch(URL_KELAS, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then((r) => r.json())
                .then((d) => {
                    const sel = document.getElementById('rekapKelas');
                    if (!sel || !d || !d.status || !Array.isArray(d.kelas)) return;
                    d.kelas.forEach((k) => {
                        const opt = document.createElement('option');
                        opt.value = k.id;
                        opt.textContent = k.nama + (k.jumlah ? ' (' + k.jumlah + ' siswa)' : '');
                        sel.appendChild(opt);
                    });
                    if (d.kelas.length === 1) sel.value = String(d.kelas[0].id);
                    refreshRekapLinks();
                })
                .catch(() => { kelasLoaded = false; });
        }

        window.openRekapModal = function () {
            const modal = document.getElementById('rekap-modal');
            const card  = document.getElementById('rekap-modal-card');
            if (!modal) return;
            modal.style.display = 'flex';
            requestAnimationFrame(() => {
                modal.style.opacity = '1';
                if (card) card.style.transform = 'translateY(0)';
            });
            loadKelas();
            refreshRekapLinks();
        };

        window.closeRekapModal = function () {
            const modal = document.getElementById('rekap-modal');
            const card  = document.getElementById('rekap-modal-card');
            if (!modal) return;
            modal.style.opacity = '0';
            if (card) card.style.transform = 'translateY(24px)';
            setTimeout(() => { modal.style.display = 'none'; }, 300);
        };

        document.getElementById('rekapMonth')?.addEventListener('change', refreshRekapLinks);
        document.getElementById('rekapKelas')?.addEventListener('change', refreshRekapLinks);
    })();

    // ── Unduh kartu presensi sebagai gambar (PNG/JPG) ───────────
    // Kartu digambar ulang di <canvas> (bukan screenshot DOM) supaya hasil
    //Always tajam di layar retina dan tidak bergantung html2canvas/CDN.
    window.TEACHER_CARD = {!! \Illuminate\Support\Js::from([
        'nama'  => trim((string) ($fullName ?? ($user->nama_guru ?? 'Guru'))),
        'nip'   => (string) $qrTeacherVal,
        'jabatan' => (string) (!empty($user->tgs_tambahan) ? $user->tgs_tambahan : (!empty($user->jenis_ptk) ? $user->jenis_ptk : 'Guru / GTK')),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!};

    function tcRoundRect(ctx, x, y, w, h, r) {
        if (typeof ctx.roundRect === 'function') { ctx.beginPath(); ctx.roundRect(x, y, w, h, r); return; }
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
    }

    // Pecah teks jadi baris-baris yang muat dalam maxWidth.
    function tcWrap(ctx, text, maxWidth) {
        const words = String(text).split(/\s+/);
        const lines = [];
        let line = '';
        words.forEach(function (w) {
            const test = line ? line + ' ' + w : w;
            if (ctx.measureText(test).width > maxWidth && line) { lines.push(line); line = w; }
            else { line = test; }
        });
        if (line) lines.push(line);
        return lines;
    }

    function tcFail(msg) {
        if (window.Swal) { Swal.fire({ icon: 'error', title: 'Gagal mengunduh', text: msg, confirmButtonColor: '#e11d48' }); }
        else { alert(msg); }
    }

    // Ambil QR yang sudah dirender menjadi data-URL (canvas / img / svg).
    function tcQrDataUrl() {
        const host = document.getElementById('modalTeacherQr');
        if (!host) return '';
        const cv = host.querySelector('canvas');
        if (cv) { try { return cv.toDataURL('image/png'); } catch (e) { /* tainted canvas */ } }
        const img = host.querySelector('img');
        if (img && img.src) return img.src;
        const svg = host.querySelector('svg');
        if (svg) {
            try {
                const xml = new XMLSerializer().serializeToString(svg);
                return 'data:image/svg+xml;base64,' + btoa(unescape(encodeURIComponent(xml)));
            } catch (e) { /* abaikan */ }
        }
        return '';
    }

    window.downloadTeacherCard = function (format) {
        // Default JPG: format yang dipakai tombol "Download Kartu".
        const isJpg = (format === undefined || format === null || format === '' || format === 'jpg' || format === 'jpeg');
        const meta = window.TEACHER_CARD || {};
        const qrSrc = tcQrDataUrl();

        if (!qrSrc) {
            tcFail('QR Code belum siap. Tutup kartu ini, lalu buka kembali.');
            return;
        }

        const W = 400, H = 566, S = 2;              // S = skala untuk layar retina
        const canvas = document.createElement('canvas');
        canvas.width = W * S; canvas.height = H * S;
        const ctx = canvas.getContext('2d');
        ctx.scale(S, S);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';

        const qrImg = new Image();
        qrImg.onload = function () { tcPaint(qrImg, isJpg); };
        qrImg.onerror = function () { tcFail('Gagal memuat gambar QR Code.'); };
        qrImg.crossOrigin = 'anonymous';
        if (qrSrc.indexOf('data:') === 0) { qrImg.src = qrSrc; }
        else { tcFail('QR Code belum siap. Tutup kartu ini, lalu buka kembali.'); }

        function tcPaint(qrImg, isJpg) {
            // Latar kartu
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, W, H);
            ctx.strokeStyle = '#f1f5f9'; ctx.lineWidth = 1;
            tcRoundRect(ctx, 0.5, 0.5, W - 1, H - 1, 28); ctx.stroke();

            // Badge
            ctx.font = '700 11px system-ui, -apple-system, "Segoe UI", sans-serif';
            const badgeTxt = 'Kartu Presensi Digital GTK';
            const badgeW = ctx.measureText(badgeTxt).width + 26;
            ctx.fillStyle = '#f5f3ff';
            tcRoundRect(ctx, (W - badgeW) / 2, 26, badgeW, 24, 12); ctx.fill();
            ctx.fillStyle = '#6d28d9';
            ctx.fillText(badgeTxt, W / 2, 38.5);

            // Nama (boleh dua baris)
            ctx.fillStyle = '#0f172a';
            ctx.font = '800 17px system-ui, -apple-system, "Segoe UI", sans-serif';
            const nameLines = tcWrap(ctx, meta.nama || 'Guru', W - 48).slice(0, 2);
            nameLines.forEach(function (l, i) { ctx.fillText(l, W / 2, 82 + i * 22); });
            const afterName = 82 + nameLines.length * 22;

            // NIP
            ctx.fillStyle = '#64748b';
            ctx.font = '12px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
            ctx.fillText('NIP: ' + (meta.nip || '-'), W / 2, afterName + 6);

            // Chip jabatan
            const job = meta.jabatan || 'Guru / GTK';
            ctx.font = '700 10px system-ui, -apple-system, "Segoe UI", sans-serif';
            const jobW = ctx.measureText(job).width + 20;
            ctx.fillStyle = '#ede9fe';
            tcRoundRect(ctx, (W - jobW) / 2, afterName + 20, jobW, 20, 10); ctx.fill();
            ctx.fillStyle = '#5b21b6';
            ctx.fillText(job, W / 2, afterName + 30.5);

            // Panel QR
            const panelY = afterName + 52, panelH = H - panelY - 20;
            ctx.fillStyle = '#f8fafc'; ctx.strokeStyle = '#e2e8f0'; ctx.lineWidth = 1;
            tcRoundRect(ctx, 24, panelY, W - 48, panelH, 20); ctx.fill(); ctx.stroke();

            // Kotak putih QR
            const qrSize = 200, qrX = (W - qrSize) / 2, qrY = panelY + 14;
            ctx.fillStyle = '#ffffff'; ctx.strokeStyle = '#e2e8f0';
            tcRoundRect(ctx, qrX, qrY, qrSize, qrSize, 12); ctx.fill(); ctx.stroke();
            ctx.drawImage(qrImg, qrX + 10, qrY + 10, qrSize - 20, qrSize - 20);

            // Kode & petunjuk
            ctx.fillStyle = '#1e293b';
            ctx.font = '800 12px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
            ctx.fillText(meta.nip || '-', W / 2, qrY + qrSize + 20);

            ctx.fillStyle = '#7c3aed';
            ctx.font = '600 10px system-ui, -apple-system, "Segoe UI", sans-serif';
            const hint = 'Arahkan QR Code ini ke kamera Kiosk Scanner untuk absensi masuk & pulang';
            tcWrap(ctx, hint, W - 76).slice(0, 3).forEach(function (l, i) {
                ctx.fillText(l, W / 2, qrY + qrSize + 40 + i * 13);
            });

            // Unduh
            const slug = String(meta.nip || 'guru').replace(/[^0-9A-Za-z_-]/g, '');
            const filename = 'Kartu-Presensi-' + (slug || 'GTK') + (isJpg ? '.jpg' : '.png');
            const mime = isJpg ? 'image/jpeg' : 'image/png';

            canvas.toBlob(function (blob) {
                if (!blob) { tcFail('Browser tidak dapat membuat file gambar.'); return; }
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url; a.download = filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
            }, mime, isJpg ? 0.92 : undefined);
        }
    };

    document.addEventListener('click', function(e) {
        const trigger = e.target.closest('#btn-teacher-qr');
        if (trigger) {
            e.preventDefault();
            window.openTeacherQrModal();
        }
    });

    document.addEventListener('DOMContentLoaded', function() {
        const modal = document.getElementById('teacher-qr-modal');
        if (modal) {
            modal.addEventListener('click', function(e) {
                if (e.target === modal) window.closeTeacherQrModal();
            });
        }
    });
</script>

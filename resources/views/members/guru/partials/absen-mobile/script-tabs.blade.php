<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('presensiPage', (config) => ({
        tab: 'home',
        menuOpen: false,
        clock: config.clock,
        dateLabel: '',
        qrEvents: [],
        ranking: [],
        rankingState: 'loading',
        detail: {
            user_id: 0,
            nama: '---',
            username: '',
            avatar: '',
            score: '0.0',
            hadir: 0,
            hadirReguler: 0,
            hadirDinas: 0,
            ontime: 0,
            late: 0,
            menit: 0,
            awal: 0,
            akhir: 0
        },
        denda: {
            bulanIni: '0',
            total: '0',
            dibayar: '0',
            cash: '0',
            poin: '0',
            saldo: '0',
            saldoRaw: 0,
            sisa: '0'
        },
        ptrStartY: null,
        clockTimer: null,

        init() {
            this.tickClock();
            this.clockTimer = setInterval(() => this.tickClock(), 1000);
            this.loadQrEvents();
        },

        destroy() {
            if (this.clockTimer) clearInterval(this.clockTimer);
        },

        get baseUrl() {
            return (config.baseUrl || '').replace(/\/+$/, '');
        },

        get jsonHeaders() {
            return { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        },

        formatAngka(value) {
            return parseInt(value || 0, 10).toLocaleString('id-ID');
        },

        tickClock() {
            if (typeof witaNow !== 'function') {
                return;
            }

            const now = witaNow();

            this.clock = now.toLocaleTimeString('id-ID', { hour12: false });
            this.dateLabel = now.toLocaleDateString('id-ID', {
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric'
            });
        },

        toggleMenu() {
            this.menuOpen = !this.menuOpen;
        },

        openTab(tab) {
            const target = (tab === 'home' || tab === 'timeline') ? 'home' : tab;
            const baruDibuka = this.tab !== target;

            this.menuOpen = false;
            this.tab = target;

            if (baruDibuka) {
                if (typeof AbsensiApp !== 'undefined') {
                    if (target === 'history') AbsensiApp.loadHistory();
                    if (target === 'koreksi') AbsensiApp.loadKoreksiData();
                }

                if (target === 'ranking') {
                    this.loadRanking();
                }
            }

            this.syncNav(target);

            if (baruDibuka && target !== 'home') {
                this.$nextTick(() => {
                    const pane = document.getElementById('content-' + target);
                    if (pane) pane.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            } else if (baruDibuka || target === 'home') {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        },

        syncNav(tab) {
            document.querySelectorAll('.nav-item').forEach((el) => el.classList.remove('active'));

            if (tab === 'home' || tab === 'timeline') {
                const firstNav = document.querySelector('.bottom-nav .nav-item');
                if (firstNav) firstNav.classList.add('active');
            } else {
                const navMatch = document.querySelector(`.bottom-nav .nav-item[data-tab="${tab}"]`);
                const navAbsen = document.getElementById('nav-btn-absen');

                if (navMatch) {
                    navMatch.classList.add('active');
                } else if (navAbsen) {
                    navAbsen.classList.add('active');
                }
            }
        },

        ptrStart(event) {
            this.ptrStartY = window.scrollY === 0 ? event.touches[0].pageY : null;
        },

        ptrEnd(event) {
            const startY = this.ptrStartY;
            this.ptrStartY = null;

            if (startY === null || window.scrollY !== 0) {
                return;
            }

            const faceModal = document.getElementById('facescan-modal');
            const modalOpen = faceModal ? !faceModal.classList.contains('hidden') : false;

            if (event.changedTouches[0].pageY > startY + 100 && !modalOpen) {
                if (typeof haptic === 'function') haptic();
                location.reload();
            }
        },

        qrEventUrl(ev) {
            return this.baseUrl + '/qr/' + encodeURIComponent(ev.current_token || '');
        },

        qrEventMeta(ev) {
            const jam = (ev.jam_mulai || '').slice(0, 5) + '–' + (ev.jam_selesai || '').slice(0, 5);
            const lok = ev.lokasi ? ' · ' + ev.lokasi : '';

            return jam + lok + ' · Masuk / Pulang';
        },

        async loadQrEvents() {
            try {
                const response = await fetch(this.baseUrl + '/presensi/qr-events', { headers: this.jsonHeaders });

                if (!response.ok) {
                    return;
                }

                const res = await response.json();

                if (res && res.status && Array.isArray(res.data)) {
                    this.qrEvents = res.data;
                }
            } catch (e) {}
        },

        rankRing(idx) {
            if (idx === 0) return 'ring-2 ring-amber-400';
            if (idx === 1) return 'ring-2 ring-slate-300';
            if (idx === 2) return 'ring-2 ring-orange-400';

            return '';
        },

        async loadRanking() {
            this.rankingState = 'loading';

            try {
                const response = await fetch(this.baseUrl + '/presensi/ranking', { headers: this.jsonHeaders });

                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }

                const res = await response.json();

                if (!res || !res.status || !Array.isArray(res.data)) {
                    throw new Error('Respons tidak valid');
                }

                this.ranking = res.data;
                this.rankingState = res.data.length ? 'ready' : 'empty';
            } catch (e) {
                this.rankingState = 'error';
            }
        },

        showRankingDetail(idx) {
            const r = this.ranking[idx];
            if (!r) return;

            const totalHadir = parseInt(r.total_hadir || 0, 10);
            const hadirDinas = parseInt(r.hadir_dinas || 0, 10);
            const hadirReguler = (r.hadir_reguler !== undefined)
                ? parseInt(r.hadir_reguler || 0, 10)
                : Math.max(0, totalHadir - hadirDinas);

            const totalYtd = parseInt(r.total_denda_ytd !== undefined ? r.total_denda_ytd : 0, 10);
            const dibayar = parseInt(r.total_dibayar_ytd !== undefined ? r.total_dibayar_ytd : 0, 10);
            const cash = parseInt(r.dibayar_cash_ytd !== undefined ? r.dibayar_cash_ytd : 0, 10);
            const poin = parseInt(r.dibayar_poin_ytd !== undefined ? r.dibayar_poin_ytd : 0, 10);
            const saldo = parseInt(r.dibayar_saldo_ytd !== undefined ? r.dibayar_saldo_ytd : 0, 10);
            const sisa = parseInt(r.sisa_denda_ytd !== undefined ? r.sisa_denda_ytd : Math.max(0, totalYtd - dibayar), 10);

            this.detail = {
                user_id: parseInt(r.user_id || 0, 10),
                nama: r.nama,
                username: r.username,
                avatar: r.avatar,
                score: Number(r.score).toFixed(1),
                hadir: totalHadir,
                hadirReguler: hadirReguler,
                hadirDinas: hadirDinas,
                ontime: r.ontime || 0,
                late: r.late || 0,
                menit: r.total_telat_menit || 0,
                awal: r.total_datang_awal || 0,
                akhir: r.total_pulang_akhir || 0
            };

            this.denda = {
                bulanIni: this.formatAngka(r.total_denda),
                total: this.formatAngka(totalYtd),
                dibayar: this.formatAngka(dibayar),
                cash: this.formatAngka(cash),
                poin: this.formatAngka(poin),
                saldo: this.formatAngka(saldo),
                saldoRaw: saldo,
                sisa: this.formatAngka(sisa)
            };

            twModalShow('#rankingDetailModal');

            fetch(this.baseUrl + '/presensi/denda-ytd?user_id=' + encodeURIComponent(r.user_id), { headers: this.jsonHeaders })
                .then((response) => (response.ok ? response.json() : null))
                .then((res) => {
                    if (!res || !res.status || !res.data) {
                        return;
                    }

                    const data = res.data;
                    const saldoBaru = parseInt(data.dibayar_saldo || 0, 10);

                    if (data.denda_bulan_ini !== undefined) {
                        this.denda.bulanIni = this.formatAngka(data.denda_bulan_ini);
                    }

                    this.denda.total = this.formatAngka(data.total_denda_ytd);
                    this.denda.dibayar = this.formatAngka(data.total_dibayar);
                    this.denda.cash = this.formatAngka(data.dibayar_cash);
                    this.denda.poin = this.formatAngka(data.dibayar_poin);
                    this.denda.saldo = this.formatAngka(saldoBaru);
                    this.denda.saldoRaw = saldoBaru;
                    this.denda.sisa = this.formatAngka(data.sisa_denda);
                })
                .catch(() => {});
        }
    }));
});
</script>

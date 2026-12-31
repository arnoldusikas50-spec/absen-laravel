        <!-- Tab: Ranking -->
        <div id="content-ranking" class="tab-content-tw px-4 pb-5" x-show="tab === 'ranking'" x-cloak :class="tab === 'ranking' ? 'fade-in-up' : ''">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-2">
                    <button type="button" class="{{ $btnKembali }}" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                        <i class="bi bi-arrow-left text-lg" aria-hidden="true"></i>
                    </button>
                    <div>
                        <h5 class="font-bold mb-0">Leaderboard</h5>
                        <p class="text-sm text-slate-400 mb-0">Kedisiplinan Bulan Ini</p>
                    </div>
                </div>
                <div class="bg-brand-50 text-brand-600 rounded-2xl p-2 text-center" style="min-width: 60px;">
                    <div class="font-bold" style="font-size: 14px;">{{ date('M') }}</div>
                    <div style="font-size: 9px; text-transform: uppercase;">{{ date('Y') }}</div>
                </div>
            </div>

            <div id="ranking-list-full" class="pb-4">
                <div x-show="rankingState === 'loading'" class="text-center py-5">
                    <div class="inline-block h-8 w-8 animate-spin rounded-full border-4 border-brand-200 border-t-brand-600"></div>
                </div>
                <div x-show="rankingState === 'error'" x-cloak class="text-center py-6 text-slate-400">
                    <i class="bi bi-cloud-slash text-3xl mb-2 block"></i>
                    <div class="text-[13px]">Gagal memuat leaderboard kedisiplinan.</div>
                    <button type="button" class="mt-1.5 text-[13px] font-bold text-blue-600 underline" data-muat-ranking @click="loadRanking()">Coba lagi</button>
                </div>
                <div x-show="rankingState === 'empty'" x-cloak class="text-center py-6 text-[13px] text-slate-400">Belum ada data kedisiplinan bulan ini.</div>
                <template x-for="(r, idx) in ranking" :key="r.user_id ?? idx">
                    <div class="activity-card m3-card-elevated mb-3" :class="rankRing(idx)" style="cursor:pointer" @click="showRankingDetail(idx)">
                        <div class="relative mr-3 shrink-0">
                            <img :src="r.avatar" :alt="r.nama" class="foto-orang shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                            <div class="absolute bottom-0 end-0 bg-white rounded-full shadow-sm flex items-center justify-center" style="width: 20px; height: 20px; margin-bottom: -5px; margin-right: -5px;">
                                <span class="font-bold text-slate-800" style="font-size: 10px;" x-text="idx + 1"></span>
                            </div>
                        </div>
                        <div class="grow min-w-0">
                            <div class="flex justify-between items-center gap-2">
                                <div class="min-w-0 pr-2">
                                    <div class="font-bold text-slate-800 truncate" style="font-size: 13px;" x-text="r.nama"></div>
                                    <div class="text-slate-400 truncate" style="font-size: 10px;" x-text="'@' + r.username"></div>
                                </div>
                                <div class="text-right shrink-0">
                                    <div class="font-bold text-brand-600" style="font-size: 15px;" x-text="Number(r.score).toFixed(1)"></div>
                                    <div class="text-slate-400" style="font-size: 9.5px; letter-spacing: .3px; text-transform: uppercase;">SKOR</div>
                                    <button type="button" class="score-denda" x-show="parseFloat(r.total_denda) > 0" @click.stop="window.showDendaDetail(parseInt(r.user_id || 0), config.month)" x-text="'Rp' + formatAngka(r.total_denda)"></button>
                                </div>
                            </div>
                        </div>
                        <i class="bi bi-chevron-right ml-2 opacity-25"></i>
                    </div>
                </template>
            </div>
        </div>
    </div>

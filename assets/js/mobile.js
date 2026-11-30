/* ============================================================
 *  Mobile interface controller
 *  Activates .mobile-view on body when screen is small.
 * ============================================================ */

(function () {
    'use strict';

    const P = window.__Player;
    if (!P) { console.warn('[mobile.js] player.js not loaded'); return; }

    const MOBILE_BREAKPOINT = 768;
    const PLAY_ICON  = '<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="5,3 19,12 5,21"/></svg>';
    const PAUSE_ICON = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/></svg>';

    let mobileActive = false;
    let mTracksLoaded = false;
    let mPlaylistsLoaded = false;
    let mPage = 1;
    let mLimit = 50;
    let mView = localStorage.getItem('mp.mview') || 'list';

    const $ = (s) => document.querySelector(s);
    const $$ = (s) => Array.from(document.querySelectorAll(s));

    const mCover = $('#m-cover');
    const mTitle = $('#m-title');
    const mArtist = $('#m-artist');
    const mElapsed = $('#m-elapsed');
    const mDuration = $('#m-duration');
    const mProgressBar = $('#m-progress-bar');
    const mProgressFill = $('#m-progress-fill');
    const mPlay = $('#m-play');
    const mPrev = $('#m-prev');
    const mNext = $('#m-next');
    const mShuffle = $('#m-shuffle');
    const mRepeat = $('#m-repeat');
    const mMenuBtn = $('#m-menu-btn');
    const mMenu = $('#m-menu');
    const mThemeBtn = $('#m-theme-btn');
    const mTracksModal = $('#m-tracks-modal');
    const mTracksList = $('#m-tracks-list');
    const mTracksClose = $('#m-tracks-close');
    const mPlaylistsModal = $('#m-playlists-modal');
    const mPlaylistsList = $('#m-playlists-list');
    const mPlaylistsClose = $('#m-playlists-close');
    const mobilePlayer = $('#mobile-player');

    function checkMobile() {
        const wasMobile = mobileActive;
        // min(width,height): в landscape на телефоне width = длинная сторона
        // (часто >768), но height ≤768 → mobile-view должен оставаться активным,
        // иначе на современном телефоне в горизонтальной ориентации показывается
        // десктоп-интерфейс. В portrait min=width → поведение НЕ меняется. v7.97.4.
        mobileActive = Math.min(window.innerWidth, window.innerHeight) <= MOBILE_BREAKPOINT;
        if (mobileActive && !wasMobile) {
            document.body.classList.add('mobile-view');
            if (mobilePlayer) mobilePlayer.style.display = 'flex';
            syncMobileUI();   // v7.97.5: сразу показать текущий трек при активации mobile-view
            console.log('[mobile.js] mobile view activated');
        } else if (!mobileActive && wasMobile) {
            document.body.classList.remove('mobile-view');
            if (mobilePlayer) mobilePlayer.style.display = 'none';
            console.log('[mobile.js] mobile view deactivated');
        }
    }
    checkMobile();
    window.addEventListener('resize', checkMobile);
    window.addEventListener('orientationchange', () => setTimeout(checkMobile, 200));

    function syncMobileUI() {
        if (!mobileActive) return;
        const trackId = P.state.queue[P.state.qIndex];
        const cur = trackId ? P.findTrack(trackId) : null;
        if (cur) {
            if (mCover) {
                mCover.src = cur.cover_url_full || cur.cover_url || 'assets/img/plast.svg';
                mCover.onerror = function() { this.src = 'assets/img/plast.svg'; };
            }
            if (mTitle) mTitle.textContent = cur.title || cur.filename || '—';
            if (mArtist) mArtist.textContent = cur.artist || '—';
            if (mCover) mCover.classList.add('playing');
        }
        if (mElapsed) mElapsed.textContent = P.fmtTime(P.audio.currentTime);
        if (mDuration) mDuration.textContent = P.fmtTime(P.audio.duration);
        if (P.audio.duration && mProgressFill) {
            mProgressFill.style.width = ((P.audio.currentTime / P.audio.duration) * 100) + '%';
        }
        if (mPlay) mPlay.innerHTML = P.audio.paused ? PLAY_ICON : PAUSE_ICON;
    }

    // v7.97.5: syncMobileUI на loadstart (новый трек) и play. Раньше хук
    // P.updateNowPlaying не срабатывал — player.js вызывает closure-функцию
    // (строка 527), а не экспортируемое свойство, которое mobile.js переопределял.
    // audio-события — надёжный сигнал смены трека.
    P.audio.addEventListener('loadstart', () => { if (mobileActive) syncMobileUI(); });
    P.audio.addEventListener('play',  () => { if (mobileActive) syncMobileUI(); });
    P.audio.addEventListener('pause', () => { if (mobileActive && mPlay) mPlay.innerHTML = PLAY_ICON; });
    P.audio.addEventListener('timeupdate', () => {
        if (!mobileActive || !mElapsed) return;
        mElapsed.textContent = P.fmtTime(P.audio.currentTime);
        if (P.audio.duration && mProgressFill) {
            mProgressFill.style.width = ((P.audio.currentTime / P.audio.duration) * 100) + '%';
        }
    });
    P.audio.addEventListener('loadedmetadata', () => {
        if (mobileActive && mDuration) mDuration.textContent = P.fmtTime(P.audio.duration);
    });

    if (mPlay) mPlay.addEventListener('click', () => P.togglePlay());
    if (mPrev) mPrev.addEventListener('click', () => P.prevTrack());
    if (mNext) mNext.addEventListener('click', () => P.nextTrack());
    // v7.97.6: мобильная кнопка shuffle зеркалирует состояние desktop-кнопки
    // #btn-shuffle (source of truth — shuffleAll ставит/снимает её active).
    // Раньше toggle('active', true) всегда добавляла active → кнопка «залипала»
    // после выключения shuffle, и пользователь не видел реальное состояние.
    if (mShuffle) {
        mShuffle.addEventListener('click', () => { if (P.btnShuffle) P.btnShuffle.click(); });
        if (P.btnShuffle) {
            const syncShuffleBtn = () => mShuffle.classList.toggle('active', P.btnShuffle.classList.contains('active'));
            new MutationObserver(syncShuffleBtn).observe(P.btnShuffle, { attributes: true, attributeFilter: ['class'] });
            syncShuffleBtn();
        }
    }
    if (mRepeat) mRepeat.addEventListener('click', () => {
        P.btnRepeat.click();
        mRepeat.classList.toggle('active', P.state.repeat !== 'none');
    });

    if (mProgressBar) mProgressBar.addEventListener('click', e => {
        if (!P.audio.duration) return;
        const rect = mProgressBar.getBoundingClientRect();
        const pct = (e.clientX - rect.left) / rect.width;
        P.audio.currentTime = pct * P.audio.duration;
    });

    if (mThemeBtn) mThemeBtn.addEventListener('click', () => {
        const tt = document.getElementById('theme-toggle');
        if (tt) tt.click();
    });

    if (mMenuBtn) mMenuBtn.addEventListener('click', e => {
        e.stopPropagation();
        mMenu.classList.toggle('active');
    });
    document.addEventListener('click', e => {
        if (mMenu && !mMenu.contains(e.target) && e.target !== mMenuBtn) {
            mMenu.classList.remove('active');
        }
    });

    $$('.mobile-menu-item').forEach(item => {
        item.addEventListener('click', () => {
            if (mMenu) mMenu.classList.remove('active');
            const section = item.dataset.mSection;
            if (section === 'library') {
                P.state.playlist = '';
                P.state.artistFilter = '';
                P.state.albumFilter = '';
                P.state.page = 1;
                mPage = 1;
                openTracksModal();
            } else if (section === 'tracks') {
                openTracksModal();
            } else if (section === 'playlists') {
                openPlaylistsModal();
            } else if (section === 'admin') {
                window.location.href = 'admin.php';
            } else if (section === 'login') {
                window.location.href = 'login.php';
            }
        });
    });

    async function openTracksModal() {
        if (mTracksModal) mTracksModal.classList.add('active');
        if (!mTracksLoaded) await loadMobileTracks();
    }
    if (mTracksClose) mTracksClose.addEventListener('click', () => mTracksModal.classList.remove('active'));

    async function loadMobileTracks() {
        if (!mTracksList) return;
        mTracksList.innerHTML = '<div style="padding:40px;text-align:center"><div class="spinner" style="display:inline-block;width:32px;height:32px;border:3px solid var(--bg-tertiary);border-top-color:var(--accent);border-radius:50%;animation:spin 1s linear infinite"></div></div>';
        try {
            const params = new URLSearchParams({
                page: mPage, limit: mLimit,
                sort: P.state.sort, order: P.state.order,
            });
            if (P.state.q) params.set('q', P.state.q);
            if (P.state.playlist) params.set('playlist_id', P.state.playlist);
            if (P.state.artistFilter) params.set('artist', P.state.artistFilter);
            if (P.state.albumFilter) params.set('album', P.state.albumFilter);
            const r = await P.api(`api/tracks.php?${params}`);
            renderMobileTracks(r.data || [], r.pages || 1, r.page || 1);
            mTracksLoaded = true;
        } catch (e) {
            mTracksList.innerHTML = `<div style="padding:20px;color:var(--accent)">${P.escapeHtml(e.message)}</div>`;
        }
    }

    function renderMobileTracks(tracks, pages, page) {
        if (!mTracksList) return;
        if (!tracks.length) {
            mTracksList.innerHTML = '<div style="padding:40px;text-align:center;color:var(--text-muted)">Нет треков</div>';
            return;
        }
        if (mView === 'cards') {
            let html = '<div class="mobile-tracks-grid">';
            tracks.forEach(t => {
                const cls = ['mobile-track-card'];
                const cur = P.state.queue[P.state.qIndex];
                if (cur === t.id) cls.push('active');
                html += `<div class="${cls.join(' ')}" data-id="${t.id}">
                    <div class="mobile-track-card-cover">
                        <img src="${t.cover_url||'assets/img/plast.svg'}" alt="" onerror="this.src='assets/img/plast.svg'">
                        <div class="mobile-track-card-duration">${P.fmtTime(t.duration)}</div>
                    </div>
                    <div class="mobile-track-card-info">
                        <div class="mobile-track-card-title">${P.escapeHtml(t.title || t.filename || '—')}</div>
                        <div class="mobile-track-card-artist">${P.escapeHtml(t.artist || '—')}</div>
                    </div>
                </div>`;
            });
            html += '</div>';
            mTracksList.innerHTML = html;
        } else {
            let html = '';
            tracks.forEach(t => {
                const cls = ['mobile-track-item'];
                const cur = P.state.queue[P.state.qIndex];
                if (cur === t.id) cls.push('active');
                html += `<div class="${cls.join(' ')}" data-id="${t.id}">
                    <img src="${t.cover_url||'assets/img/plast.svg'}" alt="" onerror="this.src='assets/img/plast.svg'">
                    <div class="mobile-track-item-info">
                        <div class="mobile-track-item-title">${P.escapeHtml(t.title || t.filename || '—')}</div>
                        <div class="mobile-track-item-artist">${P.escapeHtml([t.artist, t.album].filter(Boolean).join(' — ') || '—')}</div>
                    </div>
                </div>`;
            });
            mTracksList.innerHTML = html;
        }

        if (pages > 1) {
            let phtml = '<div class="mobile-pagination">';
            phtml += `<button class="mobile-pagination-btn ${page===1?'disabled':''}" data-p="${page-1}">←</button>`;
            const start = Math.max(1, page - 2);
            const end = Math.min(pages, start + 4);
            for (let i = start; i <= end; i++) {
                phtml += `<button class="mobile-pagination-btn ${i===page?'active':''}" data-p="${i}">${i}</button>`;
            }
            phtml += `<button class="mobile-pagination-btn ${page===pages?'disabled':''}" data-p="${page+1}">→</button>`;
            phtml += '</div>';
            mTracksList.innerHTML += phtml;
        }

        $$('.mobile-track-card, .mobile-track-item', mTracksList).forEach(el => {
            el.addEventListener('click', () => {
                const id = parseInt(el.dataset.id, 10);
                const t = tracks.find(x => x.id === id);
                if (t) {
                    P.state.tracks = tracks;
                    P.playTrack(id, true);
                    syncMobileUI();
                    if (mTracksModal) mTracksModal.classList.remove('active');
                }
            });
        });
        $$('.mobile-pagination-btn', mTracksList).forEach(b => {
            b.addEventListener('click', () => {
                if (b.classList.contains('disabled')) return;
                mPage = parseInt(b.dataset.p, 10);
                mTracksLoaded = false;
                loadMobileTracks();
            });
        });
    }

    $$('.mobile-view-btn').forEach(b => {
        b.addEventListener('click', () => {
            $$('.mobile-view-btn').forEach(x => x.classList.remove('active'));
            b.classList.add('active');
            mView = b.dataset.mView;
            localStorage.setItem('mp.mview', mView);
            loadMobileTracks();
        });
        b.classList.toggle('active', b.dataset.mView === mView);
    });

    async function openPlaylistsModal() {
        if (mPlaylistsModal) mPlaylistsModal.classList.add('active');
        if (!mPlaylistsLoaded) await loadMobilePlaylists();
    }
    if (mPlaylistsClose) mPlaylistsClose.addEventListener('click', () => mPlaylistsModal.classList.remove('active'));

    async function loadMobilePlaylists() {
        if (!mPlaylistsList) return;
        mPlaylistsList.innerHTML = '<div style="padding:40px;text-align:center"><div class="spinner" style="display:inline-block;width:32px;height:32px;border:3px solid var(--bg-tertiary);border-top-color:var(--accent);border-radius:50%;animation:spin 1s linear infinite"></div></div>';
        try {
            const r = await P.api('api/playlists.php');
            const pls = r.data || [];
            if (!pls.length) {
                mPlaylistsList.innerHTML = '<div style="padding:40px;text-align:center;color:var(--text-muted)">Нет плейлистов.<br><a href="playlists_manager.php" style="color:var(--accent)">Создать →</a></div>';
                return;
            }
            let html = '';
            html += `<div class="mobile-playlist-item system" data-pl="">
                <div class="mobile-playlist-cover" style="display:flex;align-items:center;justify-content:center"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M20 2H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2z"/></svg></div>
                <div class="mobile-playlist-info"><div class="mobile-playlist-name">Вся библиотека</div><div class="mobile-playlist-count">все треки</div></div>
            </div>`;
            ['favorites','recent','frequent'].forEach(sys => {
                const names = { favorites: '❤️ Избранное', recent: '🕐 Недавно прослушанные', frequent: '📊 Часто прослушиваемые' };
                html += `<div class="mobile-playlist-item system" data-pl="${sys}">
                    <div class="mobile-playlist-cover" style="display:flex;align-items:center;justify-content:center"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2z"/></svg></div>
                    <div class="mobile-playlist-info"><div class="mobile-playlist-name">${names[sys]}</div><div class="mobile-playlist-count">системный</div></div>
                </div>`;
            });
            pls.filter(p => !p.is_system).forEach(p => {
                html += `<div class="mobile-playlist-item" data-pl="${p.id}">
                    <div class="mobile-playlist-cover" style="display:flex;align-items:center;justify-content:center"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2z"/></svg></div>
                    <div class="mobile-playlist-info"><div class="mobile-playlist-name">${P.escapeHtml(p.name)}</div><div class="mobile-playlist-count">${p.tracks_count} треков</div></div>
                </div>`;
            });
            mPlaylistsList.innerHTML = html;
            mPlaylistsLoaded = true;

            $$('.mobile-playlist-item', mPlaylistsList).forEach(item => {
                item.addEventListener('click', () => {
                    P.state.playlist = item.dataset.pl;
                    P.state.artistFilter = '';
                    P.state.albumFilter = '';
                    P.state.page = 1;
                    mPage = 1;
                    mTracksLoaded = false;
                    if (mPlaylistsModal) mPlaylistsModal.classList.remove('active');
                    openTracksModal();
                });
            });
        } catch (e) {
            mPlaylistsList.innerHTML = `<div style="padding:20px;color:var(--accent)">${P.escapeHtml(e.message)}</div>`;
        }
    }

    // Override updateNowPlaying AND add direct audio event listeners
    // for reliable mobile UI sync
    const origUpdateNowPlaying = P.updateNowPlaying;
    P.updateNowPlaying = function(t) {
        if (origUpdateNowPlaying) origUpdateNowPlaying(t);
        syncMobileUI();
    };

    // P1-fix: дублированные audio-слушатели (play/pause/timeupdate/loadedmetadata) удалены.
    // Оригиналы в init (строки ~87-98) уже покрывают эти события; updateNowPlaying-override
    // выше вызывает syncMobileUI. Раньше каждый event fire'ил дважды (timeupdate ~4×/с — двойная работа).

    console.log('[mobile.js] initialized, mobileActive:', mobileActive);
})();

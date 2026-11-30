/* ============================================================
 *  Music Player v4 — frontend logic
 *  Adapted to original index.php layout (header/sidebar/main/player)
 * ============================================================ */

(function () {
    'use strict';

    // -------- State --------
    const state = {
        view: localStorage.getItem('mp.view') || window.__DEFAULT_VIEW__ || 'list',
        theme: localStorage.getItem('mp.theme') || window.__DEFAULT_THEME__ || 'orange',
        visualizer: 'off',
        volume: parseInt(localStorage.getItem('mp.vol') || '80', 10),
        muted: false,

        page: 1,
        limit: window.__PAGE__ || 50,
        total: 0,
        pages: 1,
        // Сортировка сохраняется в localStorage — не сбрасывается при переходе
        // между разделами (Библиотека / Избранное / и т.д.)
        sort: localStorage.getItem('mp.sort') || 'title',
        order: localStorage.getItem('mp.order') || 'asc',
        q: '',
        playlist: '',
        artistFilter: '',
        albumFilter: '',

        tracks: [],
        selected: new Set(),
        queue: [],
        qIndex: -1,

        shuffle: 'random',
        // Режим перемешивания (выбирается контекстным меню кнопки shuffle):
        // combined / simple / smart / fair / weighted / artist.
        // localStorage — персональный выбор, иначе серверная настройка shuffle_mode.
        shuffleMode: localStorage.getItem('mp.shuffleMode') || window.__SHUFFLE_MODE__ || 'combined',
        // Автоперемешивание при загрузке (local-режим) — из настройки auto_shuffle.
        autoShuffle: window.__AUTO_SHUFFLE__ !== false,
        repeat: 'none',

        source: window.__SOURCE__ || '',
        isRemote: (window.__SOURCE_TYPE__ === 'mpd'),
        mpdPlaying: false,  // tracks MPD play/pause state (set by Remote.pollStatus)
        mpdSongPos: 0,     // current song position in MPD queue (for seek)

        // Shuffle: when active, allTracksShuffled holds ALL tracks in random order.
        // loadLibrary() uses it instead of API; pagination slices it into pages.
        isShuffled: false,
        allTracksShuffled: [],
    };

    // -------- DOM refs --------
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

    const audio = $('#audio');
    const libEl = $('#library');
    const pagerEl = $('#pager');
    const searchInput = $('#search-input');
    const sourceSelect = $('#source-select');
    const playlistsList = $('#playlists-list');
    const tracksHeader = $('#tracks-header');
    const contentTitleText = $('#content-title-text');
    const resultCountEl = $('#result-count');

    // Player bar
    const nowCover = $('#now-cover');
    const nowTitle = $('#now-title');
    const nowArtist = $('#now-artist');
    const elapsedEl = $('#elapsed');
    const durationEl = $('#duration');
    const progressBar = $('#progress-bar');
    const progressFill = $('#progress-fill');
    const btnPlay = $('#btn-play');
    const btnPrev = $('#btn-prev');
    const btnNext = $('#btn-next');
    const btnShuffle = $('#btn-shuffle');
    const btnRepeat = $('#btn-repeat');
    const btnMute = $('#btn-mute');
    const volumeSlider = $('#volume-slider');
    const volumeFill = $('#volume-fill');
    const vizToggle = $('#viz-toggle');
    const vizOverlay = $('#visualizer');
    const vizCanvas = $('#visualizer-canvas');

    // Sidebar
    const sidebarCover = $('#sidebar-cover');
    const sidebarTitle = $('#sidebar-title');
    const sidebarArtist = $('#sidebar-artist');

    // Header buttons
    const selectAllBtn = $('#select-all-btn');
    const shuffleAllBtn = $('#shuffle-all-btn');
    const toPlaylistBtn = $('#to-playlist-btn');
    const themeToggle = $('#theme-toggle');

    // -------- Init --------
    document.documentElement.dataset.theme = state.theme;
    if (volumeFill) volumeFill.style.width = state.volume + '%';
    audio.volume = state.volume / 100;

    // -------- CSRF + API --------
    function csrf() {
        const m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.content : '';
    }
    async function api(url, opts = {}) {
        opts.headers = opts.headers || {};
        if (opts.method && opts.method !== 'GET') {
            opts.headers['X-CSRF-Token'] = csrf();
        }
        const res = await fetch(url, opts);
        if (!res.ok) {
            // Пытаемся распарсить JSON-ошибку от PHP (например {success:false, error:"..."})
            const txt = await res.text().catch(() => '');
            try {
                const j = JSON.parse(txt);
                if (j && j.error) {
                    throw new Error(j.error);
                }
            } catch (parseErr) {
                // Не JSON — кидаем стандартную ошибку
                if (!(parseErr instanceof SyntaxError)) throw parseErr;
            }
            throw new Error(`HTTP ${res.status}: ${txt.substring(0, 200)}`);
        }
        const ct = res.headers.get('Content-Type') || '';
        if (ct.includes('application/json')) return res.json();
        return res.text();
    }

    // -------- Notifications --------
    function notify(msg, type = 'info') {
        const pane = $('#notifications');
        if (!pane) { console.log('[notify]', msg); return; }
        const div = document.createElement('div');
        div.className = 'notification ' + type;
        div.textContent = msg;
        pane.appendChild(div);
        setTimeout(() => { div.style.opacity = '0'; setTimeout(() => div.remove(), 300); }, 3500);
    }

    // -------- Format helpers --------
    function fmtTime(s) {
        if (!s || s <= 0) return '0:00';
        s = Math.floor(s);
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        const ss = s % 60;
        if (h) return h + ':' + String(m).padStart(2,'0') + ':' + String(ss).padStart(2,'0');
        return m + ':' + String(ss).padStart(2,'0');
    }
    function escapeHtml(s) {
        if (s == null) return '';
        return String(s)
            .split('&').join('&amp;')
            .split('<').join('&lt;')
            .split('>').join('&gt;')
            .split('"').join('&quot;')
            .split("'").join('&#39;');
    }

    // -------- Library loading --------
    async function loadLibrary() {
        const listEl = libEl.querySelector('.tracks-list');
        if (listEl) listEl.innerHTML = '<div class="loading"><div class="spinner"></div></div>';

        updateContentTitle();

        // If shuffle mode is active — slice from allTracksShuffled (no API call)
        if (state.isShuffled && state.allTracksShuffled.length > 0) {
            const total = state.allTracksShuffled.length;
            state.total = total;
            state.pages = Math.max(1, Math.ceil(total / state.limit));
            if (state.page > state.pages) state.page = 1;
            const offset = (state.page - 1) * state.limit;
            state.tracks = state.allTracksShuffled.slice(offset, offset + state.limit);
            // Build queue from ALL shuffled tracks (not just current page)
            state.queue = state.allTracksShuffled.map(t => t.id);
            // Build shuffle cache for findTrack
            state.shuffleCache = {};
            state.allTracksShuffled.forEach(t => { state.shuffleCache[t.id] = t; });
            if (resultCountEl) resultCountEl.textContent = total;
            renderLibrary();
            renderPager();
            return;
        }

        // Normal mode — fetch from API
        const params = new URLSearchParams({
            page: state.page,
            limit: state.limit,
            sort: state.sort,
            order: state.order,
        });
        if (state.q)              params.set('q', state.q);
        if (state.playlist)       params.set('playlist_id', state.playlist);
        if (state.artistFilter)   params.set('artist', state.artistFilter);
        if (state.albumFilter)    params.set('album',  state.albumFilter);
        // Don't filter by source_id — tracks are stored under their original source
        // (local), not under the MPD remote source. MPD is just a playback backend.

        console.log('[player.js] loadLibrary:', 'api/tracks.php?' + params);

        try {
            const r = await api('api/tracks.php?' + params);
            console.log('[player.js] API response tracks:', (r.data||[]).length, 'of', r.total);
            state.tracks = r.data || [];
            state.total = r.total || 0;
            state.pages = r.pages || 1;
            if (resultCountEl) resultCountEl.textContent = r.total;
            renderLibrary();
            renderPager();
        } catch (e) {
            console.error('[player.js] loadLibrary error:', e);
            if (listEl) listEl.innerHTML = '<div class="empty-state"><h3>Ошибка загрузки</h3><p>' + escapeHtml(e.message) + '</p></div>';
        }
    }

    function updateContentTitle() {
        let title = 'Треки';
        if (state.artistFilter && state.albumFilter) {
            title = escapeHtml(state.albumFilter);
        } else if (state.artistFilter) {
            title = escapeHtml(state.artistFilter);
        } else if (state.albumFilter) {
            title = escapeHtml(state.albumFilter);
        } else if (state.playlist === 'favorites') {
            title = 'Избранное';
        } else if (state.playlist === 'recent') {
            title = 'Недавно прослушанные';
        } else if (state.playlist === 'frequent') {
            title = 'Часто прослушиваемые';
        } else if (state.playlist) {
            const pl = $$('.playlist-item').find(p => p.dataset.playlist === state.playlist);
            if (pl) title = pl.querySelector('.playlist-name').textContent;
        }
        if (contentTitleText) contentTitleText.innerHTML = title;
    }

    function renderLibrary() {
        const listEl = libEl.querySelector('.tracks-list');
        if (!listEl) { console.error('[player.js] .tracks-list not found'); return; }
        if (!state.tracks.length) {
            listEl.innerHTML = '<div class="empty-state"><h3>Нет треков</h3><p>Запустите сканирование в админке.</p></div>';
            if (tracksHeader) tracksHeader.style.display = state.view === 'list' ? 'grid' : 'none';
            return;
        }
        if (state.view === 'list') {
            renderListView();
        } else {
            renderCardsView();
        }
    }

    function renderListView() {
        if (tracksHeader) tracksHeader.style.display = 'grid';
        libEl.classList.remove('grid-view');

        let html = '';
        state.tracks.forEach((t, i) => {
            const cls = ['track-item'];
            if (state.selected.has(t.id)) cls.push('selected');
            const cur = state.queue[state.qIndex];
            if (cur === t.id) cls.push('active');
            const artistHtml = t.artist
                ? '<a href="#" class="filter-link track-artist" data-filter="artist" data-value="' + escapeHtml(t.artist) + '">' + escapeHtml(t.artist) + '</a>'
                : '<span class="track-artist">—</span>';
            const albumHtml = t.album
                ? '<a href="#" class="filter-link track-album" data-filter="album" data-value="' + escapeHtml(t.album) + '" data-artist="' + escapeHtml(t.artist||'') + '">' + escapeHtml(t.album) + '</a>'
                : '<span class="track-album">—</span>';
            const num = i + 1 + (state.page-1)*state.limit;
            const cover = t.cover_url
                ? '<img class="track-cover" src="' + t.cover_url + '" alt="" onerror="this.src=\'assets/img/plast.svg\'">'
                : '<img class="track-cover" src="assets/img/plast.svg" alt="">';
            html += '<div class="' + cls.join(' ') + '" data-id="' + t.id + '">' +
                '<div class="track-checkbox ' + (state.selected.has(t.id)?'checked':'') + '" data-id="' + t.id + '"></div>' +
                '<div class="track-number">' + num + '</div>' +
                cover +
                '<div class="track-info"><div class="track-title">' + escapeHtml(t.title || t.filename || '—') + '</div>' + artistHtml + '</div>' +
                albumHtml +
                '<div class="track-duration">' + fmtTime(t.duration) + '</div>' +
                '</div>';
        });
        libEl.querySelector('.tracks-list').innerHTML = html;

        $$('.track-item', libEl).forEach(row => {
            row.addEventListener('click', e => {
                if (e.target.closest('.track-checkbox') || e.target.closest('.filter-link')) return;
                const id = parseInt(row.dataset.id, 10);
                playTrack(id, true);
            });
        });
        $$('.track-checkbox', libEl).forEach(cb => {
            cb.addEventListener('click', e => {
                e.stopPropagation();
                const id = parseInt(cb.dataset.id, 10);
                if (state.selected.has(id)) { state.selected.delete(id); cb.classList.remove('checked'); }
                else { state.selected.add(id); cb.classList.add('checked'); }
                const row = cb.closest('.track-item');
                if (row) row.classList.toggle('selected', state.selected.has(id));
            });
        });
        $$('.filter-link', libEl).forEach(link => wireFilterLink(link));
    }

    function renderCardsView() {
        if (tracksHeader) tracksHeader.style.display = 'none';
        libEl.classList.add('grid-view');

        let html = '';
        state.tracks.forEach(t => {
            const cls = ['track-card'];
            if (state.selected.has(t.id)) cls.push('selected');
            const cur = state.queue[state.qIndex];
            if (cur === t.id) cls.push('active');
            const artistHtml = t.artist
                ? '<a href="#" class="filter-link track-card-artist" data-filter="artist" data-value="' + escapeHtml(t.artist) + '">' + escapeHtml(t.artist) + '</a>'
                : '<span class="track-card-artist">—</span>';
            html += '<div class="' + cls.join(' ') + '" data-id="' + t.id + '">' +
                '<div class="track-card-cover">' +
                    '<img src="' + (t.cover_url||'assets/img/plast.svg') + '" alt="" onerror="this.src=\'assets/img/plast.svg\'">' +
                    '<button class="track-card-fav ' + (t.is_favorite ? 'active' : '') + '" data-fav-id="' + t.id + '" title="Избранное"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg></button>' +
                    '<button class="track-card-play" data-id="' + t.id + '"><svg width="32" height="32" viewBox="0 0 24 24" fill="currentColor"><polygon points="5,3 19,12 5,21"/></svg></button>' +
                    '<button class="track-card-lyrics" data-lyrics-id="' + t.id + '" title="Текст песни"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg></button>' +
                '</div>' +
                '<div class="track-card-info">' +
                    '<div class="track-card-title">' + escapeHtml(t.title || t.filename || '—') + '</div>' +
                    artistHtml +
                '</div>' +
                '</div>';
        });
        libEl.querySelector('.tracks-list').innerHTML = html;

        $$('.track-card', libEl).forEach(card => {
            card.addEventListener('click', e => {
                if (e.target.closest('.filter-link')) return;
                if (e.target.closest('.track-card-lyrics')) return;
                const id = parseInt(card.dataset.id, 10);
                playTrack(id, true);
            });
        });
        // Lyrics button in card
        $$('.track-card-lyrics', libEl).forEach(btn => {
            btn.addEventListener('click', e => {
                e.preventDefault();
                e.stopPropagation();
                const id = parseInt(btn.dataset.lyricsId, 10);
                openLyricsForTrack(id);
            });
        });
        // Favorite button in card
        $$('.track-card-fav', libEl).forEach(btn => {
            btn.addEventListener('click', async e => {
                e.preventDefault();
                e.stopPropagation();
                const id = parseInt(btn.dataset.favId, 10);
                const t = findTrack(id);
                if (!t) return;
                const act = t.is_favorite ? 'unfavorite' : 'favorite';
                const body = new URLSearchParams({ action: act, _csrf: csrf() });
                body.append('track_ids[]', id);
                try {
                    await api('api/tracks.php', { method: 'POST', body });
                    t.is_favorite = !t.is_favorite;
                    btn.classList.toggle('active', t.is_favorite);
                } catch (err) { notify(err.message, 'error'); }
            });
        });
        $$('.filter-link', libEl).forEach(link => wireFilterLink(link));
    }

    function wireFilterLink(link) {
        link.addEventListener('click', e => {
            e.preventDefault();
            e.stopPropagation();
            const filter = link.dataset.filter;
            const value  = link.dataset.value;
            console.log('[player.js] filter-link clicked:', filter, '=', value);
            if (filter === 'artist') {
                state.artistFilter = value;
                state.albumFilter = '';
            } else if (filter === 'album') {
                state.albumFilter = value;
                if (link.dataset.artist) state.artistFilter = link.dataset.artist;
            }
            state.page = 1;
            // Reset sidebar selection and shuffle mode
            $$('.nav-item').forEach(x => x.classList.remove('active'));
            state.isShuffled = false;
            state.allTracksShuffled = [];
            if (btnShuffle) btnShuffle.classList.remove('active');
            loadLibrary();
            libEl.scrollTop = 0;
        });
    }

    function renderPager() {
        if (state.pages <= 1) { pagerEl.innerHTML = ''; return; }
        let html = '';
        html += '<button class="pagination-btn" ' + (state.page===1?'disabled':'') + ' data-p="' + (state.page-1) + '">←</button>';
        const cur = state.page;
        const last = state.pages;
        const range = [1];
        for (let i = Math.max(2, cur - 2); i <= Math.min(last - 1, cur + 2); i++) range.push(i);
        if (last > 1) range.push(last);
        const sorted = [...new Set(range)].sort((a, b) => a - b);
        let prev = 0;
        sorted.forEach(p => {
            if (p - prev > 1) html += '<span class="pagination-info">…</span>';
            html += '<button class="pagination-btn ' + (p===cur?'active':'') + '" data-p="' + p + '">' + p + '</button>';
            prev = p;
        });
        html += '<button class="pagination-btn" ' + (state.page===last?'disabled':'') + ' data-p="' + (state.page+1) + '">→</button>';
        pagerEl.innerHTML = html;
        $$('.pagination-btn', pagerEl).forEach(b => b.addEventListener('click', () => {
            if (b.disabled) return;
            state.page = parseInt(b.dataset.p, 10);
            loadLibrary();
            libEl.scrollTop = 0;
        }));
    }

    // -------- Playback --------
    // playingCache stores track data from the page where playback started,
    // so findTrack can locate any track in the queue even after browsing to other pages.
    state.playingCache = {};
    state.shuffleCache = {};

    function buildQueueFromCurrentPage() {
        // В shuffle режиме queue уже содержит ВСЕ перемешанные треки
        // (установлена в loadLibrary). НЕ перезаписываем её — иначе при клике
        // на трек queue схлопнется до 50 треков текущей страницы, и когда
        // доиграет последний — nextTrack() загрузит следующую страницу через
        // API, которая вернёт НЕ перемешанные треки.
        if (state.isShuffled && state.allTracksShuffled.length > 0) {
            state.queue = state.allTracksShuffled.map(t => t.id);
        } else {
            state.queue = state.tracks.map(t => t.id);
        }
        state.playbackPage = state.page;
        // Cache all tracks from this page for findTrack
        state.tracks.forEach(t => { state.playingCache[t.id] = t; });
    }

    function findTrack(id) {
        // First check current page
        const t = state.tracks.find(t => t.id === id);
        if (t) return t;
        // Then check playing cache (tracks from the page where playback started)
        if (state.playingCache[id]) return state.playingCache[id];
        // Then check shuffle cache
        return state.shuffleCache[id] || null;
    }

    // v7.97.7: Фокус на играющем треке — ТОЛЬКО если он на текущей странице
    // (row в DOM с классом .active). Если пользователь на другой странице — row
    // нет, не дёргаем (никакого scrollIntoView / yank state.page). 'nearest'
    // скроллит минимально и только если row вне видимой области .tracks-container.
    function scrollPlayingIntoView() {
        const row = libEl.querySelector('.track-item.active, .track-card.active');
        if (!row) return;
        try { row.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (e) {}
    }

    async function playTrack(id, buildQueue = false) {
        // MPD mode — mirror local mode exactly: queue stays in library order,
        // send to MPD with start = qIndex (position of clicked track)
        if (state.isRemote) {
            if (window.Remote && typeof window.Remote.play === 'function') {
                const t = findTrack(id);
                if (buildQueue) buildQueueFromCurrentPage();
                state.qIndex = state.queue.indexOf(id);
                if (state.qIndex === -1) {
                    state.queue.unshift(id);
                    state.qIndex = 0;
                }
                state.playbackPage = state.page;
                // Reset append-tracking so preload logic works for fresh queue
                if (window.Remote) window.Remote._resetAppend();

                try {
                    const body = new URLSearchParams({
                        action: 'play_queue',
                        source_id: state.source,
                        ids: state.queue.join(','),
                        start: state.qIndex,  // Play from clicked track's natural position
                        _csrf: csrf(),
                    });
                    const r = await api('api/remote.php', { method: 'POST', body });

                    // Sync local queue with what MPD actually accepted.
                    // Some tracks may have failed to add (file not in MPD library).
                    if (r && r.success && r.data && r.data.added_ids) {
                        const addedSet = new Set(r.data.added_ids);
                        const beforeLen = state.queue.length;
                        state.queue = state.queue.filter(qid => addedSet.has(qid));
                        state.qIndex = state.queue.indexOf(id);
                        if (state.qIndex === -1) state.qIndex = 0;
                        if (r.data.failed > 0) {
                            console.warn('[player.js] MPD skipped', r.data.failed,
                                         'unavailable tracks; queue reduced from', beforeLen,
                                         'to', state.queue.length);
                            notify('MPD: ' + r.data.failed + ' трек(ов) недоступны — пропущены', 'info');
                        }
                    }

                    if (window.Remote.pollStatus) setTimeout(() => window.Remote.pollStatus(), 200);
                } catch (e) { notify('Ошибка MPD: ' + e.message, 'error'); }
                if (t) updateNowPlaying(t);
                renderLibrary();
                scrollPlayingIntoView();
                return;
            }
        }
        // Local mode
        const t = findTrack(id);
        if (!t) return;
        if (buildQueue) buildQueueFromCurrentPage();
        state.qIndex = state.queue.indexOf(id);
        if (state.qIndex === -1) {
            state.queue.unshift(id);
            state.qIndex = 0;
        }
        // Set crossOrigin BEFORE src if visualizer is active
        if (state.visualizer !== 'off') {
            audio.crossOrigin = 'anonymous';
        }
        audio.src = t.stream_url;
        try { await audio.play(); } catch (e) { console.warn('autoplay blocked', e); }
        updateNowPlaying(t);
        renderLibrary();
        scrollPlayingIntoView();
    }

    function updateNowPlaying(t) {
        if (nowTitle) nowTitle.textContent = t.title || t.filename || '—';
        if (nowArtist) {
            const artistHtml = t.artist
                ? '<a href="#" class="filter-link" data-filter="artist" data-value="' + escapeHtml(t.artist) + '">' + escapeHtml(t.artist) + '</a>'
                : '—';
            nowArtist.innerHTML = artistHtml;
        }
        // Use full-size cover for player bar and sidebar
        const coverUrl = t.cover_url_full || t.cover_url || 'assets/img/plast.svg';
        if (nowCover) { nowCover.src = coverUrl; nowCover.onerror = function() { this.src = 'assets/img/plast.svg'; }; }
        if (sidebarCover) { sidebarCover.src = coverUrl; sidebarCover.onerror = function() { this.src = 'assets/img/plast.svg'; }; }
        if (sidebarTitle) sidebarTitle.textContent = t.title || t.filename || '—';
        if (sidebarArtist) sidebarArtist.textContent = t.artist || '—';
        if (sidebarCover) sidebarCover.classList.add('playing');
        if (nowArtist) $$('.filter-link', nowArtist).forEach(link => wireFilterLink(link));
    }

    // playbackPage tracks which page the queue was built from — independent
    // from state.page (which is what the user is browsing)
    state.playbackPage = 1;

    async function nextTrack() {
        // MPD mode — if at last track AND not in shuffle mode, append next
        // page before advancing; otherwise just call MPD next.
        // In shuffle mode all tracks are already in MPD queue, no append needed.
        if (state.isRemote) {
            if (window.Remote) {
                if (!state.isShuffled
                    && state.qIndex >= state.queue.length - 1
                    && window.Remote._appendNextPage) {
                    // At last track — append next page first, then advance
                    await window.Remote._appendNextPage();
                }
                window.Remote.next().catch(e => notify('MPD next: ' + e.message, 'error'));
            }
            return;
        }
        // Local mode
        if (!state.queue.length) return;
        if (state.repeat === 'one') { audio.currentTime = 0; audio.play(); return; }
        state.qIndex++;

        // Shuffle режим: queue содержит ВСЕ перемешанные треки.
        // Когда qIndex переходит на следующую страницу — обновляем визуальную
        // страницу (state.page, state.tracks) и перерисовываем библиотеку.
        // НЕ загружаем через API — треки уже в allTracksShuffled.
        if (state.isShuffled && state.allTracksShuffled.length > 0) {
            if (state.qIndex >= state.queue.length) {
                // Доиграли все треки
                if (state.repeat === 'all') {
                    state.qIndex = 0;
                } else {
                    state.qIndex = state.queue.length - 1;
                    audio.pause();
                    return;
                }
            }
            // v7.97.7: НЕ меняем state.page при переходе qIndex на другую страницу —
            // пользователь остаётся на своей странице каталога («не фокусируем, если
            // на другой странице»). Фокус (подсветка .active + scrollIntoView) сработает
            // только если играющий трек на текущей странице — см. scrollPlayingIntoView()
            // после renderLibrary в playTrack. Раньше здесь был yank state.page → список
            // «прыгал» на играющую страницу, дёргая пользователя.
            playTrack(state.queue[state.qIndex], false);
            return;
        }

        if (state.qIndex >= state.queue.length) {
            if (state.repeat === 'all') {
                state.qIndex = 0;
            } else {
                // Load next page IN BACKGROUND — don't change state.page or renderLibrary.
                // Пользователь может листать свою страницу, пока играет другая.
                const nextPage = state.playbackPage + 1;
                if (nextPage <= state.pages) {
                    try {
                        const params = new URLSearchParams({
                            page: nextPage, limit: state.limit,
                            sort: state.sort, order: state.order,
                        });
                        if (state.q)              params.set('q', state.q);
                        if (state.playlist)       params.set('playlist_id', state.playlist);
                        if (state.artistFilter)   params.set('artist', state.artistFilter);
                        if (state.albumFilter)    params.set('album',  state.albumFilter);
                        if (state.isRemote) params.set('source_id', state.source);

                        const r = await api('api/tracks.php?' + params);
                        const nextTracks = r.data || [];
                        if (nextTracks.length > 0) {
                            // Replace queue with next page tracks — don't touch state.page
                            state.queue = nextTracks.map(t => t.id);
                            nextTracks.forEach(t => { state.playingCache[t.id] = t; });
                            state.playbackPage = nextPage;
                            state.qIndex = 0;
                            playTrack(state.queue[0], false);
                            return;
                        }
                    } catch (e) {
                        console.error('[player.js] nextTrack page load error:', e);
                    }
                }
                // No more pages — stop
                state.qIndex = state.queue.length - 1;
                audio.pause();
                return;
            }
        }
        playTrack(state.queue[state.qIndex], false);
    }
    function prevTrack() {
        // MPD mode — delegate to Remote
        if (state.isRemote) {
            if (window.Remote) { window.Remote.prev().catch(e => notify('MPD prev: ' + e.message, 'error')); }
            return;
        }
        // Local mode
        if (!state.queue.length) return;
        if (audio.currentTime > 3) { audio.currentTime = 0; return; }
        state.qIndex--;
        if (state.qIndex < 0) state.qIndex = state.repeat === 'all' ? state.queue.length - 1 : 0;
        playTrack(state.queue[state.qIndex]);
    }
    function togglePlay() {
        // MPD mode — delegate to Remote
        if (state.isRemote) {
            if (window.Remote) {
                if (state.mpdPlaying) {
                    window.Remote.pause().catch(e => notify('MPD pause: ' + e.message, 'error'));
                } else {
                    window.Remote.play().catch(e => notify('MPD play: ' + e.message, 'error'));
                }
            }
            return;
        }
        // Local mode
        if (!audio.src || audio.src === '') {
            if (state.tracks.length > 0) {
                buildQueueFromCurrentPage();
                playTrack(state.queue[0], false);
            }
            return;
        }
        if (audio.paused) audio.play(); else audio.pause();
    }

    // -------- Audio events --------
    const PLAY_ICON = '<svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><polygon points="5,3 19,12 5,21"/></svg>';
    const PAUSE_ICON = '<svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/></svg>';

    audio.addEventListener('play',  () => {
        if (btnPlay) btnPlay.innerHTML = PAUSE_ICON;
        if (sidebarCover) sidebarCover.classList.add('playing');
        // Start visualizer on first play (user gesture — AudioContext allowed)
        if (state.visualizer !== 'off' && !audioCtx) {
            applyVisualizer();
        }
    });
    audio.addEventListener('pause', () => { if (btnPlay) btnPlay.innerHTML = PLAY_ICON; if (sidebarCover) sidebarCover.classList.remove('playing'); });
    audio.addEventListener('timeupdate', () => {
        if (!audio.duration) return;
        if (elapsedEl) elapsedEl.textContent = fmtTime(audio.currentTime);
        if (progressFill) progressFill.style.width = ((audio.currentTime / audio.duration) * 100) + '%';
    });
    audio.addEventListener('loadedmetadata', () => {
        if (durationEl) durationEl.textContent = fmtTime(audio.duration);
    });
    audio.addEventListener('ended', async () => {
        // MPD mode — MPD handles its own queue, don't interfere
        if (state.isRemote) return;
        const id = state.queue[state.qIndex];
        if (id) {
            try {
                await api('api/tracks.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ action: 'increment_play', 'track_ids[]': id, _csrf: csrf() })
                });
            } catch (e) {}
        }
        nextTrack();
    });

    // -------- Controls --------
    if (btnPlay) btnPlay.addEventListener('click', togglePlay);
    if (btnPrev) btnPrev.addEventListener('click', prevTrack);
    if (btnNext) btnNext.addEventListener('click', nextTrack);
    if (btnMute) btnMute.addEventListener('click', () => {
        if (state.isRemote) {
            // MPD mode — toggle volume 0/previous
            if (window.Remote) {
                if (!state.muted) {
                    state.muted = true;
                    window.Remote.setVolume(0).catch(e => notify('MPD mute: ' + e.message, 'error'));
                    btnMute.style.color = 'var(--accent)';
                } else {
                    state.muted = false;
                    window.Remote.setVolume(state.volume).catch(e => notify('MPD volume: ' + e.message, 'error'));
                    btnMute.style.color = '';
                }
            }
            return;
        }
        state.muted = !state.muted;
        audio.muted = state.muted;
        if (btnMute) btnMute.style.color = state.muted ? 'var(--accent)' : '';
    });
    // -------- Shuffle all tracks (combined algorithm) --------
    // Applies ALL criteria in one pass:
    // 1. random    — Fisher-Yates as base
    // 2. smart     — recently played tracks go to end
    // 3. fair      — each track plays once before repeat (inherent in queue)
    // 4. weighted  — more played = slightly higher priority
    // 5. artists   — no two consecutive tracks by same artist
    async function shuffleAll(force, silent) {
        // На первом запуске (auto-shuffle) state.tracks ещё пуст — force обходит
        // этот guard и позволяет загрузить все треки через API.
        if (!force && !state.tracks.length && !state.allTracksShuffled.length) {
            return notify('Нет треков', 'error');
        }

        // If already shuffled and not forced — unshuffle (return to normal)
        if (state.isShuffled && !force) {
            state.isShuffled = false;
            state.allTracksShuffled = [];
            state.shuffleCache = {};
            state.page = 1;
            if (btnShuffle) btnShuffle.classList.remove('active');
            // Re-enable auto-paging for normal playback
            if (window.Remote && window.Remote._resetAppend) {
                window.Remote._resetAppend();
            }
            if (!silent) notify('Перемешивание отключено', 'info');
            loadLibrary();
            return;
        }

        if (!silent) notify('Загружаю все треки для перемешивания...', 'info');

        try {
            const params = new URLSearchParams({
                page: 1, limit: 10000,
                sort: state.sort, order: state.order,
            });
            if (state.q)              params.set('q', state.q);
            if (state.playlist)       params.set('playlist_id', state.playlist);
            if (state.artistFilter)   params.set('artist', state.artistFilter);
            if (state.albumFilter)    params.set('album',  state.albumFilter);
            // Don't filter by source_id when shuffling — we want ALL tracks
            // regardless of whether we're in local or MPD mode

            const r = await api('api/tracks.php?' + params);
            let allTracks = r.data || [];
            if (!allTracks.length) return notify('Треки не найдены', 'error');

            // === ПЕРЕМЕШИВАНИЕ по выбранному режиму state.shuffleMode ===
            allTracks = shuffleTracks(allTracks, state.shuffleMode);

            state.allTracksShuffled = allTracks;
            state.isShuffled = true;
            state.page = 1;
            if (btnShuffle) btnShuffle.classList.add('active');

            // MPD mode — send entire shuffled queue to MPD using FAST mode
            // (commandList with 'add' — much faster than addid one-by-one for
            // large queues). All tracks are already shuffled in JS, so MPD
            // just plays them in the order we send.
            if (state.isRemote && window.Remote) {
                if (!silent) notify('Отправляю ' + allTracks.length + ' треков в MPD...', 'info');
                const ids = allTracks.map(t => t.id).join(',');
                try {
                    const body = new URLSearchParams({
                        action: 'play_queue',
                        source_id: state.source,
                        ids: ids,
                        start: 0,
                        fast: 1,  // Use commandList for speed (10000 tracks in ~0.1s)
                        _csrf: csrf(),
                    });
                    const r = await api('api/remote.php', { method: 'POST', body });
                    // Sync queue with actually-added tracks
                    if (r && r.success && r.data && r.data.added_ids) {
                        const addedSet = new Set(r.data.added_ids);
                        state.allTracksShuffled = state.allTracksShuffled.filter(t => addedSet.has(t.id));
                        state.queue = state.allTracksShuffled.map(t => t.id);
                        if (r.data.failed > 0) {
                            notify('Перемешано ' + r.data.added + ' треков (пропущено ' + r.data.failed + ')', 'info');
                        } else {
                            notify('Перемешано ' + r.data.added + ' треков, отправлено в MPD', 'info');
                        }
                    }
                    // CRITICAL: mark ALL pages as loaded so auto-paging doesn't
                    // fire and append duplicate/non-shuffled tracks. In shuffle
                    // mode, all tracks are already in MPD queue.
                    // Must call _setAllLoaded AFTER the API call but the order
                    // relative to loadLibrary() doesn't matter anymore —
                    // _setAllLoaded uses a boolean flag, not state.pages.
                    if (window.Remote._setAllLoaded) {
                        window.Remote._setAllLoaded();
                    }
                } catch (e) {
                    notify('Ошибка отправки в MPD: ' + e.message, 'error');
                }
            } else {
                if (!silent) notify('Перемешано ' + allTracks.length + ' треков (' +
                                    (SHUFFLE_LABELS[state.shuffleMode] || state.shuffleMode) + ')', 'info');
            }
            loadLibrary();
        } catch (e) {
            console.error('[player.js] shuffleAll error:', e);
            notify('Ошибка: ' + e.message, 'error');
        }
    }

    // -------- Алгоритмы перемешивания --------
    // Режимы выбираются контекстным меню #shuffle-context-menu (правый клик /
    // долгий тап по кнопке shuffle) и сохраняются в localStorage + настройке
    // shuffle_mode (админ — через api/settings.php). Раньше был захардкожен
    // только combined; теперь работают все 6 режимов.
    const SHUFFLE_LABELS = {
        combined: '🎯 Комбинированное',
        simple:   '🎲 Простое',
        smart:    '🧠 Умное',
        fair:     '⚖️ Справедливое',
        weighted: '📊 Взвешенное',
        artist:   '🎤 По исполнителям',
    };

    // Простое: Fisher–Yates, чистая случайность.
    function shuffleSimple(tracks) {
        const a = tracks.slice();
        for (let i = a.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            const t = a[i]; a[i] = a[j]; a[j] = t;
        }
        return a;
    }

    // Умное: давно не игравшие — раньше. last_played asc (никогда = первыми).
    function shuffleSmart(tracks) {
        return tracks.slice().sort((a, b) => {
            const la = a.last_played ? new Date(a.last_played).getTime() : -1;
            const lb = b.last_played ? new Date(b.last_played).getTime() : -1;
            // -1 (никогда) → первый; иначе возрастание (самый старый — раньше)
            const sa = la < 0 ? -Infinity : la;
            const sb = lb < 0 ? -Infinity : lb;
            if (sa !== sb) return sa - sb;
            return Math.random() - 0.5;
        });
    }

    // Справедливое: реже игравшие — раньше. play_count asc → last_played asc → random.
    function shuffleFair(tracks) {
        return tracks.slice().sort((a, b) => {
            const ca = a.play_count || 0, cb = b.play_count || 0;
            if (ca !== cb) return ca - cb;
            const la = a.last_played ? new Date(a.last_played).getTime() : -1;
            const lb = b.last_played ? new Date(b.last_played).getTime() : -1;
            const sa = la < 0 ? -Infinity : la, sb = lb < 0 ? -Infinity : lb;
            if (sa !== sb) return sa - sb;
            return Math.random() - 0.5;
        });
    }

    // Взвешенное: популярные (чаще играемые) — раньше. play_count desc → random.
    function shuffleWeighted(tracks) {
        return tracks.slice().sort((a, b) => {
            const ca = a.play_count || 0, cb = b.play_count || 0;
            if (ca !== cb) return cb - ca;
            return Math.random() - 0.5;
        });
    }

    // По исполнителям: случайный порядок, затем перестановка так, чтобы никакие
    // два трека одного артиста не шли подряд (best-effort, жадно).
    function shuffleArtist(tracks) {
        return rearrangeByArtist(shuffleSimple(tracks));
    }

    // Комбинированное: скоринг smart(0-100)+weighted(0-30)+random(0-50), сортировка
    // по убыванию, затем перестановка по артистам.
    function shuffleCombined(tracks) {
        if (tracks.length < 2) return tracks;
        const now = Date.now();
        const scored = tracks.map(t => {
            const lastPlayed = t.last_played ? new Date(t.last_played).getTime() : 0;
            const daysSincePlayed = (now - lastPlayed) / (1000 * 60 * 60 * 24);
            const smartScore    = Math.min(100, daysSincePlayed * 2);
            const weightedScore = Math.min(30, (t.play_count || 0) * 0.6);
            const randomScore   = Math.random() * 50;
            return { track: t, score: smartScore + weightedScore + randomScore };
        });
        scored.sort((a, b) => b.score - a.score);
        return rearrangeByArtist(scored.map(s => s.track));
    }

    // Диспетчер: выбирает алгоритм по mode (по умолчанию state.shuffleMode).
    function shuffleTracks(tracks, mode) {
        if (!tracks || tracks.length < 2) return tracks || [];
        mode = mode || state.shuffleMode || 'combined';
        switch (mode) {
            case 'simple':   return shuffleSimple(tracks);
            case 'smart':    return shuffleSmart(tracks);
            case 'fair':     return shuffleFair(tracks);
            case 'weighted': return shuffleWeighted(tracks);
            case 'artist':   return shuffleArtist(tracks);
            case 'combined':
            default:         return shuffleCombined(tracks);
        }
    }

    function rearrangeByArtist(tracks) {
        if (tracks.length < 2) return tracks;
        const result = [];
        const remaining = [...tracks];
        let lastArtist = '';

        while (remaining.length > 0) {
            // Find next track with different artist
            let idx = remaining.findIndex(t => (t.artist || 'Unknown') !== lastArtist);
            if (idx === -1) {
                // No different artist available — take first
                idx = 0;
            }
            const track = remaining.splice(idx, 1)[0];
            result.push(track);
            lastArtist = track.artist || 'Unknown';
        }
        return result;
    }

    // Shuffle button: left-click = toggle shuffle; right-click / long-press = меню режимов
    if (btnShuffle) {
        btnShuffle.addEventListener('click', () => shuffleAll());
        btnShuffle.addEventListener('contextmenu', e => {
            e.preventDefault();
            showShuffleMenu(e.clientX, e.clientY);
        });
        // Долгий тап (touch) — меню режимов
        let _tTimer = null, _tx = 0, _ty = 0;
        btnShuffle.addEventListener('touchstart', e => {
            if (!e.touches[0]) return;
            _tx = e.touches[0].clientX; _ty = e.touches[0].clientY;
            _tTimer = setTimeout(() => showShuffleMenu(_tx, _ty), 500);
        }, { passive: true });
        const _cancelTap = () => { if (_tTimer) { clearTimeout(_tTimer); _tTimer = null; } };
        btnShuffle.addEventListener('touchend', _cancelTap);
        btnShuffle.addEventListener('touchmove', _cancelTap, { passive: true });
    }

    // -------- Меню выбора режима перемешивания (#shuffle-context-menu) --------
    function showShuffleMenu(x, y) {
        const menu = document.getElementById('shuffle-context-menu');
        if (!menu) return;
        menu.querySelectorAll('.context-menu-item').forEach(it => {
            it.classList.toggle('active', it.dataset.mode === state.shuffleMode);
        });
        menu.style.display = 'block';
        const rect = menu.getBoundingClientRect();
        const px = Math.max(8, Math.min(x, window.innerWidth - rect.width - 8));
        const py = Math.max(8, Math.min(y, window.innerHeight - rect.height - 8));
        menu.style.left = px + 'px';
        menu.style.top = py + 'px';
    }
    function hideShuffleMenu() {
        const menu = document.getElementById('shuffle-context-menu');
        if (menu) { menu.style.display = 'none'; menu.style.left = ''; menu.style.top = ''; }
    }
    async function setShuffleMode(mode) {
        if (!SHUFFLE_LABELS[mode]) return;
        state.shuffleMode = mode;
        try { localStorage.setItem('mp.shuffleMode', mode); } catch (e) {}
        // Сохранить в настройках (только админ — иначе 403, игнорируем)
        const u = window.__USER__;
        if (u && u.role === 'admin') {
            try {
                const body = new URLSearchParams({ shuffle_mode: mode, _csrf: csrf() });
                await api('api/settings.php', { method: 'POST', body });
            } catch (e) { /* не критично — режим применён локально */ }
        }
        notify('Режим перемешивания: ' + SHUFFLE_LABELS[mode], 'info');
        // Если уже перемешано — пересовать с новым режимом
        if (state.isShuffled) shuffleAll(true);
    }
    document.addEventListener('click', e => {
        if (!e.target || !e.target.closest) return;
        const item = e.target.closest('#shuffle-context-menu .context-menu-item');
        if (item) {
            e.preventDefault();
            setShuffleMode(item.dataset.mode);
            hideShuffleMenu();
            return;
        }
        const menu = document.getElementById('shuffle-context-menu');
        if (menu && menu.style.display === 'block'
            && !e.target.closest('#shuffle-context-menu')
            && !e.target.closest('#btn-shuffle')) {
            hideShuffleMenu();
        }
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') hideShuffleMenu(); });
    document.addEventListener('scroll', hideShuffleMenu, true);
    if (btnRepeat) btnRepeat.addEventListener('click', () => {
        const modes = ['none','one','all'];
        const i = modes.indexOf(state.repeat);
        state.repeat = modes[(i + 1) % modes.length];
        if (btnRepeat) btnRepeat.classList.toggle('active', state.repeat !== 'none');
        // MPD mode — send repeat to MPD
        if (state.isRemote && window.Remote) {
            const mpdRepeat = state.repeat !== 'none' ? 1 : 0;
            window.Remote.setRepeat(mpdRepeat);
        }
        notify('Повтор: ' + state.repeat, 'info');
    });

    // Progress bar — click + drag
    if (progressBar) {
        function seekFromEvent(e) {
            const rect = progressBar.getBoundingClientRect();
            const pct = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
            if (state.isRemote) {
                // MPD mode — seek by percent + song position
                if (window.Remote) {
                    const percent = pct * 100;
                    const pos = state.mpdSongPos || 0;
                    const body = new URLSearchParams({ action: 'seek', source_id: state.source, pos: pos, percent: percent, _csrf: csrf() });
                    fetch('api/remote.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf() }, body })
                        .then(() => { if (window.Remote.pollStatus) setTimeout(() => window.Remote.pollStatus(), 100); })
                        .catch(e => notify('Ошибка перемотки: ' + e.message, 'error'));
                }
                return;
            }
            if (!audio.duration) return;
            audio.currentTime = pct * audio.duration;
        }
        progressBar.addEventListener('click', seekFromEvent);
        let seekDragging = false;
        progressBar.addEventListener('mousedown', e => { seekDragging = true; seekFromEvent(e); e.preventDefault(); });
        document.addEventListener('mousemove', e => { if (seekDragging) seekFromEvent(e); });
        document.addEventListener('mouseup', () => { seekDragging = false; });
        let seekTouching = false;
        progressBar.addEventListener('touchstart', e => { seekTouching = true; if (e.touches[0]) seekFromEvent(e.touches[0]); e.preventDefault(); }, { passive: false });
        document.addEventListener('touchmove', e => { if (seekTouching && e.touches[0]) { seekFromEvent(e.touches[0]); e.preventDefault(); } }, { passive: false });
        document.addEventListener('touchend', () => { seekTouching = false; });
    }

    // Volume slider — click + drag
    if (volumeSlider) {
        function setVolumeFromEvent(e) {
            const rect = volumeSlider.getBoundingClientRect();
            const pct = Math.max(0, Math.min(100, ((e.clientX - rect.left) / rect.width) * 100));
            state.volume = Math.round(pct);
            if (volumeFill) volumeFill.style.width = state.volume + '%';
            localStorage.setItem('mp.vol', String(state.volume));
            if (state.isRemote) {
                // MPD mode — set MPD volume
                if (window.Remote) window.Remote.setVolume(state.volume);
                return;
            }
            audio.volume = state.volume / 100;
        }
        volumeSlider.addEventListener('click', setVolumeFromEvent);
        let volumeDragging = false;
        volumeSlider.addEventListener('mousedown', e => { volumeDragging = true; setVolumeFromEvent(e); e.preventDefault(); });
        document.addEventListener('mousemove', e => { if (volumeDragging) setVolumeFromEvent(e); });
        document.addEventListener('mouseup', () => { volumeDragging = false; });
        let volumeTouching = false;
        volumeSlider.addEventListener('touchstart', e => { volumeTouching = true; if (e.touches[0]) setVolumeFromEvent(e.touches[0]); e.preventDefault(); }, { passive: false });
        document.addEventListener('touchmove', e => { if (volumeTouching && e.touches[0]) { setVolumeFromEvent(e.touches[0]); e.preventDefault(); } }, { passive: false });
        document.addEventListener('touchend', () => { volumeTouching = false; });
    }

    // -------- Search (debounced) --------
    let searchTimer;
    if (searchInput) searchInput.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            state.q = searchInput.value.trim();
            state.page = 1;
            // Reset shuffle mode on new search
            state.isShuffled = false;
            state.allTracksShuffled = [];
            if (btnShuffle) btnShuffle.classList.remove('active');
            loadLibrary();
        }, 300);
    });

    // -------- Session keep-alive (v7.97.11) --------
    // Каждые 5 мин пингуем api/ping.php — продлеваем серверную сессию (сбрасываем
    // gc-таймер session-файла), пока страница плеера открыта. Иначе при долгой
    // паузе (>24мин на хостингах с дефолтным session.gc_maxlifetime) сессия
    // умирает → api/stream.php возвращает 401 → воспроизведение не возобновляется
    // после паузы, и приходится перезагружать страницу + входить снова.
    setInterval(() => {
        fetch('api/ping.php', { method: 'GET' }).catch(() => {});
    }, 5 * 60 * 1000);

    // -------- Source switch --------
    if (sourceSelect) sourceSelect.addEventListener('change', () => {
        state.source = sourceSelect.value;
        const opt = sourceSelect.options[sourceSelect.selectedIndex];
        state.isRemote = !!(opt && opt.dataset.type === 'mpd');
        if (state.isRemote && window.Remote) window.Remote.activate(state.source);
        else if (window.Remote) window.Remote.deactivate();
    });

    // -------- Sidebar nav (playlists) --------
    $$('.nav-item[data-section]').forEach(item => {
        item.addEventListener('click', () => {
            const newPlaylist = item.dataset.playlist || '';
            // If clicking the same section — don't reset anything
            if (state.playlist === newPlaylist && state.artistFilter === '' && state.albumFilter === '') return;
            $$('.nav-item').forEach(x => x.classList.remove('active'));
            item.classList.add('active');
            state.playlist = newPlaylist;
            state.artistFilter = '';
            state.albumFilter = '';
            state.page = 1;
            // Reset shuffle — it was for a different playlist/context
            state.isShuffled = false;
            state.allTracksShuffled = [];
            state.shuffleCache = {};
            if (btnShuffle) btnShuffle.classList.remove('active');
            loadLibrary();
        });
    });
    $$('.playlist-item').forEach(item => {
        item.addEventListener('click', () => {
            const newPlaylist = item.dataset.playlist || '';
            if (state.playlist === newPlaylist) return;
            $$('.playlist-item').forEach(x => x.classList.remove('active'));
            $$('.nav-item').forEach(x => x.classList.remove('active'));
            item.classList.add('active');
            state.playlist = newPlaylist;
            state.artistFilter = '';
            state.albumFilter = '';
            state.page = 1;
            // Reset shuffle — it was for a different playlist/context
            state.isShuffled = false;
            state.allTracksShuffled = [];
            state.shuffleCache = {};
            if (btnShuffle) btnShuffle.classList.remove('active');
            loadLibrary();
        });
    });

    // -------- View toggle --------
    $$('.view-btn').forEach(b => {
        b.addEventListener('click', () => {
            $$('.view-btn').forEach(x => x.classList.remove('active'));
            b.classList.add('active');
            state.view = b.dataset.view;
            localStorage.setItem('mp.view', state.view);
            renderLibrary();
        });
        b.classList.toggle('active', b.dataset.view === state.view);
    });

    // -------- Sort selector --------
    const sortSelect = $('#sort-select');
    const sortOrderBtn = $('#sort-order-btn');
    const sortOrderIcon = $('#sort-order-icon');

    // Иконки: asc (по возрастанию) / desc (по убыванию)
    const SORT_ASC_ICON  = '<path d="M3 6h18v2H3V6zm0 5h12v2H3v-2zm0 5h6v2H3v-2z"/>';
    const SORT_DESC_ICON = '<path d="M3 6h6v2H3V6zm0 5h12v2H3v-2zm0 5h18v2H3v-2z"/>';

    if (sortSelect) {
        // Установить текущее значение из state
        sortSelect.value = state.sort;
        sortSelect.addEventListener('change', () => {
            state.sort = sortSelect.value;
            localStorage.setItem('mp.sort', state.sort);
            state.page = 1;
            // Сбросить shuffle — старый перемешанный порядок неактуален
            state.isShuffled = false;
            state.allTracksShuffled = [];
            state.shuffleCache = {};
            if (btnShuffle) btnShuffle.classList.remove('active');
            loadLibrary();
        });
    }
    if (sortOrderBtn) {
        // Установить иконку из state
        if (sortOrderIcon) sortOrderIcon.innerHTML = state.order === 'asc' ? SORT_ASC_ICON : SORT_DESC_ICON;
        sortOrderBtn.addEventListener('click', () => {
            state.order = state.order === 'asc' ? 'desc' : 'asc';
            localStorage.setItem('mp.order', state.order);
            if (sortOrderIcon) sortOrderIcon.innerHTML = state.order === 'asc' ? SORT_ASC_ICON : SORT_DESC_ICON;
            state.page = 1;
            state.isShuffled = false;
            state.allTracksShuffled = [];
            state.shuffleCache = {};
            if (btnShuffle) btnShuffle.classList.remove('active');
            loadLibrary();
        });
    }

    // -------- Theme toggle --------
    if (themeToggle) themeToggle.addEventListener('click', () => {
        const themes = ['dark','light','orange'];
        const i = themes.indexOf(state.theme);
        state.theme = themes[(i + 1) % themes.length];
        document.documentElement.dataset.theme = state.theme;
        localStorage.setItem('mp.theme', state.theme);
    });

    // -------- Visualizer (31 modes: 21 Canvas 2D + 10 WebGL) --------
    // Canvas 2D: off + 8 старых + 12 новых
    // WebGL: 6 Three.js + 4 GLSL (управляются через window.WebGLViz)
    const VIS_MODES = [
        'off',
        // Оригинальные Canvas 2D (оставшиеся)
        'bars', 'mirror', 'techno', 'retro',
        // GLSL-переделки (бывшие Canvas 2D → теперь Raw GLSL)
        'glsl_wave', 'glsl_circle', 'glsl_particles', 'glsl_spiral', 'glsl_plasma2',
        'glsl_melodic', 'glsl_spectrum_circle',
        'glsl_liquid', 'glsl_geo_pulse', 'glsl_parallax',
        // WebGL (Three.js)
        '3d_tunnel',
        '3d_nebula', '3d_kaleidoscope',
        // WebGL (Raw GLSL)
        'glsl_plasma', 'glsl_fractal',
        'glsl_aurora', 'glsl_voronoi'
    ];
    const VIS_LABELS = {
        off: '🚫 Выключить',
        // Оригинальные Canvas 2D
        bars: '📊 Столбики',
        mirror: '🪞 Зеркало',
        techno: '🎛️ Техно биты',
        retro: '🌌 Ретрофутуризм',
        // GLSL-переделки (бывшие Canvas 2D)
        'glsl_wave': '〰️ Волна (GLSL)',
        'glsl_circle': '⭕ Круг (GLSL)',
        'glsl_particles': '✨ Частицы (GLSL)',
        'glsl_spiral': '🌀 Спираль (GLSL)',
        'glsl_plasma2': '🌊 Плазма (GLSL)',
        'glsl_melodic': '🎶 Мелодичные вибрации (GLSL)',
        'glsl_spectrum_circle': '⭕ Круговой аудиоспектр (GLSL)',
        'glsl_liquid': '💧 Жидкий бит (GLSL)',
        'glsl_geo_pulse': '⬡ Геометрический пульс (GLSL)',
        'glsl_parallax': '〰️ Параллакс волны (GLSL)',
        // WebGL (Three.js)
        '3d_tunnel': '🚀 3D Космос (WebGL)',
        '3d_nebula': '🌌 3D Туманность (WebGL)',
        '3d_kaleidoscope': '🎨 3D Калейдоскоп (WebGL)',
        // WebGL (Raw GLSL)
        'glsl_plasma': '🌊 GLSL Плазма',
        'glsl_fractal': '🌌 GLSL Фрактал',
        'glsl_aurora': '🌠 GLSL Северное сияние',
        'glsl_voronoi': '🔬 GLSL Ворономи'
    };

    // Проверка: является ли режим WebGL визуализатором.
    // ВАЖНО: статическая проверка по префиксу работает ДО загрузки
    // visualizers-webgl.js (lazy-load). Если зависеть от window.WebGLViz,
    // то при первом выборе 3d_*/glsl_* режима ветка WebGL не выполнится,
    // lazy-load не сработает, и визуализатор никогда не запустится.
    function isWebGLMode(mode) {
        if (!mode) return false;
        if (mode.indexOf('3d_') === 0 || mode.indexOf('glsl_') === 0) return true;
        return !!(window.WebGLViz && window.WebGLViz.isWebGLMode(mode));
    }

    const vizDropdown = $('#viz-dropdown');

    // Построить dropdown со всеми режимами, с разделителями категорий
    function buildVizDropdown() {
        if (!vizDropdown) return;
        let html = '';
        let lastCategory = null;
        VIS_MODES.forEach(mode => {
            // Определить категорию
            let category = 'canvas2d';
            if (mode === 'off') category = 'off';
            else if (mode.startsWith('3d_')) category = 'webgl3d';
            else if (mode.startsWith('glsl_')) category = 'glsl';

            // Разделитель перед новой категорией
            if (category !== lastCategory && lastCategory !== null) {
                html += '<div class="viz-dropdown-separator"></div>';
            }
            lastCategory = category;

            // Заголовок категории
            if (category === 'off' && mode === 'off') {
                // off без заголовка
            } else if (category !== lastCategory || (mode === VIS_MODES[1] && lastCategory === 'canvas2d')) {
                // Пропускаем — заголовки добавляются ниже
            }

            const cls = mode === 'off' ? 'viz-dropdown-item off-item' : 'viz-dropdown-item';
            const active = state.visualizer === mode ? ' active' : '';
            let label = VIS_LABELS[mode];
            // Добавить бейдж WebGL
            if (category === 'webgl3d' || category === 'glsl') {
                label += ' <span class="viz-badge">WebGL</span>';
            }
            html += '<div class="' + cls + active + '" data-viz="' + mode + '">' +
                    label + '</div>';
        });
        vizDropdown.innerHTML = html;
        // Обработчики клика
        $$('.viz-dropdown-item', vizDropdown).forEach(item => {
            item.addEventListener('click', () => {
                state.visualizer = item.dataset.viz;
                applyVisualizer();
                // notify убран — applyVisualizer сам показывает уведомление
                // (особенно для WebGL, где нужна асинхронная загрузка Three.js)
                if (vizDropdown) vizDropdown.style.display = 'none';
                updateVizDropdownActive();
            });
        });
    }

    function updateVizDropdownActive() {
        if (!vizDropdown) return;
        $$('.viz-dropdown-item', vizDropdown).forEach(item => {
            item.classList.toggle('active', item.dataset.viz === state.visualizer);
        });
    }

    if (vizToggle) vizToggle.addEventListener('click', (e) => {
        e.stopPropagation();
        if (!vizDropdown) return;
        const isOpen = vizDropdown.style.display === 'block';
        vizDropdown.style.display = isOpen ? 'none' : 'block';
        if (!isOpen) {
            updateVizDropdownActive();
        }
    });

    // Клик вне меню — закрыть
    document.addEventListener('click', (e) => {
        if (vizDropdown && vizDropdown.style.display === 'block') {
            if (!e.target.closest('.viz-wrapper')) {
                vizDropdown.style.display = 'none';
            }
        }
    });

    buildVizDropdown();

    function applyVisualizer() {
        if (state.visualizer === 'off') {
            if (vizToggle) vizToggle.classList.remove('active');
            if (vizOverlay) vizOverlay.classList.remove('active');
            stopVisualizer();
            // Также остановить WebGL визуализатор
            if (window.WebGLViz && window.WebGLViz.isActive()) {
                window.WebGLViz.stop();
            }
            notify('Визуализация выключена', 'info');
            return;
        }
        if (isWebGLMode(state.visualizer)) {
            // P2-5: ленивая загрузка WebGL-бандла (~663 КБ) при первом использовании
            // вместо eager-загрузки на каждый page load. Loader — no-op, если
            // window.WebGLViz уже определён (например, при второй активации или
            // когда legacy-скрипт загружен напрямую).
            var startWebGL = function () {
                if (!window.WebGLViz) {
                    notify('WebGL-бандл не загрузился. Проверьте консоль (F12).', 'error');
                    state.visualizer = 'off';
                    if (vizToggle) vizToggle.classList.remove('active');
                    if (vizOverlay) vizOverlay.classList.remove('active');
                    return;
                }
                if (vizToggle) vizToggle.classList.add('active');
                if (vizOverlay) vizOverlay.classList.add('active');
                // Остановить Canvas 2D визуализатор
                stopVisualizer();
                // Инициализировать audioCtx если ещё не было
                if (!audioCtx) {
                    try {
                        audioCtx = new (window.AudioContext || window.webkitAudioContext)();
                        sourceNode = audioCtx.createMediaElementSource(audio);
                        analyser = audioCtx.createAnalyser();
                        analyser.fftSize = 256;
                        sourceNode.connect(analyser);
                        analyser.connect(audioCtx.destination);
                    } catch (e) { console.warn('Web Audio init failed', e); return; }
                }
                if (audioCtx.state === 'suspended') audioCtx.resume();
                // Скрыть Canvas 2D
                if (vizCanvas) vizCanvas.style.display = 'none';
                // Запустить WebGL визуализатор
                if (state.visualizer.indexOf('3d_') === 0) {
                    notify('Загрузка Three.js...', 'info');
                } else {
                    notify('Запуск GLSL-шейдера...', 'info');
                }
                window.WebGLViz.start(state.visualizer, audioCtx, analyser).then(ok => {
                    if (!ok) {
                        notify('Не удалось запустить WebGL визуализатор', 'error');
                        state.visualizer = 'off';
                        if (vizToggle) vizToggle.classList.remove('active');
                        if (vizOverlay) vizOverlay.classList.remove('active');
                    } else {
                        notify('Визуализация: ' + VIS_LABELS[state.visualizer], 'info');
                    }
                });
            };  // конец startWebGL
            // P2-5: ленивая загрузка visualizers-webgl.js при первом использовании, затем старт.
            (window.__loadWebGLViz ? window.__loadWebGLViz().then(startWebGL) : startWebGL());
        } else {
            // Canvas 2D визуализатор
            if (vizToggle) vizToggle.classList.add('active');
            if (vizOverlay) vizOverlay.classList.add('active');
            // Остановить WebGL визуализатор если был активен
            if (window.WebGLViz && window.WebGLViz.isActive()) {
                window.WebGLViz.stop();
            }
            startVisualizer();
            notify('Визуализация: ' + VIS_LABELS[state.visualizer], 'info');
        }
    }

    let audioCtx, analyser, sourceNode, visRaf;
    let visParticles = [];

    function startVisualizer() {
        if (!audioCtx) {
            try {
                // crossOrigin must be set BEFORE audio.src — do it in playTrack()
                // Don't set it here, it's already set if visualizer is active
                audioCtx = new (window.AudioContext || window.webkitAudioContext)();
                sourceNode = audioCtx.createMediaElementSource(audio);
                analyser = audioCtx.createAnalyser();
                analyser.fftSize = 256;
                sourceNode.connect(analyser);
                analyser.connect(audioCtx.destination);
            } catch (e) { console.warn('Web Audio init failed', e); return; }
        }
        if (audioCtx.state === 'suspended') audioCtx.resume();
        if (!vizCanvas) return;
        vizCanvas.style.display = 'block';
        vizCanvas.width = window.innerWidth;
        vizCanvas.height = window.innerHeight;
        // Canvas уже внутри .visualizer div (см. index.php) — appendChild не нужен
        const ctx = vizCanvas.getContext('2d');
        const buf = new Uint8Array(analyser.frequencyBinCount);

        // Helper: average frequency for a range
        function getAvgFreq(start, end) {
            let sum = 0;
            const s = Math.floor(start), e = Math.floor(end);
            for (let i = s; i < e && i < buf.length; i++) sum += buf[i];
            return sum / Math.max(1, e - s);
        }

        function draw() {
            if (state.visualizer === 'off') return;
            visRaf = requestAnimationFrame(draw);
            analyser.getByteFrequencyData(buf);

            const bl = buf.length;
            const W = vizCanvas.width, H = vizCanvas.height;

            // Particles mode uses trails (semi-transparent overlay instead of full clear)
            if (state.visualizer === 'particles') {
                ctx.fillStyle = 'rgba(10, 10, 15, 0.15)';
                ctx.fillRect(0, 0, W, H);
            } else {
                ctx.clearRect(0, 0, W, H);
            }

            // Reset shadow for modes that don't use it
            ctx.shadowBlur = 0;

            switch (state.visualizer) {
                case 'bars': {
                    const barW = (W / bl) * 2.5;
                    const maxH = H * 0.6;
                    let x = 0;
                    ctx.shadowBlur = 15;
                    ctx.shadowColor = 'rgba(255, 136, 0, 0.5)';
                    for (let i = 0; i < bl; i++) {
                        const barH = (buf[i] / 255) * maxH;
                        if (barH < 2) { x += barW; continue; }
                        const grad = ctx.createLinearGradient(0, H, 0, H - maxH);
                        grad.addColorStop(0, '#00ff88');
                        grad.addColorStop(0.3, '#88ff00');
                        grad.addColorStop(0.6, '#ffaa00');
                        grad.addColorStop(1, '#ff0044');
                        ctx.fillStyle = grad;
                        // Rounded top
                        ctx.beginPath();
                        const r = Math.min(barW / 2, 4);
                        ctx.moveTo(x, H);
                        ctx.lineTo(x, H - barH + r);
                        ctx.quadraticCurveTo(x, H - barH, x + r, H - barH);
                        ctx.lineTo(x + barW - 1 - r, H - barH);
                        ctx.quadraticCurveTo(x + barW - 1, H - barH, x + barW - 1, H - barH + r);
                        ctx.lineTo(x + barW - 1, H);
                        ctx.closePath();
                        ctx.fill();
                        // Reflection
                        ctx.shadowBlur = 0;
                        ctx.globalAlpha = 0.2;
                        ctx.fillRect(x, H, barW - 1, barH * 0.3);
                        ctx.globalAlpha = 1;
                        ctx.shadowBlur = 15;
                        x += barW;
                    }
                    ctx.shadowBlur = 0;
                    break;
                }
                case 'mirror': {
                    const cy = H / 2;
                    const barW = W / (bl / 2);
                    const maxA = cy * 0.9;
                    ctx.shadowBlur = 10;
                    for (let i = 0; i < bl / 2; i++) {
                        const amp = (buf[i] / 255) * maxA;
                        const x = i * barW;
                        const hue = (i / (bl / 2)) * 180 + 180;
                        const sat = 70 + (buf[i] / 255) * 30;
                        ctx.shadowColor = 'hsla(' + hue + ',' + sat + '%,50%,0.4)';
                        const gT = ctx.createLinearGradient(x, cy - amp, x, cy);
                        gT.addColorStop(0, 'hsla(' + hue + ',' + sat + '%,50%,0.95)');
                        gT.addColorStop(1, 'hsla(' + hue + ',' + sat + '%,65%,0.7)');
                        ctx.fillStyle = gT;
                        ctx.fillRect(x, cy - amp, barW - 1, amp);
                        const gB = ctx.createLinearGradient(x, cy, x, cy + amp);
                        gB.addColorStop(0, 'hsla(' + hue + ',' + sat + '%,65%,0.7)');
                        gB.addColorStop(1, 'hsla(' + hue + ',' + sat + '%,50%,0.95)');
                        ctx.fillStyle = gB;
                        ctx.fillRect(x, cy, barW - 1, amp);
                    }
                    ctx.shadowBlur = 0;
                    break;
                }

                // ===== НОВЫЕ ВИЗУАЛИЗАТОРЫ =====





                case 'techno': {
                    // Техно биты — сетка из пульсирующих квадратов
                    const time = Date.now() * 0.002;
                    const cols = 16, rows = 10;
                    const cellW = W / cols, cellH = H / rows;
                    ctx.shadowBlur = 8;
                    for (let row = 0; row < rows; row++) {
                        for (let col = 0; col < cols; col++) {
                            const fi = (col + row * cols) % bl;
                            const v = buf[fi] / 255;
                            const pulse = (Math.sin(time + col * 0.3 + row * 0.5) + 1) * 0.5;
                            const intensity = v * (0.5 + pulse * 0.5);
                            if (intensity < 0.05) continue;
                            const hue = (col * 8 + time * 30) % 360;
                            ctx.shadowColor = 'hsla(' + hue + ', 90%, 60%, ' + intensity + ')';
                            ctx.fillStyle = 'hsla(' + hue + ', 90%, 55%, ' + intensity + ')';
                            const size = intensity * 0.7;
                            const px = col * cellW + cellW * (0.5 - size / 2);
                            const py = row * cellH + cellH * (0.5 - size / 2);
                            ctx.fillRect(px, py, cellW * size, cellH * size);
                        }
                    }
                    ctx.shadowBlur = 0;
                    break;
                }



                case 'retro': {
                    // Ретрофутуризм — неоновая сетка с горизонтом
                    const time = Date.now() * 0.001;
                    const bass = getAvgFreq(0, bl * 0.1);
                    const horizon = H * 0.55;
                    // Небо — градиент
                    const skyGrad = ctx.createLinearGradient(0, 0, 0, horizon);
                    skyGrad.addColorStop(0, 'rgba(20, 5, 40, 0.3)');
                    skyGrad.addColorStop(1, 'rgba(255, 50, 150, 0.15)');
                    ctx.fillStyle = skyGrad;
                    ctx.fillRect(0, 0, W, horizon);
                    // Солнце
                    const sunR = 80 + (bass / 255) * 30;
                    const sunGrad = ctx.createLinearGradient(0, horizon - sunR, 0, horizon + sunR * 0.3);
                    sunGrad.addColorStop(0, '#ff006e');
                    sunGrad.addColorStop(0.5, '#ff8e00');
                    sunGrad.addColorStop(1, '#ffe600');
                    ctx.fillStyle = sunGrad;
                    ctx.beginPath();
                    ctx.arc(W / 2, horizon, sunR, Math.PI, 0);
                    ctx.fill();
                    // Горизонтальная сетка
                    ctx.strokeStyle = 'rgba(255, 0, 200, 0.6)';
                    ctx.lineWidth = 1.5;
                    ctx.shadowBlur = 8;
                    ctx.shadowColor = 'rgba(255, 0, 200, 0.8)';
                    // Горизонтальные линии (перспективные)
                    for (let i = 0; i < 15; i++) {
                        const t = i / 15;
                        const y = horizon + Math.pow(t, 2) * (H - horizon);
                        const offset = (time * 0.5 + t) % 1;
                        const yOff = horizon + Math.pow(offset, 2) * (H - horizon);
                        ctx.beginPath();
                        ctx.moveTo(0, yOff);
                        ctx.lineTo(W, yOff);
                        ctx.stroke();
                    }
                    // Вертикальные линии
                    for (let i = -10; i <= 10; i++) {
                        ctx.beginPath();
                        ctx.moveTo(W / 2 + i * 30, horizon);
                        ctx.lineTo(W / 2 + i * 200, H);
                        ctx.stroke();
                    }
                    ctx.shadowBlur = 0;
                    break;
                }




            }
        }
        draw();
    }
    function stopVisualizer() {
        if (visRaf) cancelAnimationFrame(visRaf);
        visRaf = null;
        visParticles = [];
        if (vizCanvas) {
            const ctx = vizCanvas.getContext('2d');
            if (ctx) ctx.clearRect(0, 0, vizCanvas.width, vizCanvas.height);
            vizCanvas.style.display = 'none';
        }
        // Также остановить WebGL визуализатор
        if (window.WebGLViz && window.WebGLViz.isActive()) {
            window.WebGLViz.stop();
        }
    }

    // Do NOT auto-start visualizer on load — browsers block AudioContext
    // before a user gesture. Visualizer starts on first play click instead.
    // If saved mode was active, just highlight the button — actual start on first play.
    if (state.visualizer !== 'off') {
        if (vizToggle) vizToggle.classList.add('active');
        // Will be started by audio 'play' event (user gesture)
    }

    // -------- Select all / shuffle all / to playlist --------
    if (selectAllBtn) selectAllBtn.addEventListener('click', () => {
        const allSelected = state.tracks.length > 0 && state.tracks.every(t => state.selected.has(t.id));
        if (allSelected) {
            state.tracks.forEach(t => state.selected.delete(t.id));
            notify('Снято выделение', 'info');
        } else {
            state.tracks.forEach(t => state.selected.add(t.id));
            notify('Выделено ' + state.tracks.length + ' треков', 'success');
        }
        renderLibrary();
    });

    if (shuffleAllBtn) shuffleAllBtn.addEventListener('click', shuffleAll);

    if (toPlaylistBtn) toPlaylistBtn.addEventListener('click', async () => {
        if (!state.selected.size) return notify('Сначала выделите треки', 'error');
        const modal = $('#add-to-playlist-modal');
        const list = $('#playlist-select-list');
        if (!modal || !list) return;
        list.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
        modal.classList.add('active');
        try {
            const r = await api('api/playlists.php');
            const userPlaylists = (r.data || []).filter(p => !p.is_system);
            if (!userPlaylists.length) {
                list.innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-secondary)">Нет плейлистов. Создайте в <a href="playlists_manager.php" style="color:var(--accent)">редакторе</a>.</div>';
                return;
            }
            list.innerHTML = userPlaylists.map(p => '<div class="playlist-option" data-id="' + p.id + '"><span>' + escapeHtml(p.name) + '</span><small>' + p.tracks_count + ' треков</small></div>').join('');
            $$('.playlist-option', list).forEach(opt => {
                opt.addEventListener('click', async () => {
                    const pid = parseInt(opt.dataset.id, 10);
                    const body = new URLSearchParams({ action: 'add_to_playlist', target_playlist_id: pid, _csrf: csrf() });
                    state.selected.forEach(id => body.append('track_ids[]', id));
                    try {
                        await api('api/tracks.php', { method: 'POST', body });
                        notify('Добавлено ' + state.selected.size + ' треков', 'success');
                        state.selected.clear();
                        modal.classList.remove('active');
                        renderLibrary();
                    } catch (e) { notify(e.message, 'error'); }
                });
            });
        } catch (e) { notify(e.message, 'error'); }
    });

    // -------- Modal close --------
    $$('[data-close-modal]').forEach(b => b.addEventListener('click', () => {
        $$('.modal-overlay').forEach(m => m.classList.remove('active'));
    }));
    $$('.modal-overlay').forEach(m => m.addEventListener('click', e => {
        if (e.target === m) m.classList.remove('active');
    }));

    // -------- Hotkeys --------
    document.addEventListener('keydown', e => {
        const t = e.target;
        if (t.tagName === 'INPUT' && t.type !== 'range' && t.type !== 'checkbox' ||
            t.tagName === 'TEXTAREA' || t.isContentEditable) return;
        switch (e.key) {
            case ' ': e.preventDefault(); togglePlay(); break;
            case 'ArrowLeft': prevTrack(); break;
            case 'ArrowRight': nextTrack(); break;
            case 'ArrowUp': e.preventDefault();
                state.volume = Math.min(100, state.volume + 5);
                audio.volume = state.volume / 100;
                if (volumeFill) volumeFill.style.width = state.volume + '%';
                localStorage.setItem('mp.vol', String(state.volume));
                break;
            case 'ArrowDown': e.preventDefault();
                state.volume = Math.max(0, state.volume - 5);
                audio.volume = state.volume / 100;
                if (volumeFill) volumeFill.style.width = state.volume + '%';
                localStorage.setItem('mp.vol', String(state.volume));
                break;
            case 'm': case 'M': if (btnMute) btnMute.click(); break;
            case 's': case 'S': if (btnShuffle) btnShuffle.click(); break;
            case 'r': case 'R': if (btnRepeat) btnRepeat.click(); break;
            case '/': e.preventDefault(); if (searchInput) searchInput.focus(); break;
            case 'Escape': $$('.modal-overlay').forEach(m => m.classList.remove('active')); break;
        }
    });

    // -------- Lyrics --------
    const lyricsModal = $('#lyrics-modal');
    const lyricsContent = $('#lyrics-content');
    const lyricsSearchBtn = $('#lyrics-search-btn');
    const lyricsTranslateBtn = $('#lyrics-translate-btn');
    const lyricsClearBtn = $('#lyrics-clear-btn');
    let currentLyricsTrackId = 0;

    // Open lyrics modal for any track (from card icon or player bar)
    async function openLyricsForTrack(trackId) {
        currentLyricsTrackId = trackId;
        const t = findTrack(trackId);
        if (!t) return;

        lyricsModal.classList.add('active');
        lyricsContent.innerHTML = '<div style="text-align:center;padding:40px"><div class="spinner" style="display:inline-block"></div></div>';
        lyricsSearchBtn.style.display = 'none';
        lyricsTranslateBtn.style.display = 'none';
        lyricsClearBtn.style.display = 'none';

        try {
            const r = await api('api/lyrics.php?track_id=' + trackId);
            const data = r.data || {};
            if (data.lyrics_text) {
                let html = '<div style="margin-bottom:8px;font-size:12px;color:var(--text-muted)">📝 ' + escapeHtml(t.artist || '—') + ' — ' + escapeHtml(t.title || '—') + '</div>';
                html += '<div style="white-space:pre-wrap;font-size:14px;line-height:1.8;color:var(--text-primary)">' + escapeHtml(data.lyrics_text) + '</div>';
                if (data.translation_ru) {
                    html += '<hr style="margin:20px 0;border:0;border-top:1px solid var(--border-color)">';
                    html += '<div style="white-space:pre-wrap;font-size:13px;line-height:1.8;color:var(--text-secondary)"><strong>🌐 Перевод:</strong><br><br>' + escapeHtml(data.translation_ru) + '</div>';
                }
                lyricsContent.innerHTML = html;
                if (!data.translation_ru) lyricsTranslateBtn.style.display = 'inline-flex';
                // Показываем кнопку Очистить — есть текст (английский и/или перевод)
                lyricsClearBtn.style.display = 'inline-flex';
            } else {
                lyricsContent.innerHTML = '<div style="margin-bottom:8px;font-size:12px;color:var(--text-muted)">📝 ' + escapeHtml(t.artist || '—') + ' — ' + escapeHtml(t.title || '—') + '</div>';
                lyricsContent.innerHTML += '<div style="text-align:center;padding:30px;color:var(--text-muted)">Текст не найден в базе.<br>Нажмите «🔍 Найти текст» для поиска.</div>';
                lyricsSearchBtn.style.display = 'inline-flex';
                // Кнопка Очистить скрыта — нет текста
            }
        } catch (e) {
            lyricsContent.innerHTML = '<div style="color:var(--accent)">Ошибка: ' + escapeHtml(e.message) + '</div>';
        }
    }

    if (lyricsSearchBtn) lyricsSearchBtn.addEventListener('click', async () => {
        if (!currentLyricsTrackId) return;
        const t = findTrack(currentLyricsTrackId);
        if (!t) return;
        lyricsSearchBtn.textContent = 'Поиск...';
        lyricsSearchBtn.disabled = true;
        try {
            const body = new URLSearchParams({
                action: 'search',
                track_id: currentLyricsTrackId,
                artist: t.artist || '',
                title: t.title || t.filename || '',
                _csrf: csrf(),
            });
            const r = await api('api/lyrics.php', { method: 'POST', body });
            if (r.success && r.lyrics) {
                // Если источник вернул и перевод (lyrsense, amalgama) — показываем оба
                if (r.translation) {
                    let html = '<div style="white-space:pre-wrap;font-size:14px;line-height:1.8;color:var(--text-primary)">' + escapeHtml(r.lyrics) + '</div>';
                    html += '<hr style="margin:20px 0;border:0;border-top:1px solid var(--border-color)">';
                    html += '<div style="white-space:pre-wrap;font-size:13px;line-height:1.8;color:var(--text-secondary)"><strong>🌐 Перевод:</strong> <em style="font-size:11px">(из ' + escapeHtml(r.source || 'источника') + ')</em><br><br>' + escapeHtml(r.translation) + '</div>';
                    lyricsContent.innerHTML = html;
                    lyricsTranslateBtn.style.display = 'none';  // перевод уже есть
                    lyricsClearBtn.style.display = 'inline-flex';
                } else {
                    lyricsContent.innerHTML = '<div style="white-space:pre-wrap;font-size:14px;line-height:1.8;color:var(--text-primary)">' + escapeHtml(r.lyrics) + '</div>';
                    lyricsTranslateBtn.style.display = 'inline-flex';
                    lyricsClearBtn.style.display = 'inline-flex';
                }
                lyricsSearchBtn.style.display = 'none';
            } else {
                // Show errors + manual entry option
                let errHtml = '<div style="text-align:center;padding:30px;color:var(--text-muted)">';
                errHtml += 'Текст не найден автоматически.<br>';
                if (r.errors && r.errors.length) {
                    errHtml += '<details style="margin-top:10px;font-size:11px;text-align:left"><summary>Подробности ошибок</summary>';
                    errHtml += r.errors.map(e => escapeHtml(e)).join('<br>') + '</details>';
                }
                errHtml += '<br>Вы можете ввести текст вручную — нажмите кнопку ниже.';
                errHtml += '</div>';
                lyricsContent.innerHTML = errHtml;
                // Show manual edit button
                const editBtn = document.createElement('button');
                editBtn.className = 'btn btn-secondary';
                editBtn.textContent = '✏️ Ввести вручную';
                editBtn.style.cssText = 'display:inline-flex;margin-top:10px;';
                editBtn.onclick = () => showLyricsEditor();
                lyricsContent.appendChild(editBtn);
            }
        } catch (e) {
            lyricsContent.innerHTML = '<div style="color:var(--accent)">Ошибка: ' + escapeHtml(e.message) + '<br><br>Сервер не может получить доступ к интернету. Вы можете ввести текст вручную.</div>';
            const editBtn = document.createElement('button');
            editBtn.className = 'btn btn-secondary';
            editBtn.textContent = '✏️ Ввести вручную';
            editBtn.style.cssText = 'display:inline-flex;margin-top:10px;';
            editBtn.onclick = () => showLyricsEditor();
            lyricsContent.appendChild(editBtn);
        }
        lyricsSearchBtn.textContent = '🔍 Найти текст';
        lyricsSearchBtn.disabled = false;
    });

    function showLyricsEditor() {
        // Fetch current lyrics if any
        api('api/lyrics.php?track_id=' + currentLyricsTrackId).then(r => {
            const data = r.data || {};
            const lyrics = data.lyrics_text || '';
            const translation = data.translation_ru || '';

            lyricsContent.innerHTML =
                '<div style="margin-bottom:12px;font-size:13px;color:var(--text-muted)">Текст песни (оригинал):</div>' +
                '<textarea id="lyrics-edit-area" style="width:100%;height:200px;background:var(--bg-primary);border:1px solid var(--border-color);border-radius:8px;padding:12px;color:var(--text-primary);font-size:14px;line-height:1.6;resize:vertical;font-family:inherit" placeholder="Введите или вставьте текст песни...">' + escapeHtml(lyrics) + '</textarea>' +
                '<div style="margin:12px 0 6px;font-size:13px;color:var(--text-muted)">Перевод (опционально):</div>' +
                '<textarea id="lyrics-edit-translation" style="width:100%;height:150px;background:var(--bg-primary);border:1px solid var(--border-color);border-radius:8px;padding:12px;color:var(--text-primary);font-size:14px;line-height:1.6;resize:vertical;font-family:inherit" placeholder="Введите перевод...">' + escapeHtml(translation) + '</textarea>' +
                '<div style="margin-top:12px;display:flex;gap:10px">' +
                    '<button type="button" class="btn btn-primary" id="lyrics-save-btn">💾 Сохранить</button>' +
                    '<button type="button" class="btn btn-ghost" id="lyrics-cancel-edit-btn">Отмена</button>' +
                '</div>';

            document.getElementById('lyrics-save-btn').onclick = async () => {
                const text = document.getElementById('lyrics-edit-area').value;
                const trans = document.getElementById('lyrics-edit-translation').value;
                try {
                    const body = new URLSearchParams({
                        action: 'save',
                        track_id: currentLyricsTrackId,
                        lyrics: text,
                        translation: trans,
                        _csrf: csrf(),
                    });
                    await api('api/lyrics.php', { method: 'POST', body });
                    notify('Текст сохранён', 'success');
                    // Reload display
                    openLyricsForTrack(currentLyricsTrackId);
                } catch (e) { notify('Ошибка: ' + e.message, 'error'); }
            };
            document.getElementById('lyrics-cancel-edit-btn').onclick = () => {
                lyricsModal.classList.remove('active');
            };
        }).catch(e => {
            // P1-fix: failure оставляла панель текстов пустой без обратной связи.
            lyricsContent.innerHTML = '<div class="error" style="padding:16px">Не удалось загрузить текст песни: ' + escapeHtml(e.message) + '</div>';
        });
    }

    if (lyricsTranslateBtn) lyricsTranslateBtn.addEventListener('click', async () => {
        if (!currentLyricsTrackId) return;
        lyricsTranslateBtn.textContent = 'Перевод...';
        lyricsTranslateBtn.disabled = true;

        // === Client-side перевод — ПЕРВИЧНЫЙ ===
        // Браузер быстрее и не вызывает 504 Gateway Timeout.
        // Серверный перевод убран как первичный, т.к. он слишком долго
        // обрабатывает длинные тексты (3 Lingva × 10 MyMemory языков × chunks).
        try {
            notify('Перевод через браузер...', 'info');
            const clientTranslation = await translateClientSide(currentLyricsTrackId);
            if (clientTranslation) {
                const r2 = await api('api/lyrics.php?track_id=' + currentLyricsTrackId);
                const data = r2.data || {};
                let html = '<div style="margin-bottom:8px;font-size:12px;color:var(--text-muted)">📝 ' + escapeHtml(data.artist || '—') + ' — ' + escapeHtml(data.title || '—') + '</div>';
                html += '<div style="white-space:pre-wrap;font-size:14px;line-height:1.8;color:var(--text-primary)">' + escapeHtml(data.lyrics_text || '') + '</div>';
                html += '<hr style="margin:20px 0;border:0;border-top:1px solid var(--border-color)">';
                html += '<div style="white-space:pre-wrap;font-size:13px;line-height:1.8;color:var(--text-secondary)"><strong>🌐 Перевод:</strong><br><br>' + escapeHtml(clientTranslation) + '</div>';
                lyricsContent.innerHTML = html;
                lyricsTranslateBtn.style.display = 'none';
                notify('Переведено', 'success');
            } else {
                notify('Не удалось перевести', 'error');
            }
        } catch (e) {
            // Если браузерный перевод не сработал (нет интернета у клиента,
            // Google заблокировал) — пробуем серверный как fallback
            console.warn('[translate] client-side failed, trying server:', e);
            notify('Браузерный перевод не удался. Пробую через сервер...', 'info');
            try {
                const body = new URLSearchParams({
                    action: 'translate',
                    track_id: currentLyricsTrackId,
                    _csrf: csrf(),
                });
                const r = await api('api/lyrics.php', { method: 'POST', body });
                if (r.success && r.translation) {
                    const r2 = await api('api/lyrics.php?track_id=' + currentLyricsTrackId);
                    const data = r2.data || {};
                    let html = '<div style="margin-bottom:8px;font-size:12px;color:var(--text-muted)">📝 ' + escapeHtml(data.artist || '—') + ' — ' + escapeHtml(data.title || '—') + '</div>';
                    html += '<div style="white-space:pre-wrap;font-size:14px;line-height:1.8;color:var(--text-primary)">' + escapeHtml(data.lyrics_text || '') + '</div>';
                    html += '<hr style="margin:20px 0;border:0;border-top:1px solid var(--border-color)">';
                    html += '<div style="white-space:pre-wrap;font-size:13px;line-height:1.8;color:var(--text-secondary)"><strong>🌐 Перевод:</strong><br><br>' + escapeHtml(data.translation_ru || '') + '</div>';
                    lyricsContent.innerHTML = html;
                    lyricsTranslateBtn.style.display = 'none';
                    notify('Переведено через сервер', 'success');
                } else {
                    notify('Не удалось перевести: ' + (r.error || 'неизвестная ошибка'), 'error');
                }
            } catch (e2) {
                notify('Не удалось перевести: ' + e2.message, 'error');
            }
        }
        lyricsTranslateBtn.textContent = '🌐 Перевести';
        lyricsTranslateBtn.disabled = false;
    });

    // Client-side перевод через браузер (если сервер не справился)
    // Браузер имеет доступ к Google Translate напрямую (у пользователя интернет)
    // Группируем строки: до 8 строк ИЛИ до 400 символов (что раньше)
    async function translateClientSide(trackId) {
        // Получаем текст песни
        const r = await api('api/lyrics.php?track_id=' + trackId);
        const lyrics = r.data?.lyrics_text || '';
        if (!lyrics) throw new Error('Нет текста для перевода');

        // Разбиваем на строки
        const lines = lyrics.split('\n');
        const MAX_GROUP_LINES = 8;
        const MAX_GROUP_CHARS = 1000;  // Google Translate лимит ~1200 на URL
        const groups = [];
        let currentGroup = '';
        let currentLineCount = 0;

        for (const line of lines) {
            // Если строка длиннее лимита — разбиваем её на части по словам
            if (line.length > MAX_GROUP_CHARS) {
                if (currentGroup) {
                    groups.push(currentGroup);
                    currentGroup = '';
                    currentLineCount = 0;
                }
                const words = line.split(' ');
                let currentPart = '';
                for (const word of words) {
                    if ((currentPart + ' ' + word).length > MAX_GROUP_CHARS) {
                        if (currentPart) groups.push(currentPart);
                        currentPart = word;
                    } else {
                        currentPart = currentPart ? currentPart + ' ' + word : word;
                    }
                }
                if (currentPart) groups.push(currentPart);
                continue;
            }
            // Проверяем, поместится ли строка в текущую группу
            const candidateGroup = currentGroup ? currentGroup + '\n' + line : line;
            if (currentLineCount >= MAX_GROUP_LINES || candidateGroup.length > MAX_GROUP_CHARS) {
                if (currentGroup) groups.push(currentGroup);
                currentGroup = line;
                currentLineCount = 1;
            } else {
                currentGroup = candidateGroup;
                currentLineCount++;
            }
        }
        if (currentGroup) groups.push(currentGroup);

        let translated = '';
        for (const group of groups) {
            if (!group.trim()) {
                translated += '\n';
                continue;
            }
            const url = 'https://translate.googleapis.com/translate_a/single?client=gtx&sl=auto&tl=ru&dt=t&q=' + encodeURIComponent(group);
            try {
                const resp = await fetch(url);
                if (!resp.ok) {
                    console.warn('[translate] group failed:', resp.status);
                    translated += group + '\n';  // fallback — оригинал
                    continue;
                }
                const data = await resp.json();
                if (Array.isArray(data) && Array.isArray(data[0])) {
                    let groupText = '';
                    for (const segment of data[0]) {
                        if (segment[0]) groupText += segment[0];
                    }
                    translated += groupText + '\n';
                } else {
                    translated += group + '\n';
                }
            } catch (e) {
                console.warn('[translate] group error:', e);
                translated += group + '\n';
            }
        }

        if (!translated.trim()) throw new Error('Пустой перевод');

        // Сохраняем через серверный save action
        const body = new URLSearchParams({
            action: 'save',
            track_id: trackId,
            lyrics: lyrics,
            translation: translated.trim(),
            _csrf: csrf(),
        });
        await api('api/lyrics.php', { method: 'POST', body });

        return translated.trim();
    }

    // Кнопка "Очистить" — удаляет текст песни и перевод из БД
    if (lyricsClearBtn) lyricsClearBtn.addEventListener('click', async () => {
        if (!currentLyricsTrackId) return;
        // Подтверждение
        if (!await customDialog({ mode:'confirm', title:'Удалить текст песни?', message:'Текст песни и перевод будут удалены из базы данных.', okText:'Удалить', okClass:'btn-danger' })) return;
        try {
            const body = new URLSearchParams({
                action: 'clear',
                track_id: currentLyricsTrackId,
                _csrf: csrf(),
            });
            await api('api/lyrics.php', { method: 'POST', body });
            notify('Текст удалён', 'success');
            // Обновляем модалку — показываем "Текст не найден"
            const t = findTrack(currentLyricsTrackId);
            lyricsContent.innerHTML = '<div style="margin-bottom:8px;font-size:12px;color:var(--text-muted)">📝 ' + escapeHtml(t?.artist || '—') + ' — ' + escapeHtml(t?.title || '—') + '</div>';
            lyricsContent.innerHTML += '<div style="text-align:center;padding:30px;color:var(--text-muted)">Текст не найден в базе.<br>Нажмите «🔍 Найти текст» для поиска.</div>';
            lyricsSearchBtn.style.display = 'inline-flex';
            lyricsTranslateBtn.style.display = 'none';
            lyricsClearBtn.style.display = 'none';
        } catch (e) {
            notify('Ошибка: ' + e.message, 'error');
        }
    });

    // -------- First load --------
    // Если дефолтный источник — MPD, активируем Remote сразу (иначе playTrack
    // уйдёт в MPD-ветку без активного polling'а и force_modes).
    if (state.isRemote && window.Remote && state.source) {
        window.Remote.activate(state.source);
    }
    // Auto-shuffle on load (только local-режим): сразу показать библиотеку
    // перемешанной. В MPD-режиме не делаем — play_queue очистил бы очередь MPD и
    // запустил воспроизведение прямо на загрузке страницы. Только на открытом
    // виде библиотеки без активного поиска/фильтра/плейлиста.
    if (state.autoShuffle
        && !state.isRemote
        && !state.q && !state.playlist
        && !state.artistFilter && !state.albumFilter) {
        shuffleAll(true, true);   // force + silent — без уведомлений
    } else {
        loadLibrary();
    }

    // Expose for remote.js and mobile.js
    window.__Player = {
        state, audio, fmtTime, escapeHtml, api, csrf,
        playTrack, nextTrack, prevTrack, togglePlay,
        updateNowPlaying, findTrack, buildQueueFromCurrentPage, scrollPlayingIntoView,
        renderLibrary, loadLibrary, renderPager,
        applyVisualizer,
        nowCover, nowTitle, nowArtist, btnPlay, btnShuffle, btnRepeat,
        elapsedEl, durationEl, progressFill,
        sidebarCover, sidebarTitle, sidebarArtist,
        notify,
    };
    console.log('[player.js] initialized, v7.90.7 (WebGL hybrid)');
})();

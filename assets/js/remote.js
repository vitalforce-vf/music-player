/* ============================================================
 *  MPD remote control — pairs with player.js
 *  Mirrors local-mode playback behaviour:
 *    - state.queue stays in library order (matches what user sees)
 *    - playTrack() sends queue as-is with start = qIndex
 *    - When nearing end of last track in MPD queue, next page is
 *      APPENDED to MPD queue (no stop, no gap — seamless auto-paging)
 *    - qIndex is kept in sync with MPD's current song via pollStatus
 *    - MPD's repeat/random/single/consume are forced OFF — they
 *      interfere with our JS-side auto-paging
 * ============================================================ */

(function () {
    'use strict';

    const P = window.__Player;
    if (!P) { console.warn('[remote.js] player.js not loaded'); return; }

    const state = P.state;
    const pollInterval = 1000;  // 1 сек — чаще проверяем, чтобы не пропустить конец трека
    let pollTimer = null;
    let active = false;
    const volumeFill = document.getElementById('volume-fill');

    const PLAY_ICON = '<svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><polygon points="5,3 19,12 5,21"/></svg>';
    const PAUSE_ICON = '<svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/></svg>';

    // lastLoadedPage = highest page number that has been loaded into MPD queue.
    let lastLoadedPage = 0;
    let appending = false;
    // allLoaded = true means ALL tracks are already in MPD queue (shuffle mode).
    let allLoaded = false;
    // rescueCooldown — защита от повторного срабатывания RESCUE
    let rescueCooldown = false;
    // Track previous state
    let prevState = 'stop';
    // Throttle force_modes calls
    let lastForceModes = 0;

    // Guard: don't send MPD API calls when in local mode.
    // state.source === 'local' means we're not using MPD — sending
    // force_modes/repeat/random/etc. would 502 if no MPD server is reachable.
    function isMpdActive() {
        return active && state.source !== 'local' && state.source !== '';
    }

    function safeRemoteApi(action, extra, method) {
        if (!isMpdActive()) return Promise.resolve({});
        return remoteApi(action, extra, method);
    }

    async function remoteApi(action, extra = {}, method = 'GET') {
        const params = new URLSearchParams({ action, ...extra });
        const url = 'api/remote.php?' + params;
        const opts = { method };
        if (method === 'POST') {
            opts.headers = { 'Content-Type': 'application/x-www-form-urlencoded' };
            opts.body = new URLSearchParams({ ...extra, _csrf: P.csrf() });
        }
        return P.api(url, opts);
    }

    function activate(sourceId) {
        active = true;
        state.source = sourceId;
        lastLoadedPage = 0;
        appending = false;
        allLoaded = false;
        rescueCooldown = false;
        prevState = 'stop';
        safeRemoteApi('force_modes', { source_id: sourceId }, 'POST');
        startPolling();
    }
    function deactivate() {
        active = false;
        // НЕ сбрасываем state.source в 'local': переключиться могли на локальный
        // источник (его id), и clobbering сломал бы выбор. source управляется
        // change-handler'ом player.js; здесь только останавливаем polling и аудио.
        stopPolling();
        P.audio.src = '';
        if (P.sidebarCover) P.sidebarCover.classList.remove('playing');
    }

    function startPolling() {
        stopPolling();
        pollStatus();
        pollTimer = setInterval(pollStatus, pollInterval);
    }
    function stopPolling() {
        if (pollTimer) clearInterval(pollTimer);
        pollTimer = null;
    }

    async function pollStatus() {
        if (!active) return;
        try {
            const r = await remoteApi('status', { source_id: state.source });
            if (!r.success) return;
            const d = r.data;
            const cur = d.current_track || {};
            state.mpdPlaying = (d.state === 'play');
            state.mpdSongPos = d.song_pos || 0;
            const dbTrackId = d.db_track_id || 0;
            const coverUrl = d.cover_url || '';
            if (P.nowTitle) P.nowTitle.textContent = cur.title || cur.file || '—';
            if (P.nowArtist) P.nowArtist.textContent = [cur.artist, cur.album].filter(Boolean).join(' — ') || 'MPD';
            if (P.elapsedEl) P.elapsedEl.textContent = P.fmtTime(d.elapsed);
            if (P.durationEl) P.durationEl.textContent = P.fmtTime(d.duration);
            if (P.progressFill) P.progressFill.style.width = d.duration ? ((d.elapsed / d.duration) * 100) + '%' : '0%';
            if (P.btnPlay) P.btnPlay.innerHTML = d.state === 'play' ? PAUSE_ICON : PLAY_ICON;
            if (P.sidebarTitle) P.sidebarTitle.textContent = cur.title || 'MPD';
            if (P.sidebarArtist) P.sidebarArtist.textContent = cur.artist || '—';
            const fullCoverUrl = coverUrl || 'assets/img/plast.svg';
            if (P.nowCover) { P.nowCover.src = fullCoverUrl; P.nowCover.onerror = function() { this.src = 'assets/img/plast.svg'; }; }
            if (P.sidebarCover) { P.sidebarCover.src = fullCoverUrl; P.sidebarCover.onerror = function() { this.src = 'assets/img/plast.svg'; }; }
            if (d.state === 'play' && P.sidebarCover) P.sidebarCover.classList.add('playing');
            if (d.state !== 'play' && P.sidebarCover) P.sidebarCover.classList.remove('playing');
            if (d.volume !== null && d.volume !== undefined && volumeFill) {
                volumeFill.style.width = d.volume + '%';
                state.volume = d.volume;
            }

            // Force-disable MPD auto-modes if any are on (throttled to 1/sec)
            // These modes would cause MPD to loop the queue on its own —
            // breaking our JS-side auto-paging.
            if (d.repeat || d.random || d.single || d.consume) {
                const now = Date.now();
                if (now - lastForceModes > 1000) {
                    lastForceModes = now;
                    console.warn('[remote.js] MPD modes detected on — forcing off',
                                 { repeat: d.repeat, random: d.random, single: d.single, consume: d.consume });
                    safeRemoteApi('force_modes', { source_id: state.source }, 'POST');
                }
            }

            // Keep qIndex in sync with MPD's currently playing song
            if (dbTrackId > 0) {
                const newQIndex = state.queue.indexOf(dbTrackId);
                if (newQIndex !== -1 && newQIndex !== state.qIndex) {
                    state.qIndex = newQIndex;
                    if (P.renderLibrary) P.renderLibrary();
                    // v7.97.7: фокус на играющем треке только если он на текущей
                    // странице (иначе scrollPlayingIntoView нет-op — row нет в DOM).
                    if (P.scrollPlayingIntoView) P.scrollPlayingIntoView();
                }
            }

            // ---- Auto-paging между страницами библиотеки ----
            // Отключено в shuffle режиме (allLoaded флаг) — все треки уже в очереди.
            //
            // СТРАТЕГИЯ 1: PRELOAD — за 10 секунд до конца последнего трека
            //   добавляем следующую страницу. MPD продолжает играть, сам
            //   перейдёт на следующий трек.
            //
            // СТРАТЕГИЯ 2: RESCUE — если MPD остановился (preempt не успел),
            //   загружаем следующую страницу и возобновляем воспроизведение.
            const queueLen = d.queue_length || 0;
            const isLastTrack = queueLen > 0 && d.song_pos === queueLen - 1;
            const nearEnd = d.duration > 0 && d.elapsed > d.duration - 10;
            const hasMorePages = lastLoadedPage < state.pages;

            // STRATEGY 1: PRELOAD
            if (!allLoaded && !state.isShuffled
                && d.state === 'play' && isLastTrack && nearEnd
                && !appending && hasMorePages) {
                console.log('[remote.js] PRELOAD: последний трек заканчивается —',
                            'загружаю страницу', lastLoadedPage + 1,
                            '(elapsed=' + d.elapsed.toFixed(1) +
                            ', duration=' + d.duration.toFixed(1) + ')');
                await appendNextPage();
            }

            // STRATEGY 2: RESCUE — MPD остановился, есть ещё страницы
            // Срабатывает когда MPD в stop и есть что грузить.
            // rescueCooldown защищает от повторного срабатывания (5 сек).
            if (!allLoaded && !state.isShuffled
                && d.state === 'stop' && hasMorePages
                && !appending && !rescueCooldown) {
                console.log('[remote.js] RESCUE: MPD остановился —',
                            'загружаю страницу', lastLoadedPage + 1, 'и возобновляю');
                rescueCooldown = true;
                setTimeout(() => { rescueCooldown = false; }, 5000);

                const result = await appendNextPage();
                if (result && result.added > 0) {
                    const playPos = result.startPos;
                    console.log('[remote.js] RESCUE: возобновляю с MPD pos', playPos);
                    setTimeout(() => {
                        remoteApi('play_pos', { source_id: state.source, pos: playPos }, 'POST')
                            .then(() => setTimeout(pollStatus, 200))
                            .catch(e => console.error('[remote.js] RESCUE play_pos error:', e));
                    }, 500);
                } else {
                    console.warn('[remote.js] RESCUE: страница не загрузилась');
                    rescueCooldown = false;  // разрешить повтор
                }
            }
            prevState = d.state;
        } catch (e) { /* ignore */ }
    }

    // Append the next page of tracks to MPD queue (does NOT clear or restart)
    // Returns the number of tracks added (0 on failure/end)
    async function appendNextPage() {
        if (appending) return 0;
        appending = true;
        try {
            const nextPage = lastLoadedPage + 1;

            if (nextPage > state.pages) {
                // No more pages — let MPD finish naturally
                return 0;
            }

            const params = new URLSearchParams({
                page: nextPage, limit: state.limit,
                sort: state.sort, order: state.order,
            });
            if (state.q) params.set('q', state.q);
            if (state.playlist) params.set('playlist_id', state.playlist);
            if (state.artistFilter) params.set('artist', state.artistFilter);
            if (state.albumFilter) params.set('album', state.albumFilter);

            const r = await P.api('api/tracks.php?' + params);
            const nextTracks = r.data || [];
            if (!nextTracks.length) {
                // Empty page — mark as loaded so we don't retry
                lastLoadedPage = nextPage;
                return 0;
            }

            // Remember queue length BEFORE append — this is the position where
            // the new tracks start in MPD queue (needed for fallback playback).
            const startPos = state.queue.length;

            // Append to MPD queue (no clear, no restart)
            const allIds = nextTracks.map(t => t.id);
            const body = new URLSearchParams({
                action: 'queue_add_batch',
                source_id: state.source,
                ids: allIds.join(','),
                _csrf: P.csrf(),
            });
            const r2 = await P.api('api/remote.php', { method: 'POST', body });

            // Update local state with ONLY the successfully-added tracks
            let addedIds = allIds;
            if (r2 && r2.success && r2.data && r2.data.added_ids) {
                addedIds = r2.data.added_ids;
            }
            nextTracks.forEach(t => { state.playingCache[t.id] = t; });
            state.queue = state.queue.concat(addedIds);
            state.playbackPage = nextPage;
            lastLoadedPage = nextPage;

            console.log('[remote.js] Page', nextPage, 'appended:',
                        addedIds.length, '/', allIds.length, 'tracks — queue now',
                        state.queue.length, 'tracks, lastLoadedPage =', lastLoadedPage,
                        '— new tracks start at MPD pos', startPos);

            // Return the start position so caller can playPos(startPos) if needed
            return { added: addedIds.length, startPos: startPos };
        } catch (e) {
            console.error('[remote.js] appendNextPage error:', e);
            return 0;
        } finally {
            appending = false;
        }
    }

    function _resetAppend() {
        lastLoadedPage = state.playbackPage || 0;
        appending = false;
        allLoaded = false;
        rescueCooldown = false;
        safeRemoteApi('force_modes', { source_id: state.source }, 'POST');
    }

    function _setAllLoaded() {
        // Called by shuffleAll() — all tracks are already in MPD queue,
        // so auto-paging should NOT fire (would append duplicates and/or
        // non-shuffled tracks). This is more reliable than setting
        // lastLoadedPage = state.pages, because state.pages may be stale
        // at the moment this is called (loadLibrary() hasn't run yet).
        allLoaded = true;
        appending = false;
        console.log('[remote.js] allLoaded = true — auto-paging disabled (shuffle mode)');
    }

    async function play(id) {
        if (id) await remoteApi('play', { source_id: state.source, id }, 'POST');
        else    await remoteApi('play', { source_id: state.source }, 'POST');
        setTimeout(pollStatus, 100);
    }
    async function pause()  { await remoteApi('pause',  { source_id: state.source }, 'POST'); setTimeout(pollStatus, 100); }
    async function stop()   { await remoteApi('stop',   { source_id: state.source }, 'POST'); setTimeout(pollStatus, 100); }
    async function next()   { await remoteApi('next',   { source_id: state.source }, 'POST'); setTimeout(pollStatus, 100); }
    async function prev()   { await remoteApi('prev',   { source_id: state.source }, 'POST'); setTimeout(pollStatus, 100); }
    async function setVolume(v) { await remoteApi('volume', { source_id: state.source, value: v }, 'POST'); }
    async function setRepeat(m) {
        // In MPD mode we don't actually use MPD's repeat — we handle it in JS.
        // But if user toggles repeat in MPD mode, force it back off to avoid
        // breaking auto-paging.
        if (m !== 0) {
            console.warn('[remote.js] repeat mode', m, 'requested in MPD mode — keeping MPD repeat off (handled by JS)');
        }
        await safeRemoteApi('force_modes', { source_id: state.source }, 'POST');
    }
    async function setRandom(m) {
        if (m !== 0) {
            console.warn('[remote.js] random mode', m, 'requested in MPD mode — keeping MPD random off (handled by JS)');
        }
        await safeRemoteApi('force_modes', { source_id: state.source }, 'POST');
    }

    // Don't override onclick — player.js handles all controls via addEventListener
    // and delegates to Remote when state.source !== 'local'
    // We only need to intercept volume and progress bar for MPD
    function wireControls() {
        const progressBar = document.getElementById('progress-bar');
        const volumeSlider = document.getElementById('volume-slider');
        if (progressBar) {
            // Replace player.js drag handlers with MPD seek
            progressBar.onmousedown = null;
            progressBar.onclick = (e) => {
                if (!active) return;
                const rect = progressBar.getBoundingClientRect();
                const pct = ((e.clientX - rect.left) / rect.width) * 100;
                // seek API now uses seekcur internally — no need to pass pos
                remoteApi('seek', { source_id: state.source, percent: pct }, 'POST')
                    .then(() => setTimeout(pollStatus, 100));
            };
        }
        if (volumeSlider) {
            volumeSlider.onclick = (e) => {
                if (!active) return;
                const rect = volumeSlider.getBoundingClientRect();
                const pct = Math.round(((e.clientX - rect.left) / rect.width) * 100);
                setVolume(pct);
                if (volumeFill) volumeFill.style.width = pct + '%';
            };
        }
    }
    // Wire controls after a delay — to override player.js handlers
    setTimeout(wireControls, 500);

    window.Remote = {
        activate, deactivate,
        play, pause, stop, next, prev, setVolume, setRepeat, setRandom,
        pollStatus,
        _resetAppend,
        _setAllLoaded,
        _appendNextPage: appendNextPage,
    };
    console.log('[remote.js] initialized (v7.70 — safeRemoteApi guard for local mode)');
})();

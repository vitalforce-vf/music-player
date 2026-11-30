/* ============================================================
 *  Playlists manager — drag-and-drop, rename, delete, toast
 * ============================================================ */

(function () {
    'use strict';

    const CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const api = async (url, opts = {}) => {
        opts.headers = opts.headers || {};
        if (opts.method && opts.method !== 'GET') opts.headers['X-CSRF-Token'] = CSRF;
        const r = await fetch(url, opts);
        if (!r.ok) {
            const txt = await r.text().catch(() => '');
            throw new Error('HTTP ' + r.status + ': ' + txt.substring(0, 200));
        }
        return r.json();
    };

    // P1-fix: active_id читаем из #app-config JSON (вместо window.__ACTIVE__ — CSP-ready).
    const _cfg = (() => { try { return JSON.parse(document.getElementById('app-config')?.textContent || '{}'); } catch (e) { return {}; } })();
    let activeId = parseInt(_cfg.active_id, 10) || 0;
    let activeTracks = [];

    function showMsg(msg, type) {
        type = type || 'info';
        let pane = document.getElementById('pl-msg');
        if (!pane) {
            // #pl-msg отсутствует — показываем временный плавающий тост вместо alert()
            pane = document.createElement('div');
            pane.id = 'pl-msg-fallback';
            pane.style.cssText = 'position:fixed;bottom:20px;left:50%;transform:translateX(-50%);padding:12px 20px;border-radius:var(--border-radius);background:var(--bg-card);color:var(--text-primary);border:1px solid var(--border-color);z-index:2000;box-shadow:0 4px 16px rgba(0,0,0,.4);transition:opacity .3s;max-width:90vw;text-align:center;';
            document.body.appendChild(pane);
        }
        pane.className = type;
        pane.textContent = msg;
        pane.style.opacity = '1';
        clearTimeout(pane._timer);
        pane._timer = setTimeout(() => { pane.style.opacity = '0'; }, 4000);
    }

    function escapeHtml(s) {
        if (s == null) return '';
        return String(s).split('&').join('&amp;').split('<').join('&lt;').split('>').join('&gt;').split('"').join('&quot;').split("'").join('&#39;');
    }

    function fmtTime(s) {
        if (!s || s <= 0) return '0:00';
        s = Math.floor(s);
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        const ss = s % 60;
        if (h) return h + ':' + String(m).padStart(2,'0') + ':' + String(ss).padStart(2,'0');
        return m + ':' + String(ss).padStart(2,'0');
    }

    async function loadPlaylist(id) {
        activeId = id;
        document.querySelectorAll('#playlists-ul .pl-item').forEach(li => {
            li.classList.toggle('active', parseInt(li.dataset.id, 10) === id);
        });
        if (!id) {
            document.getElementById('active-pl-name').textContent = 'Выберите плейлист';
            document.getElementById('active-pl-meta').textContent = '';
            document.getElementById('playlist-tracks').innerHTML =
                '<li class="pl-track-empty"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2zM17 6v8.18c-.31-.11-.65-.18-1-.18-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3V8h3V6h-5z"/></svg><div>Выберите плейлист слева,<br>чтобы увидеть его треки</div></li>';
            return;
        }
        try {
            const r = await api('api/playlists.php?id=' + id);
            const pl = r.playlist;
            activeTracks = r.tracks || [];
            document.getElementById('active-pl-name').textContent = pl.name;
            const totalDur = activeTracks.reduce((s, t) => s + (t.duration || 0), 0);
            document.getElementById('active-pl-meta').textContent =
                activeTracks.length + ' треков · ' + fmtTime(totalDur);
            renderTracks();
        } catch (e) { showMsg(e.message, 'error'); }
    }

    function renderTracks() {
        const ul = document.getElementById('playlist-tracks');
        if (!activeTracks.length) {
            ul.innerHTML = '<li class="pl-track-empty"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2z"/></svg><div>Плейлист пуст</div></li>';
            return;
        }
        ul.innerHTML = activeTracks.map((t, i) => {
            const coverUrl = t.cover_url || 'assets/img/plast.svg';
            return '<li class="pl-track" data-id="' + t.id + '" data-pos="' + i + '" draggable="true">' +
                '<span class="pl-track-num">' + (i + 1) + '</span>' +
                '<img class="pl-track-cover" src="' + coverUrl + '" alt="" onerror="this.src=\'assets/img/plast.svg\'">' +
                '<div class="pl-track-info">' +
                    '<div class="pl-track-title">' + escapeHtml(t.title || '—') + '</div>' +
                    '<div class="pl-track-artist">' + escapeHtml(t.artist || '—') + '</div>' +
                '</div>' +
                '<div class="pl-track-actions">' +
                    '<button class="btn btn-small" data-act="up" title="Выше">↑</button>' +
                    '<button class="btn btn-small" data-act="down" title="Ниже">↓</button>' +
                    '<button class="btn btn-small btn-danger" data-act="remove" title="Удалить">✕</button>' +
                '</div>' +
            '</li>';
        }).join('');
        wireRowEvents();
    }

    function wireRowEvents() {
        document.querySelectorAll('#playlist-tracks .pl-track').forEach(li => {
            li.querySelectorAll('button').forEach(b => {
                b.addEventListener('click', async e => {
                    e.stopPropagation();
                    const id = parseInt(li.dataset.id, 10);
                    const act = b.dataset.act;
                    if (act === 'remove') {
                        const fd = new FormData();
                        fd.set('_method', 'PATCH');
                        fd.set('op', 'remove');
                        fd.set('id', activeId);
                        fd.set('track_id', id);
                        fd.set('_csrf', CSRF);
                        try {
                            await api('api/playlists.php', { method: 'POST', body: fd });
                            showMsg('Трек удалён из плейлиста', 'ok');
                            loadPlaylist(activeId);
                        } catch (err) { showMsg(err.message, 'error'); }
                    } else if (act === 'up' || act === 'down') {
                        const pos = parseInt(li.dataset.pos, 10);
                        const swap = act === 'up' ? pos - 1 : pos + 1;
                        if (swap < 0 || swap >= activeTracks.length) return;
                        const newOrder = activeTracks.map(t => t.id);
                        [newOrder[pos], newOrder[swap]] = [newOrder[swap], newOrder[pos]];
                        const fd = new FormData();
                        fd.set('_method', 'PATCH');
                        fd.set('op', 'reorder');
                        fd.set('id', activeId);
                        fd.set('new_order', JSON.stringify(newOrder));
                        fd.set('_csrf', CSRF);
                        try {
                            await api('api/playlists.php', { method: 'POST', body: fd });
                            loadPlaylist(activeId);
                        } catch (err) { showMsg(err.message, 'error'); }
                    }
                });
            });
            // drag-and-drop
            li.addEventListener('dragstart', () => li.classList.add('dragging'));
            li.addEventListener('dragend',   () => li.classList.remove('dragging'));
            li.addEventListener('dragover',  e => { e.preventDefault(); li.classList.add('drag-over'); });
            li.addEventListener('dragleave', () => li.classList.remove('drag-over'));
            li.addEventListener('drop', async e => {
                e.preventDefault();
                li.classList.remove('drag-over');
                const dragged = document.querySelector('.dragging');
                if (!dragged || dragged === li) return;
                const fromPos = parseInt(dragged.dataset.pos, 10);
                const toPos   = parseInt(li.dataset.pos, 10);
                const order = activeTracks.map(t => t.id);
                const [moved] = order.splice(fromPos, 1);
                order.splice(toPos, 0, moved);
                const fd = new FormData();
                fd.set('_method', 'PATCH');
                fd.set('op', 'reorder');
                fd.set('id', activeId);
                fd.set('new_order', JSON.stringify(order));
                fd.set('_csrf', CSRF);
                try {
                    await api('api/playlists.php', { method: 'POST', body: fd });
                    loadPlaylist(activeId);
                } catch (err) { showMsg(err.message, 'error'); }
            });
        });
    }

    document.querySelectorAll('#playlists-ul .pl-item').forEach(li => {
        li.addEventListener('click', () => loadPlaylist(parseInt(li.dataset.id, 10)));
    });

    // P1-fix: локальная customDialog (96 строк) удалена — была почти точной копией
    // dialog.js (тот же SVG, та же логика, но без guard и без focusCancel для
    // btn-danger). playlists_manager.php теперь грузит dialog.js перед playlists.js;
    // вызовы customDialog(...) ниже разрешаются в window.customDialog из dialog.js.
    // dialog.js имеет guard `if (window.customDialog) return;`, так что повторное
    // определение невозможно.

    window.plCreate = async function () {
        const name = await customDialog({
            mode: 'prompt',
            title: 'Новый плейлист',
            message: 'Введите имя нового плейлиста:',
            placeholder: 'Например: Любимое',
            okText: 'Создать',
            okClass: 'btn-primary'
        });
        if (!name) return;
        const fd = new FormData();
        fd.set('name', name);
        fd.set('_csrf', CSRF);
        try {
            const r = await api('api/playlists.php', { method: 'POST', body: fd });
            showMsg('Плейлист создан', 'ok');
            setTimeout(() => location.href = 'playlists_manager.php?id=' + r.id, 600);
        } catch (e) { showMsg(e.message, 'error'); }
    };

    window.plRename = async function (id) {
        const name = await customDialog({
            mode: 'prompt',
            title: 'Переименовать плейлист',
            message: 'Введите новое имя:',
            okText: 'Сохранить',
            okClass: 'btn-primary'
        });
        if (!name) return;
        const fd = new FormData();
        fd.set('_method', 'PATCH');
        fd.set('op', 'rename');
        fd.set('id', id);
        fd.set('name', name);
        fd.set('_csrf', CSRF);
        try {
            await api('api/playlists.php', { method: 'POST', body: fd });
            showMsg('Переименовано', 'ok');
            setTimeout(() => location.reload(), 600);
        } catch (e) { showMsg(e.message, 'error'); }
    };

    window.plDelete = async function (id) {
        const ok = await customDialog({
            mode: 'confirm',
            title: 'Удалить плейлист',
            message: 'Удалить плейлист со всеми записями? Действие необратимо.',
            okText: 'Удалить',
            okClass: 'btn-danger',
            cancelText: 'Отмена'
        });
        if (!ok) return;
        const fd = new FormData();
        fd.set('_method', 'DELETE');
        fd.set('id', id);
        fd.set('_csrf', CSRF);
        try {
            await api('api/playlists.php', { method: 'POST', body: fd });
            showMsg('Плейлист удалён', 'ok');
            setTimeout(() => location.href = 'playlists_manager.php', 600);
        } catch (e) { showMsg(e.message, 'error'); }
    };

    if (activeId) loadPlaylist(activeId);
})();

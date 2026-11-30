/* ============================================================
 *  Admin panel logic — v2 (async scan, progress bar, cleanup API)
 * ============================================================ */

(function () {
    'use strict';

    console.log('[admin.js] init start');

    function getCsrf() {
        const m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.content : '';
    }
    const CSRF = getCsrf();

    async function api(url, opts = {}) {
        opts.headers = opts.headers || {};
        if (opts.method && opts.method !== 'GET') {
            opts.headers['X-CSRF-Token'] = CSRF;
        }
        const r = await fetch(url, opts);
        if (!r.ok) {
            const text = await r.text().catch(() => '');
            throw new Error('HTTP ' + r.status + ': ' + text.substring(0, 200));
        }
        return r.json();
    }

    function showMsg(msg, type) {
        type = type || 'info';
        let pane = document.getElementById('admin-msg');
        if (!pane) {
            pane = document.createElement('div');
            pane.id = 'admin-msg';
            document.body.appendChild(pane);
        }
        pane.className = type;
        pane.textContent = msg;
        pane.style.opacity = '1';
        clearTimeout(pane._timer);
        pane._timer = setTimeout(() => { pane.style.opacity = '0'; }, 5000);
    }

    // -------- Sources --------
    const form = document.getElementById('source-form');
    if (form) {
        form.addEventListener('submit', async e => {
            e.preventDefault();
            const fd = new FormData(form);
            fd.set('_csrf', CSRF);
            try {
                await api('api/sources.php', { method: 'POST', body: fd });
                showMsg('Источник сохранён, перезагружаю...', 'ok');
                setTimeout(() => location.reload(), 800);
            } catch (e) { showMsg('Ошибка: ' + e.message, 'error'); }
        });
    }

    window.sourceEdit = function (id) {
        if (id > 0) {
            api('api/sources.php').then(r => {
                const s = (r.data || []).find(x => x.id === id);
                if (!s) return;
                form.querySelector('[name=id]').value         = s.id;
                form.querySelector('[name=name]').value       = s.name;
                form.querySelector('[name=type]').value       = s.type;
                form.querySelector('[name=path]').value       = s.path;
                form.querySelector('[name=mpd_host]').value   = s.mpd_host || '';
                form.querySelector('[name=mpd_port]').value   = s.mpd_port || 6600;
                form.querySelector('[name=mpd_password]').value = '';
                const clr = form.querySelector('[name=mpd_password_clear]'); if (clr) clr.checked = false;
                const pst = form.querySelector('#mpd-pwd-state');
                if (pst) pst.textContent = s.has_password ? 'пароль сохранён — оставьте поле пустым и не ставьте галочку, чтобы сохранить его' : 'пароль не задан';
                form.querySelector('[name=is_active]').checked = !!s.is_active;
                form.parentElement.open = true;
            }).catch(e => showMsg('Ошибка: ' + e.message, 'error'));
        } else {
            form.reset();
            form.querySelector('[name=id]').value = 0;
            form.querySelector('[name=is_active]').checked = true;
            const pst2 = form.querySelector('#mpd-pwd-state'); if (pst2) pst2.textContent = '';
            form.parentElement.open = true;
        }
    };

    window.sourceDelete = async function (id) {
        if (!await customDialog({ mode:'confirm', title:'Удалить источник?', message:'Все связанные треки будут удалены. Процесс идёт в фоне с прогрессом — не закрывайте страницу.', okText:'Удалить', okClass:'btn-danger' })) return;

        // Недиссмиссабельный оверлей с прогрессом — пользователь ВИДИТ, что удаление
        // идёт, а не «зависло». Раньше sync-DELETE превышал nginx timeout → 504,
        // и казалось, что функция не работает (хотя процесс дорабатывал). v7.97.0.
        const ov = showDeleteOverlay();

        const fd = new FormData();
        fd.set('_method', 'DELETE');
        fd.set('_csrf', CSRF);
        fd.set('id', id);

        // Запускаем удаление. Ответ: 200 (async) | 409 (занято/зависло) | 504 (sync-fallback
        // превысил timeout) | network error. На non-2xx воркер НЕ запущен — поллить
        // бессмысленно, показываем ошибку API (там подсказка про сброс). На 200 — поллим.
        // На network-error запрос мог дойти и запустить воркер — поллим. v7.97.2.
        fetch('api/sources.php', { method: 'POST', headers: { 'X-CSRF-Token': CSRF }, body: fd })
            .then(async r => {
                if (!r.ok) {
                    let msg = 'Не удалось запустить удаление источника.';
                    try { const j = await r.json(); if (j && j.error) msg = j.error; } catch (e) {}
                    ov.close();
                    showMsg(msg, 'error');
                    return;
                }
                startDeletePoll(ov);
            })
            .catch(() => startDeletePoll(ov));
    };

    // -------- Source deletion: progress overlay + polling --------
    function showDeleteOverlay() {
        let ov = document.getElementById('delete-overlay');
        if (ov) ov.remove();
        ov = document.createElement('div');
        ov.id = 'delete-overlay';
        ov.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.62);z-index:10000;display:flex;align-items:center;justify-content:center;';
        ov.innerHTML = ''
            + '<div style="background:var(--bg-elevated,#1e1e2a);color:var(--text,#eee);border-radius:14px;padding:30px 34px;max-width:440px;width:90%;box-shadow:0 12px 40px rgba(0,0,0,0.55);text-align:center;font-family:inherit">'
            +   '<div style="font-size:26px;margin-bottom:10px">⏳</div>'
            +   '<div style="font-size:16px;font-weight:600;margin-bottom:8px">Удаляем источник…</div>'
            +   '<div id="delete-ov-msg" style="font-size:13px;opacity:0.82;margin-bottom:18px;line-height:1.55">Удаляю источник и все его треки в фоне. Это может занять до минуты — не закрывайте страницу.</div>'
            +   '<div style="background:rgba(255,255,255,0.1);border-radius:8px;height:10px;overflow:hidden;margin-bottom:10px">'
            +     '<div id="delete-ov-fill" style="height:100%;width:0;background:var(--accent,#ff8a00);transition:width .3s"></div>'
            +   '</div>'
            +   '<div id="delete-ov-pct" style="font-size:12px;opacity:0.7">подготовка…</div>'
            + '</div>';
        document.body.appendChild(ov);
        return {
            update(processed, total, msg) {
                const fill = ov.querySelector('#delete-ov-fill');
                const pct  = ov.querySelector('#delete-ov-pct');
                const m    = ov.querySelector('#delete-ov-msg');
                if (total > 0) {
                    const p = Math.min(100, Math.round((processed / total) * 100));
                    fill.style.width = p + '%';
                    pct.textContent = p + '% (' + processed + '/' + total + ')';
                } else if (processed > 0) {
                    fill.style.width = '100%';
                    fill.style.background = 'linear-gradient(90deg,transparent,var(--accent,#ff8a00),transparent)';
                    pct.textContent = 'удалено ' + processed + '…';
                }
                if (msg) m.textContent = msg;
            },
            close() { if (ov.parentNode) ov.remove(); }
        };
    }

    let deleteTimer = null;
    function startDeletePoll(ov) {
        let attempts = 0;
        if (deleteTimer) { clearInterval(deleteTimer); deleteTimer = null; }
        const tick = async () => {
            attempts++;
            try {
                const r = await fetch('api/scanner.php');
                const d = (await r.json()).data || {};
                // Интересует только наша задача (scan_type='delete_source').
                if (d.scan_type !== 'delete_source') {
                    // Воркер мог ещё не успеть выставить scan_type — покажем подготовку.
                    ov.update(0, 0, 'Запуск фонового удаления…');
                } else {
                    ov.update(d.processed || 0, d.total || 0, d.message || '');
                }
                if (d.state === 'finished' && d.scan_type === 'delete_source') {
                    if (deleteTimer) { clearInterval(deleteTimer); deleteTimer = null; }
                    ov.close();
                    showMsg('Источник удалён, перезагружаю…', 'ok');
                    setTimeout(() => location.reload(), 800);
                } else if (d.state === 'error' && d.scan_type === 'delete_source') {
                    if (deleteTimer) { clearInterval(deleteTimer); deleteTimer = null; }
                    ov.close();
                    showMsg('Ошибка удаления: ' + (d.message || 'нет деталей'), 'error');
                } else if (d.state === 'idle' || (d.state === 'finished' && d.scan_type !== 'delete_source') || (d.state === 'error' && d.scan_type !== 'delete_source')) {
                    // Канал занят другой задачей или сброшен — наше удаление не запущено.
                    // (Напр.: удаление отклонили 409 из-за идущего скана, а потом скан
                    // завершился — scan_type='full', state='finished'. Раньше тут был
                    // вечный цикл «Запуск фонового удаления…». v7.97.2.)
                    if (deleteTimer) { clearInterval(deleteTimer); deleteTimer = null; }
                    ov.close();
                    showMsg('Удаление не запущено — канал сканирования занят другой задачей или сброшен. Повторите удаление.', 'error');
                } else if (attempts > 120) {
                    // ~3 минуты — воркер, видимо, умер, не выставив finished/error.
                    // Закрываем оверлей и предлагаем сбросить зависшее состояние. v7.97.2.
                    if (deleteTimer) { clearInterval(deleteTimer); deleteTimer = null; }
                    ov.close();
                    showMsg('Удаление не завершилось за 3 мин — фоновый процесс, вероятно, умер и состояние зависло. Сбросьте состояние на панели «Сканирование» и повторите.', 'error');
                }
            } catch (e) {
                // Сеть мигнула — продолжаем поллить.
            }
        };
        tick();
        deleteTimer = setInterval(tick, 1500);
    }

    window.mpdPing = async function (id) {
        try {
            const r = await api('api/remote.php?action=ping&source_id=' + id);
            if (r.success) {
                showMsg('MPD ' + r.data.version + ' OK', 'ok');
            } else {
                showMsg('MPD ping: ' + (r.error || 'fail'), 'error');
            }
        } catch (e) {
            const m = e.message || '';
            // 404 «Нет доступного MPD-источника» — значит активных remote-источников
            // нет в принципе (кнопка ping скрыта для type=local, но вызов мог прийти
            // извне). Только в этом случае подсказка про local уместна.
            //
            // ВАЖНО: раньше здесь было indexOf('MPD') !== -1, что ловило ЛЮБУЮ ошибку
            // с упоминанием MPD — включая 502 «Cannot connect to MPD server» и
            // 500 «MPD password decryption failed» — и выдавало вводящее в заблужде-
            // ние «Это локальный источник». Теперь реальная ошибка показывается как есть.
            const isNoSource = m.indexOf('404') !== -1 && m.indexOf('источника') !== -1;
            if (isNoSource) {
                showMsg('Нет активного remote-источника для MPD — проверьте, что тип источника = «remote (MPD)» и галочка «Активен» включена', 'info');
            } else {
                showMsg('MPD ping: ' + m, 'error');
            }
        }
    };

    // -------- Scanner --------
    async function scanStart(type) {
        console.log('[admin.js] scanStart:', type);

        // Check if scan already running — don't start a second one
        try {
            const cur = await api('api/scanner.php');
            if (cur.data && cur.data.state === 'running') {
                showMsg('Сканирование уже идёт! Дождитесь завершения или нажмите «Остановить».', 'error');
                if (!scanTimer) scanTimer = setInterval(pollScan, 1500);
                pollScan();
                return;
            }
        } catch (e) { /* ignore — proceed */ }

        showMsg('Запускаю сканирование (' + type + ')...', 'info');

        document.querySelectorAll('.scan-buttons .btn').forEach(b => {
            if (!b.dataset.keepEnabled) b.disabled = true;
        });

        const fd = new FormData();
        fd.set('action', 'start');
        fd.set('scan_type', type);
        fd.set('_csrf', CSRF);

        if (!scanTimer) scanTimer = setInterval(pollScan, 1500);
        pollScan();

        fetch('api/scanner.php', {
            method: 'POST',
            headers: { 'X-CSRF-Token': CSRF },
            body: fd,
        }).then(r => {
            console.log('[admin.js] scan POST returned:', r.status);
            pollScan();
        }).catch(e => {
            console.error('[admin.js] scanStart fetch error:', e);
            showMsg('Ошибка запуска: ' + e.message + ' (проверяю статус...)', 'error');
            // Не сбрасываем poller и не включаем кнопки — скан мог запуститься
            // в фоне до того, как POST упал (async lyrics/full). pollScan()
            // сам определит реальный state: idle → включит кнопки, running → продолжит.
            if (!scanTimer) scanTimer = setInterval(pollScan, 1500);
            pollScan();
        });
    }

    async function scanStop() {
        showMsg('Останавливаю...', 'info');
        const fd = new FormData();
        fd.set('action', 'stop');
        fd.set('_csrf', CSRF);
        try {
            await api('api/scanner.php', { method: 'POST', body: fd });
            showMsg('Сигнал остановки отправлен', 'ok');
            pollScan();
        } catch (e) { showMsg('Ошибка: ' + e.message, 'error'); }
    }

    async function scanReset() {
        if (!await customDialog({ mode:'confirm', title:'Сбросить состояние сканирования?', message:'Используйте, если скан завис.', okText:'Сбросить', okClass:'btn-danger' })) return;
        showMsg('Сбрасываю...', 'info');
        const fd = new FormData();
        fd.set('action', 'reset');
        fd.set('_csrf', CSRF);
        try {
            await api('api/scanner.php', { method: 'POST', body: fd });
            showMsg('Состояние сброшено в idle', 'ok');
            document.querySelectorAll('.scan-buttons .btn').forEach(b => b.disabled = false);
            pollScan();
        } catch (e) { showMsg('Ошибка: ' + e.message, 'error'); }
    }

    window.scanStart = scanStart;
    window.scanStop  = scanStop;
    window.scanReset = scanReset;

    // -------- Progress bar + polling --------
    let scanTimer = null;

    function updateProgressBar(processed, total, state) {
        const bar = document.getElementById('scan-progress-bar');
        const fill = document.getElementById('scan-progress-fill');
        const pct = document.getElementById('scan-progress-pct');
        if (!bar || !fill || !pct) return;
        if (total > 0) {
            const p = Math.min(100, Math.round((processed / total) * 100));
            fill.style.width = p + '%';
            pct.textContent = p + '% (' + processed + '/' + total + ')';
            bar.style.display = 'block';
        } else if (state === 'running') {
            // Indeterminate — scan is starting, total not yet known
            fill.style.width = '100%';
            fill.style.background = 'linear-gradient(90deg, transparent, var(--accent), transparent)';
            fill.style.animation = 'pulse 1.5s ease-in-out infinite';
            pct.textContent = 'подготовка...';
            bar.style.display = 'block';
        } else {
            fill.style.width = '0%';
            fill.style.background = '';
            fill.style.animation = '';
            pct.textContent = '0%';
            bar.style.display = 'none';
        }
    }

    window.clearScanLog = async function () {
        if (!await customDialog({ mode:'confirm', title:'Очистить лог сканирования?', message:'Текущее содержимое будет удалено.', okText:'Очистить', okClass:'btn-danger' })) return;
        const fd = new FormData();
        fd.set('action', 'clear');
        fd.set('_csrf', CSRF);
        try {
            const r = await api('api/scan_log.php', { method: 'POST', body: fd });
            const logPane = document.getElementById('scan-log');
            if (logPane) logPane.textContent = r.log || '(лог очищен)';
            showMsg('Лог очищен', 'ok');
        } catch (e) { showMsg('Ошибка: ' + e.message, 'error'); }
    };

    async function pollScan() {
        try {
            const r = await api('api/scanner.php');
            const d = r.data;
            // Удаление источника использует scan_status как канал прогресса (v7.97.0),
            // но это НЕ скан — не показываем scan-сообщения (есть отдельный оверлей
            // sourceDelete). Иначе «Сканирование завершено» ошибочно вспыхнуло бы.
            if (d && d.scan_type === 'delete_source') {
                if (d.state !== 'running' && scanTimer) { clearInterval(scanTimer); scanTimer = null; }
                return;
            }
            console.log('[admin.js] scan status:', d);

            const stateEl = document.getElementById('scan-state');
            const procEl  = document.getElementById('scan-processed');
            const totEl   = document.getElementById('scan-total');
            const msgEl   = document.getElementById('scan-message');
            if (stateEl) stateEl.textContent = d.state;
            if (procEl)  procEl.textContent  = d.processed;
            if (totEl)   totEl.textContent   = d.total;
            if (msgEl)   msgEl.textContent   = d.message || '';

            updateProgressBar(d.processed || 0, d.total || 0, d.state);

            // Load scan log (last 50 lines)
            try {
                const lr = await api('api/scan_log.php?_=' + Date.now());
                const logPane = document.getElementById('scan-log');
                if (logPane) logPane.textContent = lr.log || '(лог пуст)';
            } catch (e) {}

            if (d.state !== 'running') {
                document.querySelectorAll('.scan-buttons .btn').forEach(b => {
                    if (!b.dataset.keepEnabled) b.disabled = false;
                });
            }

            if (d.state === 'running') {
                if (!scanTimer) scanTimer = setInterval(pollScan, 1500);
            } else {
                if (scanTimer) { clearInterval(scanTimer); scanTimer = null; }
                if (d.state === 'error') {
                    showMsg('Ошибка сканирования: ' + (d.message || 'нет деталей'), 'error');
                } else if (d.state === 'finished' && d.processed > 0) {
                    showMsg('Сканирование завершено: ' + d.processed + ' файлов', 'ok');
                }
                // For lyrics batch: if message says "Продолжение" but state=finished
                // it means batch ended and needs restart — only restart if NOT running
                if (d.state === 'finished' && d.scan_type === 'lyrics' && d.processed > 0 &&
                    d.message && d.message.indexOf('Продолжение') !== -1) {
                    console.log('[admin.js] lyrics batch auto-continue at', d.processed);
                    setTimeout(() => scanStart('lyrics'), 1500);
                }
            }
        } catch (e) {
            console.error('[admin.js] pollScan error:', e);
        }
    }

    // -------- Settings --------
    const settingsForm = document.getElementById('settings-form');
    if (settingsForm) {
        settingsForm.addEventListener('submit', async e => {
            e.preventDefault();
            const fd = new FormData(e.target);
            fd.set('_csrf', CSRF);
            try {
                await api('api/settings.php', { method: 'POST', body: fd });
                showMsg('Настройки сохранены', 'ok');
            } catch (err) { showMsg('Ошибка: ' + err.message, 'error'); }
        });
    }

    // -------- Danger zone (cleanup) --------
    window.dbClear = async function (what) {
        const names = {
            history:   'историю прослушиваний',
            covers:    'кэш обложек',
            playlists: 'пользовательские плейлисты',
            library:   'БИБЛИОТЕКУ ПОЛНОСТЬЮ (треки, история, плейлисты, обложки)',
        };
        const warn = names[what] || what;
        if (!await customDialog({ mode:'confirm', title:'Очистить «' + warn + '»?', message:'Операция необратима!', okText:'Очистить', okClass:'btn-danger' })) return;
        if (what === 'library') {
            if (!await customDialog({ mode:'confirm', title:'ПОСЛЕДНЕЕ ПРЕДУПРЕЖДЕНИЕ!', message:'Будут удалены ВСЕ треки из базы.\nАудиофайлы на диске останутся, но нужно будет пересканировать.', okText:'Да, удалить всё', okClass:'btn-danger' })) return;
        }

        showMsg('Очищаю...', 'info');

        if (what === 'covers') {
            try {
                const fd = new FormData();
                fd.set('what', 'covers');
                fd.set('_csrf', CSRF);
                const r = await api('api/cleanup.php', { method: 'POST', body: fd });
                showMsg(r.message || 'Обложки очищены', 'ok');
            } catch (e) { showMsg(e.message, 'error'); }
            return;
        }

        try {
            const fd = new FormData();
            fd.set('what', what);
            fd.set('_csrf', CSRF);
            const r = await api('api/cleanup.php', { method: 'POST', body: fd });
            showMsg(r.message || 'Готово', 'ok');
            setTimeout(() => location.reload(), 1500);
        } catch (e) {
            showMsg('Ошибка: ' + e.message, 'error');
        }
    };

    // -------- Users (управление доступом) --------
    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    async function loadUsers() {
        const tbody = document.getElementById('users-tbody');
        if (!tbody) return;
        try {
            const r = await api('api/users.php');
            const rows = r.data || [];
            const me = r.me || 0;
            const adminCount = r.admin_count || 0;
            if (!rows.length) {
                tbody.innerHTML = '<tr><td colspan="6" style="color:var(--text-muted)">нет пользователей</td></tr>';
                return;
            }
            tbody.innerHTML = rows.map(function (u) {
                const self = (u.id === me) ? ' <small style="color:var(--text-muted)">(вы)</small>' : '';
                const roleLbl = u.role === 'admin' ? '🛡️ admin' : '👤 user';
                const lastLogin = u.last_login_at ? u.last_login_at : '—';
                const mustChange = u.must_change_pwd ? '🔒 да' : 'нет';
                const canDelete = (u.id !== me) && !(u.role === 'admin' && adminCount <= 1);
                const delBtn = canDelete
                    ? ' <button type="button" class="btn btn-small btn-danger" onclick="userDelete(' + u.id + ')">🗑</button>'
                    : '';
                return '<tr data-uid="' + u.id + '" data-username="' + escapeHtml(u.username) + '">'
                    + '<td>' + u.id + '</td>'
                    + '<td>' + escapeHtml(u.username) + self + '</td>'
                    + '<td>' + roleLbl + '</td>'
                    + '<td>' + escapeHtml(lastLogin) + '</td>'
                    + '<td>' + mustChange + '</td>'
                    + '<td><button type="button" class="btn btn-small" onclick="userEdit(' + u.id + ')">✎</button>' + delBtn + '</td>'
                    + '</tr>';
            }).join('');
        } catch (e) {
            showMsg('Не удалось загрузить пользователей: ' + e.message, 'error');
        }
    }

    // Открыть модальное окно редактирования пользователя (имя + пароль).
    // Кастомный modal-overlay, НЕ browser prompt — чтобы дать изменить и имя,
    // и пароль в одном окне (по запросу пользователя).
    window.userEdit = function (id) {
        const row = document.querySelector('#users-tbody tr[data-uid="' + id + '"]');
        const current = row ? (row.getAttribute('data-username') || '') : '';
        const modal = document.getElementById('user-edit-modal');
        const f = document.getElementById('user-edit-form');
        if (!modal || !f) return;
        f.elements['user_id'].value = id;
        f.elements['new_username'].value = current;
        if (f.elements['new_password']) f.elements['new_password'].value = '';
        if (f.elements['force_change']) f.elements['force_change'].checked = false;
        modal.classList.add('active');
        setTimeout(() => { const ni = f.elements['new_username']; if (ni) ni.focus(); }, 50);
    };

    window.userEditClose = function () {
        const modal = document.getElementById('user-edit-modal');
        if (modal) modal.classList.remove('active');
    };

    window.userDelete = async function (id) {
        const row = document.querySelector('#users-tbody tr[data-uid="' + id + '"]');
        const name = row ? (row.getAttribute('data-username') || '') : '';
        if (!await customDialog({ mode:'confirm', title:'Удалить пользователя «' + name + '»?', message:'Плейлисты и история пользователя будут удалены (CASCADE).', okText:'Удалить', okClass:'btn-danger' })) return;
        const fd = new FormData();
        fd.set('action', 'delete');
        fd.set('user_id', id);
        fd.set('_csrf', CSRF);
        try {
            await api('api/users.php', { method: 'POST', body: fd });
            showMsg('Пользователь удалён', 'ok');
            loadUsers();
        } catch (e) { showMsg('Ошибка: ' + e.message, 'error'); }
    };

    const userCreateForm = document.getElementById('user-create-form');
    if (userCreateForm) {
        userCreateForm.addEventListener('submit', async e => {
            e.preventDefault();
            const fd = new FormData(userCreateForm);
            fd.set('_csrf', CSRF);
            try {
                const r = await api('api/users.php', { method: 'POST', body: fd });
                showMsg('Пользователь создан: ' + (r.username || ''), 'ok');
                userCreateForm.reset();
                const mc = userCreateForm.querySelector('[name=must_change_pwd]'); if (mc) mc.checked = true;
                loadUsers();
            } catch (err) { showMsg('Ошибка: ' + err.message, 'error'); }
        });
    }

    // Submit модального окна редактирования пользователя (action=edit).
    // new_password пусто → не отправляем, бэкенд оставит старый пароль.
    const userEditForm = document.getElementById('user-edit-form');
    if (userEditForm) {
        userEditForm.addEventListener('submit', async e => {
            e.preventDefault();
            const fd = new FormData(userEditForm);
            fd.set('action', 'edit');
            fd.set('_csrf', CSRF);
            if (!fd.get('new_password')) fd.delete('new_password');
            try {
                const r = await api('api/users.php', { method: 'POST', body: fd });
                let msg = 'Сохранено';
                if (r.renamed && r.password_set) msg = 'Имя и пароль изменены';
                else if (r.renamed) msg = 'Имя входа изменено: ' + (r.username || '');
                else if (r.password_set) msg = 'Пароль изменён';
                showMsg(msg, 'ok');
                userEditClose();
                loadUsers();
            } catch (err) { showMsg('Ошибка: ' + err.message, 'error'); }
        });
    }

    if (document.getElementById('users-tbody')) loadUsers();

    // -------- Initial poll --------
    console.log('[admin.js] init done, starting first poll');
    pollScan();
})();

/**
 * bootstrap-data.js (P2-6): читает конфиг приложения из
 * <script type="application/json" id="app-config"> и экспонирует его на window
 * как глобалы, которые ожидает legacy player.js (window.__USER__, __PAGE__ и
 * т.д.). Заменяет старый inline <script>-блок, чтобы можно было включить
 * строгую CSP (script-src 'self').
 */
(function () {
    'use strict';
    var el = document.getElementById('app-config');
    var cfg = {};
    if (el) {
        try { cfg = JSON.parse(el.textContent || '{}'); } catch (e) { cfg = {}; }
    }
    window.__USER__           = cfg.user || null;
    window.__PAGE__           = cfg.page_size || 50;
    window.__SOURCE__         = cfg.source || '';
    window.__SOURCE_TYPE__    = cfg.source_type || 'local';
    window.__DEFAULT_VIEW__   = cfg.default_view || 'list';
    window.__DEFAULT_THEME__  = cfg.default_theme || 'orange';
    window.__DEFAULT_VIS__    = cfg.default_vis || 'bars';
    window.__SHUFFLE_MODE__   = cfg.shuffle_mode || 'combined';
    window.__AUTO_SHUFFLE__   = cfg.auto_shuffle !== '0';   // default true
    window.__CSRF_TOKEN__     = cfg.csrf_token || '';
})();

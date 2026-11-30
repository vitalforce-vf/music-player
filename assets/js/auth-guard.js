/**
 * Auth-guard (P0-2): перехватывает fetch-ответы с HTTP 401/403-must_change
 * и редиректит браузер на login.php. Загружается перед player.js / admin.js,
 * чтобы обернуть оригинальный window.fetch до того, как любой модуль
 * захватит ссылку на него.
 */
(function () {
    'use strict';
    if (window.__MPM_AUTH_GUARD) return;
    window.__MPM_AUTH_GUARD = true;

    var origFetch = window.fetch;
    if (typeof origFetch !== 'function') return;

    function redirectToLogin() {
        if (location.pathname.indexOf('/api/') !== -1) return; // никогда не редиректим сам API-путь
        var here = location.pathname + location.search;
        location.href = 'login.php?redirect=' + encodeURIComponent(here);
    }

    window.fetch = function (input, init) {
        return origFetch.call(window, input, init).then(function (resp) {
            if (resp.status === 401) {
                redirectToLogin();
            } else if (resp.status === 403) {
                // Пытаемся прочитать флаг must_change из JSON-тела, если есть.
                resp.clone().json().then(function (data) {
                    if (data && data.must_change) {
                        location.href = 'login.php?action=change';
                    }
                }).catch(function () { /* не JSON — игнорируем */ });
            }
            return resp;
        });
    };
})();

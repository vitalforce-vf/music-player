/**
 * visualizer-loader.js (P2-5): ленивая загрузка тяжёлого WebGL-бандла
 * визуализаторов.
 *
 * Файл visualizers-webgl.js (~3939 строк, ~663 КБ с Three.js) больше НЕ
 * грузится eagerly в index.php. Вместо этого, когда пользователь впервые
 * выбирает 3D / GLSL-визуализатор, player.js вызывает window.__loadWebGLViz(),
 * которая инъектирует <script>-тег по требованию. Это ускоряет первую отрисовку
 * на ~663 КБ для всех, кто никогда не использует WebGL-визуализатор.
 *
 * Промис резолвится в true, если window.WebGLViz стал доступен, false при
 * ошибке загрузки. Последующие вызовы возвращают кэшированный промис (одна
 * загрузка).
 */
(function () {
    'use strict';
    if (window.__loadWebGLViz) return;

    // Путь к WebGL-бандлу. Предпочитает Vite-собранную dist-версию, если
    // страница отметила её доступной (index.php ставит data-атрибут на
    // <html> или <script>); иначе откатывается к legacy-источнику.
    function bundlePath() {
        var el = document.querySelector('script[data-webgl-src]');
        if (el && el.getAttribute('data-webgl-src')) {
            return el.getAttribute('data-webgl-src');
        }
        return 'assets/js/visualizers-webgl.js';
    }

    var inflight = null;

    window.__loadWebGLViz = function () {
        if (window.WebGLViz) return Promise.resolve(true);
        if (inflight) return inflight;
        inflight = new Promise(function (resolve) {
            var s = document.createElement('script');
            s.src = bundlePath();
            s.async = true;
            s.onload  = function () { resolve(!!window.WebGLViz); };
            s.onerror = function () { resolve(false); };
            document.head.appendChild(s);
        });
        return inflight;
    };
})();

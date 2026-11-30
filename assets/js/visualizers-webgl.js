/* ============================================================
 *  WebGL визуализаторы — Three.js + Raw WebGL/GLSL
 *  v7.71 — 3d_cube: ADDITIVE blending (+=), без mix — чистые яркие цвета
 *
 *  Архитектура:
 *    - WebGLVizEngine: главный движок, управляет render loop
 *    - Реестр визуализаторов VIS_WEBGL_REGISTRY
 *    - FPS мониторинг с auto-fallback на Canvas 2D
 *    - API: start(mode, analyser), stop(), isActive()
 *
 *  Визуализаторы:
 *    Three.js: 3d_cube, 3d_sphere, 3d_particles, 3d_tunnel, 3d_landscape, 3d_spiral
 *    Raw WebGL/GLSL: glsl_plasma, glsl_retrowave, glsl_fractal, glsl_audio_terrain
 *
 *  Three.js загружается динамически через ES module import.
 *  Скрипт сам добавляет importmap если его ещё нет.
 * ============================================================ */

(function () {
    'use strict';

    // ---- Динамическая загрузка Three.js через ES Modules ----
    // Three.js r150+ убрал глобальный THREE из UMD-сборки.
    // Используем importmap + dynamic import().
    // three.module.js лежит локально в assets/js/vendor/ — работает офлайн.
    let THREE = null;
    let threeLoading = null;

    // Абсолютный URL до three.module.js.
    // importmap ТРЕБУЕТ полноценный URL (http://, /, ./, ../).
    // Голый "assets/js/vendor/three.module.js" браузер игнорирует:
    //   "Ignored an import map value of 'three': Bare specifier"
    // Решаем через URL текущего скрипта — работает при любом расположении проекта.
    function detectVendorDir() {
        // Способ 1: document.currentScript (работает во время исполнения скрипта)
        try {
            const cs = document.currentScript;
            if (cs && cs.src) {
                // .../assets/js/visualizers-webgl.js -> .../assets/js/vendor/
                return cs.src.replace(/[^/]*$/, '') + 'vendor/';
            }
        } catch (e) {}

        // Способ 2: найти все <script src> с visualizers-webgl.js
        try {
            const scripts = document.querySelectorAll('script[src*="visualizers-webgl"]');
            for (const s of scripts) {
                if (s.src) {
                    return s.src.replace(/[^/]*$/, '') + 'vendor/';
                }
            }
        } catch (e) {}

        // Способ 3: относительный путь от текущей страницы
        // Предполагаем стандартное расположение index.php в корне проекта
        return './assets/js/vendor/';
    }
    const THREE_URL = detectVendorDir() + 'three.module.js';
    console.log('[viz-webgl] THREE_URL =', THREE_URL);

    function ensureImportmap() {
        if (document.querySelector('script[data-three-importmap]')) return;
        const im = document.createElement('script');
        im.type = 'importmap';
        im.setAttribute('data-three-importmap', '1');
        im.textContent = JSON.stringify({
            imports: {
                // Локальный файл — работает без интернета
                "three": THREE_URL
            }
        });
        document.head.appendChild(im);
        console.log('[viz-webgl] importmap installed:', im.textContent);
    }

    function loadThree() {
        if (THREE) return Promise.resolve(THREE);
        if (threeLoading) return threeLoading;
        // Импортируем Three.js напрямую по URL. Динамический import() принимает
        // полный URL (или './...'-путь) и работает В РАНТАЙМЕ без importmap.
        // Раньше здесь был bare-спецификатор import('three') + рантайм-importmap
        // (ensureImportmap), но браузеры игнорируют <script type="importmap">,
        // добавленный в DOM после начала загрузки модулей страницы — в итоге
        // import('three') падал с "Failed to resolve module specifier 'three'"
        // и ВСЕ 3d_* визуализаторы (type:'threejs') не запускались. GLSL-эффекты
        // (raw WebGL, без Three.js) поэтому работали, а 3D — нет.
        threeLoading = import(THREE_URL).then(mod => {
            THREE = mod;
            console.log('[viz-webgl] Three.js loaded (local), revision:', THREE.REVISION);
            return THREE;
        }).catch(e => {
            console.error('[viz-webgl] Failed to load Three.js:', e);
            threeLoading = null;
            throw e;
        });
        return threeLoading;
    }

    // Canvas для WebGL. При каждом stop() заменяем на новый элемент —
    // это ГАРАНТИРУЕТ чистый WebGL контекст. Один canvas не может иметь
    // два разных контекста (Three.js WebGL2 + raw 'webgl'), поэтому
    // при переключении между 3D и GLSL визуализаторами нужно пересоздавать canvas.
    let canvas = document.getElementById('visualizer-webgl');
    if (!canvas) {
        console.warn('[viz-webgl] canvas #visualizer-webgl not found');
        return;
    }
    // Сохранить оригинальный canvas для возможности复活
    const canvasParent = canvas.parentNode;
    const canvasId = 'visualizer-webgl';

    // ---- Состояние движка ----
    let active = false;
    let currentMode = null;
    let analyser = null;
    let audioCtx = null;
    let freqData = null;
    let rafId = null;
    let renderer = null;       // Three.js renderer или WebGL context
    let currentViz = null;     // объект визуализатора

    // ---- FPS мониторинг ----
    let fpsHistory = [];
    let lastFrameTime = 0;
    let lowFpsStartTime = 0;
    let fallbackNotified = false;

    // ---- Реестр визуализаторов ----
    // Каждый визуализатор: { type, label, init(canvas, gl?), update(freqData, dt), stop() }
    const VIS_WEBGL_REGISTRY = {};

    function registerViz(id, config) {
        VIS_WEBGL_REGISTRY[id] = config;
    }

    // ============ FPS МОНИТОРИНГ ============
    function checkFps(now) {
        if (lastFrameTime > 0) {
            const delta = now - lastFrameTime;
            const fps = 1000 / delta;
            fpsHistory.push(fps);
            if (fpsHistory.length > 60) fpsHistory.shift();

            // Средний FPS за последние 60 кадров
            const avgFps = fpsHistory.reduce((a, b) => a + b, 0) / fpsHistory.length;

            if (avgFps < 30) {
                if (lowFpsStartTime === 0) lowFpsStartTime = now;
                // Низкий FPS более 3 секунд — предложить fallback
                if (now - lowFpsStartTime > 3000 && !fallbackNotified) {
                    fallbackNotified = true;
                    console.warn('[viz-webgl] Низкий FPS:', avgFps.toFixed(1));
                    if (window.__Player && window.__Player.notify) {
                        window.__Player.notify(
                            '⚠️ Низкий FPS (' + avgFps.toFixed(0) + '). Переключаю на Canvas 2D...',
                            'error'
                        );
                    }
                    // Auto-fallback: выключаем WebGL визуализатор
                    if (window.__Player) {
                        const state = window.__Player.state;
                        if (state) {
                            state.visualizer = 'off';
                            if (window.__Player.applyVisualizer) window.__Player.applyVisualizer();
                        }
                    }
                }
            } else {
                lowFpsStartTime = 0;
            }
        }
        lastFrameTime = now;
    }

    // ============ УТИЛИТЫ ============
    function getAvgFreq(start, end) {
        if (!freqData) return 0;
        let sum = 0;
        const s = Math.floor(start), e = Math.floor(end);
        for (let i = s; i < e && i < freqData.length; i++) sum += freqData[i];
        return sum / Math.max(1, e - s);
    }

    function resizeCanvas() {
        const dpr = Math.min(window.devicePixelRatio || 1, 2);  // баланс качества/производительности
        canvas.width = window.innerWidth * dpr;
        canvas.height = window.innerHeight * dpr;
        canvas.style.width = window.innerWidth + 'px';
        canvas.style.height = window.innerHeight + 'px';
    }

    // ============ THREE.JS ВИЗУАЛИЗАТОРЫ ============

    // ---- 3D Частицы (GPU) ----
    function init3DParticles() {
        if (!THREE) return null;
        const scene = new THREE.Scene();
        const camera = new THREE.PerspectiveCamera(60, canvas.width / canvas.height, 0.1, 1000);
        camera.position.z = 5;

        const renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, alpha: true });
        renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        renderer.setSize(canvas.width, canvas.height, false);
        renderer.setClearColor(0x000000, 0);

        // 20K частиц — больше плотности, сочнее визуал
        const COUNT = 20000;
        const positions = new Float32Array(COUNT * 3);
        const colors = new Float32Array(COUNT * 3);
        const sizes = new Float32Array(COUNT);
        const offsets = new Float32Array(COUNT);

        for (let i = 0; i < COUNT; i++) {
            // Сферическое распределение — плотнее к центру
            const r = Math.pow(Math.random(), 0.6) * 2.2 + 0.3;
            const theta = Math.random() * Math.PI * 2;
            const phi = Math.acos(2 * Math.random() - 1);
            positions[i * 3] = r * Math.sin(phi) * Math.cos(theta);
            positions[i * 3 + 1] = r * Math.sin(phi) * Math.sin(theta);
            positions[i * 3 + 2] = r * Math.cos(phi);

            // Цвет — сочный неон (полный hue spectrum, max saturation)
            const hue = i / COUNT;
            const c = new THREE.Color().setHSL(hue, 1.0, 0.55);
            colors[i * 3] = c.r;
            colors[i * 3 + 1] = c.g;
            colors[i * 3 + 2] = c.b;

            sizes[i] = Math.random() * 0.06 + 0.025;
            offsets[i] = Math.random() * Math.PI * 2;
        }

        const geometry = new THREE.BufferGeometry();
        geometry.setAttribute('position', new THREE.BufferAttribute(positions, 3));
        geometry.setAttribute('aColor', new THREE.BufferAttribute(colors, 3));
        geometry.setAttribute('aSize', new THREE.BufferAttribute(sizes, 1));
        geometry.setAttribute('aOffset', new THREE.BufferAttribute(offsets, 1));

        const material = new THREE.ShaderMaterial({
            uniforms: {
                uTime: { value: 0 },
                uBass: { value: 0 },
                uMid: { value: 0 },
                uTreble: { value: 0 }
            },
            vertexShader: `
                attribute vec3 aColor;
                attribute float aSize;
                attribute float aOffset;
                uniform float uTime;
                uniform float uBass;
                uniform float uMid;
                uniform float uTreble;
                varying vec3 vColor;
                varying float vAlpha;
                
                void main() {
                    vColor = aColor;
                    
                    // Орбитальное движение
                    float angle = uTime * 0.3 + aOffset;
                    mat3 rot = mat3(
                        cos(angle), 0.0, sin(angle),
                        0.0, 1.0, 0.0,
                        -sin(angle), 0.0, cos(angle)
                    );
                    vec3 pos = rot * position;
                    
                    // Пульсация от баса
                    float pulse = 1.0 + uBass * 0.5;
                    pos *= pulse;
                    
                    // Колебание от средних частот
                    pos.x += sin(uTime * 2.0 + aOffset * 5.0) * uMid * 0.3;
                    pos.y += cos(uTime * 1.5 + aOffset * 3.0) * uMid * 0.3;
                    
                    vec4 mvPos = modelViewMatrix * vec4(pos, 1.0);
                    gl_Position = projectionMatrix * mvPos;
                    
                    // Размер частицы
                    gl_PointSize = aSize * 100.0 * (1.0 + uTreble) / -mvPos.z;
                    vAlpha = 0.7 + uTreble * 0.3;
                }
            `,
            fragmentShader: `
                varying vec3 vColor;
                varying float vAlpha;
                
                void main() {
                    // Soft particle with strong glow — 3-layer
                    vec2 uv = gl_PointCoord - 0.5;
                    float d = length(uv);
                    if (d > 0.5) discard;
                    
                    // Базовый круг
                    float core = 1.0 - smoothstep(0.0, 0.2, d);
                    // Halo (свечение)
                    float halo = 1.0 - smoothstep(0.0, 0.5, d);
                    halo = pow(halo, 2.0);
                    
                    // Цвет: ядро белое, halo — собственный цвет
                    vec3 col = mix(vColor, vec3(1.0), core * 0.6);
                    col += vColor * halo * 1.5;
                    
                    float alpha = (core + halo * 0.5) * vAlpha;
                    gl_FragColor = vec4(col, alpha);
                }
            `,
            transparent: true,
            depthWrite: false,
            blending: THREE.AdditiveBlending
        });

        const points = new THREE.Points(geometry, material);
        scene.add(points);

        return {
            scene, camera, renderer, material, points, geometry,
            update(freqData, dt) {
                const bass = getAvgFreq(0, freqData.length * 0.1) / 255;
                const mid = getAvgFreq(freqData.length * 0.2, freqData.length * 0.5) / 255;
                const treble = getAvgFreq(freqData.length * 0.6, freqData.length) / 255;

                this.material.uniforms.uTime.value += dt;
                this.material.uniforms.uBass.value = bass;
                this.material.uniforms.uMid.value = mid;
                this.material.uniforms.uTreble.value = treble;

                this.points.rotation.y += dt * 0.1;

                this.renderer.render(this.scene, this.camera);
            },
            stop() {
                this.geometry && this.geometry.dispose();
                this.material && this.material.dispose();
                this.renderer && this.renderer.dispose();
            }
        };
    }

    // ---- 3D Туннель → Полёт сквозь космос со звёздами ----
    // Концепция:
    //   - Звёзды 3 типов: холодные голубые, тёплые жёлто-красные, белые
    //   - Каждый тип по-своему реагирует на музыку:
    //     * голубые → высокие частоты (мерцают)
    //     * жёлто-красные → бас (вспыхивают и enlarging)
    //     * белые → средние (пульсируют)
    //   - Полёт ускоряется от баса → эффект warp speed
    //   - Звёзды летят мимо камеры, оставляя лёгкий trail
    //   - Far stars (медленные, далёкие) + near stars (быстрые, близкие)
    //   - При сильном басе — burst: все звёзды становятся крупнее и ярче
    //   - Лёгкая туманность на фоне — 3 цвета (магента/циан/фиолет)
    //   - Camera slight roll от средних частот (как корабль качается)
    function init3DTunnel() {
        if (!THREE) return null;
        const scene = new THREE.Scene();
        scene.fog = new THREE.FogExp2(0x000005, 0.018);
        const camera = new THREE.PerspectiveCamera(75, canvas.width / canvas.height, 0.1, 2000);
        camera.position.set(0, 0, 0);

        const renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, alpha: true });
        renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        renderer.setSize(canvas.width, canvas.height, false);
        renderer.setClearColor(0x000000, 0);

        // ===== Far stars — далёкое звёздное поле (медленное движение) =====
        const FAR_COUNT = 1500;
        const farPos = new Float32Array(FAR_COUNT * 3);
        const farCol = new Float32Array(FAR_COUNT * 3);
        const farSize = new Float32Array(FAR_COUNT);
        const farType = new Float32Array(FAR_COUNT);   // 0=blue, 1=warm, 2=white
        const farSeed = new Float32Array(FAR_COUNT);   // случайная фаза мерцания
        for (let i = 0; i < FAR_COUNT; i++) {
            // Сферическое распределение в большом объёме перед камерой
            const z = -Math.random() * 800 - 50;  // дальность
            const r = Math.random() * 60 + 5;
            const theta = Math.random() * Math.PI * 2;
            const phi = Math.acos(2 * Math.random() - 1);
            farPos[i * 3] = r * Math.sin(phi) * Math.cos(theta);
            farPos[i * 3 + 1] = r * Math.sin(phi) * Math.sin(theta);
            farPos[i * 3 + 2] = z;

            // Тип звезды: 6 типов для разнообразия цветов
            // 0=голубые, 1=тёплые, 2=белые, 3=зелёные, 4=фиолетовые, 5=розовые
            const tr = Math.random();
            let type, color;
            if (tr < 0.20) {
                type = 0;
                color = new THREE.Color().setHSL(0.55 + Math.random() * 0.11, 0.7, 0.6 + Math.random() * 0.3);
            } else if (tr < 0.45) {
                type = 1;
                color = new THREE.Color().setHSL(Math.random() * 0.12, 0.85, 0.55 + Math.random() * 0.3);
            } else if (tr < 0.60) {
                type = 2;
                const l = 0.8 + Math.random() * 0.2;
                color = new THREE.Color().setRGB(l, l, l);
            } else if (tr < 0.75) {
                type = 3;
                color = new THREE.Color().setHSL(0.30 + Math.random() * 0.07, 0.8, 0.55 + Math.random() * 0.25);
            } else if (tr < 0.88) {
                type = 4;
                color = new THREE.Color().setHSL(0.75 + Math.random() * 0.06, 0.85, 0.55 + Math.random() * 0.3);
            } else {
                type = 5;
                color = new THREE.Color().setHSL(0.92 + Math.random() * 0.06, 0.9, 0.6 + Math.random() * 0.25);
            }
            farCol[i * 3] = color.r; farCol[i * 3 + 1] = color.g; farCol[i * 3 + 2] = color.b;
            farSize[i] = 0.5 + Math.random() * 1.5;
            farType[i] = type;
            farSeed[i] = Math.random();
        }
        const farGeo = new THREE.BufferGeometry();
        farGeo.setAttribute('position', new THREE.BufferAttribute(farPos, 3));
        farGeo.setAttribute('aColor', new THREE.BufferAttribute(farCol, 3));
        farGeo.setAttribute('aSize', new THREE.BufferAttribute(farSize, 1));
        farGeo.setAttribute('aType', new THREE.BufferAttribute(farType, 1));
        farGeo.setAttribute('aSeed', new THREE.BufferAttribute(farSeed, 1));

        // ===== Near stars — близкие, проносятся мимо быстро (warp effect) =====
        const NEAR_COUNT = 500;
        const nearPos = new Float32Array(NEAR_COUNT * 3);
        const nearCol = new Float32Array(NEAR_COUNT * 3);
        const nearSize = new Float32Array(NEAR_COUNT);
        const nearType = new Float32Array(NEAR_COUNT);
        const nearSeed = new Float32Array(NEAR_COUNT);
        for (let i = 0; i < NEAR_COUNT; i++) {
            // Звёзды в более узком конусе перед камерой — для эффекта трубы
            const z = -Math.random() * 200 - 5;
            const r = Math.random() * 15 + 2;
            const theta = Math.random() * Math.PI * 2;
            nearPos[i * 3] = Math.cos(theta) * r;
            nearPos[i * 3 + 1] = Math.sin(theta) * r;
            nearPos[i * 3 + 2] = z;

            // 6 типов цветов — разнообразие
            const tr = Math.random();
            let type, color;
            if (tr < 0.17) {
                type = 0;
                color = new THREE.Color().setHSL(0.55 + Math.random() * 0.11, 0.9, 0.6);
            } else if (tr < 0.42) {
                type = 1;
                color = new THREE.Color().setHSL(Math.random() * 0.12, 0.95, 0.6);
            } else if (tr < 0.57) {
                type = 2;
                const l = 0.85;
                color = new THREE.Color().setRGB(l, l, l);
            } else if (tr < 0.72) {
                type = 3;
                color = new THREE.Color().setHSL(0.30 + Math.random() * 0.07, 0.9, 0.6);
            } else if (tr < 0.86) {
                type = 4;
                color = new THREE.Color().setHSL(0.75 + Math.random() * 0.06, 0.95, 0.6);
            } else {
                type = 5;
                color = new THREE.Color().setHSL(0.92 + Math.random() * 0.06, 0.95, 0.65);
            }
            nearCol[i * 3] = color.r; nearCol[i * 3 + 1] = color.g; nearCol[i * 3 + 2] = color.b;
            nearSize[i] = 1.5 + Math.random() * 2.5;
            nearType[i] = type;
            nearSeed[i] = Math.random();
        }
        const nearGeo = new THREE.BufferGeometry();
        nearGeo.setAttribute('position', new THREE.BufferAttribute(nearPos, 3));
        nearGeo.setAttribute('aColor', new THREE.BufferAttribute(nearCol, 3));
        nearGeo.setAttribute('aSize', new THREE.BufferAttribute(nearSize, 1));
        nearGeo.setAttribute('aType', new THREE.BufferAttribute(nearType, 1));
        nearGeo.setAttribute('aSeed', new THREE.BufferAttribute(nearSeed, 1));

        // Общий ShaderMaterial для звёзд — вся реакция на музыку в шейдере
        const starMat = new THREE.ShaderMaterial({
            uniforms: {
                uTime: { value: 0 },
                uBass: { value: 0 },
                uMid: { value: 0 },
                uTreble: { value: 0 },
                uPixelRatio: { value: Math.min(window.devicePixelRatio, 2) }
            },
            vertexShader: `
                attribute vec3 aColor;
                attribute float aSize;
                attribute float aType;   // 0=blue, 1=warm, 2=white
                attribute float aSeed;
                uniform float uTime;
                uniform float uBass;
                uniform float uMid;
                uniform float uTreble;
                uniform float uPixelRatio;
                varying vec3 vColor;
                varying float vAlpha;
                varying float vType;
                varying float vTwinkle;
                
                void main() {
                    vColor = aColor;
                    vType = aType;
                    
                    // Мерцание — каждая звезда мерцает со своей фазой
                    vTwinkle = 0.6 + 0.4 * sin(uTime * (1.5 + aSeed * 2.0) + aSeed * 6.28);
                    
                    // Реакция на частоты зависит от типа звезды (6 типов):
                    float sizeBoost = 1.0;
                    float alphaBoost = 1.0;
                    
                    if (aType < 0.5) {
                        // 0 — Голубые: реагируют на высокие (treble) — мерцают
                        sizeBoost = 1.0 + uTreble * 1.5;
                        alphaBoost = 1.0 + uTreble * 1.2;
                        vTwinkle *= (1.0 + uTreble * 1.5);
                    } else if (aType < 1.5) {
                        // 1 — Тёплые: реагируют на бас — вспыхивают
                        sizeBoost = 1.0 + uBass * 2.5;
                        alphaBoost = 1.0 + uBass * 1.5;
                        vTwinkle *= (1.0 + uBass * 0.5);
                    } else if (aType < 2.5) {
                        // 2 — Белые: реагируют на средние — пульсируют
                        sizeBoost = 1.0 + uMid * 1.8;
                        alphaBoost = 1.0 + uMid * 1.0;
                    } else if (aType < 3.5) {
                        // 3 — Зелёные: реагируют на нижние средние — дышат
                        sizeBoost = 1.0 + uMid * 1.3 + uBass * 0.5;
                        alphaBoost = 1.0 + uMid * 0.8;
                        vTwinkle *= (1.0 + uMid * 0.7);
                    } else if (aType < 4.5) {
                        // 4 — Фиолетовые: реагируют на бас + treble — вспышки
                        sizeBoost = 1.0 + uBass * 1.5 + uTreble * 1.0;
                        alphaBoost = 1.0 + uBass * 0.8 + uTreble * 0.5;
                    } else {
                        // 5 — Розовые: реагируют на верхние mid — мягкое мерцание
                        sizeBoost = 1.0 + uMid * 1.0 + uTreble * 0.8;
                        alphaBoost = 1.0 + uTreble * 0.8;
                        vTwinkle *= (1.0 + uTreble * 0.6);
                    }
                    
                    // Общий burst от сильного баса — все звёзды крупнее
                    sizeBoost += uBass * 0.5;
                    
                    vec4 mvPos = modelViewMatrix * vec4(position, 1.0);
                    gl_Position = projectionMatrix * mvPos;
                    
                    // Размер точки зависит от расстояния (ближе = больше)
                    gl_PointSize = aSize * sizeBoost * uPixelRatio * 100.0 / -mvPos.z;
                    
                    vAlpha = alphaBoost;
                }
            `,
            fragmentShader: `
                varying vec3 vColor;
                varying float vAlpha;
                varying float vType;
                varying float vTwinkle;
                
                void main() {
                    vec2 uv = gl_PointCoord - 0.5;
                    float d = length(uv);
                    if (d > 0.5) discard;
                    
                    // Ядро звезды — яркое, белое в центре
                    float core = 1.0 - smoothstep(0.0, 0.15, d);
                    // Halo — цветной
                    float halo = 1.0 - smoothstep(0.0, 0.5, d);
                    halo = pow(halo, 2.0);
                    // Доп. свечение — крест (как у ярких звёзд на фото)
                    float cross = max(
                        exp(-abs(uv.x) * 30.0) * exp(-abs(uv.y) * 5.0),
                        exp(-abs(uv.y) * 30.0) * exp(-abs(uv.x) * 5.0)
                    ) * 0.5;
                    
                    // Цвет: ядро белое, halo — собственный цвет звезды
                    vec3 col = mix(vColor, vec3(1.0), core * 0.8);
                    col += vColor * halo * 1.5;
                    col += vColor * cross;
                    
                    float alpha = (core + halo * 0.7 + cross * 0.3) * vAlpha * vTwinkle;
                    gl_FragColor = vec4(col, alpha);
                }
            `,
            transparent: true,
            depthWrite: false,
            blending: THREE.AdditiveBlending
        });

        const farStars = new THREE.Points(farGeo, starMat);
        const nearStars = new THREE.Points(nearGeo, starMat);
        scene.add(farStars);
        scene.add(nearStars);

        // ===== Туманность на фоне — 6 цветных облаков (вся палитра радуги) =====
        const NEB_COUNT = 1800;
        const nebPos = new Float32Array(NEB_COUNT * 3);
        const nebCol = new Float32Array(NEB_COUNT * 3);
        const nebSize = new Float32Array(NEB_COUNT);
        const nebSeed = new Float32Array(NEB_COUNT);
        // 6 кластеров — каждый со своим цветом радуги и позицией в пространстве
        const nebClusters = [
            { pos: [-30,  10, -150], hue: 0.00 },  // красный
            { pos: [ 40, -15, -200], hue: 0.08 },  // оранжевый
            { pos: [  0,  25, -250], hue: 0.14 },  // жёлтый
            { pos: [-45, -20, -180], hue: 0.33 },  // зелёный
            { pos: [ 35,  20, -220], hue: 0.55 },  // циан
            { pos: [  0, -30, -280], hue: 0.78 },  // фиолетовый
        ];
        for (let i = 0; i < NEB_COUNT; i++) {
            // Распределение в 6 кластерах
            const cluster = nebClusters[Math.floor(Math.random() * 6)];
            const r = Math.random() * 35;
            const theta = Math.random() * Math.PI * 2;
            const phi = Math.acos(2 * Math.random() - 1);
            nebPos[i * 3] = cluster.pos[0] + r * Math.sin(phi) * Math.cos(theta);
            nebPos[i * 3 + 1] = cluster.pos[1] + r * Math.sin(phi) * Math.sin(theta);
            nebPos[i * 3 + 2] = cluster.pos[2] + r * Math.cos(phi);

            // Цвет кластера + лёгкий hue-jitter для разнообразия
            const hueJitter = (Math.random() - 0.5) * 0.04;
            const c = new THREE.Color().setHSL(cluster.hue + hueJitter, 0.9, 0.5);
            nebCol[i * 3] = c.r; nebCol[i * 3 + 1] = c.g; nebCol[i * 3 + 2] = c.b;
            nebSize[i] = 8 + Math.random() * 15;
            nebSeed[i] = Math.random();
        }
        const nebGeo = new THREE.BufferGeometry();
        nebGeo.setAttribute('position', new THREE.BufferAttribute(nebPos, 3));
        nebGeo.setAttribute('aColor', new THREE.BufferAttribute(nebCol, 3));
        nebGeo.setAttribute('aSize', new THREE.BufferAttribute(nebSize, 1));
        nebGeo.setAttribute('aSeed', new THREE.BufferAttribute(nebSeed, 1));
        const nebMat = new THREE.ShaderMaterial({
            uniforms: {
                uTime: { value: 0 },
                uBass: { value: 0 },
                uMid: { value: 0 },
                uPixelRatio: { value: Math.min(window.devicePixelRatio, 2) }
            },
            vertexShader: `
                attribute vec3 aColor;
                attribute float aSize;
                attribute float aSeed;
                uniform float uTime;
                uniform float uBass;
                uniform float uMid;
                uniform float uPixelRatio;
                varying vec3 vColor;
                varying float vAlpha;
                
                void main() {
                    vColor = aColor;
                    vec4 mvPos = modelViewMatrix * vec4(position, 1.0);
                    gl_Position = projectionMatrix * mvPos;
                    gl_PointSize = aSize * uPixelRatio * 200.0 / -mvPos.z;
                    // Туманность дышит от баса и средних
                    vAlpha = (0.15 + uBass * 0.4 + uMid * 0.2) * (0.7 + 0.3 * sin(uTime + aSeed * 6.28));
                }
            `,
            fragmentShader: `
                varying vec3 vColor;
                varying float vAlpha;
                
                void main() {
                    vec2 uv = gl_PointCoord - 0.5;
                    float d = length(uv);
                    if (d > 0.5) discard;
                    // Мягкое облако
                    float halo = 1.0 - smoothstep(0.0, 0.5, d);
                    halo = pow(halo, 2.5);
                    vec3 col = vColor * halo * 1.5;
                    float alpha = halo * vAlpha;
                    gl_FragColor = vec4(col, alpha);
                }
            `,
            transparent: true,
            depthWrite: false,
            blending: THREE.AdditiveBlending
        });
        const nebula = new THREE.Points(nebGeo, nebMat);
        scene.add(nebula);

        let time = 0;
        const FAR_DEPTH = 800;
        const NEAR_DEPTH = 200;
        const NEB_DEPTH = 300;
        return {
            scene, camera, renderer, farStars, farGeo, nearStars, nearGeo,
            nebula, nebGeo, starMat, nebMat,
            update(freqData, dt) {
                time += dt;
                const bass = getAvgFreq(0, freqData.length * 0.1) / 255;
                const mid = getAvgFreq(freqData.length * 0.2, freqData.length * 0.5) / 255;
                const treble = getAvgFreq(freqData.length * 0.6, freqData.length) / 255;

                // Warp speed — полёт ускоряется от баса
                const farSpeed = 8 + bass * 40;
                const nearSpeed = 25 + bass * 120;  // ближние летят быстрее
                const nebSpeed = 3 + bass * 8;

                // Двигаем far stars к камере
                const farP = this.farGeo.attributes.position.array;
                for (let i = 0; i < FAR_COUNT; i++) {
                    farP[i * 3 + 2] += farSpeed * dt;
                    if (farP[i * 3 + 2] > 5) {
                        farP[i * 3 + 2] -= FAR_DEPTH;
                        // Перебросить в случайную X,Y позицию
                        const r = Math.random() * 60 + 5;
                        const theta = Math.random() * Math.PI * 2;
                        const phi = Math.acos(2 * Math.random() - 1);
                        farP[i * 3] = r * Math.sin(phi) * Math.cos(theta);
                        farP[i * 3 + 1] = r * Math.sin(phi) * Math.sin(theta);
                    }
                }
                this.farGeo.attributes.position.needsUpdate = true;

                // Двигаем near stars — быстрее
                const nearP = this.nearGeo.attributes.position.array;
                for (let i = 0; i < NEAR_COUNT; i++) {
                    nearP[i * 3 + 2] += nearSpeed * dt;
                    if (nearP[i * 3 + 2] > 5) {
                        nearP[i * 3 + 2] -= NEAR_DEPTH;
                        const r = Math.random() * 15 + 2;
                        const theta = Math.random() * Math.PI * 2;
                        nearP[i * 3] = Math.cos(theta) * r;
                        nearP[i * 3 + 1] = Math.sin(theta) * r;
                    }
                }
                this.nearGeo.attributes.position.needsUpdate = true;

                // Двигаем туманность — медленно
                const nebP = this.nebGeo.attributes.position.array;
                for (let i = 0; i < NEB_COUNT; i++) {
                    nebP[i * 3 + 2] += nebSpeed * dt;
                    if (nebP[i * 3 + 2] > 5) {
                        nebP[i * 3 + 2] -= NEB_DEPTH;
                        // Перебросить в один из 6 кластеров (новый случайный)
                        const cluster = nebClusters[Math.floor(Math.random() * 6)];
                        const r = Math.random() * 35;
                        const theta = Math.random() * Math.PI * 2;
                        const phi = Math.acos(2 * Math.random() - 1);
                        nebP[i * 3] = cluster.pos[0] + r * Math.sin(phi) * Math.cos(theta);
                        nebP[i * 3 + 1] = cluster.pos[1] + r * Math.sin(phi) * Math.sin(theta);
                    }
                }
                this.nebGeo.attributes.position.needsUpdate = true;

                // Обновляем uniforms
                this.starMat.uniforms.uTime.value = time;
                this.starMat.uniforms.uBass.value = bass;
                this.starMat.uniforms.uMid.value = mid;
                this.starMat.uniforms.uTreble.value = treble;
                this.nebMat.uniforms.uTime.value = time;
                this.nebMat.uniforms.uBass.value = bass;
                this.nebMat.uniforms.uMid.value = mid;

                // Покачивание камеры — как корабль в потоке
                this.camera.position.x = Math.sin(time * 0.3) * 0.8;
                this.camera.position.y = Math.cos(time * 0.2) * 0.5;
                // Roll камеры от средних частот
                this.camera.rotation.z = Math.sin(time * 0.4) * 0.05 + mid * 0.15;
                this.camera.lookAt(
                    Math.sin(time * 0.5) * 2,
                    Math.cos(time * 0.3) * 1.5,
                    -50
                );

                this.renderer.render(this.scene, this.camera);
            },
            stop() {
                this.farGeo && this.farGeo.dispose();
                this.nearGeo && this.nearGeo.dispose();
                this.nebGeo && this.nebGeo.dispose();
                this.starMat && this.starMat.dispose();
                this.nebMat && this.nebMat.dispose();
                this.renderer && this.renderer.dispose();
            }
        };
    }

    // ============ RAW WEBGL / GLSL ВИЗУАЛИЗАТОРЫ ============

    // ---- Утилита: создать shader program ----
    function createShaderProgram(gl, vsSource, fsSource) {
        const vs = gl.createShader(gl.VERTEX_SHADER);
        gl.shaderSource(vs, vsSource);
        gl.compileShader(vs);
        if (!gl.getShaderParameter(vs, gl.COMPILE_STATUS)) {
            console.error('[viz-webgl] VS compile error:', gl.getShaderInfoLog(vs));
            return null;
        }
        const fs = gl.createShader(gl.FRAGMENT_SHADER);
        gl.shaderSource(fs, fsSource);
        gl.compileShader(fs);
        if (!gl.getShaderParameter(fs, gl.COMPILE_STATUS)) {
            console.error('[viz-webgl] FS compile error:', gl.getShaderInfoLog(fs));
            return null;
        }
        const prog = gl.createProgram();
        gl.attachShader(prog, vs);
        gl.attachShader(prog, fs);
        gl.linkProgram(prog);
        if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) {
            console.error('[viz-webgl] Program link error:', gl.getProgramInfoLog(prog));
            return null;
        }
        return prog;
    }

    function initFullscreenGLSL(fsSource) {
        // Пробуем webgl2, потом webgl, потом experimental-webgl
        const gl = canvas.getContext('webgl2') ||
                   canvas.getContext('webgl') ||
                   canvas.getContext('experimental-webgl');
        if (!gl) {
            console.error('[viz-webgl] WebGL not supported on this canvas');
            return null;
        }
        console.log('[viz-webgl] GLSL context acquired:', gl.constructor.name);

        const vsSource = `
            attribute vec2 aPosition;
            void main() {
                gl_Position = vec4(aPosition, 0.0, 1.0);
            }
        `;

        const prog = createShaderProgram(gl, vsSource, fsSource);
        if (!prog) return null;

        // Fullscreen quad
        const buffer = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, buffer);
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([
            -1, -1,  1, -1,  -1, 1,
            -1,  1,  1, -1,   1, 1
        ]), gl.STATIC_DRAW);

        const aPos = gl.getAttribLocation(prog, 'aPosition');
        const uTime = gl.getUniformLocation(prog, 'uTime');
        const uResolution = gl.getUniformLocation(prog, 'uResolution');
        const uBass = gl.getUniformLocation(prog, 'uBass');
        const uMid = gl.getUniformLocation(prog, 'uMid');
        const uTreble = gl.getUniformLocation(prog, 'uTreble');
        const uFreq = gl.getUniformLocation(prog, 'uFreq');

        // Текстура с частотами
        const freqTex = gl.createTexture();
        const FREQ_SIZE = 128;
        const freqArr = new Uint8Array(FREQ_SIZE);

        return {
            gl, prog, buffer, freqTex,
            update(freqData, dt) {
                const gl = this.gl;
                const bass = getAvgFreq(0, freqData.length * 0.1) / 255;
                const mid = getAvgFreq(freqData.length * 0.2, freqData.length * 0.5) / 255;
                const treble = getAvgFreq(freqData.length * 0.6, freqData.length) / 255;

                // Обновить текстуру частот
                for (let i = 0; i < FREQ_SIZE; i++) {
                    freqArr[i] = freqData[Math.floor(i / FREQ_SIZE * freqData.length)] || 0;
                }
                gl.bindTexture(gl.TEXTURE_2D, this.freqTex);
                gl.texImage2D(gl.TEXTURE_2D, 0, gl.LUMINANCE, FREQ_SIZE, 1, 0,
                              gl.LUMINANCE, gl.UNSIGNED_BYTE, freqArr);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);

                gl.viewport(0, 0, canvas.width, canvas.height);
                gl.clearColor(0, 0, 0, 0);
                gl.clear(gl.COLOR_BUFFER_BIT);

                gl.useProgram(this.prog);
                gl.bindBuffer(gl.ARRAY_BUFFER, this.buffer);
                gl.enableVertexAttribArray(this.aPos);
                gl.vertexAttribPointer(this.aPos, 2, gl.FLOAT, false, 0, 0);

                const t = (this._time || 0) + dt;
                this._time = t;
                gl.uniform1f(uTime, t);
                gl.uniform2f(uResolution, canvas.width, canvas.height);
                gl.uniform1f(uBass, bass);
                gl.uniform1f(uMid, mid);
                gl.uniform1f(uTreble, treble);
                gl.activeTexture(gl.TEXTURE0);
                gl.bindTexture(gl.TEXTURE_2D, this.freqTex);
                gl.uniform1i(uFreq, 0);

                gl.drawArrays(gl.TRIANGLES, 0, 6);
            },
            stop() {
                const gl = this.gl;
                gl.deleteBuffer(this.buffer);
                gl.deleteTexture(this.freqTex);
                gl.deleteProgram(this.prog);
            }
        };
    }

    // ---- GLSL Плазма ----
    function initGLSLPlasma() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv * 2.0 - 1.0;
                p.x *= uResolution.x / uResolution.y;
                
                float t = uTime * 0.5;
                
                // Классическая плазма — больше слоёв
                float v = sin(p.x * 3.0 + t);
                v += sin(p.y * 2.0 - t * 1.3);
                v += sin((p.x + p.y) * 2.5 + t * 0.7);
                v += sin(length(p) * 4.0 - t * 2.0);
                v += uBass * 2.5 * sin(p.x * 5.0 + t * 3.0);
                v += uMid * 1.5 * sin(p.y * 4.0 - t * 2.0);
                v += uTreble * 1.0 * sin((p.x - p.y) * 7.0 + t * 4.0);
                // Нормализуем в 0..1
                float vNorm = (v + 7.0) / 14.0;
                
                // Цвет — широкий hue-диапазон (весь спектр) + анимация
                float hue = fract(vNorm + t * 0.1 + uBass * 0.3);
                // Сочный цвет: max saturation, высокая lightness
                vec3 col = hsv2rgb(vec3(hue, 1.0, 0.9));
                
                // 3 контрастных цвета для разнообразия — triadic palette
                vec3 col2 = hsv2rgb(vec3(fract(hue + 0.33), 1.0, 1.0));
                vec3 col3 = hsv2rgb(vec3(fract(hue + 0.66), 1.0, 1.0));
                
                // Смешиваем три цвета по плазме
                col = mix(col, col2, smoothstep(0.33, 0.66, vNorm));
                col = mix(col, col3, smoothstep(0.66, 1.0, vNorm));
                
                // Подсветка от баса — общий бум
                col *= 0.7 + uBass * 0.8;
                
                // Спектральные всплески — каждый с другим цветом
                float f = texture2D(uFreq, vec2(uv.x, 0.5)).r / 255.0;
                float f2 = texture2D(uFreq, vec2(fract(uv.x + 0.3), 0.5)).r / 255.0;
                col += col2 * f * 0.8;
                col += col3 * f2 * 0.6;
                
                // Bright boost — общая яркость
                col *= 1.3;
                
                // Bloom
                col += col * uBass * 0.7;
                
                gl_FragColor = vec4(col, 0.95);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Ретровейв ----
    function initGLSLRetrowave() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            float rand(vec2 co) {
                return fract(sin(dot(co.xy, vec2(12.9898, 78.233))) * 43758.5453);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv;
                
                float t = uTime;
                float horizon = 0.45 + uBass * 0.04;
                
                // Небо — глубокий закат с пурпурной дымкой
                vec3 skyTop = vec3(0.15, 0.0, 0.35);    // глубокий фиолетовый
                vec3 skyMid = vec3(0.9, 0.15, 0.55);    // маджента
                vec3 skyBot = vec3(1.0, 0.55, 0.25);    // оранжевый
                vec3 skyHorizon = vec3(1.0, 0.95, 0.5); // жёлтый на горизонте
                vec3 sky;
                if (p.y > horizon) {
                    float h = (p.y - horizon) / (1.0 - horizon);
                    sky = mix(skyHorizon, skyBot, smoothstep(0.0, 0.3, h));
                    sky = mix(sky, skyMid, smoothstep(0.3, 0.6, h));
                    sky = mix(sky, skyTop, smoothstep(0.6, 1.0, h));
                } else {
                    sky = vec3(0.05, 0.0, 0.1);
                }
                
                // Большое пульсирующее солнце с полосами
                if (p.y > horizon - 0.001) {
                    vec2 sunPos = vec2(0.5, horizon + 0.05);
                    float sunR = 0.22 + uBass * 0.06;
                    float d = length((p - sunPos) * vec2(1.0, 1.3));
                    
                    // Glow halo вокруг солнца
                    float glow = exp(-d * 4.0) * 0.5;
                    sky += vec3(1.0, 0.5, 0.3) * glow;
                    
                    if (d < sunR) {
                        vec3 sun1 = vec3(1.0, 0.95, 0.3);   // жёлто-белое ядро
                        vec3 sun2 = vec3(1.0, 0.3, 0.6);    // маджента край
                        vec3 sun = mix(sun2, sun1, 1.0 - d / sunR);
                        // Полосы на солнце — горизонтальные
                        float stripes = step(0.5, sin(p.y * 100.0 + t * 1.5));
                        // Полосы исчезают к центру
                        float stripeFade = smoothstep(0.0, 0.15, d / sunR);
                        sun *= (1.0 - stripes * 0.6 * stripeFade);
                        // Дополнительные полосы от баса
                        float bassStripes = step(0.5, sin(p.y * 60.0 - t * 3.0));
                        sun *= (1.0 - bassStripes * 0.4 * uBass * stripeFade);
                        sky = mix(sky, sun, smoothstep(sunR, sunR * 0.95, d));
                    }
                }
                
                // Сетка на земле — крупнее и ярче
                vec3 col = sky;
                if (p.y < horizon) {
                    float gy = (horizon - p.y);
                    float persp = 1.0 / (gy + 0.01);
                    // Горизонтальные линии — быстрее
                    float yLine = abs(fract(gy * 10.0 - t * 2.0) - 0.5);
                    float yGrid = smoothstep(0.46, 0.5, yLine) * persp * 0.7;
                    // Вертикальные линии
                    float xCenter = (p.x - 0.5) * persp;
                    float xLine = abs(fract(xCenter * 5.0) - 0.5);
                    float xGrid = smoothstep(0.46, 0.5, xLine) * persp * 0.5;
                    
                    // Неоновая сетка — маджента → циан
                    vec3 gridCol1 = vec3(1.0, 0.15, 0.85);  // маджента
                    vec3 gridCol2 = vec3(0.2, 1.0, 0.95);   // циан
                    float gridMix = sin(t * 0.5 + gy * 2.0) * 0.5 + 0.5;
                    vec3 gridCol = mix(gridCol1, gridCol2, gridMix);
                    
                    col = mix(vec3(0.05, 0.0, 0.1), gridCol, max(yGrid, xGrid));
                    col *= 0.6 + uBass * 1.2;
                    
                    // Glow от горизонта
                    float horizonGlow = smoothstep(0.0, 0.2, gy) * smoothstep(0.4, 0.0, gy);
                    col += gridCol * horizonGlow * 0.5;
                }
                
                // Сильные scanlines
                float scan = sin(p.y * uResolution.y * 0.7) * 0.06;
                col -= scan;
                
                // Chromatic aberration — усилен
                float ca = 0.008 + uTreble * 0.01;
                col.r = mix(col.r, col.r + 0.15, ca);
                col.b = mix(col.b, col.b - 0.1, ca);
                
                // VHS noise
                float noise = rand(p + t) * 0.06 * (0.5 + uMid);
                col += noise;
                
                // Bloom от баса
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- 3D Ландшафт ----
    function init3DLandscape() {
        if (!THREE) return null;
        const scene = new THREE.Scene();
        scene.fog = new THREE.FogExp2(0x05050a, 0.025);
        const camera = new THREE.PerspectiveCamera(60, canvas.width / canvas.height, 0.1, 1000);
        camera.position.set(0, 8, 12);
        camera.lookAt(0, 0, 0);

        const renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, alpha: true });
        renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        renderer.setSize(canvas.width, canvas.height, false);
        renderer.setClearColor(0x000000, 0);

        // PlaneGeometry с высокой детализацией — деформируем вершины в vertex shader
        const SEG = 96;
        const geometry = new THREE.PlaneGeometry(30, 30, SEG, SEG);
        geometry.rotateX(-Math.PI / 2);  // горизонтально

        const material = new THREE.ShaderMaterial({
            uniforms: {
                uTime: { value: 0 },
                uBass: { value: 0 },
                uMid: { value: 0 },
                uTreble: { value: 0 },
                uFreqTex: { value: null }
            },
            vertexShader: `
                uniform float uTime;
                uniform float uBass;
                uniform float uMid;
                uniform float uTreble;
                attribute vec2 aFreqUV;
                varying float vHeight;
                varying vec3 vWorldPos;
                varying vec2 vUv;
                
                // Simplex noise (упрощённый, 2D)
                // Ashima snoise(vec2): использует vec3 permute, не vec4!
                vec2 mod289(vec2 x) { return x - floor(x * (1.0 / 289.0)) * 289.0; }
                vec3 mod289(vec3 x) { return x - floor(x * (1.0 / 289.0)) * 289.0; }
                vec3 permute(vec3 x) { return mod289(((x*34.0)+1.0)*x); }
                vec4 taylorInvSqrt(vec4 r) { return 1.79284291400159 - 0.85373472095314 * r; }
                float snoise(vec2 v) {
                    const vec4 C = vec4(0.211324865405187, 0.366025403784439, -0.577350269189626, 0.024390243902439);
                    vec2 i = floor(v + dot(v, C.yy));
                    vec2 x0 = v - i + dot(i, C.xx);
                    vec2 i1 = (x0.x > x0.y) ? vec2(1.0, 0.0) : vec2(0.0, 1.0);
                    vec4 x12 = x0.xyxy + C.xxzz;
                    x12.xy -= i1;
                    i = mod289(i);
                    vec3 p = permute(permute(i.y + vec3(0.0, i1.y, 1.0)) + i.x + vec3(0.0, i1.x, 1.0));
                    // m — vec3, не float! Каноничный код Ashima.
                    vec3 m = max(0.5 - vec3(dot(x0,x0), dot(x12.xy,x12.xy), dot(x12.zw,x12.zw)), 0.0);
                    m = m*m;
                    m = m*m;
                    vec3 x = 2.0 * fract(p * C.www) - 1.0;
                    vec3 h = abs(x) - 0.5;
                    vec3 ox = floor(x + 0.5);
                    vec3 a0 = x - ox;
                    m *= 1.79284291400159 - 0.85373472095314 * (a0*a0 + h*h);
                    vec3 g;
                    g.x  = a0.x  * x0.x  + h.x  * x12.x;
                    g.yz = a0.yz * x12.yz + h.yz * C.xy;
                    return 130.0 * dot(m, g);
                }
                
                void main() {
                    vUv = uv;
                    vec3 pos = position;
                    
                    // Высота от шума + частот
                    float n = snoise(pos.xz * 0.2 + uTime * 0.1) * 1.5;
                    n += snoise(pos.xz * 0.5 - uTime * 0.05) * 0.5;
                    
                    // Деформация от баса по центру
                    float distFromCenter = length(pos.xz);
                    float bassHill = uBass * 3.0 * exp(-distFromCenter * 0.1);
                    
                    // Волны от средних частот
                    float wave = sin(pos.x * 0.5 + uTime * 2.0) * sin(pos.z * 0.5 - uTime * 1.5) * uMid * 1.5;
                    
                    float h = n + bassHill + wave;
                    pos.y = h;
                    vHeight = h;
                    vWorldPos = pos;
                    
                    gl_Position = projectionMatrix * modelViewMatrix * vec4(pos, 1.0);
                }
            `,
            fragmentShader: `
                uniform float uTime;
                uniform float uBass;
                uniform float uMid;
                uniform float uTreble;
                varying float vHeight;
                varying vec3 vWorldPos;
                varying vec2 vUv;
                
                vec3 hsv2rgb(vec3 c) {
                    vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                    vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                    return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
                }
                
                void main() {
                    // Биолюминесцентная палитра — сочные неоновые цвета
                    // Hue зависит от высоты — холодные низины → горячие пики
                    float hue = 0.55 - vHeight * 0.08 + uTime * 0.03;
                    vec3 col = hsv2rgb(vec3(fract(hue), 1.0, 0.5 + vHeight * 0.3));
                    
                    // Дополнительный горячий акцент на пиках
                    if (vHeight > 1.5) {
                        vec3 hotCol = hsv2rgb(vec3(fract(hue + 0.4), 1.0, 1.0));
                        col = mix(col, hotCol, smoothstep(1.5, 3.0, vHeight));
                    }
                    
                    // Сетка поверх ландшафта — яркая, цвет смещён
                    vec2 grid = abs(fract(vWorldPos.xz * 0.5) - 0.5);
                    float line = smoothstep(0.45, 0.5, max(grid.x, grid.y));
                    vec3 gridCol = hsv2rgb(vec3(fract(hue + 0.5), 1.0, 1.0));
                    col += line * gridCol * (0.8 + uBass * 2.0);
                    
                    // Glow по гребням (высокие точки)
                    float ridge = smoothstep(1.0, 2.5, vHeight);
                    col += ridge * gridCol * (0.5 + uMid * 1.5);
                    
                    // Туман по глубине
                    float dist = length(vWorldPos.xz - vec2(0.0, 0.0));
                    float fogFactor = exp(-dist * 0.04);
                    col *= fogFactor;
                    
                    // Bloom от баса
                    col += col * uBass * 0.6;
                    
                    gl_FragColor = vec4(col, 0.95);
                }
            `,
            transparent: true,
            side: THREE.DoubleSide
        });

        const terrain = new THREE.Mesh(geometry, material);
        scene.add(terrain);

        // Сетка wireframe поверх
        const wireMat = new THREE.MeshBasicMaterial({
            color: 0x00ffff, wireframe: true, transparent: true, opacity: 0.15
        });
        const wireTerrain = new THREE.Mesh(geometry, wireMat);
        wireTerrain.position.y = 0.05;
        scene.add(wireTerrain);

        let time = 0;
        return {
            scene, camera, renderer, material, terrain, wireTerrain, geometry, wireMat,
            update(freqData, dt) {
                time += dt;
                const bass = getAvgFreq(0, freqData.length * 0.1) / 255;
                const mid = getAvgFreq(freqData.length * 0.2, freqData.length * 0.5) / 255;
                const treble = getAvgFreq(freqData.length * 0.6, freqData.length) / 255;

                this.material.uniforms.uTime.value = time;
                this.material.uniforms.uBass.value = bass;
                this.material.uniforms.uMid.value = mid;
                this.material.uniforms.uTreble.value = treble;

                // Вращение камеры
                const angle = time * 0.1;
                this.camera.position.x = Math.sin(angle) * 12;
                this.camera.position.z = Math.cos(angle) * 12;
                this.camera.position.y = 8 + Math.sin(time * 0.3) * 1.5;
                this.camera.lookAt(0, 0.5, 0);

                this.renderer.render(this.scene, this.camera);
            },
            stop() {
                this.geometry && this.geometry.dispose();
                this.material && this.material.dispose();
                this.wireMat && this.wireMat.dispose();
                this.renderer && this.renderer.dispose();
            }
        };
    }

    // ---- GLSL Фрактал (Mandelbrot/Julia) ----
    function initGLSLFractal() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5) * 2.0;
                p.x *= uResolution.x / uResolution.y;
                
                // Динамический центр + сильный zoom от баса
                vec2 center = vec2(-0.5 + sin(uTime * 0.15) * 0.4, cos(uTime * 0.1) * 0.2);
                float zoom = 1.5 - uBass * 0.7 - uMid * 0.2;
                vec2 c = p * zoom + center;
                
                // Julia parameter — вращается от средних и высоких
                float juliaAngle = uTime * 0.1 + uMid * 2.0 + uTreble;
                vec2 juliaParam = 0.7885 * vec2(cos(juliaAngle), sin(juliaAngle));
                
                // Итерации Julia
                vec2 z = c;
                const int MAX_ITER = 100;
                int iter = MAX_ITER;
                for (int i = 0; i < MAX_ITER; i++) {
                    if (dot(z, z) > 4.0) { iter = i; break; }
                    z = vec2(z.x * z.x - z.y * z.y, 2.0 * z.x * z.y) + juliaParam;
                }
                
                // Smooth coloring
                float smooth_t = float(iter) + 1.0 - log2(log2(max(dot(z, z), 1.0)));
                smooth_t = smooth_t / float(MAX_ITER);
                
                // Сочная палитра — многоцветная, насыщенная
                float hue = smooth_t * 1.2 + uTime * 0.05 + uTreble * 0.3;
                vec3 col = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                
                // Дополнительный контрастный цвет
                vec3 hotCol = hsv2rgb(vec3(fract(hue + 0.4), 1.0, 1.0));
                col = mix(col, hotCol, 0.4 * smooth_t);
                
                // Глубина
                col *= 0.4 + smooth_t * 2.0;
                col *= 0.6 + uBass * 0.8;
                
                // Если точка внутри множества — глубокий чёрный с лёгким тоном
                if (iter == MAX_ITER) col = vec3(0.02, 0.0, 0.05);
                
                // Лёгкий glow от частот
                float freq = texture2D(uFreq, vec2(smooth_t, 0.5)).r / 255.0;
                col += hsv2rgb(vec3(fract(hue + 0.2), 1.0, 1.0)) * freq * 0.5;
                
                // Bloom от баса
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Audio Terrain (осциллограф-террайн) ----
    function initGLSLAudioTerrain() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv;
                
                // 3D-проекция: горизонт в центре, перспектива вниз
                float horizon = 0.42;
                vec3 col = vec3(0.0);
                
                if (p.y < horizon) {
                    // Небо — глубокое с цветными вспышками от баса
                    float h = p.y / horizon;
                    col = mix(vec3(0.05, 0.0, 0.15), vec3(0.2, 0.05, 0.35), h);
                    // Цветные акценты от баса
                    col += hsv2rgb(vec3(fract(uTime * 0.1), 1.0, 1.0)) * (1.0 - h) * uBass * 0.8;
                    // Звёзды
                    float star = step(0.998, fract(sin(dot(floor(p * 200.0), vec2(12.9898, 78.233))) * 43758.5453));
                    col += vec3(1.0) * star * (1.0 - h) * 0.8;
                } else {
                    // Земля — перспективный террайн из частот
                    float depth = (p.y - horizon) / (1.0 - horizon);
                    float persp = 1.0 / (depth + 0.05);
                    
                    // X-координата в "мире"
                    float wx = (p.x - 0.5) * persp * 2.0;
                    
                    // Частота на этой глубине
                    float freqIdx = fract(depth * 3.0 - uTime * 0.3);
                    float f = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                    
                    // Высота террейна от частоты
                    float height = f * (1.0 + persp * 0.3);
                    
                    // Сетка: горизонтальные линии
                    float yLine = abs(fract(depth * 25.0 - uTime * 0.5) - 0.5);
                    float yGrid = smoothstep(0.46, 0.5, yLine) * persp * 1.0;
                    
                    // Сетка: вертикальные линии
                    float xLine = abs(fract(wx * 5.0) - 0.5);
                    float xGrid = smoothstep(0.46, 0.5, xLine) * persp * 0.7;
                    
                    // Цвет сетки — сочный неон, меняется от частоты и глубины
                    float hue = 0.5 + depth * 0.3 + uTime * 0.05 + f * 0.2;
                    vec3 gridCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    gridCol *= 0.8 + height * 2.5;
                    
                    // Осциллограмма — волна на террейне, ярче
                    float waveY = horizon + height * 0.18 * persp;
                    float waveDist = abs(p.y - waveY);
                    float wave = smoothstep(0.015, 0.0, waveDist) * persp;
                    
                    // Сборка цвета — глубокий фон + яркая сетка
                    col = vec3(0.05, 0.0, 0.12);
                    col += gridCol * max(yGrid, xGrid);
                    
                    // Волна — контрастный цвет
                    vec3 waveCol = hsv2rgb(vec3(fract(hue + 0.5), 1.0, 1.0));
                    col += waveCol * wave * (1.5 + uTreble * 2.0);
                    
                    // Glow вокруг волны
                    float waveGlow = smoothstep(0.05, 0.0, waveDist) * persp;
                    col += waveCol * waveGlow * 0.6;
                    
                    // Затемнение по глубине
                    col *= 0.4 + depth * 0.6;
                }
                
                // Глоу от баса — пурпурный
                col += vec3(0.15, 0.0, 0.25) * uBass;
                
                // Scanlines
                float scan = sin(p.y * uResolution.y * 0.7) * 0.025;
                col -= scan;
                
                // Bloom от баса
                col += col * uBass * 0.5;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- 3D Туманность (галактика со звёздами и облаками) ----
    function init3DNebula() {
        if (!THREE) return null;
        const scene = new THREE.Scene();
        scene.fog = new THREE.FogExp2(0x000005, 0.02);
        const camera = new THREE.PerspectiveCamera(60, canvas.width / canvas.height, 0.1, 1000);
        camera.position.set(0, 1, 8);

        const renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, alpha: true });
        renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        renderer.setSize(canvas.width, canvas.height, false);
        renderer.setClearColor(0x000000, 0);

        // ===== Звёзды (20K) — фоновое звёздное поле =====
        const STARS = 8000;
        const starPos = new Float32Array(STARS * 3);
        const starCol = new Float32Array(STARS * 3);
        const starSize = new Float32Array(STARS);
        for (let i = 0; i < STARS; i++) {
            // Сферическое распределение в большом объёме
            const r = 15 + Math.random() * 20;
            const theta = Math.random() * Math.PI * 2;
            const phi = Math.acos(2 * Math.random() - 1);
            starPos[i * 3] = r * Math.sin(phi) * Math.cos(theta);
            starPos[i * 3 + 1] = r * Math.sin(phi) * Math.sin(theta);
            starPos[i * 3 + 2] = r * Math.cos(phi);
            // Цвет звёзд — холодные/тёплые
            const t = Math.random();
            const c = t < 0.5
                ? new THREE.Color().setHSL(0.55 + Math.random() * 0.05, 0.4, 0.7 + Math.random() * 0.3)
                : new THREE.Color().setHSL(0.08 + Math.random() * 0.05, 0.6, 0.7 + Math.random() * 0.3);
            starCol[i * 3] = c.r; starCol[i * 3 + 1] = c.g; starCol[i * 3 + 2] = c.b;
            starSize[i] = Math.random() * 0.08 + 0.02;
        }
        const starGeo = new THREE.BufferGeometry();
        starGeo.setAttribute('position', new THREE.BufferAttribute(starPos, 3));
        starGeo.setAttribute('aColor', new THREE.BufferAttribute(starCol, 3));
        starGeo.setAttribute('aSize', new THREE.BufferAttribute(starSize, 1));
        const starMat = new THREE.ShaderMaterial({
            uniforms: { uTime: { value: 0 }, uBass: { value: 0 } },
            vertexShader: `
                attribute vec3 aColor;
                attribute float aSize;
                uniform float uTime;
                uniform float uBass;
                varying vec3 vColor;
                varying float vTwinkle;
                void main() {
                    vColor = aColor;
                    // Мерцание
                    vTwinkle = 0.5 + 0.5 * sin(uTime * 2.0 + aSize * 100.0);
                    vec4 mvPos = modelViewMatrix * vec4(position, 1.0);
                    gl_Position = projectionMatrix * mvPos;
                    gl_PointSize = aSize * 100.0 * (1.0 + uBass * 0.3) / -mvPos.z;
                }
            `,
            fragmentShader: `
                varying vec3 vColor;
                varying float vTwinkle;
                void main() {
                    vec2 uv = gl_PointCoord - 0.5;
                    float d = length(uv);
                    if (d > 0.5) discard;
                    float core = 1.0 - smoothstep(0.0, 0.15, d);
                    float halo = 1.0 - smoothstep(0.0, 0.5, d);
                    halo = pow(halo, 2.0);
                    vec3 col = mix(vColor, vec3(1.0), core * 0.7) + vColor * halo;
                    float alpha = (core + halo * 0.4) * vTwinkle;
                    gl_FragColor = vec4(col, alpha);
                }
            `,
            transparent: true, depthWrite: false, blending: THREE.AdditiveBlending
        });
        const stars = new THREE.Points(starGeo, starMat);
        scene.add(stars);

        // ===== Туманность — газовые облака из крупных частиц =====
        const NEB = 5000;
        const nebPos = new Float32Array(NEB * 3);
        const nebCol = new Float32Array(NEB * 3);
        const nebSize = new Float32Array(NEB);
        const nebOffset = new Float32Array(NEB);
        for (let i = 0; i < NEB; i++) {
            // Эллипсоидальное распределение — диск галактики
            const r = Math.pow(Math.random(), 0.5) * 5;
            const theta = Math.random() * Math.PI * 2;
            const yJitter = (Math.random() - 0.5) * 0.8 * (1 - r / 6);
            nebPos[i * 3] = r * Math.cos(theta);
            nebPos[i * 3 + 1] = yJitter;
            nebPos[i * 3 + 2] = r * Math.sin(theta);
            // Цвет — разнообразная палитра: 6 цветовых семейств для разнообразия
            // Каждый цвет берётся случайно из 6 диапазонов hue
            const hueChoice = Math.random();
            let hue;
            if (hueChoice < 0.17) {
                hue = 0.00 + Math.random() * 0.05;  // красный
            } else if (hueChoice < 0.34) {
                hue = 0.08 + Math.random() * 0.05;  // оранжевый
            } else if (hueChoice < 0.50) {
                hue = 0.30 + Math.random() * 0.05;  // зелёный
            } else if (hueChoice < 0.67) {
                hue = 0.55 + Math.random() * 0.05;  // циан
            } else if (hueChoice < 0.84) {
                hue = 0.78 + Math.random() * 0.05;  // фиолетовый
            } else {
                hue = 0.92 + Math.random() * 0.08;  // маджента
            }
            const c = new THREE.Color().setHSL(hue, 1.0, 0.65);
            nebCol[i * 3] = c.r; nebCol[i * 3 + 1] = c.g; nebCol[i * 3 + 2] = c.b;
            nebSize[i] = 0.3 + Math.random() * 0.5;
            nebOffset[i] = Math.random();
        }
        const nebGeo = new THREE.BufferGeometry();
        nebGeo.setAttribute('position', new THREE.BufferAttribute(nebPos, 3));
        nebGeo.setAttribute('aColor', new THREE.BufferAttribute(nebCol, 3));
        nebGeo.setAttribute('aSize', new THREE.BufferAttribute(nebSize, 1));
        nebGeo.setAttribute('aOffset', new THREE.BufferAttribute(nebOffset, 1));
        const nebMat = new THREE.ShaderMaterial({
            uniforms: {
                uTime: { value: 0 }, uBass: { value: 0 },
                uMid: { value: 0 }, uTreble: { value: 0 }
            },
            vertexShader: `
                attribute vec3 aColor;
                attribute float aSize;
                attribute float aOffset;
                uniform float uTime;
                uniform float uBass;
                uniform float uMid;
                uniform float uTreble;
                varying vec3 vColor;
                varying float vAlpha;
                void main() {
                    vColor = aColor;
                    vec3 pos = position;
                    // Орбитальное вращение вокруг центра
                    float angle = uTime * (0.1 + aOffset * 0.05);
                    float r = length(pos.xz);
                    float a = atan(pos.z, pos.x) + angle;
                    pos.x = cos(a) * r;
                    pos.z = sin(a) * r;
                    // Пульсация от баса — расширение
                    pos *= 1.0 + uBass * 0.3;
                    // Волна от средних
                    pos.y += sin(uTime + aOffset * 10.0) * uMid * 0.5;
                    vec4 mvPos = modelViewMatrix * vec4(pos, 1.0);
                    gl_Position = projectionMatrix * mvPos;
                    gl_PointSize = aSize * 200.0 * (1.0 + uTreble * 0.5) / -mvPos.z;
                    vAlpha = 0.4 + uMid * 0.4;
                }
            `,
            fragmentShader: `
                varying vec3 vColor;
                varying float vAlpha;
                void main() {
                    vec2 uv = gl_PointCoord - 0.5;
                    float d = length(uv);
                    if (d > 0.5) discard;
                    // Мягкое облако
                    float halo = 1.0 - smoothstep(0.0, 0.5, d);
                    halo = pow(halo, 2.5);
                    vec3 col = vColor * halo * 1.5;
                    float alpha = halo * vAlpha;
                    gl_FragColor = vec4(col, alpha);
                }
            `,
            transparent: true, depthWrite: false, blending: THREE.AdditiveBlending
        });
        const nebula = new THREE.Points(nebGeo, nebMat);
        scene.add(nebula);

        // ===== Яркая звезда-центр =====
        const coreGeo = new THREE.SphereGeometry(0.3, 32, 32);
        const coreMat = new THREE.MeshBasicMaterial({ color: 0xffffff, transparent: true, opacity: 0.9 });
        const core = new THREE.Mesh(coreGeo, coreMat);
        scene.add(core);

        let time = 0;
        return {
            scene, camera, renderer, stars, starGeo, starMat,
            nebula, nebGeo, nebMat, core, coreGeo, coreMat,
            update(freqData, dt) {
                time += dt;
                const bass = getAvgFreq(0, freqData.length * 0.1) / 255;
                const mid = getAvgFreq(freqData.length * 0.2, freqData.length * 0.5) / 255;
                const treble = getAvgFreq(freqData.length * 0.6, freqData.length) / 255;

                this.starMat.uniforms.uTime.value = time;
                this.starMat.uniforms.uBass.value = bass;
                this.nebMat.uniforms.uTime.value = time;
                this.nebMat.uniforms.uBass.value = bass;
                this.nebMat.uniforms.uMid.value = mid;
                this.nebMat.uniforms.uTreble.value = treble;

                // Медленное вращение звёзд
                this.stars.rotation.y = time * 0.02;
                this.nebula.rotation.y = time * 0.05;

                // Пульсация ядра
                const coreScale = 1 + bass * 1.5;
                this.core.scale.set(coreScale, coreScale, coreScale);
                this.coreMat.color.setHSL((time * 0.05) % 1, 1.0, 0.8);

                // Покачивание камеры
                this.camera.position.x = Math.sin(time * 0.2) * 2;
                this.camera.position.y = 1 + Math.sin(time * 0.15) * 0.5;
                this.camera.lookAt(0, 0, 0);

                this.renderer.render(this.scene, this.camera);
            },
            stop() {
                this.starGeo && this.starGeo.dispose();
                this.starMat && this.starMat.dispose();
                this.nebGeo && this.nebGeo.dispose();
                this.nebMat && this.nebMat.dispose();
                this.coreGeo && this.coreGeo.dispose();
                this.coreMat && this.coreMat.dispose();
                this.renderer && this.renderer.dispose();
            }
        };
    }

    // ---- 3D Калейдоскоп (6-гранное зеркало с шейдером) ----
    function init3DKaleidoscope() {
        if (!THREE) return null;
        const scene = new THREE.Scene();
        const camera = new THREE.PerspectiveCamera(60, canvas.width / canvas.height, 0.1, 1000);
        camera.position.z = 2.5;

        const renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, alpha: true });
        renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        renderer.setSize(canvas.width, canvas.height, false);
        renderer.setClearColor(0x000000, 0);

        // Plane во весь экран, шейдер делает калейдоскоп
        const geometry = new THREE.PlaneGeometry(2, 2);
        const material = new THREE.ShaderMaterial({
            uniforms: {
                uTime: { value: 0 }, uBass: { value: 0 },
                uMid: { value: 0 }, uTreble: { value: 0 },
                uResolution: { value: new THREE.Vector2(canvas.width, canvas.height) }
            },
            vertexShader: `
                varying vec2 vUv;
                void main() {
                    vUv = uv;
                    gl_Position = vec4(position, 1.0);
                }
            `,
            fragmentShader: `
                uniform float uTime;
                uniform float uBass;
                uniform float uMid;
                uniform float uTreble;
                uniform vec2 uResolution;
                varying vec2 vUv;
                
                vec3 hsv2rgb(vec3 c) {
                    vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                    vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                    return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
                }
                
                // Простой 2D шум
                float hash(vec2 p) {
                    return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453);
                }
                float noise(vec2 p) {
                    vec2 i = floor(p);
                    vec2 f = fract(p);
                    f = f * f * (3.0 - 2.0 * f);
                    return mix(mix(hash(i), hash(i + vec2(1.0, 0.0)), f.x),
                               mix(hash(i + vec2(0.0, 1.0)), hash(i + vec2(1.0, 1.0)), f.x), f.y);
                }
                
                void main() {
                    vec2 uv = (vUv - 0.5) * 2.0;
                    uv.x *= uResolution.x / uResolution.y;
                    
                    // Полярные координаты
                    float r = length(uv);
                    float a = atan(uv.y, uv.x);
                    
                    // Калейдоскоп — 6 сегментов
                    float SEGMENTS = 6.0 + uMid * 4.0;
                    float seg = 6.28318 / SEGMENTS;
                    a = mod(a, seg);
                    a = abs(a - seg * 0.5);
                    
                    // Возвращаемся к декартовым
                    vec2 kUv = vec2(cos(a), sin(a)) * r;
                    
                    // Анимированный узор из шума
                    float n1 = noise(kUv * 3.0 + uTime * 0.3);
                    float n2 = noise(kUv * 6.0 - uTime * 0.5);
                    float n3 = noise(kUv * 12.0 + uTime * 0.2);
                    
                    float pattern = n1 + n2 * 0.5 + n3 * 0.25;
                    pattern += uBass * 2.0 * sin(r * 8.0 - uTime * 2.0);
                    pattern += uTreble * 1.0 * sin(a * 10.0 + uTime);
                    
                    // Цвет — насыщенный, hue зависит от радиуса, угла, времени
                    float hue = r * 0.15 + pattern * 0.2 + uTime * 0.1 + uBass * 0.3;
                    vec3 col = hsv2rgb(vec3(fract(hue), 1.0, 0.7 + pattern * 0.5));
                    
                    // Контрастный цвет
                    vec3 hotCol = hsv2rgb(vec3(fract(hue + 0.4), 1.0, 1.0));
                    col = mix(col, hotCol, smoothstep(0.5, 1.5, pattern));
                    
                    // Тёмные края
                    col *= 1.0 - smoothstep(0.8, 1.5, r) * 0.5;
                    
                    // Glow от баса
                    col += col * uBass * 0.6;
                    
                    // Bright center
                    col += vec3(1.0) * smoothstep(0.5, 0.0, r) * (0.3 + uBass);
                    
                    gl_FragColor = vec4(col, 0.97);
                }
            `
        });

        const mesh = new THREE.Mesh(geometry, material);
        scene.add(mesh);

        let time = 0;
        return {
            scene, camera, renderer, material, mesh, geometry,
            update(freqData, dt) {
                time += dt;
                const bass = getAvgFreq(0, freqData.length * 0.1) / 255;
                const mid = getAvgFreq(freqData.length * 0.2, freqData.length * 0.5) / 255;
                const treble = getAvgFreq(freqData.length * 0.6, freqData.length) / 255;

                this.material.uniforms.uTime.value = time;
                this.material.uniforms.uBass.value = bass;
                this.material.uniforms.uMid.value = mid;
                this.material.uniforms.uTreble.value = treble;

                this.renderer.render(this.scene, this.camera);
            },
            stop() {
                this.geometry && this.geometry.dispose();
                this.material && this.material.dispose();
                this.renderer && this.renderer.dispose();
            }
        };
    }

    // ---- GLSL Aurora (Северное сияние) ----
    function initGLSLAurora() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            float hash(vec2 p) {
                return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453);
            }
            float noise(vec2 p) {
                vec2 i = floor(p);
                vec2 f = fract(p);
                f = f * f * (3.0 - 2.0 * f);
                return mix(mix(hash(i), hash(i + vec2(1.0, 0.0)), f.x),
                           mix(hash(i + vec2(0.0, 1.0)), hash(i + vec2(1.0, 1.0)), f.x), f.y);
            }
            float fbm(vec2 p) {
                float v = 0.0;
                float a = 0.5;
                for (int i = 0; i < 5; i++) {
                    v += a * noise(p);
                    p *= 2.0;
                    a *= 0.5;
                }
                return v;
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv;
                p.x *= uResolution.x / uResolution.y;
                
                float t = uTime * 0.2;
                
                // Звёздное небо — глубокий тёмный фон
                vec3 col = vec3(0.02, 0.02, 0.06);
                
                // Звёзды
                float star = step(0.997, hash(floor(p * 200.0)));
                col += vec3(0.8, 0.9, 1.0) * star;
                
                // Несколько слоёв северного сияния
                // Каждый слой — лента, изгиб которой зависит от fbm
                for (int layer = 0; layer < 3; layer++) {
                    float fl = float(layer);
                    // Базовая высота ленты
                    float baseY = 0.55 + fl * 0.1;
                    // Изгиб от шума + частоты
                    float bend = fbm(vec2(p.x * 1.5 + t + fl * 2.0, fl)) * 0.2;
                    bend += uMid * 0.15;
                    float bandY = baseY + bend;
                    
                    // Расстояние до ленты
                    float dist = abs(p.y - bandY);
                    // Толщина ленты пульсирует от баса
                    float thickness = 0.1 + uBass * 0.1;
                    // Вертикальный градиент внутри ленты
                    float band = 1.0 - smoothstep(0.0, thickness, dist);
                    band = pow(band, 2.0);
                    
                    // Цвет — от зелёного к циан/фиолетовому (классика северного сияния)
                    float hue = 0.35 + fl * 0.1 + p.x * 0.1 + t * 0.2 + uTreble * 0.2;
                    vec3 auroraCol = hsv2rgb(vec3(fract(hue), 0.9, 1.0));
                    
                    // Дополнительный цвет — фиолетовый акцент сверху
                    vec3 topCol = hsv2rgb(vec3(fract(hue + 0.4), 1.0, 1.0));
                    float topMask = smoothstep(0.0, 0.05, p.y - bandY);
                    auroraCol = mix(auroraCol, topCol, topMask * 0.5);
                    
                    // Вертикальные "лучи" — модуляция от шума
                    float rays = noise(vec2(p.x * 20.0 + t * 5.0, fl * 10.0));
                    band *= 0.5 + rays * 1.2;
                    
                    // Glow — мягкое свечение вокруг
                    float glow = 1.0 - smoothstep(0.0, thickness * 2.5, dist);
                    glow = pow(glow, 3.0);
                    
                    col += auroraCol * band * (1.0 + uBass);
                    col += auroraCol * glow * 0.3;
                }
                
                // Отражение в "воде" (нижняя часть)
                if (p.y < 0.2) {
                    float refl = 1.0 - smoothstep(0.0, 0.2, p.y);
                    // Искаженное отражение сияния
                    float reflBend = fbm(vec2(p.x * 2.0 + t * 0.5, 0.0)) * 0.05;
                    float reflBand = 1.0 - smoothstep(0.0, 0.1, abs(p.y - 0.1 + reflBend));
                    vec3 reflCol = hsv2rgb(vec3(0.4, 0.9, 1.0));
                    col += reflCol * reflBand * refl * 0.4;
                    col *= 0.3 + refl * 0.7;
                }
                
                // Bloom от баса
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Ворономи — переосмысленная версия ----
    // Концепция: каждая ячейка = отдельный «биющий» объект.
    //   - Каждая ячейка привязана к своей частоте (через id)
    //   - При бите ячейки вспыхивают, центр расширяется
    //   - Сильное движение точек от средних и баса → границы «дышат»
    //   - Hue ячейки = индекс частоты → виден весь спектр
    //   - При сильном бите — эффект «shockwave»: радиусы расширяются
    //   - Границы яркие + внутреннее ядро ячейки пульсирует
    function initGLSLVoronoi() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            // 2D hash
            vec2 hash2(vec2 p) {
                return fract(sin(vec2(dot(p, vec2(127.1, 311.7)),
                                       dot(p, vec2(269.5, 183.3)))) * 43758.5453);
            }
            
            // Voronoi с подвижными точками — возвращает {F1, F2, id, pos}
            vec4 voronoi(vec2 x, float motionAmp) {
                vec2 n = floor(x);
                vec2 f = fract(x);
                float F1 = 8.0;
                float F2 = 8.0;
                float id = 0.0;
                vec2 closestPos = vec2(0.0);
                for (int j = -1; j <= 1; j++) {
                    for (int i = -1; i <= 1; i++) {
                        vec2 g = vec2(float(i), float(j));
                        vec2 o = hash2(n + g);
                        // Анимация — точки движутся сильнее от средних частот
                        // Когда mid сильный, границы «дышат» заметнее
                        o = 0.5 + 0.5 * sin(uTime * 0.8 + 6.2831 * o) * (0.4 + motionAmp * 0.4);
                        vec2 r = g + o - f;
                        float d = dot(r, r);
                        if (d < F1) {
                            F2 = F1;
                            F1 = d;
                            id = dot(n + g, vec2(2.0, 1.0));
                            closestPos = g + o;
                        } else if (d < F2) {
                            F2 = d;
                        }
                    }
                }
                return vec4(sqrt(F1), sqrt(F2), id, 0.0);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv;
                p.x *= uResolution.x / uResolution.y;
                
                // Масштаб ячеек — больше ячеек = больше деталей
                float scale = 6.0;
                
                // Сильное движение точек от средних
                float motionAmp = uMid + uBass * 0.5;
                vec4 v = voronoi(p * scale, motionAmp);
                
                // F1 — расстояние до ближайшей точки
                // F2 — расстояние до второй ближайшей
                // Граница ячейки = F2 - F1 (0 в центре, большая у границ)
                float edge = v.y - v.x;
                
                // Каждая ячейка привязана к своей частоте через id
                // Нормализованный id → индекс частоты (0..1)
                float cellFreqIdx = fract(v.z * 0.13);
                float cellFreq = texture2D(uFreq, vec2(cellFreqIdx, 0.5)).r / 255.0;
                
                // Shockwave от баса — все ячейки расширяются синхронно
                float shockwave = uBass * 0.4;
                
                // Эффективный радиус ячейки: базовый + частота + бас
                float cellRadius = 0.5 + cellFreq * 0.4 + shockwave;
                
                // Внутреннее ядро ячейки — пульсирует от своей частоты
                // v.x — расстояние до центра, чем меньше тем ближе к центру
                float coreNorm = 1.0 - smoothstep(0.0, cellRadius, v.x);
                coreNorm = pow(coreNorm, 1.5);
                
                // Цвет ячейки — hue от индекса частоты → виден весь спектр
                float hue = fract(cellFreqIdx + uTime * 0.05 + uTreble * 0.2);
                vec3 cellCol = hsv2rgb(vec3(hue, 1.0, 1.0));
                
                // Контрастный цвет ядра
                vec3 coreCol = hsv2rgb(vec3(fract(hue + 0.15), 1.0, 1.0));
                
                // Контрастный цвет границ
                vec3 edgeCol = hsv2rgb(vec3(fract(hue + 0.5), 1.0, 1.0));
                
                // Сборка цвета:
                // 1. Яркое ядро ячейки — пульсирует от своей частоты
                vec3 col = cellCol * coreNorm * (0.3 + cellFreq * 2.0);
                
                // 2. Доп. яркое ядро от баса — все ячейки вспыхивают
                float bassCore = (1.0 - smoothstep(0.0, 0.3 + shockwave, v.x));
                col += coreCol * bassCore * uBass * 1.5;
                
                // 3. Яркие границы — главный эффект
                float edgeWidth = 0.05 + uBass * 0.03;
                float edgeGlow = 1.0 - smoothstep(0.0, edgeWidth, edge);
                col += edgeCol * edgeGlow * (1.5 + cellFreq * 2.0 + uBass * 2.0);
                
                // 4. Дополнительный glow вокруг границ
                float edgeHalo = 1.0 - smoothstep(0.0, 0.2 + shockwave, edge);
                col += edgeCol * edgeHalo * 0.5;
                
                // 5. Спектральная модуляция — общий цветовой фон от частот
                float f = texture2D(uFreq, vec2(uv.x, 0.5)).r / 255.0;
                col += hsv2rgb(vec3(fract(hue + 0.3), 1.0, 1.0)) * f * 0.4;
                
                // Bright boost
                col *= 1.2;
                
                // Bloom от баса
                col += col * uBass * 0.6;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ============================================================
    // GLSL-ПЕРЕДЕЛКИ (бывшие Canvas 2D → теперь Raw GLSL)
    // 15 эффектов: wave, circle, particles, spiral, plasma2, bass,
    // melodic, spectrum_circle, beat_cube, podcast, liquid, rainbow,
    // sphere, parallax, city
    // Все используют общий initFullscreenGLSL(fsSource) — fullscreen quad
    // с uniforms: uTime, uResolution, uBass, uMid, uTreble, uFreq (текстура)
    // ============================================================

    // ---- GLSL Волна (wave) ----
    function initGLSLWave() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                float aspect = uResolution.x / uResolution.y;
                
                // Тёмный фон с лёгким градиентом
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // Главная волна — отклик от частот
                float freqVal = texture2D(uFreq, vec2(uv.x, 0.5)).r / 255.0;
                float waveY = 0.5 + freqVal * 0.4 * (1.0 + uBass * 0.5);
                waveY += sin(uv.x * 20.0 + uTime * 2.0) * 0.03 * (1.0 + uMid);
                
                // Glow вокруг волны
                float waveDist = abs(uv.y - waveY);
                float waveGlow = exp(-waveDist * 40.0) * 1.5;
                float waveHalo = exp(-waveDist * 12.0) * 0.5;
                
                // Цвет — циклический hue
                float hue = uTime * 0.1 + uv.x * 0.3 + uBass * 0.2;
                vec3 waveCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                
                col += waveCol * waveGlow;
                col += waveCol * waveHalo * 0.5;
                
                // Заливка под волной
                if (uv.y < waveY) {
                    col += waveCol * (1.0 - smoothstep(0.0, 0.4, waveY - uv.y)) * 0.3;
                }
                
                // Вторая волна — смещённая
                float wave2Y = 0.5 + texture2D(uFreq, vec2(fract(uv.x + 0.1), 0.5)).r / 255.0 * 0.3;
                wave2Y += sin(uv.x * 30.0 - uTime * 1.5) * 0.02;
                float wave2Dist = abs(uv.y - wave2Y + 0.1);
                vec3 wave2Col = hsv2rgb(vec3(fract(hue + 0.5), 1.0, 1.0));
                col += wave2Col * exp(-wave2Dist * 60.0) * 0.7;
                
                // Bloom от баса
                col += col * uBass * 0.5;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Круг (circle) ----
    function initGLSLCircle() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv - 0.5;
                p.x *= uResolution.x / uResolution.y;
                
                float r = length(p);
                float a = atan(p.y, p.x);
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // Базовый круг
                float baseR = 0.25 + uBass * 0.08;
                
                // Центральное свечение
                float centerGlow = exp(-r * 5.0) * (0.4 + uBass);
                vec3 centerCol = hsv2rgb(vec3(fract(uTime * 0.1), 1.0, 1.0));
                col += centerCol * centerGlow;
                
                // Точки на окружности — отклик от частот
                const int N = 64;
                for (int i = 0; i < 64; i++) {
                    float fi = float(i) / 64.0;
                    float angle = fi * 6.28318 + uTime * 0.1;
                    float freq = texture2D(uFreq, vec2(fi, 0.5)).r / 255.0;
                    float dotR = baseR + freq * 0.15 + uBass * 0.05;
                    vec2 dotPos = vec2(cos(angle), sin(angle)) * dotR;
                    float d = length(p - dotPos);
                    
                    float hue = fi + uTime * 0.1 + uBass * 0.2;
                    vec3 dotCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    
                    // Glow точки
                    col += dotCol * exp(-d * 80.0) * 1.5;
                    col += dotCol * exp(-d * 30.0) * 0.5;
                }
                
                // Контурная линия, соединяющая точки
                float lineR = baseR + uBass * 0.05;
                float lineDist = abs(r - lineR);
                col += hsv2rgb(vec3(fract(uTime * 0.2), 1.0, 1.0)) * exp(-lineDist * 40.0) * 0.4;
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Частицы (particles) — синхронизированы с треком ----
    // Каждая частица привязана к своей частоте (текстура uFreq)
    // - размер пульсирует с амплитудой частоты → видна каждая нота
    // - скорость орбитального движения = темп (бас + mid)
    // - взрыв от баса: все частицы летят наружу когда bass высокий
    // - цвет = hue от индекса частоты → виден спектр
    function initGLSLParticles() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            float hash(vec2 p) {
                return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5);
                p.x *= uResolution.x / uResolution.y;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // Темп — управляет скоростью движения всех частиц
                // Когда бас сильный (бит), частицы летят быстрее
                float tempo = 0.5 + uBass * 3.0 + uMid * 1.5;
                
                // Взрыв от бита: чем выше бас, тем дальше разлетаются частицы
                float burstRadius = uBass * 0.4;
                
                // 48 частиц — каждая привязана к своей частоте
                const int N = 48;
                for (int i = 0; i < 48; i++) {
                    float fi = float(i);
                    float t = fi / float(N);  // 0..1 — индекс частоты
                    
                    // Базовая позиция на круге (равномерное распределение)
                    float baseAngle = t * 6.28318;
                    float baseR = 0.15 + hash(vec2(fi, 1.0)) * 0.1;
                    vec2 basePos = vec2(cos(baseAngle), sin(baseAngle)) * baseR;
                    
                    // Амплитуда частоты для этой частицы
                    float freq = texture2D(uFreq, vec2(t, 0.5)).r / 255.0;
                    
                    // Орбитальное движение — скорость зависит от темпа
                    float orbitAngle = baseAngle + uTime * tempo * (0.3 + hash(vec2(fi, 3.0)) * 0.4);
                    
                    // Орбитальный радиус: базовый + взрыв от баса + пульсация от частоты
                    // Когда частота высока — частица улетает дальше (видна нота)
                    float orbitR = baseR
                        + burstRadius                         // взрыв от баса
                        + freq * 0.25                          // отклик частоты
                        + sin(uTime * 2.0 + fi * 0.5) * 0.02;  // лёгкое колебание
                    
                    vec2 particlePos = vec2(cos(orbitAngle), sin(orbitAngle)) * orbitR;
                    
                    // Размер частицы — прямо пропорционален амплитуде частоты
                    // → каждая нота видна как вспышка
                    float size = 0.005 + freq * 0.04 + uBass * 0.01;
                    
                    float d = length(p - particlePos);
                    
                    // Цвет — hue = индекс частоты → виден весь спектр
                    float hue = t + uTime * 0.05;
                    vec3 particleCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    
                    // Glow частицы — ядро + halo
                    float core = exp(-d * d / (size * size * 0.5)) * 2.5;
                    float halo = exp(-d * d / (size * size * 4.0)) * 0.6;
                    
                    // Яркость зависит от частоты → тихие ноты тусклее
                    float brightness = 0.3 + freq * 1.5;
                    col += particleCol * (core + halo) * brightness;
                }
                
                // Центральное свечение — пульсирует от баса (визуальный индикатор бита)
                float centerGlow = exp(-length(p) * 4.0) * (0.2 + uBass * 1.5);
                vec3 centerCol = hsv2rgb(vec3(fract(uTime * 0.1), 1.0, 1.0));
                col += centerCol * centerGlow;
                
                // Bloom
                col += col * uBass * 0.5;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Спираль (spiral) ----
    function initGLSLSpiral() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv - 0.5;
                p.x *= uResolution.x / uResolution.y;
                
                float r = length(p);
                float a = atan(p.y, p.x);
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // 4 слоя спирали
                for (int layer = 0; layer < 4; layer++) {
                    float fl = float(layer);
                    float layerAngle = a + uTime * (0.3 + fl * 0.2);
                    
                    // Спиральная функция: точки на спирали
                    float spiralR = (fract(layerAngle * 2.0 / 6.28318 + fl * 0.25) + fl * 0.1) * 0.4;
                    
                    // Отклик от частот
                    float freqIdx = fract(layerAngle / 6.28318);
                    float freq = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                    spiralR += freq * 0.1 + uBass * 0.05;
                    
                    // Рисуем спираль как линию
                    float lineDist = abs(r - spiralR);
                    float line = exp(-lineDist * 30.0) * 1.5;
                    float halo = exp(-lineDist * 10.0) * 0.4;
                    
                    float hue = fl * 0.25 + uTime * 0.05 + uBass * 0.2;
                    vec3 lineCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    
                    col += lineCol * (line + halo * 0.6) * (0.8 + freq);
                }
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Плазма 2 (plasma2) — слоистые волны как бывшая Canvas plasma ----
    function initGLSLPlasma2() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5);
                p.x *= uResolution.x / uResolution.y;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // 5 слоёв волн
                for (int layer = 0; layer < 5; layer++) {
                    float fl = float(layer);
                    float yBase = 0.5 - fl * 0.08;
                    
                    // Волна от частот
                    float freq = texture2D(uFreq, vec2(uv.x, 0.5)).r / 255.0;
                    
                    // Сдвинутая синусоида + частота
                    float waveY = yBase
                        + sin(uv.x * 15.0 + uTime * 2.0 + fl) * 0.05 * (1.0 + uBass)
                        + sin(uv.x * 30.0 - uTime * 1.5 + fl * 2.0) * 0.03 * (1.0 + uMid)
                        + freq * 0.15;
                    
                    // Glow вокруг волны
                    float waveDist = abs(uv.y - waveY);
                    float line = exp(-waveDist * 50.0) * 1.2;
                    float halo = exp(-waveDist * 15.0) * 0.3;
                    
                    float hue = fl * 0.15 + uTime * 0.08 + uBass * 0.2;
                    vec3 waveCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    
                    col += waveCol * (line + halo) * (0.9 - fl * 0.1);
                }
                
                // Центральное свечение
                float centerGlow = exp(-length(p) * 3.0) * (0.3 + uBass * 0.5);
                vec3 centerCol = hsv2rgb(vec3(fract(uTime * 0.2), 1.0, 1.0));
                col += centerCol * centerGlow;
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Мелодичные вибрации (melodic) — синхронизированы с треком ----
    // 7 слоёв волн — каждый привязан к своей полосе частот
    // - амплитуда слоя = амплитуда частоты → видна каждая полоса
    // - скорость фазы = темп (бас + mid) → волны движутся в ритм
    // - бас добавляет вертикальный толчок всем волнам → виден бит
    // - цвет = hue от слоя → виден спектр
    function initGLSLMelodic() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // Темп — управляет скоростью движения всех волн
                // Когда бас сильный, фазы движутся быстрее → синхронно с битом
                float tempo = 0.5 + uBass * 2.5 + uMid * 1.0;
                
                // Битовый толчок — вертикальное смещение всех волн от баса
                float beatKick = uBass * 0.15;
                
                // 7 слоёв волн — каждый对应 своей полосе частот
                // Слой 0: бас (0.0-0.15), 1-3: нижний mid, 4-5: верхний mid, 6: treble
                const int LAYERS = 7;
                for (int layer = 0; layer < 7; layer++) {
                    float fl = float(layer);
                    
                    // Индекс частоты для этого слоя (равномерно по спектру)
                    float freqIdx = fl / float(LAYERS);
                    float freq = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                    
                    // Фаза — скорость зависит от темпа
                    // Каждый слой движется с разной скоростью, но все синхронно с битом
                    float phase = uTime * tempo * (0.4 + fl * 0.2);
                    
                    // Амплитуда напрямую = частота → каждая полоса видна
                    // Минимум 0.02 чтобы даже тишина давала лёгкую рябь
                    float amp = 0.02 + freq * 0.18;
                    
                    // Базовая Y-позиция слоя — распределены вертикально
                    float yBase = 0.5 + (fl - 3.0) * 0.06;
                    
                    // Главная волна — несколько синусоид для богатой формы
                    float y = yBase
                        + sin(uv.x * 6.28 * (1.0 + fl * 0.4) + phase) * amp
                        + sin(uv.x * 18.0 + phase * 1.5) * amp * 0.3
                        + sin(uv.x * 36.0 + phase * 2.0) * amp * 0.15;
                    
                    // Битовый толчок — все волны подскакивают от баса
                    y += beatKick * (1.0 - fl / float(LAYERS));  // нижние слои реагируют сильнее
                    
                    // Glow вокруг волны — ширина = амплитуда
                    float waveDist = abs(uv.y - y);
                    float lineWidth = 0.003 + freq * 0.005;
                    float line = exp(-waveDist * waveDist / (lineWidth * lineWidth)) * 1.5;
                    float halo = exp(-waveDist * 30.0) * 0.4;
                    
                    // Цвет — hue = индекс слоя → виден весь спектр
                    float hue = freqIdx + uTime * 0.03;
                    vec3 waveCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    
                    // Яркость зависит от частоты → тихие слои тусклее
                    float brightness = 0.4 + freq * 1.5;
                    col += waveCol * (line + halo) * brightness;
                }
                
                // Центральная линия-индикатор бита — пульсирует от баса
                float beatLine = exp(-abs(uv.y - 0.5) * 100.0) * uBass * 1.0;
                vec3 beatCol = hsv2rgb(vec3(fract(uTime * 0.2), 1.0, 1.0));
                col += beatCol * beatLine;
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Круговой аудиоспектр (spectrum_circle) ----
    function initGLSLSpectrumCircle() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = uv - 0.5;
                p.x *= uResolution.x / uResolution.y;
                
                float r = length(p);
                float a = atan(p.y, p.x);
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                float baseR = 0.18;
                float angleNorm = (a + 3.14159) / 6.28318;  // 0..1
                
                // Лепестки — отклик от частот
                float freq = texture2D(uFreq, vec2(angleNorm, 0.5)).r / 255.0;
                float petalR = baseR + freq * 0.25 + uBass * 0.05;
                
                // Glow линия лепестка
                float lineDist = abs(r - petalR);
                float line = exp(-lineDist * 25.0) * 1.5;
                float halo = exp(-lineDist * 8.0) * 0.4;
                
                float hue = angleNorm + uTime * 0.1;
                vec3 petalCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                col += petalCol * (line + halo) * (0.7 + freq);
                
                // Заполнение лепестка
                if (r > baseR && r < petalR) {
                    float fill = (1.0 - abs(angleNorm - floor(angleNorm * 64.0) / 64.0 - 0.5) * 4.0);
                    fill = max(0.0, fill);
                    col += petalCol * fill * 0.1;
                }
                
                // Внутренний круг
                float innerRing = abs(r - baseR);
                col += vec3(1.0) * exp(-innerRing * 40.0) * 0.3;
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Бит куба (beat_cube) — изометрический 3D куб ----
    function initGLSLBeatCube() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            // Проекция 3D точки на 2D — простая изометрия
            vec2 project(vec3 p3, float rotX, float rotY, float scale) {
                // rotY
                float x1 = p3.x * cos(rotY) - p3.z * sin(rotY);
                float z1 = p3.x * sin(rotY) + p3.z * cos(rotY);
                // rotX
                float y1 = p3.y * cos(rotX) - z1 * sin(rotX);
                z1 = p3.y * sin(rotX) + z1 * cos(rotY);
                return vec2(x1, y1) * scale;
            }
            
            // Distance to line segment
            float lineSegDist(vec2 p, vec2 a, vec2 b) {
                vec2 pa = p - a;
                vec2 ba = b - a;
                float h = clamp(dot(pa, ba) / dot(ba, ba), 0.0, 1.0);
                return length(pa - ba * h);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5);
                p.x *= uResolution.x / uResolution.y;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                float rotX = uMid * 0.5 + sin(uTime * 0.3) * 0.3;
                float rotY = uTime * 0.5 + uTreble * 0.5;
                float scale = 0.25 + uBass * 0.08;
                
                // 8 вершин куба — проецируем каждую
                vec2 v0 = project(vec3(-1.0, -1.0, -1.0), rotX, rotY, scale);
                vec2 v1 = project(vec3( 1.0, -1.0, -1.0), rotX, rotY, scale);
                vec2 v2 = project(vec3( 1.0,  1.0, -1.0), rotX, rotY, scale);
                vec2 v3 = project(vec3(-1.0,  1.0, -1.0), rotX, rotY, scale);
                vec2 v4 = project(vec3(-1.0, -1.0,  1.0), rotX, rotY, scale);
                vec2 v5 = project(vec3( 1.0, -1.0,  1.0), rotX, rotY, scale);
                vec2 v6 = project(vec3( 1.0,  1.0,  1.0), rotX, rotY, scale);
                vec2 v7 = project(vec3(-1.0,  1.0,  1.0), rotX, rotY, scale);
                
                // Универсальная функция: нарисовать ребро с заданным индексом и цветом
                // Используем явный if-else для совместимости со всеми WebGL
                #define DRAW_EDGE(IDX, A, B, H) \\
                { \\
                    float d = lineSegDist(p, A, B); \\
                    float line = exp(-d * 200.0) * 2.0; \\
                    float halo = exp(-d * 60.0) * 0.5; \\
                    vec3 edgeCol = hsv2rgb(vec3(fract(H), 1.0, 1.0)); \\
                    col += edgeCol * (line + halo); \\
                }
                
                // 12 рёбер — каждое явно
                DRAW_EDGE(0, v0, v1, 0.0 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(1, v1, v2, 0.08 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(2, v2, v3, 0.16 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(3, v3, v0, 0.24 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(4, v4, v5, 0.32 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(5, v5, v6, 0.40 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(6, v6, v7, 0.48 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(7, v7, v4, 0.56 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(8, v0, v4, 0.64 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(9, v1, v5, 0.72 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(10, v2, v6, 0.80 + uTime * 0.05 + uBass * 0.2);
                DRAW_EDGE(11, v3, v7, 0.88 + uTime * 0.05 + uBass * 0.2);
                
                // Glow вершин
                float hue0 = uTime * 0.1;
                col += hsv2rgb(vec3(fract(hue0 + 0.0), 1.0, 1.0)) * exp(-length(p - v0) * 100.0) * 1.5;
                col += hsv2rgb(vec3(fract(hue0 + 0.12), 1.0, 1.0)) * exp(-length(p - v1) * 100.0) * 1.5;
                col += hsv2rgb(vec3(fract(hue0 + 0.24), 1.0, 1.0)) * exp(-length(p - v2) * 100.0) * 1.5;
                col += hsv2rgb(vec3(fract(hue0 + 0.36), 1.0, 1.0)) * exp(-length(p - v3) * 100.0) * 1.5;
                col += hsv2rgb(vec3(fract(hue0 + 0.48), 1.0, 1.0)) * exp(-length(p - v4) * 100.0) * 1.5;
                col += hsv2rgb(vec3(fract(hue0 + 0.60), 1.0, 1.0)) * exp(-length(p - v5) * 100.0) * 1.5;
                col += hsv2rgb(vec3(fract(hue0 + 0.72), 1.0, 1.0)) * exp(-length(p - v6) * 100.0) * 1.5;
                col += hsv2rgb(vec3(fract(hue0 + 0.84), 1.0, 1.0)) * exp(-length(p - v7) * 100.0) * 1.5;
                
                // Bloom
                col += col * uBass * 0.5;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Подкаст (podcast) — минималистичный waveform ----
    function initGLSLPodcast() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                
                vec3 col = vec3(0.02, 0.02, 0.06);
                
                // 60 сегментов waveform
                const int SEG = 60;
                float segW = 1.0 / float(SEG);
                
                // Найти текущий сегмент
                float segIdx = floor(uv.x / segW);
                float segCenter = (segIdx + 0.5) * segW;
                
                // Частота для этого сегмента
                float freqIdx = segIdx / float(SEG);
                float freq = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                float h = max(0.02, freq * 0.4 + 0.05);
                
                // Полоса с скруглёнными углами
                float xDist = abs(uv.x - segCenter) - segW * 0.3;
                float yDist = abs(uv.y - 0.5) - h;
                float boxDist = max(xDist, yDist);
                float bar = exp(-boxDist * 30.0) * 1.5;
                float barHalo = exp(-boxDist * 10.0) * 0.4;
                
                // Цвет — голубой с белым центром
                vec3 barCol = vec3(0.4, 0.7, 1.0);
                vec3 centerCol = vec3(0.8, 0.95, 1.0);
                float centerWeight = 1.0 - abs(uv.y - 0.5) / h;
                centerWeight = max(0.0, centerWeight);
                vec3 finalCol = mix(barCol, centerCol, centerWeight * 0.7);
                
                col += finalCol * (bar + barHalo);
                
                // Лёгкое свечение от баса
                col += vec3(0.1, 0.2, 0.4) * uBass * 0.3;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Жидкий бит (liquid) — переливающиеся blob'ы ----
    function initGLSLLiquid() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5);
                p.x *= uResolution.x / uResolution.y;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // 5 blob'ов
                for (int b = 0; b < 5; b++) {
                    float fb = float(b);
                    
                    // Базовый радиус от частоты
                    float freqIdx = fract(fb * 0.2);
                    float freq = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                    float baseR = 0.1 + fb * 0.04 + uBass * 0.05 + freq * 0.05;
                    
                    // Деформация через синусы
                    float angle = atan(p.y, p.x);
                    float deform = sin(angle * 3.0 + uTime + fb) * 0.03
                                 + cos(angle * 5.0 - uTime * 1.5 + fb) * 0.02;
                    float blobR = baseR + deform;
                    
                    // Цвет
                    float hue = fb * 0.2 + uTime * 0.1;
                    vec3 blobCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    
                    // Glow
                    float d = length(p) - blobR;
                    if (d < 0.0) {
                        col += blobCol * (1.0 - smoothstep(-baseR * 0.5, 0.0, d)) * 0.4;
                    }
                    col += blobCol * exp(-abs(d) * 15.0) * 0.6;
                }
                
                // Bloom
                col += col * uBass * 0.5;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Радуга (rainbow) — разноцветные дуги ----
    function initGLSLRainbow() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5);
                p.x *= uResolution.x / uResolution.y;
                
                // Центр радуги внизу
                vec2 center = vec2(0.0, -0.5);
                float r = length(p - center);
                float a = atan(p.y - center.y, p.x - center.x);
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // 7 дуг
                for (int arc = 0; arc < 7; arc++) {
                    float fa = float(arc);
                    float arcR = 0.4 + fa * 0.08 + uBass * 0.05;
                    
                    // Отклик от частоты
                    float freqIdx = fract(fa * 0.1);
                    float freq = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                    
                    // Толщина от частоты
                    float thickness = 0.008 + freq * 0.015;
                    
                    // Только верхняя половина
                    if (a > 0.0 && a < 3.14159) {
                        float arcDist = abs(r - arcR);
                        float line = exp(-arcDist * arcDist / (thickness * thickness)) * 1.5;
                        float halo = exp(-arcDist * arcDist / (thickness * thickness * 9.0)) * 0.5;
                        
                        // 7 цветов радуги
                        float hue = fa / 7.0;
                        vec3 arcCol = hsv2rgb(vec3(hue, 1.0, 1.0));
                        
                        col += arcCol * (line + halo) * (0.6 + freq * 0.4);
                    }
                }
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Абстрактная сфера (sphere) ----
    function initGLSLSphere() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5);
                p.x *= uResolution.x / uResolution.y;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // 200 точек на сфере (Фибоначчи-распределение)
                const int N = 200;
                for (int i = 0; i < 200; i++) {
                    float fi = float(i);
                    float phi = acos(1.0 - 2.0 * (fi / 200.0));
                    float theta = 3.14159 * (1.0 + sqrt(5.0)) * fi + uTime * 0.3;
                    
                    // 3D координаты
                    vec3 p3 = vec3(
                        sin(phi) * cos(theta),
                        sin(phi) * sin(theta),
                        cos(phi)
                    );
                    
                    // Отклик от частоты
                    float freqIdx = fract(fi * 0.01);
                    float freq = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                    float scale = 0.25 + uBass * 0.04 + freq * 0.04;
                    
                    // Проецирование на 2D (просто x,y)
                    vec2 proj = p3.xy * scale;
                    
                    // Глубина для яркости
                    float depth = (p3.z + 1.0) * 0.5;
                    
                    // Размер точки
                    float dotSize = 0.005 + freq * 0.015;
                    float d = length(p - proj);
                    
                    float dot = exp(-d * d / (dotSize * dotSize)) * 2.0;
                    float halo = exp(-d * d / (dotSize * dotSize * 9.0)) * 0.5;
                    
                    float hue = fi / 200.0 + uTime * 0.1;
                    vec3 dotCol = hsv2rgb(vec3(fract(hue), 1.0, 0.5 + depth * 0.5));
                    
                    col += dotCol * (dot + halo) * (0.3 + depth * 0.7);
                }
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Геометрический пульс (geo_pulse) ----
    // Концепция: лёгкий, быстрый, яркий эффект.
    // 6 концентрических многоугольников (3 → 4 → 5 → 6 → 7 → 8 сторон),
    // которые пульсируют от бита, вращаются и оставляют неоновый trail.
    // Каждый слой: своя геометрия, цвет (hue), скорость вращения, радиус.
    // SDF правильного N-угольника — без частиц, без сфер, чисто в фрагменте.
    function initGLSLGeoPulse() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            // SDF правильного N-угольника (signed distance to boundary)
            // center в (0,0), радиус r, N сторон
            float sdPolygon(vec2 p, float r, float N) {
                // Угол сектора
                float an = 3.14159 / N;
                // Поворот к ближайшему сектору
                float bn = mod(atan(p.x, p.y), 2.0 * an) - an;
                return length(p) * cos(bn) - r * cos(an);
            }
            
            // Альтернатива: граница многоугольника через модуль
            float polygonEdge(vec2 p, float r, float N, float rot) {
                // Поворот
                float c = cos(rot), s = sin(rot);
                p = mat2(c, -s, s, c) * p;
                float an = 6.28318 / N;
                float bn = mod(atan(p.x, p.y), an) - an * 0.5;
                // distance to nearest edge
                float d = length(p - r * vec2(cos(bn), sin(bn)) * vec2(1.0, 1.0));
                return d;
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                vec2 p = (uv - 0.5);
                p.x *= uResolution.x / uResolution.y;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // 6 слоёв многоугольников — от треугольника до 8-угольника
                // Каждый: свой радиус, скорость вращения, цвет, отклик от частоты
                for (int layer = 0; layer < 6; layer++) {
                    float fl = float(layer);
                    float sides = 3.0 + fl;  // 3, 4, 5, 6, 7, 8
                    
                    // Базовый радиус — растёт с層
                    float baseR = 0.1 + fl * 0.07;
                    
                    // Отклик от частоты (каждый слой = своя полоса)
                    float freqIdx = fl / 6.0;
                    float freq = texture2D(uFreq, vec2(freqIdx, 0.5)).r / 255.0;
                    
                    // Пульсация от частоты + общий басовый толчок
                    float pulseR = baseR + freq * 0.1 + uBass * 0.15;
                    
                    // Скорость вращения — каждый слой крутится в свою сторону
                    float rotSpeed = (fl * 0.3 + 0.2) * (1.0 + uMid * 2.0);
                    if (mod(fl, 2.0) > 0.5) rotSpeed = -rotSpeed;  // чередуем направление
                    float rot = uTime * rotSpeed;
                    
                    // SDF многоугольника
                    float d = sdPolygon(p, pulseR, sides);
                    // Угол с учётом вращения для дополнительного эффекта
                    float angle = atan(p.y, p.x) + rot;
                    
                    // Линия контура — тонкая яркая
                    float lineDist = abs(d);
                    float line = exp(-lineDist * 60.0) * 1.5;
                    float halo = exp(-lineDist * 18.0) * 0.5;
                    
                    // Trail — пунктир по контуру, зависит от угла и времени
                    float trail = sin(angle * sides + uTime * 3.0 * (1.0 + fl * 0.2));
                    trail = max(0.0, trail);
                    
                    // Цвет — hue от слоя, насыщенный
                    float hue = freqIdx + uTime * 0.05 + uBass * 0.2;
                    vec3 lineCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    
                    // Яркость с trail
                    float brightness = (0.5 + freq * 1.5) * (0.6 + trail * 0.4);
                    col += lineCol * (line + halo) * brightness;
                }
                
                // Центральный пульсирующий ядерный glow — индикатор бита
                float centerGlow = exp(-length(p) * 8.0) * (0.3 + uBass * 2.0);
                vec3 centerCol = hsv2rgb(vec3(fract(uTime * 0.15), 1.0, 1.0));
                col += centerCol * centerGlow;
                
                // Лёгкие радиальные лучи от центра — пульсируют от баса
                float angle = atan(p.y, p.x);
                float rays = pow(max(0.0, sin(angle * 12.0 + uTime * 0.5)), 8.0);
                col += centerCol * rays * uBass * 0.3 * exp(-length(p) * 2.0);
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Параллакс волны (parallax) ----
    function initGLSLParallax() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                
                vec3 col = vec3(0.02, 0.0, 0.05);
                
                // 6 слоёв волн с разной скоростью и глубиной
                for (int layer = 0; layer < 6; layer++) {
                    float fl = float(layer);
                    float speed = (fl + 1.0) * 0.3;
                    float amp = 0.04 + fl * 0.02;
                    float yBase = 0.3 + fl * 0.1;
                    
                    float freq = texture2D(uFreq, vec2(fract(uv.x + fl * 0.1), 0.5)).r / 255.0;
                    
                    // Волна
                    float waveY = yBase
                        + sin(uv.x * 6.28 + uTime * speed) * (amp + freq * 0.06)
                        + cos(uv.x * 15.0 + uTime * speed * 1.5) * (amp * 0.5);
                    
                    // Заливка под волной
                    if (uv.y < waveY) {
                        float depth = (waveY - uv.y) / 0.3;
                        float hue = 0.55 + fl * 0.08 + uTime * 0.03;
                        vec3 waveCol = hsv2rgb(vec3(fract(hue), 0.9, 0.7));
                        col = mix(col, waveCol, (0.5 - fl * 0.05) * (1.0 - depth));
                    }
                    
                    // Линия волны
                    float waveDist = abs(uv.y - waveY);
                    float line = exp(-waveDist * 80.0) * 1.0;
                    float hue = 0.55 + fl * 0.08 + uTime * 0.03;
                    vec3 lineCol = hsv2rgb(vec3(fract(hue), 1.0, 1.0));
                    col += lineCol * line * (0.6 - fl * 0.05);
                }
                
                // Bloom
                col += col * uBass * 0.4;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ---- GLSL Городской таймлапс (city) — силуэты зданий с окнами ----
    function initGLSLCity() {
        const fs = `
            precision highp float;
            uniform float uTime;
            uniform vec2 uResolution;
            uniform float uBass;
            uniform float uMid;
            uniform float uTreble;
            uniform sampler2D uFreq;
            
            vec3 hsv2rgb(vec3 c) {
                vec4 K = vec4(1.0, 2.0/3.0, 1.0/3.0, 3.0);
                vec3 p = abs(fract(c.xxx + K.xyz) * 6.0 - K.www);
                return c.z * mix(K.xxx, clamp(p - K.xxx, 0.0, 1.0), c.y);
            }
            
            float hash(vec2 p) {
                return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453);
            }
            float noise(vec2 p) {
                vec2 i = floor(p);
                vec2 f = fract(p);
                f = f * f * (3.0 - 2.0 * f);
                return mix(mix(hash(i), hash(i + vec2(1.0, 0.0)), f.x),
                           mix(hash(i + vec2(0.0, 1.0)), hash(i + vec2(1.0, 1.0)), f.x), f.y);
            }
            
            void main() {
                vec2 uv = gl_FragCoord.xy / uResolution.xy;
                
                // Небо — закат с градиентом
                vec3 skyTop = vec3(0.08, 0.08, 0.25);
                vec3 skyMid = vec3(1.0, 0.4, 0.2);
                vec3 skyBot = vec3(1.0, 0.8, 0.4);
                vec3 sky;
                if (uv.y > 0.5) {
                    float h = (uv.y - 0.5) / 0.5;
                    sky = mix(skyBot, skyMid, smoothstep(0.0, 0.5, h));
                    sky = mix(sky, skyTop, smoothstep(0.5, 1.0, h));
                } else {
                    sky = mix(skyBot, vec3(0.5, 0.2, 0.1), (0.5 - uv.y) / 0.5);
                }
                
                vec3 col = sky;
                
                // 3 слоя параллакса зданий
                for (int layer = 0; layer < 3; layer++) {
                    float fl = float(layer);
                    float baseY = 0.45 - fl * 0.1;
                    float buildingsCount = 8.0 + fl * 6.0;
                    float buildingWidth = 1.0 / buildingsCount;
                    
                    // Найти текущее здание
                    float buildingIdx = floor(uv.x / buildingWidth);
                    float seed = buildingIdx * 7.3 + fl * 100.0;
                    
                    // Ширина здания
                    float bw = buildingWidth * (0.7 + hash(vec2(seed, 1.0)) * 0.3);
                    
                    // Высота здания
                    float bh = (0.2 + hash(vec2(seed, 2.0)) * 0.3) * (1.0 + fl * 0.3);
                    
                    // X позиция здания
                    float bxCenter = (buildingIdx + 0.5) * buildingWidth;
                    float xDist = abs(uv.x - bxCenter);
                    
                    if (xDist < bw * 0.5 && uv.y < baseY && uv.y > baseY - bh) {
                        // Тело здания
                        vec3 buildingCol = mix(vec3(0.05, 0.05, 0.1), vec3(0.15, 0.1, 0.2), fl / 3.0);
                        col = buildingCol;
                        
                        // Окна — пульсируют от баса
                        float lit = 0.3 + uBass * 0.5;
                        vec2 winUv = vec2(
                            (uv.x - (bxCenter - bw * 0.5)) / bw,
                            (uv.y - (baseY - bh)) / bh
                        );
                        
                        // Сетка окон 5x10
                        float winSize = 0.12;
                        float winGap = 0.18;
                        vec2 winIdx = floor(winUv / winGap);
                        vec2 winCenter = (winIdx + 0.5) * winGap;
                        vec2 winDist = abs(winUv - winCenter) - winSize * 0.5;
                        float winBox = max(winDist.x, winDist.y);
                        
                        if (winBox < 0.0) {
                            // Светящееся окно
                            float onProb = hash(winIdx + seed);
                            float isOn = step(1.0 - lit, onProb);
                            
                            // Цвет окна — тёплый жёлтый с редкими голубыми
                            vec3 winCol = mix(
                                vec3(1.0, 0.85, 0.4),
                                vec3(0.6, 0.8, 1.0),
                                step(0.85, onProb)
                            );
                            
                            // Дополнительная модуляция от средних частот
                            float winPulse = 0.7 + 0.3 * sin(uTime * 2.0 + winIdx.x * 3.0 + winIdx.y);
                            col = mix(col, winCol * winPulse, isOn);
                        }
                    }
                }
                
                // Звёзды в верхней части неба
                if (uv.y > 0.7) {
                    float star = step(0.998, hash(floor(uv * 200.0)));
                    col += vec3(1.0) * star * (uv.y - 0.7) * 3.0;
                }
                
                // Bloom
                col += col * uBass * 0.3;
                
                gl_FragColor = vec4(col, 0.97);
            }
        `;
        return initFullscreenGLSL(fs);
    }

    // ============ РЕГИСТРАЦИЯ ВИЗУАЛИЗАТОРОВ ============
    registerViz('3d_tunnel',       { type: 'threejs', label: '🚀 3D Космос (WebGL)', init: init3DTunnel });
    registerViz('3d_nebula',       { type: 'threejs', label: '🌌 3D Туманность (WebGL)', init: init3DNebula });
    registerViz('3d_kaleidoscope', { type: 'threejs', label: '🎨 3D Калейдоскоп (WebGL)', init: init3DKaleidoscope });
    registerViz('glsl_plasma',     { type: 'webgl',   label: '🌊 GLSL Плазма',         init: initGLSLPlasma });
    registerViz('glsl_fractal',    { type: 'webgl',   label: '🌌 GLSL Фрактал',        init: initGLSLFractal });
    registerViz('glsl_aurora',     { type: 'webgl',   label: '🌠 GLSL Северное сияние', init: initGLSLAurora });
    registerViz('glsl_voronoi',    { type: 'webgl',   label: '🔬 GLSL Ворономи',       init: initGLSLVoronoi });
    // GLSL-переделки (бывшие Canvas 2D → теперь Raw GLSL)
    registerViz('glsl_wave',          { type: 'webgl', label: '〰️ Волна (GLSL)',          init: initGLSLWave });
    registerViz('glsl_circle',        { type: 'webgl', label: '⭕ Круг (GLSL)',           init: initGLSLCircle });
    registerViz('glsl_particles',     { type: 'webgl', label: '✨ Частицы (GLSL)',        init: initGLSLParticles });
    registerViz('glsl_spiral',        { type: 'webgl', label: '🌀 Спираль (GLSL)',        init: initGLSLSpiral });
    registerViz('glsl_plasma2',       { type: 'webgl', label: '🌊 Плазма (GLSL)',         init: initGLSLPlasma2 });
    registerViz('glsl_melodic',       { type: 'webgl', label: '🎶 Мелодичные вибрации (GLSL)', init: initGLSLMelodic });
    registerViz('glsl_spectrum_circle',{ type: 'webgl', label: '⭕ Круговой аудиоспектр (GLSL)', init: initGLSLSpectrumCircle });
    registerViz('glsl_liquid',        { type: 'webgl', label: '💧 Жидкий бит (GLSL)',     init: initGLSLLiquid });
    registerViz('glsl_geo_pulse',    { type: 'webgl', label: '⬡ Геометрический пульс (GLSL)', init: initGLSLGeoPulse });
    registerViz('glsl_parallax',      { type: 'webgl', label: '〰️ Параллакс волны (GLSL)', init: initGLSLParallax });

    // ============ ДВИЖОК ============
    // start() теперь асинхронный — для threejs визуализаторов сначала
    // загружаем Three.js, потом инициализируем.
    // Возвращает Promise<boolean>.
    function start(mode, ctx, an) {
        if (active) stop();
        if (!VIS_WEBGL_REGISTRY[mode]) {
            console.error('[viz-webgl] unknown mode:', mode);
            return Promise.resolve(false);
        }
        audioCtx = ctx;
        analyser = an;
        freqData = new Uint8Array(analyser.frequencyBinCount);

        resizeCanvas();
        canvas.style.display = 'block';

        const config = VIS_WEBGL_REGISTRY[mode];

        // Для threejs визуализаторов сначала загрузить Three.js
        const prepare = (config.type === 'threejs') ? loadThree() : Promise.resolve();

        return prepare.then(() => {
            try {
                currentViz = config.init();
                if (!currentViz) {
                    console.error('[viz-webgl] failed to init:', mode,
                                  config.type === 'threejs' ? '(THREE loaded? ' + (!!THREE) + ')' : '');
                    return false;
                }
            } catch (e) {
                console.error('[viz-webgl] init error:', e);
                return false;
            }

            currentMode = mode;
            active = true;
            fpsHistory = [];
            lastFrameTime = 0;
            lowFpsStartTime = 0;
            fallbackNotified = false;

            const startTime = performance.now();
            let frameCount = 0;
            function loop(now) {
                if (!active) return;
                rafId = requestAnimationFrame(loop);
                const dt = Math.min(0.05, (now - (loop._last || now)) / 1000);
                loop._last = now;

                frameCount++;
                if (frameCount <= 3) {
                    console.log('[viz-webgl] loop frame', frameCount, 'mode=', currentMode, 'dt=', dt.toFixed(3));
                }

                checkFps(now);
                if (analyser) analyser.getByteFrequencyData(freqData);
                if (currentViz) {
                    try {
                        currentViz.update(freqData, dt);
                    } catch (e) {
                        console.error('[viz-webgl] update error:', e);
                        stop();
                    }
                }
            }
            loop._last = startTime;
            rafId = requestAnimationFrame(loop);
            console.log('[viz-webgl] started:', mode, 'canvas size:', canvas.width, 'x', canvas.height);
            return true;
        }).catch(e => {
            console.error('[viz-webgl] start failed:', e);
            return false;
        });
    }

    function stop() {
        if (rafId) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        if (currentViz && currentViz.stop) {
            try { currentViz.stop(); } catch (e) { console.error('[viz-webgl] stop error:', e); }
        }
        currentViz = null;
        currentMode = null;
        active = false;

        // КРИТИЧНО: пересоздать canvas элемент.
        // Один canvas не может иметь два разных WebGL контекста.
        // Three.js создаёт WebGL2, raw GLSL пытается создать 'webgl' — конфликт.
        // Решение: заменить canvas на новый — старый собирается GC, контекст освобождается.
        try {
            const oldCanvas = canvas;
            const newCanvas = document.createElement('canvas');
            newCanvas.id = canvasId;
            newCanvas.style.display = 'none';
            newCanvas.style.cssText = oldCanvas.style.cssText;
            if (canvasParent) {
                canvasParent.replaceChild(newCanvas, oldCanvas);
            }
            // Force context loss на старом canvas (немедленное освобождение)
            try {
                const loseExt = oldCanvas.getContext('webgl2') || oldCanvas.getContext('webgl');
                if (loseExt) {
                    const ext = loseExt.getExtension('WEBGL_lose_context');
                    if (ext) ext.loseContext();
                }
            } catch (e) { /* ignore */ }
            canvas = newCanvas;
        } catch (e) {
            console.error('[viz-webgl] canvas replace error:', e);
        }

        console.log('[viz-webgl] stopped');
    }

    function isActive() { return active; }
    function getCurrentMode() { return currentMode; }

    function resize() {
        if (!active) return;
        resizeCanvas();
        if (currentViz && currentViz.renderer && currentViz.renderer.setSize) {
            currentViz.renderer.setSize(canvas.width, canvas.height, false);
        }
        if (currentViz && currentViz.camera) {
            currentViz.camera.aspect = canvas.width / canvas.height;
            currentViz.camera.updateProjectionMatrix();
        }
    }
    window.addEventListener('resize', resize);

    // ============ ЭКСПОРТ ============
    window.WebGLViz = {
        start, stop, isActive, getCurrentMode, resize,
        registry: VIS_WEBGL_REGISTRY,
        isWebGLMode: function(mode) { return !!VIS_WEBGL_REGISTRY[mode]; }
    };
    console.log('[viz-webgl] initialized, registry:', Object.keys(VIS_WEBGL_REGISTRY));
})();

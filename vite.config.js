// vite.config.js — сборка фронтенда Music Player (P1-7)
//
// Два режима:
//   1. Legacy-бандл (по умолчанию `vite build`): минифицирует существующие
//      assets/js/*.js файлы в assets/dist/ со source-maps. Legacy-файлы —
//      IIFE, обрабатываются как отдельные entry-точки — Vite делает tree-
//      shaking внутри каждого файла и минифицирует (terser/esbuild), что
//      даёт немедленное сокращение размера на ~30–40%. index.php грузит
//      dist-версию если она есть, иначе откатывается к legacy-файлу.
//
//   2. Разбиение на ES-модули (в работе, см. src/player/): когда player.js
//      будет полностью декомпозирован на src/player/{core,controls,queue,
//      keyboard,ui}.js, переключить entry `player` ниже на
//      'src/player/index.js' и грузить бандл как
//      <script type="module">. Каркас в src/player/ документирует
//      предполагаемые границы модулей.
//
// Запуск: npm install && npm run build

import { defineConfig } from 'vite';
import { resolve } from 'node:path';

export default defineConfig({
  build: {
    outDir: 'assets/dist',
    emptyOutDir: true,
    sourcemap: true,
    minify: 'esbuild',          // быстро, ~30-40% сокращение размера
    target: 'es2020',
    rollupOptions: {
      input: {
        player:        resolve(__dirname, 'assets/js/player.js'),
        remote:        resolve(__dirname, 'assets/js/remote.js'),
        mobile:        resolve(__dirname, 'assets/js/mobile.js'),
        admin:         resolve(__dirname, 'assets/js/admin.js'),
        playlists:     resolve(__dirname, 'assets/js/playlists.js'),
        'auth-guard':  resolve(__dirname, 'assets/js/auth-guard.js'),
        'bootstrap-data': resolve(__dirname, 'assets/js/bootstrap-data.js'),
        'visualizers-webgl': resolve(__dirname, 'assets/js/visualizers-webgl.js'),
      },
      output: {
        entryFileNames: '[name].js',
        chunkFileNames: 'chunks/[name]-[hash].js',
        assetFileNames: 'assets/[name][extname]',
        // Legacy-файлы — браузерные глобалы (IIFE), не ES-модули —
        // оставить format: iife, чтобы они выполнялись по обычному
        // <script src>.
        format: 'iife',
      },
    },
  },
  // visualizers-webgl.js импортирует 'three' — пока зависимость three не
  // добавлена через npm, исключить её из оптимизации, чтобы legacy-паттерн
  // с глобалом продолжал работать.
  optimizeDeps: {
    exclude: ['three'],
  },
});

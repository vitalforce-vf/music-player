// src/player/index.js (P1-7 — точка входа для ES-модульного бандла)
//
// Композирует пять player-* модулей. Когда извлечение завершено и entry
// `player` в vite.config.js указывает сюда, index.php будет грузить собранный
// бандл как <script type="module" src="assets/dist/player.js">.
//
// Пока что этот файл — каркас и НЕ подключён к приложению.

import * as core      from './player-core.js';
import * as controls  from './player-controls.js';
import * as queue     from './player-queue.js';
import * as keyboard  from './player-keyboard.js';
import * as ui        from './player-ui.js';

function init() {
  core.init();
  ui.init();
  controls.init();
  queue.init();
  keyboard.init();
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init);
} else {
  init();
}

# src/player/ — разбиение player.js на ES-модули (P1-7)

Этот каталог — каркас планируемого разбиения legacy-IIFE `assets/js/player.js`
(1976 строк) на сфокусированные ES-модули. Разбиение **в работе**: модули
ниже документируют предполагаемые границы и экспортируют свой публичный
интерфейс; сами тела функций пока живут в legacy-файле и импортируются через
`./legacy-shim.js`, пока каждый не будет мигрирован.

## Целевые модули

| Модуль                 | Ответственность                                        |
| ---------------------- | ------------------------------------------------------ |
| `player-core.js`       | `state` приложения, DOM-ссылки, `api()` fetch-обёртка, CSRF, init |
| `player-controls.js`   | Play/pause/prev/next, seek, громкость, mute, progress-bar |
| `player-queue.js`      | Управление очередью, shuffle, repeat, авто-пагинация   |
| `player-keyboard.js`   | Горячие клавиши (space=pause, arrows=seek/next и т.д.)  |
| `player-ui.js`         | Рендеринг списка треков, сайдбар, пейджер, поиск, тема, visualizer-toggle |

## Точка входа

`index.js` импортирует все пять модулей и связывает их вместе. Когда полное
извлечение будет закончено, переключить entry `player` в `vite.config.js`
на `src/player/index.js` и грузить бандл как
`<script type="module" src="assets/dist/player.js">`.

## План миграции (follow-up)

1. Вынести `state` + DOM-хелперы `$`/`$$` в `player-core.js` как именованные
   экспорты.
2. Перенести функции play/pause/seek/volume в `player-controls.js`,
   импортируя `state` и `audio` из core.
3. Перенести логику очереди/shuffle/repeat в `player-queue.js`.
4. Вынести `keydown`-обработчик в `player-keyboard.js`.
5. Перенести функции рендеринга (`renderLibrary`, `renderPager`,
   `renderPlayer`, `updateTheme`) в `player-ui.js`.
6. `index.js` импортирует и вызывает `init()` каждого модуля по порядку.
7. Запустить `npm run build` + ручной smoke-test перед заменой script-тега
   в `index.php`.

Legacy-файл `assets/js/player.js` продолжает работать без изменений, пока
миграция не завершена — `index.php` грузит `assets/dist/player.js` если
он есть (собран из legacy-IIFE), иначе откатывается к `assets/js/player.js`.

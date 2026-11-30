// src/player/player-core.js (P1-7 — каркас)
//
// Предполагаемое содержимое (извлекается из assets/js/player.js):
//   - объект `state` (строки 10–46 legacy-файла)
//   - DOM-хелперы `$` и `$$` и кэшированные ссылки на элементы
//   - `csrf()` и `api()` fetch-обёртка (строки 98–130)
//   - последовательность init (тема, громкость, setup audio-элемента)
//
// Пока извлечение не завершено, этот файл — заглушка, документирующая границу.

export const state = window.__MP_CORE_STATE ?? null;
export const api   = window.__MP_CORE_API   ?? null;
export const csrf  = window.__MP_CORE_CSRF  ?? null;

export function init() {
  // TODO: перенести последовательность init из player.js строки 93–96.
  console.warn('[player-core] stub init — legacy player.js всё ещё используется');
}

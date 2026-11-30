// src/player/player-queue.js (P1-7 — каркас)
//
// Предполагаемое содержимое: массив очереди + qIndex, addToQueue,
// removeFromQueue, shuffle (random/album), repeat (none/all/one),
// авто-пагинация по страницам библиотеки, синхронизация очереди MPD через
// api/remote.php.

export function addToQueue(id)         {}
export function removeFromQueue(pos)   {}
export function playAt(pos)            {}
export function setShuffle(mode)       {}
export function setRepeat(mode)        {}

export function init() {
  console.warn('[player-queue] stub init — legacy player.js всё ещё используется');
}

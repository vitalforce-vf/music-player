// src/player/player-controls.js (P1-7 — каркас)
//
// Предполагаемое содержимое: play/pause/prev/next, seek (вкл. seekPercent),
// слайдер громкости + mute, обновление progress-bar, отображение elapsed/duration.
// Импортирует `state`, `audio` и DOM-ссылки из player-core.js.

export function togglePlay() {}
export function next()        {}
export function prev()        {}
export function seekTo(t)     {}
export function setVolume(v)  {}
export function toggleMute()  {}

export function init() {
  console.warn('[player-controls] stub init — legacy player.js всё ещё используется');
}

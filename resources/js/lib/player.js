/* The one player of this display. It lives outside the pages, so playing goes on while you move around. */
import { reactive } from 'vue';

export const player = reactive({ item: null, list: [], mini: false, subs: false, autoplay: localStorage.getItem('jv_autoplay') !== '0' });
export const mediaSrc = it => `/workspace/media/stream?path=${encodeURIComponent(it.path)}`;

export function playItem(item, siblings = []) {
    player.list = siblings.filter(i => !i.dir && i.kind !== 'image');
    player.item = item;
    player.mini = false;
}
export function stepItem(n) {
    const i = player.list.findIndex(x => x.path === player.item?.path);
    if (i >= 0 && player.list[i + n]) player.item = player.list[i + n];
}
export const subsSrc = it => `/workspace/media/subtitles?path=${encodeURIComponent(it.path)}`;
export function setAutoplay(on) {
    player.autoplay = on;
    localStorage.setItem('jv_autoplay', on ? '1' : '0');
}
export const closePlayer = () => { player.item = null; };

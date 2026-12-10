/* The one player of this display. It lives outside the pages, so playing goes on while you move around. */
import { reactive } from 'vue';

export const player = reactive({ item: null, list: [], mini: false });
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
export const closePlayer = () => { player.item = null; };

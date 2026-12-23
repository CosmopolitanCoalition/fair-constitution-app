/* The picture of how network devices connect (W-0739): where each box and each line goes.

   The tree comes from App\Services\Monitoring\Topology: { id, name, kind, state, children }.
   Each device with nothing under it takes one column. A device with others under it stands in the
   middle of them, one row higher. The sizes are in the units of the picture, which scales. */

export const BOX = { w: 200, h: 92, gapX: 20, gapY: 56 };

/** The text on lines of at most `size` characters, at most two lines. A longer text ends in dots. */
export function lines(text, size = 20) {
    const out = [''];
    for (const word of String(text || '').trim().split(/\s+/)) {
        const last = out[out.length - 1];
        const next = last ? `${last} ${word}` : word;
        if (next.length <= size || !last) out[out.length - 1] = next;
        else out.push(word);
    }
    const cut = s => (s.length > size ? `${s.slice(0, size - 1)}…` : s);
    if (out.length <= 2) return out.map(cut);
    return [cut(out[0]), cut(`${out[1]} ${out[2]}`.padEnd(size + 1))];
}

/**
 * @param tree the devices as a tree
 * @returns {{ width: number, height: number, boxes: object[], links: object[] }}
 */
export function layout(tree) {
    const boxes = [], links = [];
    let column = 0, deepest = -1;
    const place = (node, depth) => {
        deepest = Math.max(deepest, depth);
        const kids = (node.children || []).map(child => place(child, depth + 1));
        const cx = kids.length ? (kids[0].cx + kids[kids.length - 1].cx) / 2 : (column++) * (BOX.w + BOX.gapX) + BOX.w / 2;
        const box = { id: node.id, name: node.name, kind: node.kind, state: node.state, cx, x: cx - BOX.w / 2, y: depth * (BOX.h + BOX.gapY) };
        boxes.push(box);
        for (const kid of kids) {
            const top = box.y + BOX.h, middle = top + BOX.gapY / 2;
            links.push({ id: `${box.id}-${kid.id}`, state: kid.state, d: `M${cx} ${top}V${middle}H${kid.cx}V${kid.y}` });
        }
        return box;
    };
    for (const root of tree || []) place(root, 0);
    return {
        width: Math.max(0, column * (BOX.w + BOX.gapX) - BOX.gapX),
        height: Math.max(0, (deepest + 1) * (BOX.h + BOX.gapY) - BOX.gapY),
        boxes, links,
    };
}

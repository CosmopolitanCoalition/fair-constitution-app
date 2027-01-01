/**
 * The muscle map: a front and a back figure, with the main muscles of an exercise and the helping ones marked.
 * The figure was drawn by Chris for this project. No picture of another source is used. Which muscles an exercise
 * works comes from the node (app/Services/Workouts/ExerciseMuscles.php), with the same area names.
 *
 * Everything is drawn for the right half of the body (x grows to the right, y downward, 0 is the centre line)
 * and mirrored for the left half.
 */
const E = (x, y, rx, ry, rot) => `<ellipse cx="${x}" cy="${y}" rx="${rx}" ry="${ry}"${rot ? ` transform="rotate(${rot} ${x} ${y})"` : ''}/>`;
const P = d => `<path d="${d}"/>`;
// Pose: arms held away from the body, feet apart (the usual anatomy-chart pose), so every muscle has its own shape.
// All shapes are our own drawing; no outside image is used.
export const SHAPES = {
  front: {
    'chest':      [P('M3 78 C16 73 36 74 50 84 C54 92 50 104 42 110 C30 117 14 116 3 112 Z')],
    'delt-front': [P('M46 74 C54 72 60 76 62 84 C62 96 60 106 58 112 C52 104 49 94 50 84 C49 80 48 77 46 74 Z')],
    'delt-side':  [P('M56 73 C66 75 71 84 71 94 C70 104 66 110 61 114 C62 102 63 90 62 84 C61 79 59 75 56 73 Z')],
    'biceps':     [P('M58 110 C66 112 76 126 82 142 C78 148 72 148 68 142 C62 130 58 120 58 110 Z')],
    'forearms':   [P('M78 152 C86 150 92 154 94 162 C100 176 102 188 101 198 L92 200 C88 186 82 168 78 152 Z')],
    'abs':        [P('M2 118 L14 119 Q15 127 14 134 L2 134 Z'), P('M2 137 L14 137 Q15 145 14 153 L2 153 Z'), P('M2 156 L14 156 Q14 164 13 172 L2 172 Z'), P('M2 175 L13 175 C12 184 8 194 2 198 Z')],
    'obliques':   [P('M18 140 C26 141 34 142 40 144 C38 156 36 166 36 176 C38 186 42 196 44 204 C34 202 22 196 16 186 Z')],
    'serratus':   [E(33, 119, 6, 3.2, -20), E(35, 127, 6, 3.2, -20), E(36, 135, 6, 3.2, -20)],
    'hipflex':    [P('M4 201 C12 199 22 201 30 207 C24 215 14 219 6 217 Z')],
    'quads':      [P('M22 216 C30 214 36 218 38 228 C40 252 38 276 34 294 C30 298 26 296 24 290 C20 268 18 240 22 216 Z'),
                   P('M40 218 C48 226 50 250 49 270 C48 284 44 294 40 298 C40 280 42 250 40 218 Z'),
                   P('M16 252 C20 262 22 280 22 294 C24 300 20 304 17 300 C15 286 14 268 16 252 Z')],
    'adductors':  [P('M4 221 C10 219 18 219 20 223 C18 236 16 244 15 250 C12 244 7 232 4 221 Z')],
  },
  back: {
    'traps':      [P('M0 50 C6 56 9 60 10 62 C24 65 40 67 52 73 C44 80 34 86 26 90 C16 104 8 118 0 132 Z')],
    'delt-rear':  [P('M50 73 C62 74 70 82 71 94 C70 104 66 110 61 114 C54 104 50 94 46 86 C46 80 48 76 50 73 Z')],
    'rotator':    [P('M26 92 C34 88 44 88 50 93 C52 100 48 106 42 108 C34 106 28 100 26 92 Z')],
    'lats':       [P('M8 128 C20 120 34 114 48 110 C50 124 46 144 40 158 C34 166 22 172 8 174 C10 158 10 142 8 128 Z')],
    'midback':    [P('M4 97 L22 93 L24 108 L6 117 Z')],
    'lowerback':  [P('M2 136 L7 130 C10 148 10 168 9 186 L2 190 Z')],
    'triceps':    [P('M60 112 C68 106 76 112 80 122 C86 134 88 142 86 148 C80 150 74 146 70 140 C64 130 60 122 60 112 Z')],
    'glutes':     [P('M2 193 C14 187 36 191 46 208 C48 224 40 236 26 240 C14 242 6 238 2 234 Z')],
    'abductors':  [P('M24 180 C34 178 44 186 46 204 C40 196 32 190 22 188 Z')],
    'hamstrings': [P('M30 244 C40 242 48 246 50 256 C50 276 48 290 44 300 C38 300 34 296 34 288 C34 272 32 256 30 244 Z'),
                   P('M10 240 C18 244 24 244 28 246 C30 262 32 280 30 294 C26 300 20 300 18 294 C16 276 12 256 10 240 Z')],
    'calves':     [P('M34 308 C42 306 50 314 50 326 C50 342 46 354 42 360 C38 356 34 344 34 330 Z'),
                   P('M18 310 C24 306 32 308 33 318 C34 334 32 350 28 360 C22 356 18 342 18 326 Z')],
  },
};
const mirrored = inner => `${inner}<g transform="scale(-1 1)">${inner}</g>`;
const HALF = 'M0 48 L9 48 L10 60 C22 64 40 66 52 72 C62 74 68 82 70 92 C76 110 84 128 88 146 C94 160 100 180 103 198 C108 206 110 220 104 230 C100 234 94 232 92 226 L90 204 C86 184 80 166 76 150 C70 134 60 118 50 106 C48 124 40 142 36 160 C35 180 44 196 46 212 C50 244 50 272 46 300 C50 322 50 346 44 374 C42 384 42 392 43 398 L48 409 L24 409 C22 404 18 402 18 398 C18 380 19 350 18 322 L17 302 C16 270 10 236 0 216 Z';
const DETAIL = { front: '<path d="M4 70 C18 68 34 68 48 73"/><ellipse cx="32" cy="306" rx="7" ry="8"/><path d="M30 316 C28 340 28 366 30 392"/>', back: '<path d="M0 60 L0 190"/><ellipse cx="32" cy="304" rx="6" ry="4"/><path d="M31 362 L31 396"/>' };
const BODY = 'translate(0 9) scale(0.88 1)';
const HEAD = 'M0 2 C13 2 20 13 20 27 C20 37 17 47 10 54 C7 57 3 59 0 59 Z', EAR = '<ellipse cx="20.5" cy="31" rx="2.6" ry="5.5"/>';
function silhouette() {
    const parts = `${mirrored(EAR)}<g transform="${BODY}">${mirrored(P(HALF))}</g>${mirrored(P(HEAD))}`;
    // The second copy has no outline, so the seam down the middle is hidden.
    return `<g class="mm-line">${parts}</g><g class="mm-fill">${parts}</g>`;
}

/** 'main', 'help' or '' for one area. */
export const roleOf = (muscles, area) => ((muscles?.main || []).includes(area) ? 'main' : (muscles?.help || []).includes(area) ? 'help' : '');

/** The inside of one figure ('front' or 'back') as SVG text, from fixed shapes only. */
export function figure(view, muscles) {
    const areas = Object.entries(SHAPES[view]).map(([id, parts]) => `<g class="mm-area ${roleOf(muscles, id) && `mm-${roleOf(muscles, id)}`}" data-area="${id}">${mirrored(parts.join(''))}</g>`).join('');
    return `${silhouette()}<g transform="${BODY}"><g class="mm-det">${mirrored(DETAIL[view])}</g>${areas}</g>`;
}

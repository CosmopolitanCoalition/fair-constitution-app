/* A SQUARE OF THE FIXED WORLD GRID (W-1116). The page turns a tap into the smallest square here, so
   the tapped position never leaves the browser: only three whole numbers are sent (the size in
   kilometres, the row and the column). App\Services\Atlas\MapSquare holds the same sum, and
   tests/js/mapSquare.test.mjs holds the two together. */

export const MIN_KM = 2;
const KM_PER_DEGREE = 110.5;

const rowsOf = (km) => Math.ceil((180 * KM_PER_DEGREE) / km);

function columnsOf(km, row) {
    const step = km / KM_PER_DEGREE;
    const edge = Math.min(90, Math.max(Math.abs(-90 + row * step), Math.abs(-90 + (row + 1) * step)));
    return Math.max(1, Math.floor((360 * Math.cos((edge * Math.PI) / 180)) / step));
}

/** The square of this size that holds a point. */
export function squareAt(lat, lng, km = MIN_KM) {
    const y = Math.max(-90, Math.min(90, lat));
    const x = (((lng + 180) % 360) + 360) % 360;
    const row = Math.min(rowsOf(km) - 1, Math.floor((y + 90) / (km / KM_PER_DEGREE)));
    const cols = columnsOf(km, row);
    return { km, row, col: Math.min(cols - 1, Math.floor(x / (360 / cols))) };
}

export function squareBounds({ km, row, col }) {
    const step = km / KM_PER_DEGREE;
    const width = 360 / columnsOf(km, row);
    return { south: -90 + row * step, west: -180 + col * width, north: Math.min(90, -90 + (row + 1) * step), east: -180 + (col + 1) * width };
}

/** The next square to the north, south, east or west: the way to pick one with no pointer. */
export function squareBeside(square, way) {
    const b = squareBounds(square);
    const lat = (b.south + b.north) / 2;
    const lng = (b.west + b.east) / 2;
    const high = b.north - b.south;
    const wide = b.east - b.west;
    const to = { north: [lat + high, lng], south: [lat - high, lng], east: [lat, lng + wide], west: [lat, lng - wide] }[way];
    return to ? squareAt(to[0], to[1], square.km) : square;
}

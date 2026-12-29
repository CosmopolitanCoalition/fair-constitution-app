/* THE WAIT RULE OF A MAP LAYER THAT DID NOT LOAD. On a slow box the server can stop the database
   work of a layer (503, Retry-After 30). The page then says so and asks again by itself, each time
   after a longer wait, and stops after a fixed number of tries. Pure functions: no page, no timer. */

/* Seconds before each try. The first is the Retry-After of the server (app/Support/PageTooLong.php). */
export const LAYER_RETRY_SECONDS = Object.freeze([30, 60, 120, 240]);

/* How long the map waits for the districts inside the large places after the places arrived.
   Past it the map is drawn without them, and they are added when they arrive. */
export const LATE_LAYER_MS = 8000;

/** Milliseconds before the next try, or null when `triesDone` used up all the tries. */
export function layerRetryDelay(triesDone) {
    const seconds = LAYER_RETRY_SECONDS[Math.max(0, Math.trunc(Number(triesDone) || 0))];
    return seconds === undefined ? null : seconds * 1000;
}

/** The layers that did not load. `parts` holds the answer of each layer, or null for one that failed. */
export function missingLayers(parts) {
    return ['children', 'revealed'].filter((name) => !parts?.[name]);
}

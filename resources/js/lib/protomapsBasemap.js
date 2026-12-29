/**
 * lib/protomapsBasemap — the ONE way a Leaflet map on this app gets its
 * background (2026-09-10: the residency page's maps rendered no basemap
 * because they called leafletLayer with only a url and a flavor; the layer
 * needs paintRules and labelRules built FROM the flavor, or it paints nothing,
 * silently. This mirrors the jurisdiction viewer's construction).
 *
 * Lane atlas-boot (W-0718): the node operator chooses the background in setup
 * or on the Map settings page, read from GET /api/maps/background:
 *   local  the local Protomaps file only;
 *   web    the web only;
 *   both   the local file when it is present, else the web. This is the choice
 *          of a box whose operator chose nothing (his order of 2026-12-29).
 * "The web" is one of two things, and the server says which:
 *   stream_url  a link to a .pmtiles file on the internet. The browser reads it
 *               in parts, exactly as it reads the local file. With no address
 *               typed by the operator, this is the public Protomaps planet file.
 *   web_url     a web tile service the operator entered, with its credit text.
 *
 * Lookup order for the local PMTiles bundle, first match wins:
 *   1. the latest dated bundle in the operator's protomaps directory, via
 *      GET /api/maps/latest-pmtiles;
 *   2. the legacy fixed file at /maps/world.pmtiles;
 *   3. a remote URL from VITE_PROTOMAPS_URL.
 * With no background at all the map keeps the place shapes on a plain ground,
 * and a small note on the map says why. The function then returns false.
 *
 * Tiles are streamed by HTTP range requests, so a 135 GB planet bundle costs
 * the browser only the tiles it looks at. This holds for the file on the box
 * and for the file on the internet.
 */
import { i18n } from '@/i18n';

/** A translated text, or the English text when the catalog is not loaded on this page. */
function say(key, english) {
    try {
        const full = 'c_personal.' + key;
        return i18n.global.te(full) ? i18n.global.t(full) : english;
    } catch {
        return english;
    }
}

/** The saved choice. A failed read means the local file, the choice of a node that set none. */
async function readChoice() {
    try {
        const res = await fetch('/api/maps/background', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) {
            const data = await res.json();
            if (data && typeof data.mode === 'string') return data;
        }
    } catch { /* fall through */ }
    return { mode: 'local', web_url: null, stream_url: null, attribution: null };
}

/** The credit a map shows with the Protomaps background (OpenStreetMap data, ODbL). */
export const BASEMAP_CREDIT = 'Basemap © <a href="https://protomaps.com">Protomaps</a> · © <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>';

const isHttps = (url) => typeof url === 'string' && /^https:\/\//i.test(url);

/** Seconds the first small read of the internet file may take before the map goes on without it. */
const STREAM_PROBE_MS = 8000;

/**
 * True when the map file on the internet answers. One read of one byte, with a time limit, so a
 * box with no internet shows its note at once in place of a silent empty ground.
 */
async function streamAnswers(url) {
    const stop = new AbortController();
    const timer = setTimeout(() => stop.abort(), STREAM_PROBE_MS);
    try {
        const res = await fetch(url, { headers: { Range: 'bytes=0-0' }, credentials: 'omit', signal: stop.signal });
        const ok = res.ok;
        // A host that ignores the range would send the whole file: the read ends here.
        stop.abort();
        return ok;
    } catch {
        return false;
    } finally {
        clearTimeout(timer);
    }
}

/** The file a map draws for this choice. `local` is the file found on the box, or null. */
async function fileForChoice(choice, local) {
    if (choice.mode === 'local') return local || null;
    if (choice.mode === 'both' && local) return local;
    if (isHttps(choice.stream_url) && (await streamAnswers(choice.stream_url))) return choice.stream_url;
    return null;
}

/**
 * For a map page that builds its own layer (the place page and the two district pages). The
 * page gives the file it found on the box, or null. The answer is the file to draw: the file
 * on the box, the file on the internet that the browser reads in parts, or null.
 */
export async function backgroundFileFor(local) {
    try {
        return await fileForChoice(await readChoice(), local || null);
    } catch {
        return local || null;
    }
}

/** The address of the local file, or null when there is none. */
async function findLocalFile() {
    try {
        const res = await fetch('/api/maps/latest-pmtiles', { credentials: 'same-origin' });
        if (res.ok) {
            const data = await res.json();
            if (data?.url) return data.url;
        }
    } catch { /* fall through */ }
    try {
        const head = await fetch('/maps/world.pmtiles', { method: 'HEAD' });
        if (head.ok) return '/maps/world.pmtiles';
    } catch { /* ignore */ }
    const remote = import.meta.env?.VITE_PROTOMAPS_URL || '';
    return remote || null;
}

function ensurePane(map, paneZIndex) {
    if (!map.getPane('basemapPane')) {
        map.createPane('basemapPane');
        map.getPane('basemapPane').style.zIndex = paneZIndex;
    }
}

/** Adds the web tile service. The credit text is shown as plain text. */
async function addWebTiles(map, choice, paneZIndex) {
    if (!choice.web_url || !/^https:\/\//i.test(choice.web_url)) return false;
    const L = (await import('leaflet')).default;
    ensurePane(map, paneZIndex);
    const credit = String(choice.attribution || '').replace(/[<>&"]/g, (c) => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;' }[c]));
    L.tileLayer(choice.web_url, { pane: 'basemapPane', attribution: credit, crossOrigin: true }).addTo(map);
    return true;
}

/** A short note on a map that has no background, so a person knows why the ground is plain. */
async function addPlainGroundNote(map, mode) {
    try {
        const L = (await import('leaflet')).default;
        const note = L.control({ position: 'bottomleft' });
        note.onAdd = () => {
            const div = L.DomUtil.create('div', 'basemap-note');
            div.style.cssText = 'background: rgba(255,255,255,0.9); color: #222; padding: 4px 8px; border-radius: 4px; font-size: 12px; max-width: 18rem;';
            div.textContent = mode === 'local'
                ? say('atb_plain_ground_local', 'No map background on this box yet. The places are drawn on a plain ground. The box operator can add the local map file, or choose a web map service in Map settings.')
                : say('atb_plain_ground_web', 'The map background could not load. The places are drawn on a plain ground.');
            return div;
        };
        note.addTo(map);
    } catch { /* the map still works without the note */ }
}

/**
 * For a map page that builds its own local layer (the place page and the two district
 * pages, W-0718). True when the operator chose the web service only and its tiles were
 * added: the page then builds no local layer.
 */
export async function webBackgroundInsteadOfLocal(map, { paneZIndex = 150 } = {}) {
    try {
        const choice = await readChoice();
        // The web as a file link is drawn by the page's own layer (backgroundFileFor).
        if (choice.mode !== 'web' || !choice.web_url) return false;
        const ok = await addWebTiles(map, choice, paneZIndex);
        if (!ok) await addPlainGroundNote(map, 'web');
        return true;
    } catch {
        return false;
    }
}

/**
 * For the same pages when they found no local file. True when the operator chose both
 * and the web tiles were added: the web service shows until the local file is present.
 */
export async function webBackgroundForMissingLocal(map, { paneZIndex = 150 } = {}) {
    try {
        const choice = await readChoice();
        if (choice.mode === 'both' && (await addWebTiles(map, choice, paneZIndex))) return true;
        await addPlainGroundNote(map, choice.mode);
        return false;
    } catch {
        return false;
    }
}

export async function addProtomapsBasemap(map, { paneZIndex = 150, flavorName = 'light' } = {}) {
    try {
        const choice = await readChoice();

        if (choice.mode === 'web' && choice.web_url) {
            const ok = await addWebTiles(map, choice, paneZIndex);
            if (!ok) await addPlainGroundNote(map, 'web');
            return ok;
        }

        // The web alone never asks the box for its file.
        const url = await fileForChoice(choice, choice.mode === 'web' ? null : await findLocalFile());
        if (!url) {
            // 'both' shows the web service until the local file is present.
            if (choice.mode === 'both' && (await addWebTiles(map, choice, paneZIndex))) return true;
            await addPlainGroundNote(map, choice.mode);
            return false;
        }

        const protomaps = await import('protomaps-leaflet');
        const basemaps = await import('@protomaps/basemaps');
        ensurePane(map, paneZIndex);
        const lang = (navigator.language || 'en').split('-')[0].toLowerCase();
        const flavor = basemaps.namedFlavor(flavorName);
        protomaps
            .leafletLayer({
                url,
                paintRules: protomaps.paintRules(flavor),
                labelRules: protomaps.labelRules(flavor, lang),
                lang,
                pane: 'basemapPane',
                attribution: BASEMAP_CREDIT,
            })
            .addTo(map);
        return true;
    } catch (e) {
        console.warn('Map background unavailable, places drawn on a plain ground:', e);
        return false;
    }
}

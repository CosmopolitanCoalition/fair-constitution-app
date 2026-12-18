/**
 * lib/areaWords — the area of a page in plain words.
 *
 * A surface module is a code word ('electoral', 'jurisdictions'). The page head shows the
 * area in plain words instead. CivicPage and PageScaffold both read this map. An unknown
 * module gives an empty string: the head then shows no area, never the code.
 */
const AREA_KEYS = {
    civic: 'area_civic',
    shared: 'area_civic',
    electoral: 'area_elections',
    elections: 'area_elections',
    jurisdictions: 'area_places',
    legislature: 'area_chamber',
    'legislature-home': 'area_chamber',
    executive: 'area_executive',
    judiciary: 'area_courts',
    system: 'area_records',
    social: 'area_square',
    'live-rooms': 'area_rooms',
    education: 'area_learning',
    learn: 'area_learning',
    support: 'area_help',
    market: 'area_market',
    economy: 'area_money',
};

/** The plain area word for a surface module, or '' when the module is unknown. */
export function areaWord(module, t) {
    const mod = String(module ?? '').trim().toLowerCase();
    if (!Object.prototype.hasOwnProperty.call(AREA_KEYS, mod)) return '';
    return t('c_civic_frame.' + AREA_KEYS[mod]);
}

// Lane districts-read (W-0670). The districts map pages' child shapes, read in pages.
//
// GET /api/district-shapes answers one bounded page of a parent's children and names the next
// page. This module asks page after page until the server says there is no next page, then
// hands back one FeatureCollection, so the map code that draws it stays as it was.

/** Most pages followed for one parent. A parent with more children than this is cut short. */
export const MAX_PAGES = 400

/** The address of one page of a parent's child shapes. */
export function shapePageUrl(parentId, zoom, page) {
    return `/api/district-shapes?parent=${encodeURIComponent(parentId)}&zoom=${Number(zoom) || 0}&page=${page}`
}

/**
 * Every page of a parent's child shapes as one FeatureCollection.
 *
 * fetchPage(url) returns the parsed JSON of one page. onPage(featuresSoFar) runs after each
 * page, so a caller can draw progress. A failed page rejects the whole read; the caller then
 * falls back to the one-answer children layer.
 */
export async function fetchShapePages(parentId, zoom, { fetchPage, onPage = null, maxPages = MAX_PAGES } = {}) {
    if (typeof fetchPage !== 'function') throw new Error('fetchPage is required')
    const features = []
    let page = 0
    for (let i = 0; i < maxPages && page !== null && page !== undefined; i++) {
        const data = await fetchPage(shapePageUrl(parentId, zoom, page))
        for (const f of (data?.features ?? [])) features.push(f)
        if (onPage) onPage(features.length)
        const next = data?.next_page
        // A next page must move forward. Anything else ends the read (no loop on a bad answer).
        page = Number.isInteger(next) && next > page ? next : null
    }
    return { type: 'FeatureCollection', features }
}

/**
 * One canvas renderer for the shape layers of a map. Every shape is drawn on one canvas
 * element instead of one SVG element per shape. Leaflet's canvas renderer keeps the same
 * hover, click and style calls per shape, so the layer code does not change.
 */
export function shapeCanvasRenderer(L) {
    return L.canvas({ padding: 0.5 })
}

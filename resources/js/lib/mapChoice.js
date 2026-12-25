/* THE STEPS OF A MAP CHOICE (W-1116), as data. Components/Map/MapChoiceFlow.vue draws them. The
   server checks every rule again (App\Services\Atlas\MapChoices). */

/** The steps of a level, in order. Hidden and counted need no shape, no reader and no details. */
export function stepsOf(level) {
    return level === 'area' || level === 'square' ? ['level', 'shape', 'audience', 'fields', 'preview'] : ['level'];
}

/**
 * The choice a flow starts from: the saved one, with nothing ticked when there is none. After a move
 * of the home the old place and the old square are not filled in: they are not near the new home.
 */
export function draftOf(choice) {
    return {
        level: choice?.level || 'hidden',
        place: (!choice?.held && choice?.place) || null,
        square: (!choice?.held && choice?.square) || null,
        audience: choice?.audience || null,
        audience_ref: choice?.audience_ref || null,
        fields: [...(choice?.fields || [])],
        note: choice?.note || '',
        confirm_public: false,
    };
}

export const isGroup = (type, audience) => type === 'person' && ['household', 'organization', 'circle'].includes(audience);

/** May the person go on from this step? */
export function stepReady(type, step, draft) {
    if (step === 'level') return Boolean(draft.level);
    if (step === 'shape') return draft.level === 'area' ? Boolean(draft.place?.id) : Boolean(draft.square);
    if (step === 'audience') {
        if (!draft.audience || (isGroup(type, draft.audience) && !draft.audience_ref)) return false;
        return !(type === 'person' && draft.audience === 'public' && !draft.confirm_public);
    }
    return true;
}

/** What is sent. A square goes as three whole numbers. */
export function bodyOf(type, id, draft) {
    const body = { type, id, level: draft.level };
    if (draft.level !== 'area' && draft.level !== 'square') return body;
    const s = draft.square;
    return {
        ...body,
        place_id: draft.place?.id || null,
        square: draft.level === 'square' && s ? { km: s.km, row: s.row, col: s.col } : null,
        audience: draft.audience,
        audience_ref: isGroup(type, draft.audience) ? draft.audience_ref : null,
        fields: draft.fields,
        note: draft.fields.includes('note') ? draft.note : null,
        confirm_public: draft.confirm_public,
    };
}

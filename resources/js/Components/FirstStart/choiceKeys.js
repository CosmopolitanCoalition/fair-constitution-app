/**
 * Lane start-point (S3): the arrow keys of a one-choice list (role="radiogroup").
 *
 * Down and Right move to the next choice, Up and Left to the one before, Home and End to the first
 * and the last. The choice follows the focus, as in a native radio group, so a TV remote with arrow
 * keys and OK works. Only the chosen item (or the first, when none is chosen) is in the Tab order.
 * On a television the arrows are left to the remote engine (lib/tvInput.js): it moves between the choices and
 * also out of the list, to Back and Next. A list that keeps the arrows is a place a remote cannot leave
 * (W-1110). OK chooses there.
 *
 * Use: <div role="radiogroup" @keydown="onChoiceKey($event, ids, current, pick)">, where each item
 * carries data-choice="<id>" and tabindex from choiceTabIndex(id, ids, current).
 */
import { tvFocusOn } from '../../lib/tvFocus.js'

export function onChoiceKey(event, ids, current, pick) {
    if (tvFocusOn()) return
    if (!ids.length) return
    const at = Math.max(0, ids.indexOf(current))
    let next = null
    switch (event.key) {
        case 'ArrowDown':
        case 'ArrowRight':
            next = (at + (ids.indexOf(current) < 0 ? 0 : 1)) % ids.length
            break
        case 'ArrowUp':
        case 'ArrowLeft':
            next = (at - 1 + ids.length) % ids.length
            break
        case 'Home':
            next = 0
            break
        case 'End':
            next = ids.length - 1
            break
        default:
            return
    }
    event.preventDefault()
    const id = ids[next]
    pick(id)
    const group = event.currentTarget
    const el = group?.querySelector?.(`[data-choice="${CSS.escape(String(id))}"]`)
    el?.focus()
}

export function choiceTabIndex(id, ids, current) {
    if (ids.includes(current)) return id === current ? 0 : -1
    return id === ids[0] ? 0 : -1
}

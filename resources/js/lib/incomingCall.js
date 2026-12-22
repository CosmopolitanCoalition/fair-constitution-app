/* ============================================================================
   lib/incomingCall.js - W-0548: the call that waits for an answer in a conversation.

   A call is a message of the kind "call". It rings while it is new: two minutes on
   the page, and ten minutes when the person came from the notice of the call, because
   a phone in a pocket is answered late. A call the person started, a call they said
   "not now" to and a call they are already in do not ring.
   ============================================================================ */

export const RING_MS = 2 * 60 * 1000;
export const FROM_NOTICE_MS = 10 * 60 * 1000;

/**
 * @param messages  the messages of the open conversation, oldest first
 * @param now       the time in milliseconds
 * @param fromNotice  the page was opened from the notice of a call
 * @param declined  the ids of the calls the person answered with "not now"
 * @param inCall    the person is in the call of this conversation
 */
export function incomingCall(messages, { now = Date.now(), fromNotice = false, declined = [], inCall = false } = {}) {
    if (inCall) return null;
    const call = [...(messages || [])].reverse().find(m => m.kind === 'call');
    if (!call || call.mine || declined.includes(call.id)) return null;
    const age = now - new Date(call.at).getTime();
    return Number.isFinite(age) && age < (fromNotice ? FROM_NOTICE_MS : RING_MS) ? call : null;
}

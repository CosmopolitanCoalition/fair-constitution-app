"""The numbers of the speaker bench (work row W-0976). Plain Python, no package needed, so the tests run anywhere.

A print is the mean of the enrolment embeddings of one person. A check is one short clip. A score is the
cosine of a check and a print. Two kinds of error are counted:
  false accept   a check of another person passes as this person
  false reject   a check of the person does not pass (the screen then asks, as today)
"""
import math


def unit(v):
    n = math.sqrt(sum(x * x for x in v)) or 1.0
    return [x / n for x in v]


def mean_print(vectors):
    """The print of one person: the mean of the unit vectors, as a unit vector."""
    us = [unit(v) for v in vectors]
    return unit([sum(col) / len(us) for col in zip(*us)])


def cosine(a, b):
    return sum(x * y for x, y in zip(unit(a), unit(b)))


def rates_at(targets, impostors, threshold):
    """(false accept rate, false reject rate) when a score of threshold or more passes."""
    fa = sum(1 for s in impostors if s >= threshold) / float(len(impostors) or 1)
    fr = sum(1 for s in targets if s < threshold) / float(len(targets) or 1)
    return fa, fr


def eer(targets, impostors):
    """The equal error rate and its threshold: where the false accept rate and the false reject rate meet."""
    best = (2.0, 0.0, 0.0)
    for t in sorted(set(targets) | set(impostors)):
        fa, fr = rates_at(targets, impostors, t)
        if abs(fa - fr) < best[0]:
            best = (abs(fa - fr), (fa + fr) / 2.0, t)
    return best[1], best[2]


def threshold_for(targets, impostors, max_false_accept):
    """The lowest threshold whose false accept rate is max_false_accept or less, and the false reject rate there.
    With max_false_accept 0 it is the threshold just above the highest impostor score."""
    for t in sorted(set(targets) | set(impostors)):
        fa, fr = rates_at(targets, impostors, t)
        if fa <= max_false_accept:
            return t, fa, fr
    top = max(impostors) + 1e-6 if impostors else 0.0
    return (top,) + rates_at(targets, impostors, top)


def households(speakers, size=4):
    """Groups of `size` people. speakers: {id: sex}. First groups of one sex (the hard case: voices of one sex are
    closer), then mixed groups of half and half. The order is fixed, so two runs make the same groups."""
    by = {}
    for sid in sorted(speakers):
        by.setdefault(speakers[sid], []).append(sid)
    out = []
    for sex in sorted(by):
        ids = by[sex]
        out += [{"kind": "same", "members": ids[i:i + size]} for i in range(0, len(ids) - size + 1, size)]
    if len(by) == 2:
        a, b = (by[k] for k in sorted(by))
        half = size // 2
        n = min(len(a), len(b)) // half
        out += [{"kind": "mixed", "members": a[i * half:(i + 1) * half] + b[i * half:(i + 1) * half]} for i in range(n)]
    return out


def trials(house, prints, checks, outsiders=()):
    """The scores of one household. prints: {person: print}. checks: {person: [embedding, ...]}.
    Returns (targets, in-house impostors, outside impostors). An in-house impostor score is a check of one member
    against the print of another member. An outside impostor score is a check of a person outside the household."""
    tg, inh, outs = [], [], []
    for m in house:
        for c in checks.get(m, []):
            for o in house:
                (tg if o == m else inh).append(cosine(c, prints[o]))
    for x in outsiders:
        for c in checks.get(x, []):
            outs += [cosine(c, prints[o]) for o in house]
    return tg, inh, outs


def decide(scores, threshold, margin):
    """The rule of the display (SpeakerGate): the best member is taken when its score is threshold or more and it is
    ahead of the second by margin or more. scores: {person: score}. Returns the person or None (the screen asks)."""
    order = sorted(scores.items(), key=lambda kv: (-kv[1], kv[0]))
    if not order or order[0][1] < threshold:
        return None
    if len(order) > 1 and order[0][1] - order[1][1] < margin:
        return None
    return order[0][0]


def household_rule(house, prints, checks, threshold, margin, outsiders=()):
    """Counts with the rule of the display. Returns a dict: checks of members, taken as the right member (right),
    taken as another member (wrong), not taken (asked); checks of outsiders, taken as a member (outsider_taken)."""
    n = {"member_checks": 0, "right": 0, "wrong": 0, "asked": 0, "outsider_checks": 0, "outsider_taken": 0}
    for m in list(house) + list(outsiders):
        for c in checks.get(m, []):
            who = decide({o: cosine(c, prints[o]) for o in house}, threshold, margin)
            if m in house:
                n["member_checks"] += 1
                n["right" if who == m else "asked" if who is None else "wrong"] += 1
            else:
                n["outsider_checks"] += 1
                n["outsider_taken"] += 0 if who is None else 1
    return n

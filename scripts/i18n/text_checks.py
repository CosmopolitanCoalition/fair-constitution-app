#!/usr/bin/env python3
"""
CGA - scripts/i18n/text_checks.py
The checks of one translated text that need more than a token count: plural
forms, the vue-i18n grammar, HTML tags, leftover markers. And the notes a
person reads: text left in English, a settled term that is not used, a button
that grew.

ONE OWNER. translate_catalog.qa() calls refuse() for every provider: the API,
a local model, the files of plan_run.py, the second pass and the import. A note
never refuses a text.

It also finds the PLACE of a text (button, heading, label ...) from the .vue
files, because a length only matters where the room is small.
"""

from __future__ import annotations

import html
import re
import unicodedata
from pathlib import Path

ESCAPED = re.compile(r"\{'[|{}@]'\}")
_LITERAL = re.compile(r"\{\s*'(?:[^'\\\n]|\\.)*'\s*\}")
_VUE_TOKEN = re.compile(r"(?<!\{')\{([A-Za-z_$][\w$]*)\}")
# A name after a letter is text ("import:media"), but :value stands there as a
# token ("Voicemail:value."), and other scripts must not read it differently.
_SERVER_TOKEN = re.compile(r"(?<![A-Za-z0-9_:]):[A-Za-z_][A-Za-z0-9_]*"
                           r"|(?<=[A-Za-z0-9_]):value(?:_\d+)?(?![A-Za-z0-9_])")

# ─── The forms of a text ──────────────────────────────────────────────────────
# A bar separates plural forms, in the browser (vue-i18n) and on the server
# (Laravel trans_choice). A bar written as {'|'} or \| is a character.
CONDITION = re.compile(r"^\s*(?:\{[-\d,*.]+\}|\[[-\d,*.]+\])")

# Forms a browser message can show, by plural family (the RULES of
# locales.generated.js). slavic and polish name four categories and their rule
# reaches three; the fourth form is allowed and never shown.
_REACHED = {"slavic": 3, "polish": 3}

# Forms Laravel's MessageSelector::getPluralIndex reaches for a text with no
# {1} or [2,*] in front. A language that is not in the selector gets one form.
_SERVER_FORMS = {
    1: "az id ja jv ka km kn ko ms th tr vi zh-Hans zh-Hant kk lo my si su uz",
    3: "bs hr ru sr uk cs sk ga lt lv pl ro",
    4: "sl mt cy",
    6: "ar",
    2: "af bg bn ca da de el es et eu fa fi gl gu he hu is it ml mn mr ne nl no ps pt so sq sv sw ta te ur zu "
       "am fil fr hi hy mk",
}
_SERVER_COUNT = {code: n for n, codes in _SERVER_FORMS.items() for code in codes.split()}


# The order of the server's forms where it is not the order of the browser's
# (getPluralIndex of Laravel). The translators' instructions name it.
SERVER_ORDER = {
    "he": "1; every other number", "ga": "1; 2; every other number",
    "sl": "1 (also 101); 2 (also 102); 3 and 4; every other number",
    "cy": "1; 2; 8 and 11; every other number",
    "mt": "1; 0 and 2 to 10; 11 to 19; every other number",
    "lv": "0; 1 (also 21); every other number",
}


def split_forms(text: str) -> list[str]:
    """The text apart at each bar that is a separator."""
    out, buf, i = [], "", 0
    while i < len(text):
        lit = _LITERAL.match(text, i) if text[i] == "{" else None
        if lit:
            buf += lit.group(0)
            i = lit.end()
        elif text[i] == "\\" and i + 1 < len(text) and text[i + 1] in "{}@|\\":
            buf += text[i:i + 2]
            i += 2
        elif text[i] == "|":
            out.append(buf)
            buf, i = "", i + 1
        else:
            buf += text[i]
            i += 1
    return out + [buf]


def has_words(text: str) -> bool:
    """True when letters are left after the tokens, codes and citations go."""
    bare = re.sub(r"Art\.\s*[IVXLC]+(?:\s*§+\s*[\d–—, -]+)?", "", text)
    bare = _VUE_TOKEN.sub("", _SERVER_TOKEN.sub("", CONDITION.sub("", bare)))
    return re.search(r"[^\W\d_]", bare) is not None


def is_plural(source: str, server: bool = False) -> bool:
    """
    True when the bars of an English text separate plural forms. On the server
    a bar is also a plain character ("yes|no|abstain"), so there the forms need
    a {1} in front, or the same :token in each.
    """
    forms = split_forms(source)
    if len(forms) < 2 or not all(has_words(f) for f in forms):
        return False
    if not server:
        return True
    if any(CONDITION.match(f) for f in forms):
        return True
    tokens = [frozenset(_SERVER_TOKEN.findall(f)) for f in forms]
    return len(forms) == 2 and bool(tokens[0]) and tokens[0] == tokens[1] and all(" " in f.strip() for f in forms)


def browser_forms(family: str | None, source_forms: int = 2) -> tuple[int, int]:
    """(fewest, most) forms a browser message of this plural family may have."""
    import languages

    names = languages.PLURAL_FAMILIES.get(family or "")
    if not names:
        return source_forms, source_forms
    if len(names) == 1:
        return 1, max(source_forms, 1)      # the first form is always the one shown
    return _REACHED.get(family, len(names)), len(names)


def server_forms(locale: str | None) -> int:
    return _SERVER_COUNT.get(locale or "", 1)


def _conditions(forms: list[str]) -> list[str]:
    return [m.group(0).replace(" ", "") if (m := CONDITION.match(f)) else "" for f in forms]


def plural_reason(source: str, out: str, server: bool, locale: str | None, family: str | None) -> str | None:
    src, got = split_forms(source), split_forms(out)
    if not is_plural(source, server):
        if len(src) == len(got):
            return None
        return ("a bar separates plural forms and the English has one form: write {'|'} for the character"
                if len(got) > len(src) else "a part after a bar is lost")
    if any(not f.strip() for f in got):
        return "a plural form is empty"
    if not server:
        low, high = browser_forms(family, len(src))
        if not low <= len(got) <= high:
            return f"plural forms: {len(got)} given, this language needs {low}"
    else:
        want, have = _conditions(src), _conditions(got)
        need = server_forms(locale) if locale else len(src)
        kept = any(want) and have == want
        plain = not any(have) and len(got) == need and "{0}" not in want
        if not kept and not plain:
            return (f"plural forms: keep {' and '.join(w for w in want if w)} in front of the forms"
                    if any(want) and (any(have) or need == len(src))
                    else f"plural forms: {len(got)} given, this language needs {need}")
    pattern = _SERVER_TOKEN if server else _VUE_TOKEN
    whole, mine = set(pattern.findall(source)), set(pattern.findall(out))
    if whole != mine:
        return "placeholder mismatch"
    if set(pattern.findall(src[-1])) - set(pattern.findall(got[-1])):
        return "the last plural form lost a placeholder"
    return None


# ─── The vue-i18n grammar ─────────────────────────────────────────────────────
_LINK = re.compile(r"@(?:\.[A-Za-z_][\w$]*)?:(?:[^\s{}@|():.]|\{[A-Za-z_][\w$-]*\})")


def compile_reason(text: str) -> str | None:
    """
    The reason vue-i18n cannot compile a text, or None. A reading of the
    tokenizer of @intlify/message-compiler; tests/js/i18nPlanRun.test.mjs
    holds it against the real compiler over the catalogues and broken texts.
    """
    i, n, items = 0, len(text), 0
    plural = False
    while i < n:
        ch = text[i]
        if ch == "\\" and i + 1 < n and text[i + 1] in "{}@|\\":
            i += 2
            items += 1
        elif ch == "}":
            return "vue-i18n cannot read it: a closing brace with no opening brace"
        elif ch == "{":
            end = _placeholder(text, i)
            if end is None:
                return "vue-i18n cannot read it: a brace that is not a {placeholder}"
            i = end
            items += 1
        elif ch == "@":
            m = _LINK.match(text, i)
            if not m:
                return "vue-i18n cannot read it: write {'@'} for the character @"
            i = m.end()
            items += 1
        elif ch == "|":
            if not items:
                return "vue-i18n cannot read it: a plural form is empty"
            plural, items = True, 0
            i += 1
            while i < n and text[i] in " \n":
                i += 1
        else:
            # Blanks in front of a bar belong to the bar, not to the form.
            j = i
            while j < n and text[j] in " \n":
                j += 1
            if j > i and j < n and text[j] == "|":
                i = j
                continue
            items += 1
            i += 1
    if plural and not items:
        return "vue-i18n cannot read it: a plural form is empty"
    return None


def _placeholder(text: str, i: int) -> int | None:
    """The end of the {placeholder} that opens at i, or None when it does not read."""
    n = len(text)
    i += 1

    def blanks(at: int) -> int:
        while at < n and text[at] in " \n":
            at += 1
        return at

    i = blanks(i)
    if i >= n:
        return None
    if text[i] == "'":
        i += 1
        while i < n and text[i] not in "'\n":
            if text[i] == "\\":
                m = re.compile(r"\\(?:[\\']|u[0-9a-fA-F]{4}|U[0-9a-fA-F]{6})").match(text, i)
                if not m:
                    return None
                i = m.end()
            else:
                i += 1
        if i >= n or text[i] != "'":
            return None
        i += 1
    else:
        m = re.compile(r"[A-Za-z_][A-Za-z0-9_$-]*|-?[0-9]+").match(text, i)
        if not m:
            return None
        i = m.end()
    i = blanks(i)
    return i + 1 if i < n and text[i] == "}" else None


_BRACES = re.compile(r"\{\s*(?:'(?:[^'\\\n]|\\.)*'|[^{}'\n]*?)\s*\}")


def grammar_items(text: str) -> set[str]:
    """What vue-i18n resolves in a text: each {..} and each @:link. The written-out
    signs of ESCAPED are not here; qa() counts them."""
    bare = ESCAPED.sub(" ", re.sub(r"\\[{}@|\\]", " ", text))
    found = {re.sub(r"^\{\s*|\s*\}$", "", m) for m in _BRACES.findall(bare)}
    return {"{" + x + "}" for x in found} | {m.group(0) for m in _LINK.finditer(_BRACES.sub(" ", bare))}


def added_reason(source: str, out: str) -> str | None:
    """
    A {brace} or @:link the English does not have. Each one compiles, and each
    one can harm a page: an unknown name shows as nothing, {'<'} writes a sign
    the tag check does not see, and a link to its own key never ends.
    """
    extra = grammar_items(out) - grammar_items(source)
    return f"the English does not have {sorted(extra)[0][:40]}" if extra else None


# ─── HTML tags and markers ────────────────────────────────────────────────────
_TAG = re.compile(r"<(/?)([A-Za-z][\w-]*)((?:\s[^<>]*)?/?)>")
# A sign that opens markup in a browser, also where _TAG does not read it:
# "<svg/onload=..>" and "<img src=x" with no end are tags to a browser.
_OPENER = re.compile(r"<(?=[A-Za-z/!?])")
MARKER = re.compile(r"[\[［【]\s*(\d+)\s*[\]］】]")


def tags(text: str) -> list[tuple[str, str]]:
    """Each tag as (name, attributes), in one spelling of quotes and blanks."""
    return [(f"{m.group(1)}{m.group(2).lower()}", re.sub(r"\s+", " ", m.group(3)).strip())
            for m in _TAG.finditer(html.unescape(text))]


def html_reason(source: str, out: str) -> str | None:
    want, have = tags(source), tags(out)
    if sorted(want) != sorted(have):
        return "HTML tags lost or changed"
    if len(_OPENER.findall(_TAG.sub(" ", out))) > len(_OPENER.findall(_TAG.sub(" ", source))):
        return "a < that opens a broken HTML tag"

    def nests(seq) -> bool:
        stack = []
        for name, attrs in seq:
            if not name.startswith("/"):
                if not attrs.endswith("/"):
                    stack.append(name)
            elif not stack or stack.pop() != name[1:]:
                return False
        return not stack

    if nests(want) and not nests(have):
        return "HTML tags do not close in order"
    return None


def forms_html_reason(source: str, out: str, server: bool) -> str | None:
    """html_reason for each plural form on its own: a language has another count
    of forms, so tags are never counted over the whole text."""
    if not is_plural(source, server):
        return html_reason(source, out)
    wanted = split_forms(source)
    for form in split_forms(out):
        reasons = [html_reason(w, form) for w in wanted]
        if all(reasons):
            return reasons[-1]
    return None


def marker_reason(source: str, out: str) -> str | None:
    if len(MARKER.findall(out)) > len(MARKER.findall(source)):
        return "a marker like [0] was not put back"
    if "�" in out and "�" not in source:
        return "a broken character"
    return None


# Characters no text of a page needs. A line break and a tab are not here.
_CONTROL = re.compile("[\x00-\x08\x0b-\x1f\x7f-\x9f\u2028\u2029\u202d\u202e\ufff9-\ufffb\U000e0000-\U000e007f]")
_BIDI = {"\u202a": "\u202c", "\u202b": "\u202c", "\u2066": "\u2069", "\u2067": "\u2069", "\u2068": "\u2069"}


def control_reason(source: str, out: str) -> str | None:
    """An invisible character that harms the text beside it. A direction mark
    (LRM, RLM) and an isolate that closes are ordinary in right-to-left text."""
    extra = set(_CONTROL.findall(out)) - set(source)
    if extra:
        return f"a control character (U+{ord(sorted(extra)[0]):04X})"
    stack = []
    for ch in out:
        if ch in _BIDI:
            stack.append(_BIDI[ch])
        elif ch in _BIDI.values() and (not stack or stack.pop() != ch):
            return "a direction sign with no start"
    return "a direction sign that does not close" if stack else None


# ─── Buttons ──────────────────────────────────────────────────────────────────
# Characters a button text may always have. Above it, four times the English is
# refused; far less than that is a note for a look on a phone.
BUTTON_ABSURD = 40


def width(text: str) -> int:
    """Characters as a reader sees them: wide scripts count twice."""
    s = unicodedata.normalize("NFC", text)
    return sum(2 if unicodedata.east_asian_width(c) in "WF" else 1 for c in s if not unicodedata.combining(c))


def _button_size(source: str, out: str) -> tuple[int, int]:
    longest = lambda t: max(width(_VUE_TOKEN.sub("", f).strip()) for f in split_forms(t))  # noqa: E731
    return longest(source), longest(out)


def refuse(source: str, out: str, *, server: bool, locale: str | None, family: str | None,
           place, word_list: bool = False) -> str | None:
    """The refusals of this file for one text, or None. The caller has checked
    that the text is there; the token and length rails are in qa()."""
    reason = marker_reason(source, out) or control_reason(source, out)
    if not reason and not server and compile_reason(source) is None:
        reason = compile_reason(out) or added_reason(source, out)
    if reason or word_list:
        return reason
    reason = plural_reason(source, out, server, locale, family) or forms_html_reason(source, out, server)
    if reason:
        return reason
    # The place comes from a read of every page, so it is asked for only when the
    # length could matter.
    if width(out) > BUTTON_ABSURD and (place() if callable(place) else place) == "button":
        src, got = _button_size(source, out)
        if got > max(BUTTON_ABSURD, src * 4):
            return f"far too long for a button ({got} characters, the English has {src})"
    return None


# ─── Notes: a person reads them, nothing is refused ───────────────────────────
_STOP = {"the", "and", "with", "your", "you", "this", "that", "which", "from", "for", "not", "was", "will", "have"}


def _fold(s: str) -> str:
    return "".join(c for c in unicodedata.normalize("NFD", s) if not unicodedata.combining(c)).casefold()


def _uses(rendering: str, folded_out: str) -> bool:
    """The rendering is there, with room for case endings and plurals."""
    words = [w for w in re.split(r"[\s-]+", _fold(rendering)) if w]
    return all((w if len(w) < 4 else w[:max(3, len(w) - 3)]) in folded_out for w in words)


def notes(source: str, out: str, *, glossary: dict[str, str], place: str | None = None,
          word_list: bool = False) -> list[tuple[str, str]]:
    """(kind, detail) for each thing a person should look at. Kinds:
    english, glossary, button."""
    if word_list:
        return []
    found: list[tuple[str, str]] = []
    bare = MARKER.sub(" ", _SERVER_TOKEN.sub(" ", _VUE_TOKEN.sub(" ", ESCAPED.sub(" ", source))))
    bare = re.sub(r"Art\.\s*[IVXLC]+|\S*[^\W\d_][._/:@-]\S+|<[^<>]*>", " ", html.unescape(bare))
    kept_english = {t.casefold() for t, r in glossary.items() if t == r}
    words = [w for w in re.findall(r"[A-Za-z]{3,}", bare) if not w.isupper() and w.casefold() not in kept_english]
    if words and out.strip().casefold() == source.strip().casefold():
        found.append(("english", "the same as the English"))
    else:
        left = _STOP & {w.lower() for w in re.findall(r"[A-Za-z]+", out)}
        if len(left) >= 3:
            found.append(("english", "English words are left: " + ", ".join(sorted(left))))
    folded = _fold(out)
    for term, rendering in glossary.items():
        if re.search(rf"\b{re.escape(term)}(?:s|es)?\b", source, re.I) and not _uses(rendering, folded):
            found.append(("glossary", f"{term} -> {rendering}"))
    if place == "button":
        src, got = _button_size(source, out)
        if got > 14 and got > max(src + 8, src * 1.6):
            found.append(("button", f"{got} characters, the English has {src}"))
    return found


# ─── The place of a text ──────────────────────────────────────────────────────
_ANY_TAG = re.compile(r"<(/?)([A-Za-z][\w.-]*)((?:\"[^\"]*\"|'[^']*'|[^<>\"'])*)>|<!--.*?-->", re.S)
_ATTR = re.compile(r"([:@#\w.-]+)\s*=\s*(\"[^\"]*\"|'[^']*')", re.S)
_WORD = re.compile(r"['\"`]([A-Za-z_][\w.-]*)['\"`]")
_PREFIX = re.compile(r"['\"`]([a-z_][\w-]*\.(?:[\w-]+\.)*)(?:['\"`]\s*\+|\$\{)")
_VOID = {"input", "br", "hr", "img", "source", "track", "col", "area", "wbr"}
_ATTR_PLACE = {"placeholder": "placeholder", "aria-label": "read aloud", "alt": "read aloud", "title": "tooltip"}
_RANK = ["button", "column", "option", "heading", "label", "link", "placeholder", "tooltip", "read aloud"]


def _tag_place(name: str, attrs: str) -> str | None:
    low = name.lower()
    if "button" in low or "btn" in low or re.search(r"class=[\"'][^\"']*\bbtn\b", attrs) or 'role="button"' in attrs:
        return "button"
    if re.fullmatch(r"h[1-6]", low):
        return "heading"
    return {"a": "link", "link": "link", "label": "label", "legend": "label", "th": "column",
            "option": "option", "summary": "heading"}.get(low)


def places(js_dir: Path, keys: set[str]) -> dict[str, str]:
    """
    full key ("<namespace>.<key>", or the dotted root key) -> its place, for
    each key a .vue template names. A key that stands in more than one place
    gets the narrowest one. A key no template names is absent: no guess.
    """
    found: dict[str, str] = {}

    def put(key: str, place: str | None) -> None:
        if place and (key not in found or _RANK.index(place) < _RANK.index(found[key])):
            found[key] = place

    if not js_dir.exists():
        return found
    for path in sorted(js_dir.rglob("*.vue")):
        source = path.read_text(encoding="utf-8")
        a, b = source.find("<template"), source.rfind("</template>")
        if a < 0 or b < a:
            continue
        prefixes = {p for p in _PREFIX.findall(source)}

        def named(snippet: str) -> list[str]:
            out = []
            for word in _WORD.findall(snippet):
                out += [k for k in (word, *(p + word for p in prefixes)) if k in keys]
            return out

        stack: list[tuple[str, str | None]] = []
        at = a
        for m in _ANY_TAG.finditer(source, a, b):
            for key in named(source[at:m.start()]):
                put(key, next((p for _, p in reversed(stack[-3:]) if p), None))
            at = m.end()
            if not m.group(2):
                continue
            name, attrs = m.group(2), m.group(3) or ""
            if m.group(1):
                while stack and stack.pop()[0] != name:
                    pass
                continue
            place = _tag_place(name, attrs)
            for attr, value in _ATTR.findall(attrs):
                bare = attr.lstrip(":").removeprefix("v-bind:")
                if bare in _ATTR_PLACE or bare in ("label", "text"):
                    for key in named(value[1:-1]):
                        put(key, _ATTR_PLACE.get(bare) or (place if place == "button" else "label"))
            if not attrs.rstrip().endswith("/") and name.lower() not in _VOID:
                stack.append((name, place))
    return found

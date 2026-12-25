"""The letters of spoken words in every script: the same rule as SpokenScript on the node.

No word of a language stands here. letters() gives one written form for each letter and the digits
0 to 9. tokens() counts words, also in a script that writes no space between two words. Speech to
text writes the digits, the signs and the spaces of the language it hears, and the word lists of the
node match only when both sides are read the same way (work row W-1110)."""
import re
import unicodedata

# Letters of a script that writes no space between two words: Han, kana, Thai, Lao, Khmer and Myanmar.
# The same scripts as SpokenLexicon::NO_SPACE.
UNSPACED = (r"\u3005-\u3007\u3031-\u3035\u303b\u303c\u3040-\u30ff\u31f0-\u31ff\u3400-\u4dbf\u4e00-\u9fff\uf900-\ufaff\U00020000-\U000323af"
            r"\u0e01-\u0e3a\u0e40-\u0e4e\u0e81-\u0ece\u0edc-\u0edf\u1780-\u17d3\u17d7\u17dc\u1000-\u103f\u1050-\u108f")
_ONE = re.compile(r"[%s]" % UNSPACED)
_ARABIC = r"\u0600-\u06ff\u0750-\u077f\u08a0-\u08ff"
_WIDE = re.compile(r"[\uff01-\uffee\ufb50-\ufdff\ufe70-\ufefc]+")
_JOINER = re.compile(r"(?<=[%s])\u200c(?=[%s])" % (_ARABIC, _ARABIC))
# Signs that are no letter, and the vowel signs of Arabic and Hebrew, which are written only at times.
_SIGNS = re.compile(r"[\u00ad\u200b-\u200f\u202a-\u202e\u2060-\u2069\ufeff\u0640\u064b-\u0652\u0670\u0591-\u05bd\u05bf\u05c1\u05c2\u05c4\u05c5\u05c7]")


def letters(text):
    """The text with one written form for each letter and digit. Latin words in their usual form are not changed."""
    t = unicodedata.normalize("NFC", text or "")
    t = _WIDE.sub(lambda m: unicodedata.normalize("NFKC", m.group(0)), t)
    t = _SIGNS.sub("", _JOINER.sub(" ", t))
    return "".join(str(unicodedata.decimal(ch)) if ch > "\x7f" and unicodedata.category(ch) == "Nd" else ch for ch in t)


def unspaced(text):
    """True when the text holds a letter of a script that writes no space between two words."""
    return bool(_ONE.search(text or ""))


def latin(text):
    """True when every letter of the text is of the Latin script (or it holds no letter)."""
    return all("LATIN" in unicodedata.name(ch, "LATIN") for ch in (text or "") if ch > "\x7f" and unicodedata.category(ch)[0] == "L")


def tokens(plain):
    """The words of plain text. In a script with no spaces each letter counts as one word."""
    out = []
    for word in (plain or "").split():
        if not unspaced(word):
            out.append(word)
            continue
        run = ""
        for ch in word:
            if unicodedata.category(ch)[0] == "M" and not run and out:
                out[-1] += ch
            elif _ONE.match(ch):
                out.extend([run, ch] if run else [ch])
                run = ""
            else:
                run += ch
        if run:
            out.append(run)
    return out


def word_starts(text):
    """The places in a text where a word may begin: after a space, and beside each letter of a script with no spaces."""
    text = text or ""
    return [i for i, ch in enumerate(text) if not ch.isspace() and unicodedata.category(ch)[0] != "M"
            and (i == 0 or text[i - 1].isspace() or _ONE.match(ch) or _ONE.match(text[i - 1]))]

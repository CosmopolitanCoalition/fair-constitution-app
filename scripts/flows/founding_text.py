#!/usr/bin/env python3
"""Writes resources/flows/founding/text.txt: the words of each article and section of the founding text.

Work row W-0965. The words are COPIED from docs/Fair_Constitution_Labeled.docx, paragraph by paragraph. This
script changes no word: it only puts a key line before each article or section and a heading line before each
clause. A change of the words of the founding text is the operator's alone, and it is made in the document,
never in the text file. Run this script again after the document changes:

    python3 scripts/flows/founding_text.py            writes the file
    python3 scripts/flows/founding_text.py --check    fails when the file is not in step with the document

File format (UTF-8, one paragraph a line):
    @ II.2            the key of an article (I) or of a section (II.2), as resources/flows/founding/articles.json names it
    # <heading>       the heading of one clause
    <words>           the words of the clause, one line for each paragraph of the document
Lines that start with ";" are notes. tests/Feature/Flows/FlowCitationsTest.php compares the file with the document.
"""
import re
import sys
from pathlib import Path

import docx

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / 'docs' / 'Fair_Constitution_Labeled.docx'
TARGET = ROOT / 'resources' / 'flows' / 'founding' / 'text.txt'

HEAD = [
    '; The words of the founding text (A Fair Constitution), by article and section.',
    '; Copied from docs/Fair_Constitution_Labeled.docx by scripts/flows/founding_text.py. No word is changed here.',
    '; The founding text is advisory. The rules of the app and the laws in force are the ones in force.',
    '; A change of these words is made in the document, by the operator alone. Then the script is run again.',
]


def build() -> str:
    out = list(HEAD)
    article = None
    for p in docx.Document(str(SOURCE)).paragraphs:
        text = ' '.join(p.text.split())
        if text == '':
            continue
        style = p.style.name
        if style == 'Heading 1':
            m = re.search(r'Article ([IVX]+)$', text)
            article = m.group(1) if m else None
            if article:
                out += ['', '@ ' + article]
            continue
        if article is None:
            continue  # the title and the preamble are outside the articles
        if style == 'Heading 2':
            m = re.match(r'Article ([IVX]+) \S+ Section (\d+) ', text)
            if not m:
                raise SystemExit('A section heading has another form: ' + text)
            out += ['', '@ %s.%s' % (m.group(1), m.group(2))]
        elif style == 'Heading 3':
            out.append('# ' + text)
        else:
            out.append(text)
    return '\n'.join(out) + '\n'


if __name__ == '__main__':
    made = build()
    if '--check' in sys.argv:
        if not TARGET.exists() or TARGET.read_text(encoding='utf-8') != made:
            raise SystemExit('resources/flows/founding/text.txt is not in step. Run: python3 scripts/flows/founding_text.py')
        print('in step')
    else:
        TARGET.write_text(made, encoding='utf-8', newline='\n')
        print('written', TARGET, len(made))

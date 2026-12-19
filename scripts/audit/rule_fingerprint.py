#!/usr/bin/env python3
"""The rule-code mark (constitutional_version) of this checkout, without PHP.

It repeats ConstitutionalVersionService::derive(): the files of HARDENED_SURFACE (a folder gives
its *.php files), as forward-slash paths in byte order, each hashed as path, newline, the content
with CRLF as LF, and a zero byte. The mark is "cv1." and the first 32 hex digits of the SHA-256.

Use it after a merge that changed a file of the surface: the current fingerprint constant in
app/Services/ConstitutionalVersionService.php must equal the printed value
(tests/Constitutional/ElectionVersionCompatibilityTest.php holds it to that).

    python scripts/audit/rule_fingerprint.py            prints the mark and the files
    python scripts/audit/rule_fingerprint.py --check    exit 1 when no FINGERPRINT_ constant holds the mark
"""
import hashlib
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SERVICE = 'app/Services/ConstitutionalVersionService.php'


def surface():
    src = open(os.path.join(ROOT, SERVICE), encoding='utf-8').read()
    block = re.search(r'HARDENED_SURFACE = \[(.*?)\];', src, re.S).group(1)
    files = set()
    for entry in re.findall(r"'([^']+)'", block):
        full = os.path.join(ROOT, entry)
        if os.path.isdir(full):
            for base, _dirs, names in os.walk(full):
                for name in names:
                    if name.endswith('.php'):
                        files.add(os.path.relpath(os.path.join(base, name), ROOT).replace(os.sep, '/'))
        elif os.path.isfile(full):
            files.add(entry.replace('\\', '/'))
    return sorted(files, key=lambda f: f.encode('utf-8')), src


def mark(files, change=lambda rel, body: body):
    h = hashlib.sha256()
    for rel in files:
        body = open(os.path.join(ROOT, rel), 'rb').read().replace(b'\r\n', b'\n')
        body = change(rel, body)
        if body is None:
            continue
        h.update(rel.encode('utf-8') + b'\n' + body + b'\0')
    return 'cv1.' + h.hexdigest()[:32]


def main():
    files, src = surface()
    value = mark(files)
    print(value)
    for rel in files:
        print('  ' + rel)
    if '--check' in sys.argv:
        recorded = re.findall(r"FINGERPRINT_[A-Z0-9_]+ = '(cv1\.[0-9a-f]{32})'", src)
        if value not in recorded:
            print('NOT RECORDED: no FINGERPRINT_ constant holds this mark.', file=sys.stderr)
            return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())

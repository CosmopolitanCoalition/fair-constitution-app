#!/usr/bin/env python3
"""
Writes the text of an agreement as a PDF, in every language of the app (row W-1115).

App\\Services\\Signing\\Paper\\FullPaper starts it and gives it one JSON object on the standard input:

    {"title": "...", "lang": "hi", "blocks": [{"text": "...", "style": "body", "gap": 0}, {"style": "page"}]}

The PDF comes on the standard output. Pango shapes the letters, picks a Noto font for each script, and
starts each line at the side its language starts. The packages come with the image of the app:
python3-gi, python3-gi-cairo, gir1.2-pango-1.0 and the Noto fonts (docker/php/Dockerfile).

Exit codes: 0 written, 3 a letter of the text has no font here, 4 the packages are not here.
Nothing is read from the network, and no part of the text is run or read as a command.
"""
import io
import json
import sys

try:
    import cairo
    import gi
    gi.require_version('Pango', '1.0')
    gi.require_version('PangoCairo', '1.0')
    from gi.repository import Pango, PangoCairo
except (ImportError, ValueError):
    sys.exit(4)

W, H = 595.0, 842.0            # A4 in points
SIDE, TOP, FOOT = 54.0, 54.0, 64.0
# style: size, bold, the part it is for a screen reader
STYLES = {'title': (18, True, 'H1'), 'heading': (13, True, 'H2'), 'fact': (9, False, 'P'), 'body': (11, False, 'P'), 'mark': (6, False, 'P')}


def main():
    job = json.load(io.TextIOWrapper(sys.stdin.buffer, encoding='utf-8'))
    pages = [[]]               # each page: (part, block number, layout line, x, baseline)
    out = io.BytesIO()
    surface = cairo.PDFSurface(out, W, H)
    surface.set_metadata(cairo.PDFMetadata.TITLE, job['title'])
    surface.set_metadata(cairo.PDFMetadata.CREATOR, 'Statecraft')
    ctx = cairo.Context(surface)
    pango = PangoCairo.create_context(ctx)
    pango.set_language(Pango.Language.from_string(job.get('lang') or 'en'))
    y = TOP
    kept = []                  # a line lives as long as its layout
    for number, block in enumerate(job['blocks']):
        if block['style'] == 'page':
            pages.append([])
            y = TOP
            continue
        size, bold, part = STYLES[block['style']]
        layout = Pango.Layout.new(pango)
        font = Pango.FontDescription.from_string('Noto Sans')
        font.set_size(int(size * Pango.SCALE))
        font.set_weight(Pango.Weight.BOLD if bold else Pango.Weight.NORMAL)
        layout.set_font_description(font)
        layout.set_width(int((W - 2 * SIDE) * Pango.SCALE))
        layout.set_wrap(Pango.WrapMode.WORD_CHAR)
        layout.set_auto_dir(True)
        layout.set_line_spacing(1.15)
        layout.set_text(block['text'], -1)
        if layout.get_unknown_glyphs_count() > 0:
            sys.exit(3)
        kept.append(layout)
        it = layout.get_iter()
        while True:
            _, box = it.get_line_extents()
            height = box.height / Pango.SCALE
            if y + height > H - FOOT and pages[-1]:
                pages.append([])
                y = TOP
            base = it.get_baseline() / Pango.SCALE - box.y / Pango.SCALE
            pages[-1].append((part, number, it.get_line_readonly(), SIDE + box.x / Pango.SCALE, y + base))
            y += height
            if not it.next_line():
                break
        y += float(block.get('gap') or 0)
    for i, page in enumerate(pages):
        open_block = None
        for part, number, line, x, base in page:
            if number != open_block:
                if open_block is not None:
                    ctx.tag_end(open_part)
                ctx.tag_begin(part, '')
                open_block, open_part = number, part
            ctx.move_to(x, base)
            PangoCairo.show_layout_line(ctx, line)
        if open_block is not None:
            ctx.tag_end(open_part)
        foot = Pango.Layout.new(pango)
        foot.set_font_description(Pango.FontDescription.from_string('Noto Sans 9'))
        foot.set_text('%d / %d' % (i + 1, len(pages)), -1)
        ctx.move_to((W - foot.get_pixel_size()[0]) / 2, H - 44)
        PangoCairo.show_layout(ctx, foot)
        ctx.show_page()
    surface.finish()
    sys.stdout.buffer.write(out.getvalue())


if __name__ == '__main__':
    main()

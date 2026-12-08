#!/usr/bin/env python3
"""
Build the PDF export assets (development only; not shipped in the zip).

    pip install fonttools
    python3 bin/build-pdf-assets.py <dir with ProximaNova-*.otf> <condensed-mark.svg>

Writes pdf-assets/font-<weight>.php for each weight and pdf-assets/logo.php.
Each font file returns metrics, a Unicode -> glyph map, glyph widths,
kerning pairs and the TrueType program (converted from the OTF and cut
down to Latin text). They are PHP so the web server runs them (and
returns nothing) instead of serving the font to anyone who asks.
"""
import base64
import io
import os
import re
import sys

from fontTools.pens.cu2quPen import Cu2QuPen
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.subset import Options, Subsetter
from fontTools.ttLib import TTFont, newTable

WEIGHTS = {
    'light': 'ProximaNova-Light.otf',
    'regular': 'ProximaNova-Regular.otf',
    'bold': 'ProximaNova-Bold.otf',
    'extrabold': 'ProximaNova-Extrabold.otf',
}

# Basic Latin, Latin-1, Latin Extended-A, punctuation, currency, symbols we use.
UNICODES = (
    list(range(0x20, 0x7F))
    + list(range(0xA0, 0x180))
    + list(range(0x2010, 0x2028))
    + list(range(0x2030, 0x203B))
    + [0x20AC, 0x2122, 0x2190, 0x2192, 0x2713, 0x25A0, 0x25CF]
)


def to_ttf(font):
    """CFF outlines -> quadratic TrueType outlines (fontTools otf2ttf recipe)."""
    order = font.getGlyphOrder()
    glyphset = font.getGlyphSet()
    glyf = newTable('glyf')
    glyf.glyphOrder = order
    glyf.glyphs = {}
    for name in order:
        tt_pen = TTGlyphPen(glyphset)
        glyphset[name].draw(Cu2QuPen(tt_pen, 1.0, reverse_direction=True))
        glyf.glyphs[name] = tt_pen.glyph()
    font['loca'] = newTable('loca')
    font['glyf'] = glyf
    del font['CFF ']
    if 'VORG' in font:
        del font['VORG']
    glyf.compile(font)
    hmtx = font['hmtx']
    for name, g in glyf.glyphs.items():
        adv, _ = hmtx.metrics[name]
        hmtx.metrics[name] = (adv, getattr(g, 'xMin', 0) if g.numberOfContours else 0)
    maxp = newTable('maxp')
    maxp.tableVersion = 0x00010000
    for k in ('maxZones',):
        setattr(maxp, k, 1)
    for k in ('maxTwilightPoints', 'maxStorage', 'maxFunctionDefs', 'maxInstructionDefs',
              'maxStackElements', 'maxSizeOfInstructions', 'maxComponentElements'):
        setattr(maxp, k, 0)
    font['maxp'] = maxp
    post = font['post']
    post.formatType = 2.0
    post.extraNames = []
    post.mapping = {}
    post.glyphOrder = order
    font.sfntVersion = '\x00\x01\x00\x00'


def kern_pairs(font):
    """Flatten GPOS pair kerning (formats 1 + 2) to {(left, right): xAdvance}."""
    pairs = {}
    if 'GPOS' not in font:
        return pairs
    order = font.getGlyphOrder()
    for lookup in font['GPOS'].table.LookupList.Lookup:
        subtables = lookup.SubTable
        if lookup.LookupType == 9:
            subtables = [s.ExtSubTable for s in subtables]
        for st in subtables:
            if getattr(st, 'LookupType', 2) != 2 and lookup.LookupType != 9:
                continue
            if not hasattr(st, 'Format') or not hasattr(st, 'Coverage'):
                continue
            covered = st.Coverage.glyphs
            if st.Format == 1:
                for i, left in enumerate(covered):
                    for pvr in st.PairSet[i].PairValueRecord:
                        v = getattr(pvr.Value1, 'XAdvance', 0) if pvr.Value1 else 0
                        if v and (left, pvr.SecondGlyph) not in pairs:
                            pairs[(left, pvr.SecondGlyph)] = v
            elif st.Format == 2:
                c1 = st.ClassDef1.classDefs
                c2 = st.ClassDef2.classDefs
                by_class2 = {}
                for g in order:
                    by_class2.setdefault(c2.get(g, 0), []).append(g)
                for left in covered:
                    rec = st.Class1Record[c1.get(left, 0)]
                    for k, c2rec in enumerate(rec.Class2Record):
                        v = getattr(c2rec.Value1, 'XAdvance', 0) if c2rec.Value1 else 0
                        if not v:
                            continue
                        for right in by_class2.get(k, []):
                            if (left, right) not in pairs:
                                pairs[(left, right)] = v
    return pairs


def php_str(s):
    return "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"


def build_font(path, out):
    font = TTFont(path)
    opts = Options()
    opts.layout_features = ['kern']
    opts.name_IDs = ['*']
    opts.notdef_outline = True
    opts.recalc_bounds = True
    sub = Subsetter(opts)
    sub.populate(unicodes=UNICODES)
    sub.subset(font)
    kerns = kern_pairs(font)
    to_ttf(font)
    for t in ('GPOS', 'GSUB', 'GDEF'):
        if t in font:
            del font[t]
    buf = io.BytesIO()
    font.save(buf)
    data = buf.getvalue()
    font = TTFont(io.BytesIO(data))

    order = font.getGlyphOrder()
    gid = {name: i for i, name in enumerate(order)}
    cmap = font.getBestCmap()
    upm = font['head'].unitsPerEm
    scale = 1000.0 / upm
    hmtx = font['hmtx']
    os2 = font['OS/2']
    head = font['head']
    widths = [int(round(hmtx[n][0] * scale)) for n in order]
    uni = {u: gid[n] for u, n in sorted(cmap.items())}
    used = set(uni.values())
    kern = {}
    for (l, r), v in kerns.items():
        if l in gid and r in gid and gid[l] in used and gid[r] in used:
            v = int(round(v * scale))
            if abs(v) >= 4:
                kern[(gid[l], gid[r])] = v
    ps_name = font['name'].getDebugName(6) or os.path.splitext(os.path.basename(path))[0]

    lines = ['<?php', '// Generated by bin/build-pdf-assets.py. Do not edit.', "defined( 'ABSPATH' ) || exit;", 'return array(']
    lines.append("\t'name' => %s," % php_str(ps_name))
    lines.append("\t'ascent' => %d," % round(os2.sTypoAscender * scale))
    lines.append("\t'descent' => %d," % round(os2.sTypoDescender * scale))
    lines.append("\t'cap' => %d," % round(getattr(os2, 'sCapHeight', 700) * scale))
    lines.append("\t'bbox' => array(%d, %d, %d, %d)," % tuple(round(v * scale) for v in (head.xMin, head.yMin, head.xMax, head.yMax)))
    lines.append("\t'cmap' => array(" + ','.join('%d=>%d' % kv for kv in uni.items()) + '),')
    lines.append("\t'w' => array(" + ','.join(str(w) for w in widths) + '),')
    lines.append("\t'kern' => array(" + ','.join('%d=>%d' % ((l << 16) | r, v) for (l, r), v in sorted(kern.items())) + '),')
    lines.append("\t'ttf' => '" + base64.b64encode(data).decode('ascii') + "',")
    lines.append(');')
    with open(out, 'w') as fh:
        fh.write('\n'.join(lines) + '\n')
    print('%s: %d glyphs, %d kern pairs, %d KB' % (out, len(order), len(kern), len(data) // 1024))


def svg_paths(svg):
    """SVG path data -> PDF path operators in SVG units (y down)."""
    vb = [float(v) for v in re.search(r'viewBox="([^"]+)"', svg).group(1).replace(',', ' ').split()]
    ops = []
    for d in re.findall(r'<path[^>]*\sd="([^"]+)"', svg):
        tokens = re.findall(r'[A-Za-z]|-?(?:\d+\.?\d*|\.\d+)(?:e-?\d+)?', d)
        i = 0
        cmd = None
        x = y = sx = sy = 0.0
        lcx = lcy = None  # Last cubic control point, for S/s.

        def num():
            nonlocal i
            v = float(tokens[i])
            i += 1
            return v

        while i < len(tokens):
            if re.match('[A-Za-z]', tokens[i]):
                cmd = tokens[i]
                i += 1
                if cmd in 'Zz':
                    ops.append('h')
                    x, y = sx, sy
                    lcx = None
                    continue
            rel = cmd.islower()
            c = cmd.upper()
            if c == 'M':
                nx, ny = num(), num()
                x, y = (x + nx, y + ny) if rel else (nx, ny)
                sx, sy = x, y
                ops.append('%.2f %.2f m' % (x, y))
                cmd = 'l' if rel else 'L'
                lcx = None
            elif c == 'L':
                nx, ny = num(), num()
                x, y = (x + nx, y + ny) if rel else (nx, ny)
                ops.append('%.2f %.2f l' % (x, y))
                lcx = None
            elif c == 'H':
                nx = num()
                x = x + nx if rel else nx
                ops.append('%.2f %.2f l' % (x, y))
                lcx = None
            elif c == 'V':
                ny = num()
                y = y + ny if rel else ny
                ops.append('%.2f %.2f l' % (x, y))
                lcx = None
            elif c == 'C':
                p = [num() for _ in range(6)]
                if rel:
                    p = [p[0] + x, p[1] + y, p[2] + x, p[3] + y, p[4] + x, p[5] + y]
                ops.append('%.2f %.2f %.2f %.2f %.2f %.2f c' % tuple(p))
                lcx, lcy = p[2], p[3]
                x, y = p[4], p[5]
            elif c == 'S':
                p = [num() for _ in range(4)]
                if rel:
                    p = [p[0] + x, p[1] + y, p[2] + x, p[3] + y]
                c1x, c1y = (2 * x - lcx, 2 * y - lcy) if lcx is not None else (x, y)
                ops.append('%.2f %.2f %.2f %.2f %.2f %.2f c' % (c1x, c1y, p[0], p[1], p[2], p[3]))
                lcx, lcy = p[0], p[1]
                x, y = p[2], p[3]
            else:
                raise SystemExit('Unsupported SVG path command: ' + cmd)
    return vb, ' '.join(ops)


def main():
    if len(sys.argv) < 3:
        raise SystemExit(__doc__)
    src, svg = sys.argv[1], sys.argv[2]
    out_dir = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'pdf-assets')
    os.makedirs(out_dir, exist_ok=True)
    for weight, name in WEIGHTS.items():
        build_font(os.path.join(src, name), os.path.join(out_dir, 'font-%s.php' % weight))
    vb, ops = svg_paths(open(svg).read())
    with open(os.path.join(out_dir, 'logo.php'), 'w') as fh:
        fh.write('<?php\n// Generated by bin/build-pdf-assets.py from the BLKRM condensed mark. Do not edit.\n'
                 "defined( 'ABSPATH' ) || exit;\n"
                 "return array( 'w' => %.2f, 'h' => %.2f, 'ops' => '%s' );\n" % (vb[2], vb[3], ops + ' f'))
    print('logo.php: %d bytes of path data' % len(ops))


if __name__ == '__main__':
    main()

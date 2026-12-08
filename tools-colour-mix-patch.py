#!/usr/bin/env python3
"""Order 88090 (2026-12-08): pages of one PDF blended in different colour spaces
(covers sRGB, inside SWOP CMYK, front cover none) printed as different shades.
Adds window.ppsPdfColourMix(bytes) and makes ppsAnalyzePdfRisks report it.
Usage: tools-colour-mix-patch.py SRC_DIR DST_DIR  (one anchored edit pair per file)."""
import sys, os
FN = open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'tools-colour-mix-fn.js')).read()
A1 = 'window.ppsAnalyzePdfRisks = async'
A2 = '  } catch (e3) {}\n  return risks;\n};'
ADD = ('  } catch (e3) {}\n  try { if (doc.getData) { var cmix = await window.ppsPdfColourMix(await doc.getData());'
       ' if (cmix) add("different colour settings on different pages (they may print as different shades \\u2014 export as PDF/X in CMYK)"); } } catch (e4) {}\n  return risks;\n};')
src, dst = sys.argv[1], sys.argv[2]
os.makedirs(dst, exist_ok=True)
for f in sorted(os.listdir(src)):
    if not (f.startswith('calc-') and f.endswith('.html')): continue
    s = open(os.path.join(src, f), encoding='utf-8').read()
    assert 'ppsPdfColourMix' not in s, f + ' already patched'
    for a in (A1, A2): assert s.count(a) == 1, (f, a)
    s = s.replace(A1, FN + A1).replace(A2, ADD)
    assert '</script' not in FN
    open(os.path.join(dst, f), 'w', encoding='utf-8').write(s)
    print('patched', f)

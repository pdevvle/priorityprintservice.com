#!/usr/bin/env python3
"""Coupon book share link (2026-12-08, owner): the link never carried the binding style
(Wraparound Cover), single/double sided, front/back colour, magnetic backer, outfold or
perforation, so opening it fell back to a padded, double-sided book.
Usage: tools-coupon-link-patch.py IN.html OUT.html"""
import sys
s = open(sys.argv[1], encoding='utf-8').read()
assert 'p.get("sides")' not in s, 'already patched'
W_A = 'p.set("state",shipState);p.set("qty",sets[0].qty);'
W_B = ('p.set("bindstyle",bindStyle);p.set("sides",sidesPrinted);p.set("frontcolor",frontColor);'
       'p.set("backcolor",backColor);if(magnetBacker>0)p.set("magnet",magnetBacker);'
       'if(outfold>0)p.set("outfold",outfold);if(perforation>0)p.set("perf",perforation);') + W_A
R_A = 'if(p.has("coverval"))base.coverPaper=p.get("coverval");}catch(e){}return base;'
R_B = ('if(p.has("coverval"))base.coverPaper=p.get("coverval");'
       'if(["openface","wraparound"].includes(p.get("bindstyle")))base.bindStyle=p.get("bindstyle");'
       'if(["double","single"].includes(p.get("sides")))base.sidesPrinted=p.get("sides");'
       'if(!["color","bw"].includes(base.frontColor))delete base.frontColor;'
       'if(!["color","bw"].includes(base.backColor))delete base.backColor;'
       'if(p.has("magnet")&&_float(p.get("magnet"))!=null)base.magnetBacker=_float(p.get("magnet"));'
       'if(p.has("outfold")&&_float(p.get("outfold"))!=null)base.outfold=_float(p.get("outfold"));'
       'if(p.has("perf")&&_float(p.get("perf"))!=null)base.perforation=_float(p.get("perf"));'
       '}catch(e){}return base;')
for a in (W_A, R_A): assert s.count(a) == 1, a
s = s.replace(W_A, W_B).replace(R_A, R_B)
open(sys.argv[2], 'w', encoding='utf-8').write(s)
print('patched', sys.argv[2])

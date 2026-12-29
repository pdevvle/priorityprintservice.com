"""Impose never changes a letter of the customer's text (1.79). It rewrites a page's
drawing text to thicken zero-width lines, to turn a mask into a clip and on merged jobs. It used to
write accented letters and curly quotes back as other letters, and to cut a hidden mark InDesign puts
around special spaces one character short, so some readers dropped the rest of the page's text. Made-up
files, built here; the engine's own steps (text_kept.cjs), read back byte for byte."""
import base64
import json
import shutil
import subprocess
import zlib
from pathlib import Path

import pytest

HERE = Path(__file__).parent
pytestmark = pytest.mark.skipif(not shutil.which("node"), reason="needs node and playwright")

MARK = b"/Span <</ActualText <FEFF00A0>>>BDC\n( ) Tj\nEMC\n"                       # a hex string right before >>
MARKS = MARK + b"/Span<</Lang (en-US)/E (a >> b \\) c)/MCID 0 >>BDC EMC\n"           # ">>" inside words
RAW = b"(Caf\xe9 \x93Ni\xf1o\x94 \x80 \x81\x8d\xff) Tj\n[(\xc4)-20 <E9>(\\)\xdf)] TJ\n"   # letters as plain bytes
INLINE = b"q 9 0 0 9 5 5 cm BI /W 4 /H 2 /BPC 8 /CS /G ID \x00(<\xff%[\x80\x0a EI Q\n"    # an inline picture's bytes
TEXT = b"BT /F1 12 Tf 20 100 Td\n" + RAW + MARKS + RAW + b"ET\n"
HAIR = b"0 w 10 20 m 240 20 l S\n0 0.0 w 1 0 0 1 0 0 cm\n"


def _pdf(content: bytes, form: bytes | None = None, extra: bytes = b"", objs: tuple = ()) -> bytes:
    def stream(d, c):
        return b"<<" + d + b"/Length %d>>\nstream\n" % len(c) + c + b"\nendstream"
    body = [b"<</Type/Catalog/Pages 2 0 R>>", b"<</Type/Pages/Kids[3 0 R]/Count 1>>",
            b"<</Type/Page/Parent 2 0 R/MediaBox[0 0 252 144]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>/XObject<</X1 6 0 R>>"
            + extra + b">>>>", stream(b"", content),
            b"<</Type/Font/Subtype/Type1/BaseFont/Helvetica/Encoding/WinAnsiEncoding>>",
            stream(b"/Type/XObject/Subtype/Form/BBox[0 0 252 144]/Resources<</Font<</F1 5 0 R>>>>", form or b"q Q"), *objs]
    out, at = b"%PDF-1.4\n", []
    for i, b in enumerate(body, 1):
        at.append(len(out))
        out += b"%d 0 obj\n" % i + b + b"\nendobj\n"
    x, n = len(out), len(body) + 1
    out += b"xref\n0 %d\n0000000000 65535 f \n" % n + b"".join(b"%010d 00000 n \n" % a for a in at)
    return out + b"trailer\n<</Size %d/Root 1 0 R>>\nstartxref\n%d\n%%%%EOF" % (n, x)


def _packed(c: bytes) -> bytes:
    z = zlib.compress(c)
    return b"<</Filter/FlateDecode/Length %d>>\nstream\n" % len(z) + z + b"\nendstream"


def _nested() -> bytes:
    """Two compressed drawing streams on the page, and a form drawn inside another form."""
    inner = HAIR + TEXT
    form = (b"<</Type/XObject/Subtype/Form/BBox[0 0 252 144]/Resources<</Font<</F1 5 0 R>>>>/Length %d>>\nstream\n" % len(inner)
            + inner + b"\nendstream")
    pdf = _pdf(b"q Q", TEXT + b"/X2 Do\n", objs=(form, _packed(HAIR + b"BT /F1 12 Tf\n" + RAW), _packed(MARKS + RAW + b"ET /X1 Do\n")))
    return (pdf.replace(b"/Contents 4 0 R", b"/Contents[8 0 R 9 0 R]")
            .replace(b"/Resources<</Font<</F1 5 0 R>>>>", b"/Resources<</Font<</F1 5 0 R>>/XObject<</X2 7 0 R>>>>", 1)
            .replace(b"/XObject<</X1 6 0 R>>", b"/XObject<</X1 6 0 R/X2 7 0 R>>"))


MASK_GS = b"/ExtGState<</GS1<</Type/ExtGState/SMask<</Type/Mask/S/Alpha/G 7 0 R>>>>>>"
MASK_GROUP = (b"<</Type/XObject/Subtype/Form/BBox[0 0 252 144]/Group<</S/Transparency/CS/DeviceGray>>/Length 27>>\n"
              b"stream\n1 g 20 20 100 100 re f     \nendstream")
PALETTE = (b"<</Type/XObject/Subtype/Image/Width 8/Height 1/BitsPerComponent 1/ColorSpace[/Indexed/DeviceRGB 1 < 000000 ffffff >]"
           b"/Length 1>>\nstream\n\xaa\nendstream")
CASES = {
    "hairline": ("load", _pdf(HAIR + TEXT + INLINE + TEXT, HAIR + TEXT)),
    "nested": ("load", _nested()),
    "clip": ("load", _pdf(b"q /GS1 gs\n" + TEXT + b"Q\n" + TEXT, extra=MASK_GS, objs=(MASK_GROUP,))),
    "merge": ("merge", _pdf(b"0 0 0 rg\n" + TEXT + b"1 1 1 rg 0 0 9 9 re f\n", b"0 0 0 rg\n" + TEXT)),
    "palette": ("gray", _pdf(b"q 9 0 0 9 0 0 cm /P1 Do Q\n" , extra=b"", objs=(PALETTE,)).replace(b"/X1 6 0 R", b"/P1 7 0 R")),
}


@pytest.fixture(scope="module")
def out(tmp_path_factory):
    p = tmp_path_factory.mktemp("text") / "cases.json"
    p.write_text(json.dumps([[how, base64.b64encode(pdf).decode()] for how, pdf in CASES.values()]))
    r = subprocess.run(["node", str(HERE / "text_kept.cjs"), str(p)], capture_output=True, text=True, timeout=240)
    assert r.returncode == 0, r.stderr[-3000:]
    got = json.loads(r.stdout.strip().splitlines()[-1])
    return {k: (b"\n".join(base64.b64decode(x) for x in g["page"]), g["forms"]) for k, g in zip(CASES, got)}


def test_a_thickened_hairline_changes_only_its_number(out):
    page, forms = out["hairline"]
    fixed = HAIR.replace(b"0 w 10", b"0.25 w 10").replace(b"0 0.0 w", b"0 0.25 w")
    assert fixed + TEXT + INLINE + TEXT in page, page
    assert fixed + TEXT in base64.b64decode(forms["/X1"])


def test_compressed_streams_and_a_form_inside_a_form(out):
    page, forms = out["nested"]
    fixed = HAIR.replace(b"0 w 10", b"0.25 w 10").replace(b"0 0.0 w", b"0 0.25 w")
    assert page == fixed + b"BT /F1 12 Tf\n" + RAW + b"\n" + MARKS + RAW + b"ET /X1 Do\n", page
    assert base64.b64decode(forms["/X1"]) == TEXT + b"/X2 Do\n"      # no thin line there: not a byte changed
    assert base64.b64decode(forms["/X2"]) == fixed + TEXT


def test_a_mask_made_a_clip_leaves_the_text_as_it_was(out):
    page, _ = out["clip"]
    assert b"/GS1_ppsclip gs" in page and b"/GS1 gs" not in page, page
    assert page.count(TEXT) == 2, page


def test_a_merged_page_keeps_every_letter_and_mark(out):
    page, forms = out["merge"]
    for got in (page, base64.b64decode(forms["/X1"])):
        assert b"0 g" in got and b"0 0 0 rg" not in got, got           # it was rewritten
        assert got.count(RAW.splitlines()[0]) == 2 and got.count(RAW.splitlines()[1]) == 2, got
        assert b"<</ActualText <FEFF00A0>>>" in got and b"(a >> b \\) c)/MCID 0 >>" in got, got
        assert b">> >" not in got, got


def test_a_palette_written_with_spaces_keeps_its_white(out):
    assert out["palette"][1]["/P1"].replace(" ", "").lower() == "[/indexed/devicegray1<00ff>]", out["palette"]

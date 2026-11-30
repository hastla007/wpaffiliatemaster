#!/usr/bin/env python3
"""Build the fonts embedded in Factur-X/ZUGFeRD credit notes (PDF/A-3, SET-AC-32).

PDF/A requires embedded fonts. The PDF writer (src/Payouts/Pdf.php) prints Windows-1252 text
with Helvetica metrics, so the embedded fonts are Liberation Sans 2.x (metric-compatible with
Helvetica/Arial, SIL Open Font License 1.1) reduced to the Windows-1252 characters.

"Liberation" and "Arimo" are Reserved Font Names of the OFL: a modified version (this subset)
must not use them, so the subset is renamed "Captain Sans". The copyright notices and the
licence stay in the font (name IDs 0, 13, 14) and in assets/fonts/OFL.txt.

Usage (needs fontTools: pip install fonttools):
    python3 bin/build-fonts.py /usr/share/fonts/truetype/liberation
Writes assets/fonts/CaptainSans-Regular.ttf and CaptainSans-Bold.ttf. The output is
deterministic for the same input fonts and fontTools version.
"""
import os
import sys

from fontTools import subset
from fontTools.ttLib import TTFont

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "assets", "fonts")

# Every character of Windows-1252 (0x20-0xFF; the five undefined codes are skipped).
CHARS = sorted({ord(bytes([b]).decode("cp1252")) for b in range(0x20, 0x100)
                if b not in (0x81, 0x8D, 0x8F, 0x90, 0x9D)})

STYLES = {"Regular": "LiberationSans-Regular.ttf", "Bold": "LiberationSans-Bold.ttf"}


def rename(font, style):
    family = "Captain Sans"
    ps = "CaptainSans-" + style
    names = {1: family, 3: "Captain Sans " + style + " (subset of Liberation Sans 2)",
             4: family + ("" if style == "Regular" else " " + style), 6: ps, 16: family, 17: style}
    table = font["name"]
    for rec in list(table.names):
        if rec.nameID in (7, 8, 9, 11, 12):  # Trademark, vendor, designer: not for the subset.
            table.removeNames(nameID=rec.nameID)
        elif rec.nameID in names:
            rec.string = names[rec.nameID]
        elif rec.nameID not in (0, 2, 5, 13, 14):
            table.removeNames(nameID=rec.nameID)
    for text in (r.toUnicode() for r in table.names if r.nameID not in (0, 13)):
        assert "Liberation" not in text or "subset of" in text, text
        assert "Arimo" not in text, text


def main(src):
    os.makedirs(OUT, exist_ok=True)
    for style, name in STYLES.items():
        font = TTFont(os.path.join(src, name))
        opts = subset.Options()
        opts.hinting = False
        opts.desubroutinize = True
        opts.name_IDs = ["*"]
        opts.name_languages = ["*"]
        opts.notdef_outline = True
        opts.recalc_timestamp = False
        opts.layout_features = []
        opts.drop_tables += ["GSUB", "GPOS", "GDEF", "kern", "DSIG", "gasp", "FFTM"]
        sub = subset.Subsetter(opts)
        sub.populate(unicodes=CHARS)
        sub.subset(font)
        rename(font, style)
        # Only the Windows (3,1) cmap: what a PDF reader uses for a non-symbolic TrueType font.
        font["cmap"].tables = [t for t in font["cmap"].tables if (t.platformID, t.platEncID) == (3, 1)]
        font["head"].modified = font["head"].created
        font.save(os.path.join(OUT, "CaptainSans-" + style + ".ttf"))


if __name__ == "__main__":
    main(sys.argv[1] if len(sys.argv) > 1 else "/usr/share/fonts/truetype/liberation")

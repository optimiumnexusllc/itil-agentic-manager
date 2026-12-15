#!/usr/bin/env python3
"""Génère tous les logos à partir de brand.json (texte vectorisé, aucune police requise ensuite).

Dépendances : fonttools, Pillow, rsvg-convert. Police : Inter (licence OFL).
Usage : python3 branding/make_logos.py [--font-dir /usr/share/fonts/opentype/inter]
"""
import argparse, io, json, pathlib, subprocess
from fontTools.ttLib import TTFont
from fontTools.pens.svgPathPen import SVGPathPen
from fontTools.pens.transformPen import TransformPen
from PIL import Image

HERE = pathlib.Path(__file__).resolve().parent
BRAND = json.loads((HERE / "brand.json").read_text())
OUT = HERE / "assets"
P, INK, ACCENT = BRAND["palette"], BRAND["ink"], BRAND["accent"]


def text_path(font, text, size, x, y, tracking=0.0):
    """Retourne (d, largeur) pour `text` posé sur la ligne de base y."""
    glyphs, cmap, hmtx = font.getGlyphSet(), font.getBestCmap(), font["hmtx"]
    scale, start, out = size / font["head"].unitsPerEm, x, []
    for ch in text:
        name = cmap[ord(ch)]
        pen = SVGPathPen(glyphs, ntos=lambda v: f"{v:.2f}".rstrip("0").rstrip("."))
        glyphs[name].draw(TransformPen(pen, (scale, 0, 0, -scale, x, y)))
        out.append(pen.getCommands())
        x += hmtx[name][0] * scale + tracking
    return "".join(out), x - tracking - start


def mark(cx, cy, r, ring, core, dot):
    """Boucle d'amélioration continue (anneau ouvert) et agent (point) qui la parcourt."""
    import math
    w, a, b = r * 0.26, math.radians(-12), math.radians(-78)
    x1, y1 = cx + r * math.cos(a), cy + r * math.sin(a)
    x2, y2 = cx + r * math.cos(b), cy + r * math.sin(b)
    m = math.radians(-45)
    return (f'<path d="M{x1:.2f} {y1:.2f}A{r} {r} 0 1 1 {x2:.2f} {y2:.2f}" fill="none" stroke="{ring}" '
            f'stroke-width="{w:.2f}" stroke-linecap="round"/>'
            f'<circle cx="{cx}" cy="{cy}" r="{r*0.34:.2f}" fill="{core}"/>'
            f'<circle cx="{cx+r*math.cos(m):.2f}" cy="{cy+r*math.sin(m):.2f}" r="{r*0.2:.2f}" fill="{dot}"/>')


def svg(w, h, body):
    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {w:g} {h:g}" role="img">'
            f'<title>{BRAND["name"]}</title>{body}</svg>\n')


def png(svg_text, width, height=None):
    cmd = ["rsvg-convert", "-w", str(width)] + (["-h", str(height)] if height else [])
    return Image.open(io.BytesIO(subprocess.run(cmd, input=svg_text.encode(), stdout=subprocess.PIPE, check=True).stdout)).convert("RGBA")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--font-dir", default="/usr/share/fonts/opentype/inter")
    fonts = pathlib.Path(ap.parse_args().font_dir)
    bold, semi = TTFont(fonts / "InterDisplay-Bold.otf"), TTFont(fonts / "InterDisplay-Medium.otf")
    OUT.mkdir(exist_ok=True)
    first, last = BRAND["name"].rsplit("-", 1)

    def stacked(text, ring, accent=ACCENT):
        """Symbole + nom sur deux lignes, pour les emplacements 7:3 (menu, portail, connexion)."""
        d1, w1 = text_path(bold, first, 46, 150, 82, 0.4)
        _, raw = text_path(semi, last, 30, 0, 0)
        d2, _ = text_path(semi, last, 30, 151, 122, (w1 - raw) / (len(last) - 1))
        body = mark(72, 82, 50, ring, ring, accent) + f'<path d="{d1}{d2}" fill="{text}"/>'
        return svg(150 + w1 + 14, 164, body)

    def single(text, ring):
        d, w = text_path(bold, BRAND["name"], 40, 88, 50, 0.3)
        return svg(88 + w + 8, 72, mark(40, 36, 25, ring, ring, ACCENT) + f'<path d="{d}" fill="{text}"/>')

    square = svg(250, 250, f'<circle cx="125" cy="125" r="125" fill="{P["600"]}"/>' + mark(125, 125, 78, "#fff", "#fff", ACCENT))
    on_dark, on_light = stacked("#fff", P["400"]), stacked(INK, P["600"])
    files = {"logo-on-dark.svg": on_dark, "logo-on-light.svg": on_light, "logo-inline-on-dark.svg": single("#fff", P["400"]),
             "logo-inline-on-light.svg": single(INK, P["600"]), "logo-square.svg": square}
    for name, content in files.items():
        (OUT / name).write_text(content)

    def canvas(svg_text, w, h, pad):
        im = png(svg_text, w - 2 * pad)
        base = Image.new("RGBA", (w, h))
        base.paste(im, (pad, (h - im.height) // 2))
        return base

    canvas(on_dark, 1400, 600, 60).save(OUT / "logo-on-dark.png")
    canvas(on_light, 1400, 600, 60).save(OUT / "logo-on-light.png")
    png(square, 250).save(OUT / "logo-square.png")
    png(square, 64).save(OUT / "logo-square-64.png")
    png(square, 256).save(OUT / "favicon.ico", sizes=[(16, 16), (32, 32), (48, 48), (64, 64)])


if __name__ == "__main__":
    main()

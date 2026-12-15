#!/usr/bin/env python3
"""Génère les visuels du système d'exploitation : menu GRUB, écran de démarrage (Plymouth), logo de la console.

Dépendances : celles de make_logos.py, plus grub-mkfont (paquet grub-common).
Usage : python3 branding/make_os.py
"""
import math, pathlib, subprocess, tempfile
from fontTools.ttLib import TTFont
from fontTools.varLib import instancer
from PIL import Image
from make_logos import ACCENT, BRAND, HERE, P, mark, png, svg, text_path

OS = HERE.parent / "os"
WORDS = {
    "fr": {"boot": "Démarrage", "shutdown": "Arrêt en cours", "reboot": "Redémarrage", "updates": "Mise à jour du système", "password": "Phrase de passe du disque",
           "grub_help": "Entrée : démarrer    e : modifier    c : ligne de commande", "grub_timeout": "Démarrage automatique dans %d s"},
    "en": {"boot": "Starting", "shutdown": "Shutting down", "reboot": "Restarting", "updates": "Updating the system", "password": "Disk passphrase",
           "grub_help": "Enter: start    e: edit    c: command line", "grub_timeout": "Starting automatically in %d s"},
}


def font(weight, width=100):
    return instancer.instantiateVariableFont(TTFont(HERE / "fonts/instrument-sans-latin-standard-normal.woff2"), {"wght": weight, "wdth": width})


def arc(cx, cy, r, start, end, color, w):
    a, b = math.radians(start), math.radians(end)
    return (f'<path d="M{cx+r*math.cos(a):.2f} {cy+r*math.sin(a):.2f}A{r:g} {r:g} 0 {int(end-start > 180)} 1 {cx+r*math.cos(b):.2f} {cy+r*math.sin(b):.2f}" '
            f'fill="none" stroke="{color}" stroke-width="{w:g}" stroke-linecap="round"/>')


def ring(cx, cy, r, w=2):
    return f'<circle cx="{cx}" cy="{cy}" r="{r}" fill="none" stroke="{P["700"]}" stroke-width="{w}"/>'


def label(f, text, size, color, name):
    d, w = text_path(f, text, size, 4, size * 1.05)
    png(svg(w + 8, size * 1.45, f'<path d="{d}" fill="{color}"/>'), math.ceil(w + 8)).save(name)


def grub():
    out = OS / "grub"
    # Même motif que la page de connexion, coupé par le bord droit : le menu garde toute la gauche
    cx, cy = 1640, 540
    art = f'<rect width="1920" height="1080" fill="{P["950"]}"/>' + "".join(ring(cx, cy, r) for r in (210, 350, 500, 680))
    art += arc(cx, cy, 210, 200, 300, ACCENT, 15) + arc(cx, cy, 350, 110, 205, P["400"], 15) + arc(cx, cy, 500, 150, 188, P["500"], 15) + arc(cx, cy, 680, 205, 232, P["600"], 15)
    art += f'<circle cx="{cx}" cy="{cy}" r="66" fill="#fff"/><circle cx="{cx-500}" cy="{cy}" r="0"/>'
    for r, angle, size, color in ((350, 60, 12, "#fff"), (500, 225, 17, ACCENT), (680, 168, 11, P["300"])):
        a = math.radians(angle)
        art += f'<circle cx="{cx+r*math.cos(a):.1f}" cy="{cy+r*math.sin(a):.1f}" r="{size}" fill="{color}"/>'
    png(svg(1920, 1080, art), 1920).convert("RGB").quantize(128, dither=Image.Dither.NONE).convert("RGB").save(out / "background.png", optimize=True)
    png((HERE / "assets/logo-inline-on-dark.svg").read_text(), 560).save(out / "logo.png")
    # Ligne choisie : fond plein et repère orange, découpés en neuf morceaux par GRUB
    sel = png(svg(60, 48, f'<rect width="60" height="48" rx="8" fill="{P["700"]}"/><rect x="0" y="9" width="5" height="30" rx="2.5" fill="{ACCENT}"/>'), 60)
    xs, ys = (0, 12, 48, 60), (0, 10, 38, 48)
    for j, v in enumerate("ncs"):
        for i, h in enumerate("wce"):
            part = {"nw": "nw", "nc": "n", "ne": "ne", "cw": "w", "cc": "c", "ce": "e", "sw": "sw", "sc": "s", "se": "se"}[v + h]
            sel.crop((xs[i], ys[j], xs[i + 1], ys[j + 1])).save(out / f"select_{part}.png")
    with tempfile.TemporaryDirectory() as tmp:
        for weight, size, name in ((600, 24, "item"), (500, 18, "text")):
            path = pathlib.Path(tmp) / f"{name}.ttf"
            f = font(weight); f.flavor = None; f.save(path)
            subprocess.run(["grub-mkfont", "-s", str(size), "-n", f"ITIL {name}", "-r", "0x20-0x17F,0x2013-0x2026", "-o", str(out / f"{name}.pf2"), str(path)], check=True)


def plymouth():
    out = OS / "plymouth"
    (out / "labels").mkdir(exist_ok=True)
    S, c = 420, 210
    png(svg(S, S, ring(c, c, 78) + ring(c, c, 124) + f'<circle cx="{c}" cy="{c}" r="26" fill="#fff"/>'), S).save(out / "orbit.png", optimize=True)
    png(svg(S, S, arc(c, c, 78, 200, 300, ACCENT, 9)), S).save(out / "arc-agent.png", optimize=True)
    png(svg(S, S, arc(c, c, 124, 110, 250, P["400"], 9)), S).save(out / "arc-team.png", optimize=True)
    for name, color, r in (("dot-off", P["700"], 4), ("dot-on", "#FFFFFF", 5), ("bullet", "#FFFFFF", 6)):
        png(svg(14, 14, f'<circle cx="7" cy="7" r="{r}" fill="{color}"/>'), 14).save(out / f"{name}.png")
    d, w = text_path(font(700, 88), BRAND["name"], 34, 4, 38, 0.3)
    png(svg(w + 8, 50, f'<path d="{d}" fill="#fff"/>'), math.ceil(w + 8)).save(out / "name.png", optimize=True)
    png(svg(420, 46, f'<rect x="1" y="1" width="418" height="44" rx="8" fill="{P["900"]}" stroke="{P["400"]}" stroke-width="2"/>'), 420).save(out / "entry.png")
    small = font(500)
    for lang, words in WORDS.items():
        for key in ("boot", "shutdown", "reboot", "updates", "password"):
            label(small, words[key], 20, P["300"], out / "labels" / f"{key}.{lang}.png")


def console():
    """Symbole en demi-blocs : deux points par caractère, en 256 et en 16 couleurs (console Linux)."""
    size = 22
    im = png(svg(250, 250, mark(125, 125, 92, P["400"], ACCENT, "#fff")), size * 8).resize((size, size), Image.LANCZOS)
    rgb = lambda h: tuple(int(h[i:i + 2], 16) for i in (1, 3, 5))
    palette = [(rgb(P["400"]), "36"), (rgb(ACCENT), "33"), ((255, 255, 255), "97")]

    def pick(x, y):
        r, g, b, a = im.getpixel((x, y))
        return None if a < 118 else min(range(3), key=lambda k: sum((v - w) ** 2 for v, w in zip((r, g, b), palette[k][0])))
    cube = lambda c: 16 + sum(round(v / 51) * m for v, m in zip(c, (36, 6, 1)))
    for name, fg, bg in (("logo-256", lambda k: f"38;5;{cube(palette[k][0])}", lambda k: f"48;5;{cube(palette[k][0])}"),
                         ("logo-16", lambda k: palette[k][1], lambda k: {"36": "46", "33": "43", "97": "47"}[palette[k][1]])):
        rows = []
        for y in range(0, size, 2):
            row = ""
            for x in range(size):
                top, low = pick(x, y), pick(x, y + 1)
                if top is None and low is None:
                    row += " "
                elif low is None:
                    row += f"\033[{fg(top)}m▀\033[0m"
                elif top is None:
                    row += f"\033[{fg(low)}m▄\033[0m"
                elif top == low:
                    row += f"\033[{fg(top)}m█\033[0m"
                else:
                    row += f"\033[{fg(top)};{bg(low)}m▀\033[0m"
            rows.append(row)
        (OS / "console" / f"{name}.ans").write_text("\n".join(rows) + "\n")
    # Seize couleurs de la console virtuelle, au format de setvtrgb : rouges, verts puis bleus
    base = [P["950"], "#E0654F", "#5FB878", ACCENT, "#5B9BD5", "#C58AC9", P["400"], "#D5E3E4", "#51767C", "#FF8B77", "#8FDB9F", "#FFC979", "#8FC1EE", "#E3B2E6", P["300"], "#FFFFFF"]
    (OS / "console/vtrgb").write_text("\n".join(",".join(str(rgb(h)[i]) for h in base) for i in range(3)) + "\n")


if __name__ == "__main__":
    grub(); plymouth(); console()

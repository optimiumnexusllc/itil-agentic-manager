#!/usr/bin/env python3
"""Génère toutes les images de l'interface (icônes, illustrations, avatars, fonds) dans branding/overlay/.

overlay/ reproduit l'arborescence de app/ : le moteur de rebranding le recopie par-dessus l'amont.
Tracés d'icônes : Tabler Icons (licence MIT), copiés dans branding/icons/. Dépendance : rsvg-convert.
Usage : python3 branding/make_images.py [répertoire icons/outline de @tabler/icons, pour en importer de nouvelles]
"""
import json, math, pathlib, random, re, shutil, subprocess, sys

HERE = pathlib.Path(__file__).resolve().parent
BRAND = json.loads((HERE / "brand.json").read_text())
P, INK, ACCENT = BRAND["palette"], BRAND["ink"], BRAND["accent"]
SRC, OUT = HERE / "icons", HERE / "overlay"
IMPORT = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else None

# Une famille de sujets, une couleur : (fond, aplat, trait)
FAMILY = {
    "infra": ("#E3F3F2", "#A9DDD8", P["700"]),
    "ticket": ("#FFF1DC", "#FBD08F", "#8A4B06"),
    "people": ("#F0E9F7", "#D3BEE8", "#5B3A82"),
    "doc": ("#E8EEF6", "#BBCDE4", "#2C4A73"),
    "change": ("#E6F3E4", "#B4DBAE", "#2C6330"),
    "alert": ("#FCE8E4", "#F5B5A8", "#9C2F1C"),
    "app": ("#E7ECEE", "#BECBD0", INK),
}


def glyph(name):
    f = SRC / f"{name}.svg"
    if not f.exists():
        if IMPORT is None or not (IMPORT / f.name).exists():
            raise SystemExit(f"icône Tabler introuvable : {name}")
        SRC.mkdir(exist_ok=True)
        shutil.copy(IMPORT / f.name, f)
    inner = re.search(r"<svg[^>]*>(.*)</svg>", f.read_text(), re.S).group(1)
    return re.sub(r"\s+", " ", re.sub(r"<path stroke=\"none\"[^>]*/>", "", inner)).strip()


def strokes(name, x, y, size, color, width=1.7):
    return (f'<g transform="translate({x:g} {y:g}) scale({size/24:.4f})" fill="none" stroke="{color}" '
            f'stroke-width="{width}" stroke-linecap="round" stroke-linejoin="round">{glyph(name)}</g>')


def svg(w, h, body, extra=""):
    return f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {w:g} {h:g}"{extra}>{body}</svg>\n'


def tile(name, family, badge=None):
    bg, fill, line = FAMILY[family]
    body = (f'<rect x="1" y="1" width="46" height="46" rx="13" fill="{bg}"/>'
            f'<circle cx="31" cy="31" r="11" fill="{fill}"/>' + strokes(name, 9, 9, 30, line))
    if badge:
        bname, bfam = badge
        body += f'<circle cx="38" cy="38" r="9" fill="{FAMILY[bfam][2]}" stroke="#fff" stroke-width="2"/>' + strokes(bname, 32, 32, 12, "#fff", 3)
    return svg(48, 48, body, ' width="240" height="240"')


def save(path, content):
    f = OUT / path
    f.parent.mkdir(parents=True, exist_ok=True)
    f.write_text(content)


def save_png(path, content, size):
    f = OUT / path
    f.parent.mkdir(parents=True, exist_ok=True)
    f.write_bytes(subprocess.run(["rsvg-convert", "-w", str(size[0]), "-h", str(size[1])], input=content.encode(), stdout=subprocess.PIPE, check=True).stdout)


# nom amont -> (tracé Tabler, famille)
ICONS = {
    "adjust": ("adjustments", "app"), "administrative-tools": ("tools", "app"), "application-window": ("app-window", "app"),
    "apps-tab": ("apps", "app"), "archive-folder": ("archive", "doc"), "audit-album": ("checklist", "doc"), "audit-folder": ("folder-check", "doc"),
    "audit": ("clipboard-check", "doc"), "automatic": ("settings-automation", "app"), "bandage": ("bandage", "change"),
    "book-error": ("bug", "alert"), "calendar": ("calendar", "doc"), "cassette": ("device-audio-tape", "infra"), "checkmark": ("check", "change"),
    "cloud-file": ("cloud-data-connection", "infra"), "cloud": ("cloud", "infra"), "comments-alt": ("messages", "people"), "comments": ("message", "people"),
    "conflict": ("git-merge", "alert"), "contract": ("contract", "doc"), "customer": ("user-heart", "people"), "database-custom": ("database-cog", "infra"),
    "database": ("database", "infra"), "delete": ("trash", "alert"), "department": ("sitemap", "people"), "desktop": ("device-desktop", "infra"),
    "discussion-forum": ("message-circle-question", "people"), "documents": ("files", "doc"), "electrical": ("bolt", "ticket"), "electricity": ("plug-connected", "ticket"),
    "electronics": ("cpu", "infra"), "enclosure-for-servers": ("server-2", "infra"), "enclosure": ("container", "infra"), "export-csv": ("table-export", "doc"),
    "faq": ("help", "people"), "farm": ("topology-star-3", "infra"), "file": ("file", "doc"), "globe-cable": ("world", "infra"), "globe-fiber": ("world-bolt", "infra"),
    "globe-wire": ("world-share", "infra"), "hdd": ("device-sd-card", "infra"), "hierarchy": ("hierarchy-3", "app"), "hypervisor": ("stack-3", "infra"),
    "import-csv": ("table-import", "doc"), "important-book": ("notebook", "doc"), "in-transit": ("truck-delivery", "ticket"), "laptop": ("device-laptop", "infra"),
    "licence": ("certificate", "doc"), "mailing": ("mail-forward", "people"), "map-as-drive": ("folders", "infra"), "map-marker": ("map-pin", "people"),
    "mobile": ("device-mobile", "infra"), "music-robot": ("robot", "app"), "nas": ("server-cog", "infra"), "network": ("network", "infra"),
    "new-item": ("file-plus", "app"), "note": ("note", "doc"), "notification": ("bell-ringing", "ticket"), "office-phone": ("phone-call", "infra"),
    "old-vmware-logo": ("stack-2", "infra"), "organization": ("building", "people"), "person-female": ("user", "people"), "phone": ("phone", "infra"),
    "plug-socket": ("plug", "ticket"), "power-plant": ("battery-charging", "ticket"), "print": ("printer", "infra"), "process-improvement": ("refresh-dot", "change"),
    "puzzle": ("puzzle", "app"), "rack": ("columns-3", "infra"), "security-pass": ("id-badge-2", "people"), "server-custom": ("server-spark", "infra"),
    "server-storage": ("server-bolt", "infra"), "server": ("server", "infra"), "service": ("heart-handshake", "people"), "services": ("layout-grid", "people"),
    "smartphone-tablet": ("devices", "infra"), "software-instance": ("binary-tree", "app"), "software-license": ("license", "doc"), "software-other": ("package", "app"),
    "software": ("code", "app"), "solve": ("bulb", "change"), "stack": ("stack", "infra"), "switch-san": ("arrows-exchange", "infra"), "switch": ("switch-horizontal", "infra"),
    "tape-library": ("library", "infra"), "tasklist": ("list-check", "doc"), "team": ("users-group", "people"), "telephone": ("phone-calling", "infra"),
    "time-limit": ("hourglass", "ticket"), "virtual-machine": ("box-multiple", "infra"), "web": ("browser", "app"),
}
CHANGE = {"change": None, "change-approved": ("thumb-up", "change"), "change-emergency": ("urgent", "alert"), "change-normal": None, "change-routine": ("repeat", "doc"),
          "change-ongoing": ("progress", "ticket"), "change-done": ("check", "change"), "change-rejected": ("x", "alert"), "change-closed": ("lock", "app")}
STATES = {"": None, "-deadline": ("clock", "ticket"), "-escalated": ("arrow-up", "alert"), "-closed": ("check", "change"), "-red": ("exclamation-mark", "alert")}
DM = "datamodels/2.x/"
MODULE_ICONS = {
    "combodo-mfa-recovery-codes/assets/img/icons8-access": ("key", "people"), "combodo-mfa-totp/assets/img/icons8-one-time-password": ("device-mobile-message", "people"),
    "combodo-mfa-totp/assets/img/icons8-mail-password": ("mail-code", "people"), "combodo-mfa-base/assets/img/icons8-cyber-security": ("shield-lock", "people"),
    "itop-container-mgmt/images/icons8-application-container": ("box", "infra"), "itop-container-mgmt/images/icons8-host-container": ("server", "infra"),
    "itop-container-mgmt/images/icons8-image-container": ("photo", "infra"), "itop-container-mgmt/images/icons8-cluster-container": ("packages", "infra"),
    "itop-config-mgmt/images/icons8-os-family-software": ("binary-tree-2", "app"), "itop-config-mgmt/images/icons8-ios-version-software": ("versions", "app"),
    "itop-config-mgmt/images/icons8-os-version-software": ("versions", "app"), "itop-config-mgmt/assets/img/icons8-loadbalancer": ("arrows-split-2", "infra"),
    "itop-config-mgmt/assets/img/icons8-firewall": ("wall", "alert"), "itop-config-mgmt/assets/img/icons8-router-4g": ("antenna-bars-5", "infra"),
    "itop-config-mgmt/assets/img/icons8-router": ("router", "infra"), "itop-config-mgmt/assets/img/icons8-acess-point": ("access-point", "infra"),
    "itop-flow-map/images/icons8-sorting-arrows-horizontal": ("arrows-left-right", "app"),
}
ATTACH = {"mail": ("mail", "people"), "html-filetype": ("file-type-html", "doc"), "libre-office-writer": ("file-text", "doc"), "archive-folder": ("file-zip", "doc"),
          "sql": ("file-database", "doc"), "libre-office-impress": ("presentation", "doc"), "video-file": ("video", "doc"), "ppt": ("file-type-ppt", "alert"),
          "image-file": ("photo", "doc"), "file": ("file", "doc"), "libre-office-calc": ("table", "doc"), "libre-office-base": ("database", "doc"),
          "libre-office-draw": ("vector", "doc"), "code-file": ("file-code", "doc"), "csv": ("file-type-csv", "change"), "word": ("file-type-doc", "doc"),
          "document": ("file-description", "doc"), "xml-file": ("file-type-xml", "doc"), "audio-file": ("music", "doc"), "xls": ("file-type-xls", "change"),
          "txt": ("file-type-txt", "doc"), "event-log": ("list-details", "doc"), "bandage": ("bandage", "change"), "pdf": ("file-type-pdf", "alert")}
WEBHOOK = {"integrations": "plug-connected", "remote-application-type": "apps", "remote-application-connection": "link", "webhook": "webhook", "webhook-application": "api"}
PNG = {"back": "arrow-left", "bell": "bell", "clean-mid": "wand", "clean": "wand", "csv": "file-type-csv", "database": "database", "extension": "puzzle", "folder_documents": "folder",
       "info-mid": "info-circle", "info": "info-circle", "kservices-big": "heart-handshake", "laptop_pcmcia": "device-laptop", "locked": "lock", "unlocked": "lock-open", "logoff": "logout",
       "messagebox_warning-mid": "alert-triangle", "messagebox_warning": "alert-triangle", "modules": "layout-grid", "network-server": "server", "password": "key", "preferences": "adjustments",
       "refresh": "refresh", "starthere": "flag", "stop-mid": "hand-stop", "stop": "hand-stop", "synchro": "arrows-exchange", "tar": "archive", "users2-big": "users", "xlsx": "file-type-xls",
       "dahslet-groupby2-table": "table", "dashlet-badge": "badge", "dashlet-bar-chart": "chart-bar", "dashlet-groupby-table": "table", "dashlet-header-stats": "chart-histogram",
       "dashlet-header": "heading", "dashlet-heatmap": "chart-treemap", "dashlet-list": "list", "dashlet-pie-chart": "chart-donut", "dashlet-proxy": "copy", "dashlet-stackedbars": "chart-bar",
       "dashlet-text": "align-left", "dashlet-unknown": "help", "layout_1col": "square", "layout_2col": "columns-2", "layout_3col": "columns-3"}
DASH48 = {"badge": "badge", "bar-chart": "chart-bar", "header-1": "heading", "header": "heading", "header-altered": "chart-histogram", "list": "list", "pie-chart": "chart-donut",
          "text-box": "align-left", "transaction-list": "list-details"}
PORTAL = {"checklist-ok": "checklist", "headset-mic": "headset", "laptop-cursor": "device-laptop", "network-device": "network", "puzzle-piece": "puzzle", "warning-sign": "alert-triangle"}
WARN = {"stop", "stop-mid", "messagebox_warning", "messagebox_warning-mid"}

# Illustrations : sujet central, puis trois satellites
SCENES = {
    "active_support": ("headset", "message", "heart", "clock"), "building_blocks": ("robot", "stack-2", "puzzle", "bulb"), "content": ("file-text", "photo", "list", "pencil"),
    "designer_mindset": ("palette", "bulb", "pencil", "layout"), "duplicate": ("copy", "file", "file", "check"), "education": ("school", "book", "bulb", "certificate"),
    "empty": ("inbox", "file", "search", "plus"), "empty_alternative": ("folder-open", "file", "plus", "search"), "export-files": ("file-export", "table", "download", "file"),
    "forming_ideas": ("bulb", "message", "users", "pencil"), "maintenance": ("tool", "server", "settings", "check"), "new_notifications": ("bell", "mail", "message", "check"),
    "newsletter": ("mail", "news", "send", "heart"), "newspaper": ("news", "photo", "align-left", "world"), "preferences_popup": ("adjustments", "palette", "bell", "user"),
    "prototyping_process": ("browser", "device-mobile", "palette", "click"), "reading_time": ("book", "clock", "coffee", "bookmark"), "relaunch_day": ("rocket", "flag", "check", "calendar"),
    "search": ("search", "file", "server", "user"), "searching_everywhere": ("world-search", "map-pin", "server", "file"), "social_serenity": ("bell-z", "coffee", "check", "sun"),
    "to_the_moon": ("rocket", "moon", "flag", "users"), "two_factor_authentication": ("shield-lock", "device-mobile", "key", "check"), "upload": ("cloud-upload", "file", "photo", "check"),
    "web_search": ("browser", "search", "link", "star"),
}


def scene(key, names):
    """Boucle de service vue de face : le sujet au centre, ce qui gravite autour sur deux orbites."""
    rnd = random.Random(key)
    w, h, cx, cy = 640, 460, 320, 226
    base = rnd.uniform(0, 360)
    out = [f'<ellipse cx="{cx}" cy="426" rx="212" ry="13" fill="{INK}" opacity=".08"/>']
    for r, dash in ((128, ""), (192, ' stroke-dasharray="3 11"')):
        out.append(f'<circle cx="{cx}" cy="{cy}" r="{r}" fill="none" stroke="{P["300"]}" stroke-width="2.5" stroke-linecap="round"{dash}/>')
    a1, a2 = math.radians(base), math.radians(base + 74)
    out.append(f'<path d="M{cx+128*math.cos(a1):.1f} {cy+128*math.sin(a1):.1f}A128 128 0 0 1 {cx+128*math.cos(a2):.1f} {cy+128*math.sin(a2):.1f}" fill="none" stroke="{ACCENT}" stroke-width="13" stroke-linecap="round"/>')
    a3, a4 = math.radians(base + 104), math.radians(base + 250)
    out.append(f'<path d="M{cx+128*math.cos(a3):.1f} {cy+128*math.sin(a3):.1f}A128 128 0 0 1 {cx+128*math.cos(a4):.1f} {cy+128*math.sin(a4):.1f}" fill="none" stroke="{P["500"]}" stroke-width="13" stroke-linecap="round"/>')
    out.append(f'<rect x="{cx-72}" y="{cy-72}" width="144" height="144" rx="38" fill="{P["900"]}"/>' + strokes(names[0], cx - 43, cy - 43, 86, "#fff", 1.5))
    fams = ["people", "ticket", "infra"]
    for i, n in enumerate(names[1:]):
        a = math.radians(base + 20 + i * 120 + rnd.uniform(-14, 14))
        x, y, s = cx + 192 * math.cos(a), cy + min(1, 170 / 192) * 192 * math.sin(a), 66
        bg, fill, line = FAMILY[fams[i]]
        out.append(f'<rect x="{x-s/2:.1f}" y="{y-s/2:.1f}" width="{s}" height="{s}" rx="19" fill="{bg}" stroke="#fff" stroke-width="5"/>' + strokes(n, x - 18, y - 18, 36, line))
    return svg(w, h, "".join(out))


def avatar(i, long_hair):
    """Portraits géométriques : peau, coiffure, vêtement et fond tirés d'une graine fixe."""
    rnd = random.Random(f"{i}-{long_hair}")
    skin = rnd.choice(["#F6D3B3", "#EABF98", "#D39C6F", "#B27848", "#8A5633", "#5F3A22"])
    hair = rnd.choice(["#1E1A1A", "#3B2620", "#6B4226", "#A8692F", "#D9A441", "#8C8F94", "#5A2A2A"])
    top = rnd.choice([P["600"], P["800"], ACCENT, "#5B3A82", "#2C4A73", "#9C2F1C", "#E7ECEE", "#2C6330"])
    bg = rnd.choice([P["200"], P["300"], "#FBE3BE", "#E3D6F0", "#D3DFEE", "#D5EAD1", "#F7CFC5"])
    b = [f'<rect width="256" height="256" fill="{bg}"/>']
    style = rnd.randrange(4)
    if long_hair:
        b.append([f'<path d="M66 118a62 66 0 0 1 124 0v76H66z" fill="{hair}"/>', f'<circle cx="128" cy="54" r="27" fill="{hair}"/><path d="M68 120a60 62 0 0 1 120 0v22H68z" fill="{hair}"/>',
                  f'<path d="M58 132a70 76 0 0 1 140 0v96H58z" fill="{hair}"/>', f'<circle cx="74" cy="104" r="30" fill="{hair}"/><circle cx="182" cy="104" r="30" fill="{hair}"/><circle cx="128" cy="72" r="46" fill="{hair}"/>'][style])
    b.append(f'<path d="M34 256c4-50 42-70 94-70s90 20 94 70z" fill="{top}"/><path d="M106 160h44v36a22 22 0 0 1-44 0z" fill="{skin}"/><path d="M106 176a44 44 0 0 0 44 0v8a44 44 0 0 1-44 0z" fill="#000" opacity=".1"/>')
    b.append(f'<rect x="78" y="72" width="100" height="112" rx="50" fill="{skin}"/><circle cx="77" cy="132" r="11" fill="{skin}"/><circle cx="179" cy="132" r="11" fill="{skin}"/>')
    if long_hair:
        b.append(f'<path d="M76 122c2-42 26-58 52-58s50 16 52 58c-22-4-40-16-50-34-10 18-30 30-54 34z" fill="{hair}"/>')
    else:
        b.append([f'<path d="M76 118c-4-46 24-62 54-62s54 18 50 62c-8-18-18-26-30-28-24 4-52 0-60 6-6 5-10 12-14 22z" fill="{hair}"/>', f'<path d="M76 112c0-40 24-56 52-56s52 16 52 56c-30-14-74-14-104 0z" fill="{hair}"/>',
                  f'<path d="M74 116c-2-50 30-64 62-62 34 2 48 28 44 62-6-14-12-22-22-28-30 10-64 4-84 28z" fill="{hair}"/>', f'<path d="M80 104c4-30 24-44 48-44s44 14 48 44c-28-10-68-10-96 0z" fill="{hair}" opacity=".85"/>'][style])
        if rnd.random() < .35:
            b.append(f'<path d="M78 138c2 34 22 50 50 50s48-16 50-50c-8 14-18 20-26 20-8-6-40-6-48 0-8 0-18-6-26-20z" fill="{hair}"/>')
    b.append(f'<circle cx="109" cy="130" r="5" fill="{INK}"/><circle cx="147" cy="130" r="5" fill="{INK}"/><path d="M113 157c9 9 21 9 30 0" fill="none" stroke="{INK}" stroke-width="4.5" stroke-linecap="round"/>')
    if rnd.random() < .3:
        b.append(f'<g fill="none" stroke="{INK}" stroke-width="4"><circle cx="109" cy="130" r="16"/><circle cx="147" cy="130" r="16"/><path d="M125 130h6"/></g>')
    return svg(256, 256, "".join(b))


def silhouette():
    return svg(256, 256, f'<rect width="256" height="256" fill="{P["200"]}"/><circle cx="128" cy="104" r="46" fill="{P["600"]}"/><path d="M34 256c4-56 42-82 94-82s90 26 94 82z" fill="{P["600"]}"/>')


def orbits(w, h, cx, cy, radii, line, dots, opacity=1.0, seed="fond"):
    rnd = random.Random(seed)
    out = []
    for i, r in enumerate(radii):
        out.append(f'<circle cx="{cx}" cy="{cy}" r="{r}" fill="none" stroke="{line}" stroke-width="1.5" opacity="{opacity*(1-i/len(radii)*.75):.2f}"/>')
        for _ in range(1 + i % 2):
            a = rnd.uniform(0, 2 * math.pi)
            out.append(f'<circle cx="{cx+r*math.cos(a):.0f}" cy="{cy+r*math.sin(a):.0f}" r="{rnd.choice([4,6,9])}" fill="{rnd.choice(dots)}" opacity="{opacity:.2f}"/>')
    return svg(w, h, "".join(out))


def main():
    shutil.rmtree(OUT, ignore_errors=True)
    for k, v in ICONS.items():
        save(f"images/icons/icons8-{k}.svg", tile(*v))
    for k, badge in CHANGE.items():
        content = tile("arrows-transfer-up-down" if k != "change-emergency" else "urgent", "change" if k != "change-emergency" else "alert", badge if k != "change-emergency" else None)
        if k in ("change", "change-approved", "change-emergency", "change-normal", "change-routine"):
            save(f"images/icons/icons8-{k}.svg", content)
        if k not in ("change-emergency", "change-normal", "change-routine"):
            save(f"{DM}itop-change-mgmt/images/{k}.svg", content)
            save(f"{DM}itop-change-mgmt-itil/images/{k}.svg", content)
            save_png(f"{DM}itop-change-mgmt-itil/images/{k}.png", content, (240, 240))
    for suffix, badge in STATES.items():
        if suffix != "-red":
            for mod in ("itop-request-mgmt", "itop-request-mgmt-itil"):
                save(f"{DM}{mod}/images/user-request{suffix}.svg", tile("ticket", "ticket", badge))
        save(f"{DM}itop-incident-mgmt-itil/images/incident{suffix}.svg", tile("flame", "alert", badge))
    save(f"{DM}itop-request-mgmt/images/incident-red.svg", tile("flame", "alert", STATES["-red"]))
    save(f"{DM}itop-welcome-itil/images/user-request-deadline.svg", tile("ticket", "ticket", STATES["-deadline"]))
    for k, v in MODULE_ICONS.items():
        save(f"{DM}{k}.svg", tile(*v))
    for k, v in ATTACH.items():
        save(f"{DM}itop-attachments/icons/icons8-{k}.svg", tile(*v))
    for k, v in WEBHOOK.items():
        save_png(f"{DM}combodo-webhook-integration/asset/img/icon-{k}-48px.png", tile(v, "app"), (48, 48))
    for k, v in {"service": ("heart-handshake", 32), "sla": ("stopwatch", 48), "slt": ("target-arrow", 48)}.items():
        save_png(f"{DM}itop-service-mgmt/{k}.png", tile(v[0], "people"), (v[1], v[1]))
    from PIL import Image
    for k, v in PNG.items():
        save_png(f"images/{k}.png", tile(v, "alert" if k in WARN else "app"), Image.open(HERE.parent / f"app/images/{k}.png").size)
    for k, v in DASH48.items():
        save_png(f"images/dashlets/icons8-{k}-48.png", tile(v, "app"), (48, 48))
    for k, v in PORTAL.items():
        save_png(f"{DM}itop-portal-base/portal/public/img/icons/{k}-orange-100px.png", tile(v, "alert" if k == "warning-sign" else "infra"), (100, 100))
    for k, names in SCENES.items():
        save(f"images/illustrations/undraw_{k}.svg", scene(k, names))
    save(f"{DM}combodo-mfa-base/assets/img/illustrations/undraw_two_factor_authentication.svg", scene("two_factor_authentication", SCENES["two_factor_authentication"]))
    for n in range(0, 23):
        save_png("images/user-pictures/boy" + (f"-{n}" if n else "") + ".png", avatar(n, False), (512, 512))
    for n in range(0, 27):
        save_png("images/user-pictures/girl" + (f"-{n}" if n else "") + ".png", avatar(n, True), (512, 512))
    save_png("images/user-pictures/user-profile-default-256px.png", silhouette(), (256, 256))
    save_png(f"{DM}itop-portal-base/portal/public/img/user-profile-default-256px.png", silhouette(), (256, 256))
    save_png(f"{DM}itop-structure/images/silhouette.png", silhouette(), Image.open(HERE.parent / f"app/{DM}itop-structure/images/silhouette.png").size)
    bg = f"{DM}itop-portal-base/portal/public/img/backgrounds/"
    save(bg + "dots-right-bottom.svg", orbits(720, 620, 720, 620, range(110, 620, 84), P["400"], [P["400"], ACCENT], .55))
    save(bg + "dots-left-top.svg", orbits(520, 460, 0, 0, range(90, 460, 80), P["400"], [P["400"], ACCENT], .4, "haut"))
    save(bg + "geometric-orange.svg", orbits(1200, 400, 1000, 200, range(80, 900, 90), "#FFFFFF", ["#FFFFFF", ACCENT], .35, "bandeau"))
    print(sum(1 for f in OUT.rglob("*") if f.is_file()), "images générées")


if __name__ == "__main__":
    main()

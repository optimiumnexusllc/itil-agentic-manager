#!/usr/bin/env python3
"""Relève une boîte aux lettres IMAP. Entrée : un ordre JSON sur l'entrée standard ; sortie : un résultat JSON.

Python lit IMAP et MIME bien mieux que PHP ne le peut sans extension. Les secrets passent par l'entrée standard, jamais par la ligne de commande.
"""
import base64, email, email.policy, email.utils, html, html.parser, imaplib, json, re, ssl, sys, time, urllib.parse, urllib.request

MAX_FILE, MAX_FILES, MAX_MESSAGE = 20 * 1024 * 1024, 12, 40 * 1024 * 1024
MAX_BATCH = 45 * 1024 * 1024
MAX_INLINE, MAX_HTML = 30, 400000
SCOPES = {"oauth_ms": "https://outlook.office365.com/.default", "oauth_google": "https://mail.google.com/"}


class Fail(Exception):
    pass


BLOCKS = {"p", "div", "tr", "li", "h1", "h2", "h3", "h4", "h5", "h6", "blockquote", "table", "ul", "ol", "pre", "td", "th"}
KEPT = BLOCKS | {"b", "strong", "i", "em", "u", "s", "code", "thead", "tbody", "a"}


class Rich(html.parser.HTMLParser):
    """Message HTML réduit à une liste de balises sûres, et découpé en lignes pour y retrouver citations et transferts.

    Aucun style, aucune image distante : elles diraient à l'expéditeur quand et d'où le ticket est lu.
    """
    def __init__(self):
        super().__init__(); self.tokens, self.lines, self.skip, self.line = [], [], 0, None

    def newline(self):
        self.line = None

    def put(self, kind, value, tag=""):
        if self.line is None:
            self.line = len(self.lines); self.lines.append([len(self.tokens), ""])
        self.tokens.append((kind, value, tag))

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag in ("script", "style", "head", "title"): self.skip += 1
        # Repères des réponses citées par Outlook, Gmail, Apple Mail et Thunderbird
        if a.get("id") in ("divRplyFwdMsg", "appendonsend") or "gmail_quote" in (a.get("class") or "") or "moz-cite-prefix" in (a.get("class") or "") or (tag == "blockquote" and a.get("type") == "cite"):
            self.newline(); self.put("mark", "\x00"); self.lines[-1][1] += "\x00"; self.newline()
        if self.skip: return
        if tag == "br":
            self.put("one", "<br>"); self.newline()
        elif tag == "img":
            src = (a.get("src") or "").strip()
            if src.lower().startswith("cid:"):
                self.put("img", urllib.parse.unquote(src[4:]))
            elif m := re.match(r"data:image/(png|jpeg|gif|webp);base64,(.+)", src, re.I | re.S):
                self.put("data", (m[1].lower(), m[2]))
        elif tag in KEPT:
            if tag in BLOCKS: self.newline()
            extra = ""
            if tag == "a":
                href = (a.get("href") or "").strip(); extra = f' href="{html.escape(href)}"' if re.match(r"(https?|mailto|tel):", href, re.I) else ""
            for k in ("colspan", "rowspan"):
                if tag in ("td", "th") and (a.get(k) or "").isdigit(): extra += f' {k}="{int(a[k])}"'
            self.put("open", f"<{tag}{extra}>", tag)

    def handle_endtag(self, tag):
        if tag in ("script", "style", "head", "title"): self.skip = max(0, self.skip - 1)
        elif tag in KEPT and not self.skip:
            if self.line is None and self.lines: self.tokens.append(("close", f"</{tag}>", tag))  # appartient à la ligne qui finit
            else: self.put("close", f"</{tag}>", tag)
            if tag in BLOCKS: self.newline()

    def handle_data(self, data):
        data = re.sub(r"\s+", " ", data.replace("\x00", ""))
        if self.skip or (data in ("", " ") and (self.line is None)): return
        self.put("text", html.escape(data, quote=False)); self.lines[self.line][1] += data

    def at(self, line):
        return self.lines[line][0] if line < len(self.lines) else len(self.tokens)

    def text(self, first=0, last=None):
        return "\n".join(x[1].strip() for x in self.lines[first:last] if x[1].strip("\x00 "))

    def render(self, first=0, last=None, ids=None):
        """Balises d'un groupe de lignes, refermées proprement. Les images gardées deviennent src="cid:<numéro>"."""
        out, stack, seen = [], [], []
        for kind, value, tag in self.tokens[self.at(first):self.at(len(self.lines) if last is None else last)]:
            if kind == "open": stack.append((tag, len(out))); out.append(value)
            elif kind == "close":
                if tag not in [x[0] for x in stack]: continue
                while True:
                    name, at = stack.pop()
                    # Un bloc vide, reste d'une mise en page, n'apporte que du blanc
                    if not "".join(out[at + 1:]).replace("<br>", "").strip() and name not in ("td", "th"): del out[at:]
                    else: out.append(f"</{name}>")
                    if name == tag: break
            elif kind == "img":
                if value in (ids or {}): seen.append(ids[value]); out.append(f'<img src="cid:{ids[value]}" alt="">')
            elif kind in ("text", "one"): out.append(value)
        while stack: out.append(f"</{stack.pop()[0]}>")
        return re.sub(r"^(\s|<br>)+|(\s|<br>)+$", "", re.sub(r"(<br>\s*){3,}", "<br><br>", "".join(out))), seen


def b64url(b):
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


def token(box):
    """Jeton d'application : pas de mot de passe de boîte, pas de fenêtre de consentement."""
    if box["auth"] == "oauth_ms":
        url = box.get("token_url") or f"https://login.microsoftonline.com/{urllib.parse.quote(box['tenant'], safe='')}/oauth2/v2.0/token"
        data = {"grant_type": "client_credentials", "client_id": box["client_id"], "client_secret": box["client_secret"], "scope": SCOPES["oauth_ms"]}
    else:
        from cryptography.hazmat.primitives import hashes, serialization
        from cryptography.hazmat.primitives.asymmetric import padding
        try:
            key = json.loads(box["service_key"]); private = serialization.load_pem_private_key(key["private_key"].encode(), None)
        except (ValueError, KeyError, TypeError):
            raise Fail("la clé du compte de service Google n'est pas un fichier JSON valide")
        url, now = "https://oauth2.googleapis.com/token", int(time.time())
        body = b64url(json.dumps({"alg": "RS256", "typ": "JWT"}).encode()) + "." + b64url(json.dumps({"iss": key["client_email"], "sub": box["username"], "scope": SCOPES["oauth_google"], "aud": url, "iat": now, "exp": now + 3000}).encode())
        data = {"grant_type": "urn:ietf:params:oauth:grant-type:jwt-bearer", "assertion": body + "." + b64url(private.sign(body.encode(), padding.PKCS1v15(), hashes.SHA256()))}
    try:
        with urllib.request.urlopen(urllib.request.Request(url, urllib.parse.urlencode(data).encode()), timeout=20) as r:
            return json.load(r)["access_token"]
    except urllib.error.HTTPError as e:
        try:
            why = json.load(e); why = why.get("error_description") or why.get("error")
        except ValueError:
            why = e.code
        raise Fail(f"autorisation refusée : {str(why)[:300]}")


def connect(box):
    context = ssl.create_default_context()
    if not box.get("verify", True):
        context.check_hostname, context.verify_mode = False, ssl.CERT_NONE
    try:
        if box["security"] == "ssl":
            c = imaplib.IMAP4_SSL(box["host"], int(box["port"]), ssl_context=context, timeout=25)
        else:
            c = imaplib.IMAP4(box["host"], int(box["port"]), timeout=25); c.starttls(context)
    except ssl.SSLCertVerificationError as e:
        raise Fail(f"certificat du serveur refusé : {e.verify_message}")
    except (OSError, imaplib.IMAP4.error) as e:
        raise Fail(f"serveur injoignable : {e}")
    try:
        if box["auth"] == "password":
            c.login(box["username"], box["password"])
        else:
            t = token(box); c.authenticate("XOAUTH2", lambda _: f"user={box['username']}\x01auth=Bearer {t}\x01\x01".encode())
    except imaplib.IMAP4.error as e:
        raise Fail(f"connexion refusée : {str(e)[:200]}")
    return c


def mutf7(name):
    out, buf = "", ""
    for ch in name + "\0":
        if 0x20 <= ord(ch) <= 0x7E or ch == "\0":
            if buf:
                out += "&" + base64.b64encode(buf.encode("utf-16-be")).rstrip(b"=").decode().replace("/", ",") + "-"; buf = ""
            out += "&-" if ch == "&" else ch if ch != "\0" else ""
        else:
            buf += ch
    return '"' + out.replace("\\", "\\\\").replace('"', '\\"') + '"'


def select(c, box, readonly):
    ok, why = c.select(mutf7(box.get("folder") or "INBOX"), readonly)
    if ok != "OK":
        raise Fail(f"dossier introuvable : {box.get('folder')}")


SEPARATOR = re.compile(r"^\W*(original message|message d'origine|message transféré|début du message (transféré|réexpédié)|forwarded message|begin forwarded message|ursprüngliche nachricht|weitergeleitete nachricht)\W*$|^_{10,}$", re.I)
WROTE = re.compile(r"^(le|on|am|el)\b.{6,200}\b(a écrit|wrote|schrieb|escribió)\s*:?$", re.I)
FROM = re.compile(r"^\W*(de|from|von|van)\s*\*?\s*:\s*\*?\s*(\S.*)$", re.I)
SUBJECT = re.compile(r"^\W*(objet|subject|betreff|onderwerp|asunto)\s*\*?\s*:", re.I)
HEADER = re.compile(r"^\W*(de|from|von|van|date|envoyé( le)?|sent|gesendet|enviado|verzonden|à|a|to|an|para|aan|cc|objet|subject|betreff|asunto|onderwerp|importance|priorité|reply-to|répondre à|pièces? jointes?|attachments?)\s*\*?\s*:", re.I)
ADDRESS = re.compile(r"[\w.!#$%&'*+/=?^`{|}~-]+@[\w-]+(?:\.[\w-]+)+")


def quote_at(lines):
    """Première ligne de ce que la personne a cité, ou le nombre de lignes si elle n'a rien cité."""
    for i, line in enumerate(lines):
        s = line.strip(); two = s + " " + (lines[i + 1].strip() if i + 1 < len(lines) else "")
        if "\x00" in line or SEPARATOR.match(s) or WROTE.match(s) or (re.match(r"(le|on|am|el)\b", s, re.I) and WROTE.match(two)):
            return i
        if FROM.match(s) and ("@" in s or any(SUBJECT.match(x.strip()) for x in lines[i + 1:i + 8])):
            return i
    return len(lines)


def forward_at(lines):
    """Message transféré dans le corps : (première ligne de l'en-tête, première ligne du message, auteur, son nom), ou None."""
    for i, line in enumerate(lines):
        m = FROM.match(line.strip("\x00 \t>"))
        if not m or not any(SUBJECT.match(x.strip(" \t>")) for x in lines[i + 1:i + 9]):
            continue
        address = ADDRESS.search(m[2]) or next((ADDRESS.search(x) for x in lines[i + 1:i + 2] if not HEADER.match(x.strip(" \t>"))), None)
        if not address:
            return None  # Outlook tait parfois l'adresse : on ne devine pas une identité d'après un nom
        end, last = i, ""
        while end < len(lines):
            s = lines[end].strip(" \t>*")
            if h := HEADER.match(s): last = h[1].lower()
            elif not s or not (last in ("à", "a", "to", "an", "para", "aan", "cc", "de", "from", "von", "van") and "@" in s): break
            end += 1
        while end < len(lines) and not lines[end].strip(" \t>"): end += 1
        name = re.split(r"[<\[(]", m[2])[0].strip(" \"'*"); start = i
        while start and (not lines[start - 1].strip("\x00 \t") or SEPARATOR.match(lines[start - 1].strip())): start -= 1
        return start, end, address[0].lower().strip("."), "" if "@" in name else name[:200]
    return None


def own_text(text):
    """Retire ce que la personne a cité : seule sa réponse est utile dans le ticket."""
    lines = text.replace("\r", "").split("\n")
    return re.sub(r"\n{3,}", "\n\n", "\n".join(x.rstrip() for x in lines[:quote_at(lines)] if not x.strip().startswith(">"))).strip()


def dmarc(header):
    """Verdict DMARC du serveur. Textes entre guillemets et commentaires retirés : l'expéditeur y glisse ce qu'il veut."""
    header = re.sub(r'"(?:\\.|[^"\\])*"?', "", header)
    while (short := re.sub(r"\([^()]*\)", " ", header)) != header:
        header = short
    for part in header.split(";")[1:]:
        if m := re.match(r"\s*dmarc\s*=\s*(\w+)", part, re.I):
            # Microsoft, pour un domaine sans politique DMARC dont l'adresse est néanmoins vérifiée
            return "pass" if m[1].lower() == "bestguesspass" else m[1].lower()
    return "none" if header.strip() else ""


def clean(x):
    """Aucun demi-caractère : JSON les accepte, PHP les refuse en bloc."""
    if isinstance(x, str):
        return x.encode("utf-8", "replace").decode()
    return {k: clean(v) for k, v in x.items()} if isinstance(x, dict) else [clean(v) for v in x] if isinstance(x, list) else x


def read(m):
    """Textes et fichiers d'un message, sans descendre dans un message joint."""
    plain, rich, files, inner = "", "", [], []
    def walk(part):
        nonlocal plain, rich
        kind, filename = part.get_content_type(), part.get_filename()
        if kind == "message/rfc822":
            inner.extend(x for x in part.get_payload() if not isinstance(x, str)); return
        if part.is_multipart():
            for x in part.iter_parts(): walk(x)
            return
        if kind in ("text/plain", "text/html") and not filename and part.get_content_disposition() != "attachment":
            try:
                body = part.get_content()
            except (LookupError, ValueError):
                body = (part.get_payload(decode=True) or b"").decode("utf-8", "replace")
            if kind == "text/plain": plain += body
            else: rich += body
            return
        data = part.get_payload(decode=True) or b""
        if data:
            files.append({"name": filename or "piece-jointe", "data": data, "cid": str(part.get("Content-ID") or "").strip(" <>"), "image": kind in ("image/png", "image/jpeg", "image/gif", "image/webp")})
    walk(m)
    return plain, rich, files, inner


def body(m):
    """Ce que le ticket doit montrer : texte, mise en forme, réponse seule, message transféré."""
    plain, rich, files, inner = read(m); page, ids = None, {}
    if rich.strip():
        page = Rich(); page.feed(rich); page.close()
        for i, (kind, value, tag) in enumerate(page.tokens):
            if kind == "data":  # image collée dans le texte même du message
                try:
                    files.append({"name": f"image.{value[0]}", "data": base64.b64decode(value[1]), "cid": f"data-{i}", "image": True}); page.tokens[i] = ("img", f"data-{i}", "")
                except ValueError:
                    pass
        shown = {v for k, v, _ in page.tokens if k == "img"}
        # Sous 200 octets : un pixel de suivi, pas une image
        ids = {f["cid"]: i for i, f in enumerate(files) if f["cid"] in shown and f["image"] and 200 <= len(f["data"]) <= MAX_FILE}
    keep, lost = [], []
    for i, f in enumerate(files):
        if i in ids.values(): pass
        elif f["cid"] and f["image"] and len(f["data"]) < 12000: continue  # logo de signature que rien ne montre
        elif len(f["data"]) > MAX_FILE or sum(not x["embedded"] for x in keep) >= MAX_FILES: lost.append(f["name"]); continue
        if i in ids.values() and sum(x["embedded"] for x in keep) >= MAX_INLINE: ids = {k: v for k, v in ids.items() if v != i}; continue
        keep.append({"id": i, "name": f["name"], "data": base64.b64encode(f["data"]).decode(), "embedded": i in ids.values()})
    text = plain if plain.strip() or page is None else page.text()
    out = {"text": tidy(text), "reply": own_text(text), "html": "", "reply_html": "", "files": keep, "lost": lost, "forwarded": None, "note": ""}
    lines = [x[1] for x in page.lines] if page else []
    if page:
        out["html"] = page.render(ids=ids)[0][:MAX_HTML]; out["reply_html"] = page.render(0, quote_at(lines), ids)[0][:MAX_HTML]
    if inner:  # « transférer en pièce jointe »
        first = inner[0]; b = body(first); name, sender = email.utils.parseaddr(head(first, "From"))
        for f in b["files"]: f["id"] += 1000 + len(files)
        for k in ("html", "reply_html"): b[k] = re.sub(r'src="cid:(\d+)"', lambda x: f'src="cid:{int(x[1]) + 1000 + len(files)}"', b[k])
        out["files"] += b["files"]; out["lost"] += b["lost"]
        out["forwarded"] = {"attached": True, "from": sender.lower(), "name": name[:200], "text": b["text"], "html": b["html"]}; out["note"] = out["text"]
    else:
        source = lines if page else text.replace("\r", "").split("\n")
        if f := forward_at(source):
            start, end, sender, name = f
            out["forwarded"] = {"from": sender, "name": name, "text": tidy("\n".join(re.sub(r"^\s*> ?", "", x) for x in source[end:])), "html": page.render(end, None, ids)[0][:MAX_HTML] if page else ""}
            out["note"] = tidy("\n".join(source[:start]))
    return out


def tidy(text):
    return re.sub(r"\n{3,}", "\n\n", text.replace("\x00", "").replace("\r", "")).strip()[:60000]


def head(m, k):
    return re.sub(r"\s+", " ", str(m.get(k, "") or "")).strip()


def parse(raw, uid):
    m = email.message_from_bytes(raw, policy=email.policy.default)
    h = lambda k: head(m, k)
    name, sender = email.utils.parseaddr(h("From"))
    # Seul le premier résultat compte : il est posé par notre serveur, les suivants peuvent venir de l'expéditeur
    auth = str((m.get_all("Authentication-Results") or [""])[0])
    auto = h("Auto-Submitted").lower() not in ("", "no") or h("Precedence").lower() in ("bulk", "junk", "list", "auto_reply") or bool(h("List-Id") or h("X-Autoreply") or h("X-Autorespond")) or sender.lower().startswith(("mailer-daemon@", "postmaster@")) or h("Return-Path") == "<>"
    try:
        date = int(email.utils.parsedate_to_datetime(h("Date")).timestamp()); date = date if 946684800 <= date <= time.time() + 86400 else int(time.time())
    except (ValueError, TypeError, OverflowError):
        date = int(time.time())
    return {"uid": uid, "message_id": h("Message-ID")[:250], "references": re.findall(r"<[^<>\s]+>", h("References") + " " + h("In-Reply-To"))[-40:], "from": sender.lower(), "from_name": name[:200],
            "to": [[n[:200], a.lower()] for n, a in email.utils.getaddresses([h("To"), h("Cc")]) if "@" in a][:50], "subject": h("Subject")[:250], "date": date, "auto": auto, "dmarc": dmarc(auth), **body(m)}


def main():
    order = json.load(sys.stdin); box = order["box"]; c = connect(box)
    try:
        if order["op"] == "test":
            select(c, box, True); ok, data = c.uid("SEARCH", "UNSEEN")
            return {"unseen": len(data[0].split()) if ok == "OK" and data[0] else 0}
        select(c, box, False)
        if order["op"] == "fetch":
            ok, data = c.uid("SEARCH", "UNSEEN"); out, total = [], 0
            for uid in (data[0] or b"").split()[:int(order.get("limit", 10))]:
                uid = uid.decode(); ok, size = c.uid("FETCH", uid, "(RFC822.SIZE)"); n = re.search(rb"RFC822\.SIZE (\d+)", size[0] if size and isinstance(size[0], bytes) else b"")
                if n and int(n[1]) > MAX_MESSAGE:
                    ok, top = c.uid("FETCH", uid, "(BODY.PEEK[HEADER])"); raw = next((x[1] for x in top if isinstance(x, tuple)), b"")
                    out.append({**parse(raw, uid), "error": "message de plus de 40 Mo"}); continue
                total += int(n[1]) if n else 0
                if out and total > MAX_BATCH:
                    break  # la suite au prochain passage : tout ceci tient en mémoire côté application
                ok, data2 = c.uid("FETCH", uid, "(BODY.PEEK[])"); raw = next((x[1] for x in data2 if isinstance(x, tuple)), None)
                try:
                    out.append(parse(raw, uid) if raw else {"uid": uid, "error": "message illisible"})
                except Exception as e:
                    out.append({"uid": uid, "error": f"message illisible : {type(e).__name__}"})
            return {"messages": out}
        if order["op"] == "done":
            uids = ",".join(str(int(u)) for u in order["uids"])
            c.uid("STORE", uids, "+FLAGS", r"(\Seen)")
            if box.get("done_folder"):
                target = mutf7(box["done_folder"]); c.create(target); ok, _ = c.uid("COPY", uids, target)
                if ok == "OK":
                    c.uid("STORE", uids, "+FLAGS", r"(\Deleted)"); c.uid("EXPUNGE", uids) if "UIDPLUS" in c.capabilities else c.expunge()
            return {}
        raise Fail("ordre inconnu")
    finally:
        try:
            c.logout()
        except Exception:
            pass


if __name__ == "__main__":
    try:
        result = {"ok": True, **main()}
    except Fail as e:
        result = {"ok": False, "error": str(e)}
    except Exception as e:
        result = {"ok": False, "error": f"{type(e).__name__} : {str(e)[:200]}"}
    json.dump(clean(result), sys.stdout)

#!/usr/bin/env python3
"""Relève une boîte aux lettres IMAP. Entrée : un ordre JSON sur l'entrée standard ; sortie : un résultat JSON.

Python lit IMAP et MIME bien mieux que PHP ne le peut sans extension. Les secrets passent par l'entrée standard, jamais par la ligne de commande.
"""
import base64, email, email.policy, email.utils, html, html.parser, imaplib, json, re, ssl, sys, time, urllib.parse, urllib.request

MAX_FILE, MAX_FILES, MAX_MESSAGE = 20 * 1024 * 1024, 12, 40 * 1024 * 1024
MAX_BATCH = 45 * 1024 * 1024
SCOPES = {"oauth_ms": "https://outlook.office365.com/.default", "oauth_google": "https://mail.google.com/"}


class Fail(Exception):
    pass


class Text(html.parser.HTMLParser):
    """Texte d'un message HTML, paragraphes conservés."""
    def __init__(self):
        super().__init__(); self.out, self.skip = [], 0

    def handle_starttag(self, tag, attrs):
        if tag in ("script", "style", "head", "title"): self.skip += 1
        if tag in ("br", "p", "div", "tr", "li", "h1", "h2", "h3", "blockquote"): self.out.append("\n")
        # Repères des réponses citées par Outlook et Gmail
        a = dict(attrs)
        if a.get("id") in ("divRplyFwdMsg", "appendonsend") or "gmail_quote" in (a.get("class") or ""): self.out.append("\n\x00\n")

    def handle_endtag(self, tag):
        if tag in ("script", "style", "head", "title"): self.skip = max(0, self.skip - 1)
        if tag in ("p", "div", "tr", "table"): self.out.append("\n")

    def handle_data(self, data):
        if not self.skip: self.out.append(re.sub(r"\s+", " ", data))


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


def own_text(text):
    """Retire ce que la personne a cité : seule sa réponse est utile dans le ticket."""
    keep = []
    for line in text.replace("\r", "").split("\n"):
        s = line.strip()
        if "\x00" in line or re.match(r"^(-{2,}\s*(original message|message d'origine|message transféré|forwarded message)|_{10,}$)", s, re.I) \
                or re.match(r"^(le|on|am|el)\b.{6,200}\b(a écrit|wrote|schrieb|escribió)\s*:?$", s, re.I) or re.match(r"^\*?(de|from|von)\s*:\*?\s.*@", s, re.I):
            break
        if not s.startswith(">"):
            keep.append(line.rstrip())
    # « Le … a écrit : » coupé sur deux lignes par certaines messageries
    out = re.sub(r"\n(Le|On) [^\n]{5,200}\n[^\n]{0,120}(a écrit|wrote)\s*:\s*$", "", "\n".join(keep))
    return re.sub(r"\n{3,}", "\n\n", out).strip()


def dmarc(header):
    """Verdict DMARC du serveur. Textes entre guillemets et commentaires retirés : l'expéditeur y glisse ce qu'il veut."""
    header = re.sub(r'"(?:\\.|[^"\\])*"?', "", header)
    while (short := re.sub(r"\([^()]*\)", " ", header)) != header:
        header = short
    for part in header.split(";")[1:]:
        if m := re.match(r"\s*dmarc\s*=\s*(\w+)", part, re.I):
            return m[1].lower()
    return "none" if header.strip() else ""


def clean(x):
    """Aucun demi-caractère : JSON les accepte, PHP les refuse en bloc."""
    if isinstance(x, str):
        return x.encode("utf-8", "replace").decode()
    return {k: clean(v) for k, v in x.items()} if isinstance(x, dict) else [clean(v) for v in x] if isinstance(x, list) else x


def parse(raw, uid):
    m = email.message_from_bytes(raw, policy=email.policy.default)
    h = lambda k: re.sub(r"\s+", " ", str(m.get(k, "") or "")).strip()
    name, sender = email.utils.parseaddr(h("From"))
    plain, rich, files = "", "", []
    for part in m.walk():
        if part.is_multipart():
            continue
        kind, filename = part.get_content_type(), part.get_filename()
        if kind in ("text/plain", "text/html") and not filename and part.get_content_disposition() != "attachment":
            try:
                body = part.get_content()
            except (LookupError, ValueError):
                body = (part.get_payload(decode=True) or b"").decode("utf-8", "replace")
            if kind == "text/plain": plain += body
            else: rich += body
            continue
        data = part.get_payload(decode=True) or b""
        # Les petites images incorporées sont des logos de signature
        if not data or len(data) > MAX_FILE or (part.get("Content-ID") and kind.startswith("image/") and len(data) < 12000):
            continue
        if len(files) < MAX_FILES:
            files.append({"name": filename or "piece-jointe", "data": base64.b64encode(data).decode()})
    if not plain.strip() and rich:
        t = Text(); t.feed(rich); plain = "".join(t.out)
    # Seul le premier résultat compte : il est posé par notre serveur, les suivants peuvent venir de l'expéditeur
    auth = str((m.get_all("Authentication-Results") or [""])[0])
    auto = h("Auto-Submitted").lower() not in ("", "no") or h("Precedence").lower() in ("bulk", "junk", "list", "auto_reply") or bool(h("List-Id") or h("X-Autoreply") or h("X-Autorespond")) or sender.lower().startswith(("mailer-daemon@", "postmaster@")) or h("Return-Path") == "<>"
    try:
        date = int(email.utils.parsedate_to_datetime(h("Date")).timestamp()); date = date if 946684800 <= date <= time.time() + 86400 else int(time.time())
    except (ValueError, TypeError, OverflowError):
        date = int(time.time())
    return {"uid": uid, "message_id": h("Message-ID")[:250], "references": re.findall(r"<[^<>\s]+>", h("References") + " " + h("In-Reply-To"))[-40:], "from": sender.lower(), "from_name": name[:200], "to": [a for _, a in email.utils.getaddresses([h("To"), h("Cc")])][:50], "subject": h("Subject")[:250], "date": date,
            "text": re.sub(r"\n{3,}", "\n\n", plain.replace("\x00", "").replace("\r", "")).strip()[:60000], "reply": own_text(plain)[:60000], "files": files, "auto": auto, "dmarc": dmarc(auth)}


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
                    out.append({"uid": uid, "error": "message de plus de 40 Mo"}); continue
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

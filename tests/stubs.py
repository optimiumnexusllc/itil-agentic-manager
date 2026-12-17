#!/usr/bin/env python3
"""Services factices pour les tests de la suite : messagerie (SMTP, SMTPS, STARTTLS), webhook, moteur d'IA (API Ollama).

Le faux moteur répond par des règles simples et prévisibles : il vérifie la mécanique des agents, pas la qualité d'un modèle.
GET /mails rend les e-mails reçus ; POST /mode {"down": true} simule une panne du moteur.
"""
import base64, email, hashlib, html, json, math, re, socketserver, ssl, sys, threading, unicodedata, urllib.parse
from email import policy
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

MAILS, HOOKS, SIGNED, STATE = [], [], [], {"down": False}
ACCOUNT = ("itil@suite.test", "Smtp-Secret-1")


def words(text):
    text = unicodedata.normalize("NFD", text.lower()).encode("ascii", "ignore").decode()
    return [w for w in re.findall(r"[a-z]{4,}", text)]


def embed(text):
    v = [0.0] * 256
    for w in words(text):
        v[int(hashlib.md5(w[:6].encode()).hexdigest(), 16) % 256] += 1
    n = math.sqrt(sum(x * x for x in v)) or 1
    return [x / n for x in v]


def answer(schema, prompt):
    props, out = schema["properties"], {}
    tickets = re.findall(r"<ticket>(.*?)</ticket>", prompt, re.S)
    best = None
    if "categorie" in props:
        lines = re.findall(r"^(C\d+) : (.*)$", prompt, re.M)
        score = lambda t: len(set(words(t)) & set(words(tickets[0])))
        best = max(lines, key=lambda l: (score(l[1]), l[0])) if lines else None
        out["categorie"] = best[0] if best and score(best[1]) else "aucune"
    for key, d in props.items():
        if key in out:
            continue
        if key == "equipe":
            out[key] = d["enum"][0]
        elif key == "meme_probleme":
            out[key] = True
        elif key == "sources":
            out[key] = [d["items"]["enum"][0]]
        elif key == "confiance":
            out[key] = 92
        elif "enum" in d:
            out[key] = d["enum"][-2]
        else:
            out[key] = {"string": f"{key} factice, boîte de messagerie pleine, archiver", "boolean": True, "integer": 1, "array": []}[d["type"]]
    return out


class Http(BaseHTTPRequestHandler):
    def reply(self, data, code=200):
        body = json.dumps(data).encode()
        self.send_response(code); self.send_header("Content-Type", "application/json"); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)

    def do_GET(self):
        if self.path == "/mails":
            return self.reply(MAILS)
        if self.path.startswith("/v1/vulns/"):
            fixed = [{"introduced": "0"}] + ([{"fixed": "3.0.13-0ubuntu3.5"}] if "1111" in self.path else [])
            return self.reply({"id": self.path.split("/")[-1], "upstream": ["CVE-" + self.path.split("CVE-")[-1]], "details": "Faille <script>x</script>", "published": "2026-11-02T00:00:00Z", "severity": [{"type": "CVSS_V3", "score": "CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H"}, {"type": "Ubuntu", "score": "high"}], "affected": [{"package": {"ecosystem": "Ubuntu:24.04:LTS", "name": "openssl"}, "ranges": [{"events": fixed}]}]})
        if self.path.startswith("/rest/json/cves"):
            hit = "firefox:128.0" in urllib.parse.unquote(self.path)
            return self.reply({"totalResults": int(hit), "vulnerabilities": [{"cve": {"id": "CVE-2026-3333", "published": "2026-11-03T00:00:00", "descriptions": [{"lang": "en", "value": "Use after free"}], "metrics": {"cvssMetricV31": [{"cvssData": {"baseScore": 6.5}}]}, "configurations": [{"nodes": [{"cpeMatch": [{"criteria": "cpe:2.3:a:mozilla:firefox:*:*", "versionEndExcluding": "129.0"}]}]}]}}] if hit else []})
        if self.path == "/kev":
            return self.reply({"vulnerabilities": [{"cveID": "CVE-2026-3333"}]})
        if self.path == "/signed":
            return self.reply(SIGNED)
        if self.path == "/hooks":
            return self.reply(HOOKS)
        if STATE["down"]:
            return self.reply({"error": "panne simulee"}, 503)
        self.reply({"models": [{"name": "factice:latest"}, {"name": "factice-embed:latest"}]})

    def do_POST(self):
        raw = self.rfile.read(int(self.headers["Content-Length"])); data = json.loads(raw)
        if self.path == "/mode":
            STATE.update(data); return self.reply(STATE)
        if self.path == "/v1/querybatch":  # base OSV : openssl 3.0.13-0ubuntu3.1 est vulnérable, 3.0.13-0ubuntu3.5 ne l'est plus
            return self.reply({"results": [{"vulns": [{"id": i} for i in ("UBUNTU-CVE-2026-1111", "USN-1-1", "UBUNTU-CVE-2026-2222")]} if q["package"]["name"] == "openssl" and q["version"].endswith("3.1") else {} for q in data["queries"]]})
        if self.path == "/hook":
            HOOKS.append(data); SIGNED.append({"body": raw.decode(), "signature": self.headers.get("X-Signature")}); return self.reply({})
        if STATE["down"]:
            return self.reply({"error": "panne simulee"}, 503)
        if self.path == "/api/embed":
            return self.reply({"embeddings": [embed(data["input"])]})
        self.reply({"message": {"content": json.dumps(answer(data["format"], data["messages"][-1]["content"]))}})

    def log_message(self, *a):
        pass


class Smtp(socketserver.StreamRequestHandler):
    mode, context = "none", None  # none : sans compte ; ssl et tls : compte exigé, chiffrement obligatoire

    def handle(self):
        say = lambda s: self.wfile.write((s + "\r\n").encode())
        secure, known = self.mode == "ssl", self.mode == "none"
        if secure:
            try:
                self.request = self.context.wrap_socket(self.request, server_side=True); self.setup()
            except OSError:
                return
        say("220 test"); to = []
        while raw := self.rfile.readline():
            line = raw.decode(errors="replace").strip(); cmd = line[:4].upper()
            if cmd == "EHLO" and self.mode != "none":
                say("250-test"); say("250 AUTH PLAIN LOGIN" if secure else "250 STARTTLS")
            elif cmd == "STAR" and self.mode == "tls":
                say("220 go")
                try:
                    self.request = self.context.wrap_socket(self.request, server_side=True); self.setup(); secure = True
                except OSError:
                    return
            elif cmd == "AUTH" and secure:
                kind, *rest = line[5:].split()
                if kind == "PLAIN":
                    got = tuple(base64.b64decode(rest[0]).decode().split("\0")[1:])
                else:
                    if rest:
                        user = rest[0]
                    else:
                        say("334 VXNlcm5hbWU6"); user = self.rfile.readline().decode().strip()
                    say("334 UGFzc3dvcmQ6"); got = (base64.b64decode(user).decode(), base64.b64decode(self.rfile.readline()).decode())
                known = got == ACCOUNT; say("235 ok" if known else "535 identifiants refuses")
            elif cmd in ("MAIL", "RCPT", "DATA") and not known:
                say("530 authentification requise")
            elif cmd == "RCPT":
                to.append(re.search(r"<(.*?)>", line).group(1)); say("250 ok")
            elif cmd == "DATA":
                say("354 go"); buf = []
                for l in self.rfile:
                    if l == b".\r\n":
                        break
                    buf.append(l[1:] if l.startswith(b"..") else l)
                m = email.message_from_bytes(b"".join(buf), policy=policy.default)
                part = m.get_body(("html", "plain"))
                MAILS.append({"to": to, "subject": str(m["subject"]), "auto": str(m["Auto-Submitted"]), "files": [[a.get_filename(), len(a.get_content())] for a in m.iter_attachments()], "raw": part.get_content() if part else "", "body": html.unescape(part.get_content()) if part else ""}); to = []; say("250 ok")
            elif cmd == "QUIT":
                say("221 bye"); return
            else:
                say("250 ok")


if __name__ == "__main__":
    http, smtp = int(sys.argv[1]), int(sys.argv[2])
    socketserver.ThreadingTCPServer.allow_reuse_address = True
    servers = [(smtp, "none")]
    if len(sys.argv) > 4:  # certificat et clé : SMTPS et STARTTLS sur les deux ports suivants
        Smtp.context = ssl.create_default_context(ssl.Purpose.CLIENT_AUTH); Smtp.context.load_cert_chain(sys.argv[3], sys.argv[4])
        servers += [(smtp + 1, "ssl"), (smtp + 2, "tls")]
    for port, mode in servers:
        s = socketserver.ThreadingTCPServer(("0.0.0.0", port), type("Smtp", (Smtp,), {"mode": mode})); threading.Thread(target=s.serve_forever, daemon=True).start()
    ThreadingHTTPServer(("0.0.0.0", http), Http).serve_forever()

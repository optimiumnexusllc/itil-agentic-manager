#!/usr/bin/env python3
"""Fournisseur OpenID Connect factice. GET /next?… règle le prochain jeton ; /authorize renvoie aussitôt un code.

Les variantes (signature d'un autre, mauvais destinataire, alg none, nonce rejoué…) servent à vérifier ce que l'application refuse.
"""
import base64, hashlib, http.server, json, sys, time, urllib.parse
from cryptography.hazmat.primitives import hashes, hmac
from cryptography.hazmat.primitives.asymmetric import padding, rsa

PORT, ISSUER = int(sys.argv[1]), sys.argv[2]
KEY, OTHER = (rsa.generate_private_key(public_exponent=65537, key_size=2048) for _ in range(2))
CODES, NEXT = {}, {}
b64 = lambda b: base64.urlsafe_b64encode(b).rstrip(b"=").decode()
num = lambda n: b64(n.to_bytes((n.bit_length() + 7) // 8, "big"))


def sign(claims, attack):
    head = {"alg": {"none": "none", "hs256": "HS256"}.get(attack, "RS256"), "kid": "k1", "typ": "JWT"}
    body = b64(json.dumps(head).encode()) + "." + b64(json.dumps(claims).encode())
    if attack == "none": return body + "."
    if attack == "hs256":  # clé publique prise pour un secret partagé
        h = hmac.HMAC(num(KEY.public_key().public_numbers().n).encode(), hashes.SHA256()); h.update(body.encode()); return body + "." + b64(h.finalize())
    return body + "." + b64((OTHER if attack == "key" else KEY).sign(body.encode(), padding.PKCS1v15(), hashes.SHA256()))


class Idp(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass

    def reply(self, data, code=200):
        b = json.dumps(data).encode(); self.send_response(code); self.send_header("Content-Type", "application/json"); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)

    def do_GET(self):
        u = urllib.parse.urlsplit(self.path); q = dict(urllib.parse.parse_qsl(u.query))
        if u.path == "/next":
            NEXT.clear(); NEXT.update(json.loads(q["set"])); return self.reply({})
        if u.path == "/.well-known/openid-configuration":
            return self.reply({"issuer": ISSUER, "authorization_endpoint": ISSUER + "/authorize", "token_endpoint": ISSUER + "/token", "jwks_uri": ISSUER + "/jwks"})
        if u.path == "/jwks":
            n = KEY.public_key().public_numbers(); return self.reply({"keys": [{"kty": "RSA", "kid": "k1", "use": "sig", "n": num(n.n), "e": num(n.e)}]})
        if u.path == "/authorize":
            code = b64(hashlib.sha256(str(time.time()).encode()).digest()); CODES[code] = q
            self.send_response(302); self.send_header("Location", q["redirect_uri"] + "&" + urllib.parse.urlencode({"code": code, "state": q["state"]})); self.end_headers(); return
        self.reply({}, 404)

    def do_POST(self):
        p = dict(urllib.parse.parse_qsl(self.rfile.read(int(self.headers["Content-Length"])).decode())); q = CODES.pop(p.get("code"), None)
        if not q or p.get("client_secret") != "Sso-Secret-1" or b64(hashlib.sha256(p.get("code_verifier", "").encode()).digest()) != q["code_challenge"]:
            return self.reply({"error": "invalid_grant", "error_description": "code ou PKCE refuse"}, 400)
        attack, now = NEXT.get("attack", ""), int(time.time())
        claims = {"iss": ISSUER, "aud": q["client_id"], "sub": "s1", "nonce": q["nonce"], "iat": now, "exp": now + 300, **NEXT.get("claims", {})}
        claims.update({"aud": {"aud": "autre-application"}, "nonce": {"nonce": "rejoue"}, "expired": {"exp": now - 600}, "iss": {"iss": "https://pirate.test"}}.get(attack, {}))
        self.reply({"access_token": "x", "token_type": "Bearer", "id_token": sign(claims, attack)})


http.server.ThreadingHTTPServer(("0.0.0.0", PORT), Idp).serve_forever()

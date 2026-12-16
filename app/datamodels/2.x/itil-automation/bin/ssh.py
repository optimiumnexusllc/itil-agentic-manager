#!/usr/bin/env python3
"""Exécute une commande préparée sur une machine, par SSH. Ordre JSON sur l'entrée standard, résultat JSON en sortie."""
import base64, hashlib, io, json, socket, sys, time


def fingerprint(key):
    return "SHA256:" + base64.b64encode(hashlib.sha256(key.asbytes()).digest()).decode().rstrip("=")


def main():
    import paramiko
    o = json.load(sys.stdin); seen = {}

    class Pinned(paramiko.MissingHostKeyPolicy):
        # Avant toute authentification : une machine inconnue ou dont la clé a changé ne reçoit ni compte ni commande
        def missing_host_key(self, client, hostname, key):
            seen["key"] = fingerprint(key)
            if o["op"] == "run" and seen["key"] != o["hostkey"]:
                raise paramiko.SSHException("la clé de cette machine n'est pas celle qui a été acceptée")
            if o["op"] == "key":
                raise paramiko.SSHException("lecture seule")

    key = None
    if o.get("key"):
        for kind in (paramiko.Ed25519Key, paramiko.ECDSAKey, paramiko.RSAKey):
            try:
                key = kind.from_private_key(io.StringIO(o["key"]), password=o.get("password") or None); break
            except (paramiko.SSHException, ValueError):
                continue
        if key is None:
            return {"ok": False, "error": "clé privée illisible"}
    client = paramiko.SSHClient(); client.set_missing_host_key_policy(Pinned())
    try:
        client.connect(o["host"], int(o.get("port") or 22), o.get("username") or "x", password=None if key else o.get("password") or "x", pkey=key, timeout=12, banner_timeout=15, auth_timeout=15, allow_agent=False, look_for_keys=False)
    except (paramiko.SSHException, OSError) as e:
        return {"ok": True, "hostkey": seen["key"]} if o["op"] == "key" and "key" in seen else {"ok": False, "error": str(e)[:300]}
    try:
        channel = client.get_transport().open_session(); channel.settimeout(2); channel.set_combine_stderr(True); channel.exec_command(o["command"])
        out, end = b"", time.monotonic() + min(int(o.get("limit", 120)), 280)
        while time.monotonic() < end:
            try:
                part = channel.recv(65536)
                if not part:
                    break
                out = (out + part)[:60000]
            except socket.timeout:
                if channel.exit_status_ready():
                    break
        # La sortie se ferme parfois juste avant que le code de retour n'arrive
        if not channel.status_event.wait(max(3, end - time.monotonic())):
            return {"ok": False, "error": "toujours en cours à la fin du délai : vérifiez sur la machine", "output": out.decode("utf-8", "replace")}
        return {"ok": True, "code": channel.recv_exit_status(), "output": out.decode("utf-8", "replace")}
    finally:
        client.close()


if __name__ == "__main__":
    try:
        result = main()
    except Exception as e:
        result = {"ok": False, "error": f"{type(e).__name__} : {str(e)[:200]}"}
    json.dump(result, sys.stdout)

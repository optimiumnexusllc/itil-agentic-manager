#!/usr/bin/env python3
"""Installe l'agent d'inventaire sur cette machine, reçoit ses relevés, les contrôle, puis le retire. À lancer en administrateur."""
import json, pathlib, platform, subprocess, sys, threading
from http.server import BaseHTTPRequestHandler, HTTPServer

sys.stdout.reconfigure(encoding="utf-8"); sys.stderr.reconfigure(encoding="utf-8")
GOT, HOME = [], pathlib.Path(__file__).resolve().parent.parent / "suite/modules/itil-inventory/agents"


class Server(BaseHTTPRequestHandler):
    def do_POST(self):
        d = json.loads(self.rfile.read(int(self.headers["Content-Length"])).decode()); GOT.append((self.headers["X-Token"], d))
        body = json.dumps({"ok": True, "data": {"token": "b" * 48} if d["action"] == "enroll" else {"software": 1, "ci": 0}}).encode()
        self.send_response(200); self.send_header("Content-Type", "application/json"); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)

    def log_message(self, *a):
        pass


def agent(*args):
    cmd = ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", str(HOME / "agent.ps1")] if platform.system() == "Windows" else ["sh", str(HOME / "agent.sh")]
    r = subprocess.run([*cmd, *args], capture_output=True, timeout=400); out = (r.stdout + r.stderr).decode("utf-8", "replace")
    if r.returncode:
        sys.exit(f"{args[0]} : code {r.returncode}\n{out[-1500:]}")
    return out


server = HTTPServer(("127.0.0.1", 18999), Server); threading.Thread(target=server.serve_forever, daemon=True).start()
agent("install", "http://127.0.0.1:18999/", "a" * 48); count = len(GOT); agent("run"); agent("remove")
assert GOT[0][0] == "a" * 48 and GOT[0][1]["action"] == "enroll", "inscription avec la clé d'installation"
assert all(t == "b" * 48 for t, _ in GOT[1:]) and len(GOT) > count, "relevés envoyés avec le jeton de l'agent"
d = GOT[-1][1]; h, soft = d["hardware"], d["software"]
print(d["platform"], d["os"], "|", h["name"], h["vendor"], h["model"], h["cpu"], h["cpu_count"], h["ram_mb"], "|", len(h["interfaces"]), "interfaces |", len(soft), "logiciels")
for ok, label in ((len(d["machine_id"]) >= 8, "identifiant"), (d["os"]["name"] and d["os"]["version"], "système"), (h["name"], "nom"), (h["cpu_count"] > 0 and h["ram_mb"] > 500, "processeur ou mémoire"), (h["interfaces"] and all(len(i["mac"]) == 17 for i in h["interfaces"]), "interfaces"), (len(soft) >= 5 and all(len(x) == 3 and x[0] for x in soft), "logiciels")):
    assert ok, f"relevé incomplet : {label} {json.dumps(h)[:600]} {json.dumps(soft)[:400]}"
print("exemple :", soft[0])
print("agent installé, relevé, retiré")

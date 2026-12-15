#!/usr/bin/env python3
"""Petit réseau d'entreprise pour éprouver la découverte : un espace réseau Linux par équipement, reliés par de vrais ponts et un vrai routage.

Usage (root) : lab.py up | down | run <url> <jeton>. « run » lance le collecteur depuis un poste du réseau bureautique.
Vrais services : routage, ARP, snmpd, sshd. Imités : Windows (SMB2), page d'un téléphone, MIB que snmpd ne connaît pas.
"""
import http.server, json, os, pathlib, shutil, socket, socketserver, struct, subprocess, sys, threading, time, urllib.parse

DIR, HERE, ME = pathlib.Path("/tmp/itil-lab"), pathlib.Path(__file__).resolve().parent, pathlib.Path(__file__).resolve()
VLANS = {10: "Bureautique", 20: "Serveurs", 30: "Impression", 40: "Telephonie"}
COMMUNITY, V3 = "labo-lecture", ("itil", "Auth-labo-2026", "Priv-labo-2026")
Q, LLDP, ENT = ".1.3.6.1.2.1.17.", ".1.0.8802.1.1.2.1.", ".1.3.6.1.2.1.47.1.1.1.1."
oidmac = lambda m: ".".join(str(int(x, 16)) for x in m.split(":"))
MACS = {"coeur": "00:1b:54:00:10:01", "acces": "00:1b:54:00:20:01", "pc": "f8:b4:6a:00:00:11", "srv": "ac:1f:6b:00:00:21", "esx": "ac:1f:6b:00:00:22", "vm": "00:50:56:00:00:23", "nas": "00:11:32:00:00:24", "prn": "00:80:77:00:00:31", "tel": "80:5e:c0:00:00:41", "mystere": "da:a1:19:00:00:12"}


def entity(serial, vendor, model):
    return {ENT + "5.1": ("integer", 3), ENT + "11.1": ("string", serial), ENT + "12.1": ("string", vendor), ENT + "13.1": ("string", model)}


CORE = {**{Q + f"7.1.2.2.1.2.{v}.{oidmac(MACS[m])}": ("integer", p) for m, v, p in (("acces", 10, 1), ("pc", 10, 1), ("srv", 20, 2), ("esx", 20, 3), ("vm", 20, 3), ("nas", 20, 4), ("prn", 30, 5))}, **entity("FOC2233L0AB", "Cisco Systems", "C9300-24T"), **{Q + f"7.1.4.3.1.1.{t}": ("string", n) for t, n in VLANS.items()},
        LLDP + "3.7.1.3.1": ("string", "te1"), LLDP + "4.1.1.5.0.1.1": ("octet", MACS["acces"].replace(":", " ")), LLDP + "4.1.1.7.0.1.1": ("string", "gi1"), LLDP + "4.1.1.9.0.1.1": ("string", "SW-ACCES-01"), LLDP + "4.1.1.10.0.1.1": ("string", "Cisco IOS"), LLDP + "4.2.1.3.0.1.1.1.4.10.77.10.2": ("integer", 2)}
# Commutateur d'accès : port de pont N => interface giN ; gi1 remonte au cœur
ACCESS = {**entity("FOC2233L0CD", "Cisco Systems", "C9200L-24P"), **{Q + f"7.1.4.3.1.1.{t}": ("string", VLANS[t]) for t in (10, 40)},
          **{Q + f"7.1.2.2.1.2.10.{oidmac(MACS[m])}": ("integer", p) for m, p in (("pc", 3), ("mystere", 4), ("coeur", 1))},
          LLDP + "3.7.1.3.1": ("string", "gi1"), LLDP + "4.1.1.5.0.1.1": ("octet", MACS["coeur"].replace(":", " ")), LLDP + "4.1.1.7.0.1.1": ("string", "te1"), LLDP + "4.1.1.9.0.1.1": ("string", "SW-COEUR-01"), LLDP + "4.2.1.3.0.1.1.1.4.10.77.10.1": ("integer", 2)}
ESX = {".1.3.6.1.4.1.6876.2.1.1.2.1": ("string", "srv-intranet"), ".1.3.6.1.4.1.6876.2.1.1.4.1": ("string", "ubuntu64Guest"), ".1.3.6.1.4.1.6876.2.1.1.5.1": ("integer", 4096), ".1.3.6.1.4.1.6876.2.1.1.6.1": ("string", "powered on"), ".1.3.6.1.4.1.6876.2.1.1.9.1": ("integer", 2), **entity("CZJ24500XY", "Dell Inc.", "PowerEdge R650")}
PRINTER = {".1.3.6.1.2.1.43.5.1.1.17.1": ("string", "E78210A9N123456")}
#        réseau, adresse, SNMP (objectID, description, services, MIB en plus)
HOSTS = {
    "acces": (10, "10.77.10.2", "SW-ACCES-01", ("1.3.6.1.4.1.9.1.2500", "Cisco IOS Software, C9200L Switch", 2, ACCESS)),
    "pc": (10, "10.77.10.50", "PC-COMPTA-07", None), "mystere": (10, "10.77.10.77", "", None),
    "srv": (20, "10.77.20.10", "srv-erp", None), "esx": (20, "10.77.20.11", "esx-01", ("1.3.6.1.4.1.6876.4.1", "VMware ESXi 8.0.2 build-22380479 VMware, Inc. x86_64", 72, ESX)),
    "vm": (20, "10.77.20.12", "srv-intranet", ("1.3.6.1.4.1.8072.3.2.10", "Linux srv-intranet 6.8.0-45-generic x86_64", 72, {})), "nas": (20, "10.77.20.20", "nas-archives", ("1.3.6.1.4.1.6574.1", "Linux nas-archives 4.4.302 Synology", 72, entity("2150RTR8K9", "Synology", "DS1522+"))),
    "prn": (30, "10.77.30.15", "IMP-RH", ("1.3.6.1.4.1.2435.2.3.9.1", "Brother NC-8900h, Firmware Ver.1.45", 72, PRINTER)), "tel": (40, "10.77.40.101", "", None),
}


def sh(cmd, check=True):
    return subprocess.run(cmd, shell=True, check=check, capture_output=True, text=True).stdout


def spawn(ns, *args, name=None):
    log = open(DIR / f"{ns}.log", "a")
    prefix = ["ip", "netns", "exec", "lab-" + ns]
    p = subprocess.Popen(prefix + (["unshare", "-u", "sh", "-c", 'hostname "$0"; exec "$@"', name] if name else []) + list(map(str, args)), stdout=log, stderr=log, stdin=subprocess.DEVNULL, start_new_session=True)
    with open(DIR / "pids", "a") as f:
        f.write(f"{p.pid}\n")


def snmpd(ns, name, oid, descr, services, extra, v3=False):
    d = DIR / ns
    d.mkdir(exist_ok=True)
    (d / "mib.json").write_text(json.dumps(extra))
    roots = sorted({next(r for r in (Q, LLDP, ENT, ".1.3.6.1.2.1.43.", ".1.3.6.1.4.1.6876.") if k.startswith(r)).rstrip(".") for k in extra})
    conf = [f"agentaddress udp:161", f"sysobjectid .{oid}", f"sysdescr {descr}", f"sysname {name}", f"sysservices {services}", "syslocation Siege, salle serveurs", "syscontact dsi@exemple.test"]
    conf += [f"createUser {V3[0]} SHA {V3[1]} AES {V3[2]}", f"rouser {V3[0]} priv .1"] if v3 else [f"rocommunity {COMMUNITY}"]
    conf += [f"pass_persist {r} {sys.executable} {ME} agent {d / 'mib.json'}" for r in roots]
    (d / "snmpd.conf").write_text("\n".join(conf) + "\n")
    spawn(ns, "env", f"SNMP_PERSISTENT_DIR={d}", "snmpd", "-f", "-LE", "4", "-C", "-c", d / "snmpd.conf", "-p", d / "snmpd.pid")


def up():
    down()
    DIR.mkdir()
    sh("ip netns add lab-coeur; ip netns add lab-collecteur")
    for t in VLANS:
        # Les ponts vivent dans l'espace du cœur de réseau : hors de portée du pare-feu de Docker, et adresse du VLAN portée par le pont, comme sur un vrai commutateur
        sh(f"ip -n lab-coeur link add vlan{t} address {MACS['coeur']} type bridge && ip -n lab-coeur addr add 10.77.{t}.1/24 dev vlan{t} && ip -n lab-coeur link set vlan{t} up")
    sh("ip netns exec lab-coeur sysctl -qw net.ipv4.ip_forward=1")
    for n, cidr in (("wan", "198.51.100.1/28"), ("vlan200", "10.200.0.1/16")):
        sh(f"ip -n lab-coeur link add {n} type bridge; ip -n lab-coeur addr add {cidr} dev {n}; ip -n lab-coeur link set {n} up")
    plug("collecteur", 10, "10.77.10.200/24", "ac:1f:6b:00:00:99", "eth0")
    for ns, (vlan, ip, name, snmp) in HOSTS.items():
        sh(f"ip netns add lab-{ns}")
        plug(ns, vlan, ip + "/24", MACS[ns], "vlan10" if ns == "acces" else "eth0")
        sh(f"ip -n lab-{ns} route add default via 10.77.{vlan}.1")
        if ns == "acces":
            ports(ns, snmp[3], "gi", {1: 10, 2: 10, 3: 10, 4: 40})
        if snmp:
            snmpd(ns, name, *snmp, v3=ns == "acces")
    ports("coeur", CORE, "te", {1: 10, 2: 20, 3: 20, 4: 20, 5: 30})
    snmpd("coeur", "SW-COEUR-01", "1.3.6.1.4.1.9.1.2494", "Cisco IOS Software, C9300 Switch Software, Version 17.9.4", 6, CORE)
    # Chemin du collecteur vers l'application, hors du réseau étudié
    sh("ip link add lab-app type veth peer name app netns lab-collecteur; ip addr add 172.30.255.1/30 dev lab-app; ip link set lab-app up; ip -n lab-collecteur addr add 172.30.255.2/30 dev app; ip -n lab-collecteur link set app up; ip -n lab-collecteur route add default via 10.77.10.1")
    for ns in ("pc", "nas", "prn", "tel"):
        spawn(ns, sys.executable, ME, "serve", ns)
    spawn("pc", sys.executable, ME, "smb", "PC-COMPTA-07", "22631")
    # Vrai sshd ; seul ce que la machine dit de son matériel est fourni, pour un résultat identique partout
    d = DIR / "srv"
    d.mkdir()
    sh(f"ssh-keygen -qt ed25519 -N '' -f {d}/host; ssh-keygen -qt ed25519 -N '' -f {d}/client; mkdir -p /run/sshd")
    (d / "sshd_config").write_text(f"Port 22\nHostKey {d}/host\nAuthorizedKeysFile {d}/client.pub\nPermitRootLogin prohibit-password\nStrictModes no\nUsePAM no\nPidFile {d}/sshd.pid\n")
    dmi = {"sys_vendor": "Dell Inc.", "product_name": "PowerEdge R450", "product_serial": "7XK4LM3", "chassis_type": "23"}
    (d / "start").write_text("set -e\nhostname srv-erp\nmount -t tmpfs none /sys/class\nmkdir -p /sys/class/dmi/id\n" + "".join(f"echo '{v}' > /sys/class/dmi/id/{k}\n" for k, v in dmi.items()) + f"printf '#!/bin/sh\\necho none\\n' > {d}/virt; chmod 755 {d}/virt\nif [ -e /usr/bin/systemd-detect-virt ]; then mount --bind {d}/virt /usr/bin/systemd-detect-virt; fi\nexec $(command -v sshd) -D -f {d}/sshd_config\n")
    spawn("srv", "unshare", "-um", "sh", d / "start")
    time.sleep(2)


def ports(ns, mib, prefix, vlans):
    """Ports physiques d'un commutateur, avec le VLAN de chacun."""
    for i, vlan in vlans.items():
        sh(f"ip -n lab-{ns} link add {prefix}{i} type bridge; ip -n lab-{ns} link set {prefix}{i} up")
        mib.update({Q + f"1.4.1.2.{i}": ("integer", int(sh(f"ip -n lab-{ns} -o link show {prefix}{i}").split(":")[0])), Q + f"7.1.4.5.1.1.{i}": ("gauge", vlan)})


def rekey():
    """Le serveur « réinstallé » : sshd redémarre avec une autre clé."""
    d = DIR / "srv"
    sh(f"kill $(cat {d}/sshd.pid); rm {d}/host {d}/host.pub; ssh-keygen -qt ed25519 -N '' -f {d}/host")
    spawn("srv", "unshare", "-um", "sh", d / "start")
    time.sleep(1)


def plug(ns, vlan, cidr, mac, dev):
    tag = f"l{ns[:8]}{vlan}"
    sh(f"ip -n lab-coeur link add {tag} type veth peer name {dev} netns lab-{ns} && ip -n lab-coeur link set {tag} master vlan{vlan} up && ip -n lab-{ns} link set {dev} address {mac} && ip -n lab-{ns} addr add {cidr} dev {dev} && ip -n lab-{ns} link set {dev} up && ip -n lab-{ns} link set lo up")


def down():
    if (DIR / "pids").exists():
        for pid in (DIR / "pids").read_text().split():
            sh(f"kill -TERM -- -{pid}", check=False)
        time.sleep(0.5)
    for ns in ["coeur", "collecteur", *HOSTS]:
        sh(f"ip netns del lab-{ns}", check=False)
    sh("ip link del lab-app", check=False)
    shutil.rmtree(DIR, ignore_errors=True)


def agent(path):
    """Protocole pass_persist de snmpd."""
    mib = {k: v for k, v in json.load(open(path)).items()}
    order = sorted(mib, key=lambda k: [int(x) for x in k.strip(".").split(".")])
    key = lambda k: [int(x) for x in k.strip(".").split(".")]
    line = lambda: sys.stdin.readline().strip()
    while True:
        cmd = line()
        if not cmd:
            return
        if cmd == "PING":
            print("PONG", flush=True)
            continue
        oid = line()
        hit = oid if cmd == "get" and oid in mib else next((k for k in order if key(k) > key(oid)), None) if cmd == "getnext" else None
        print(f"{hit}\n{mib[hit][0]}\n{mib[hit][1]}" if hit else "NONE", flush=True)


def serve(ns):
    """Ports et pages d'administration des équipements imités."""
    pages = {"nas": (5000, "nas-archives - Synology NAS"), "tel": (80, "Yealink SIP-T54W IP Phone"), "prn": (80, "Brother MFC-L8900CDW series")}
    ports = {"prn": [9100, 515], "tel": [5060], "pc": [135, 3389], "nas": [2049, 548]}[ns]
    socketserver.ThreadingTCPServer.allow_reuse_address = True
    for p in ports:
        threading.Thread(target=socketserver.ThreadingTCPServer(("0.0.0.0", p), socketserver.BaseRequestHandler).serve_forever, daemon=True).start()
    if ns not in pages:
        return threading.Event().wait()

    class Page(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            body = f"<html><head><title>{pages[ns][1]}</title></head></html>".encode()
            self.send_response(200); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
    http.server.ThreadingHTTPServer(("0.0.0.0", pages[ns][0]), Page).serve_forever()


def smb(name, build):
    """Ce que répond un Windows avant authentification : négociation SMB2 puis défi NTLMSSP portant nom et version."""
    class Handler(socketserver.BaseRequestHandler):
        def handle(self):
            for command in (0, 1):
                size = struct.unpack(">I", self.request.recv(4))[0]
                got = b""
                while len(got) < size:
                    got += self.request.recv(size - len(got))
                header = b"\xfeSMB" + struct.pack("<HHIHHIIQIIQ16s", 64, 1, 0xC0000016 if command else 0, command, 1, 1, 0, command, 0xFEFF, 0, 1, b"")
                if command == 0:
                    body = struct.pack("<HHHHI16s", 65, 1, 0x0210, 0, 0, b"\1" * 16) + b"\0" * 37
                else:
                    info = b"".join(struct.pack("<HH", k, len(v.encode("utf-16-le"))) + v.encode("utf-16-le") for k, v in ((2, "EXEMPLE"), (1, name), (4, "exemple.test"), (3, name.lower() + ".exemple.test"))) + b"\0" * 4
                    ntlm = b"NTLMSSP\0" + struct.pack("<IHHII", 2, 0, 0, 56, 0xA2898205) + b"\2" * 8 + b"\0" * 8 + struct.pack("<HHI", len(info), len(info), 56) + struct.pack("<BBH", 10, 0, int(build)) + b"\0\0\0\x0f" + info
                    body = struct.pack("<HHHH", 9, 0, 72, len(ntlm)) + ntlm
                self.request.sendall(struct.pack(">I", len(header + body)) + header + body)
    socketserver.ThreadingTCPServer.allow_reuse_address = True
    socketserver.ThreadingTCPServer(("0.0.0.0", 445), Handler).serve_forever()


def relay(port):
    class Handler(socketserver.BaseRequestHandler):
        def handle(self):
            with socket.create_connection(("172.30.255.1", int(port))) as out:
                def pump(a, b):
                    try:
                        while data := a.recv(65536):
                            b.sendall(data)
                        b.shutdown(socket.SHUT_WR)
                    except OSError:
                        pass
                t = threading.Thread(target=pump, args=(out, self.request), daemon=True); t.start()
                pump(self.request, out); t.join()
    socketserver.ThreadingTCPServer.allow_reuse_address = True
    socketserver.ThreadingTCPServer(("127.0.0.1", int(port)), Handler).serve_forever()


def credentials():
    return [{"type": "snmp2", "label": "Coeur et serveurs", "community": COMMUNITY, "scope": []}, {"type": "snmp3", "label": "Commutateurs", "username": V3[0], "auth_protocol": "SHA", "auth_password": V3[1], "priv_protocol": "AES", "priv_password": V3[2], "scope": ["10.77.10.0/24"]},
            {"type": "ssh", "label": "Serveurs Linux", "username": "root", "key": (DIR / "srv/client").read_text(), "scope": ["10.77.20.0/24"]}]


if __name__ == "__main__":
    action, args = sys.argv[1], sys.argv[2:]
    if action == "run":
        # L'application est jointe par la boucle locale du collecteur, comme dans l'installation en un seul serveur
        port = urllib.parse.urlsplit(args[0]).port
        spawn("collecteur", sys.executable, ME, "relay", port)
        time.sleep(1)
        env = {**os.environ, "COLLECTOR_URL": args[0], "COLLECTOR_TOKEN": args[1], "COLLECTOR_INSECURE": "1"}
        sys.exit(subprocess.run(["ip", "netns", "exec", "lab-collecteur", sys.executable, "-u", HERE.parent / "deploy/collector/collector.py", "--once"], env=env).returncode)
    if action == "credentials":
        print(json.dumps(credentials()))
    else:
        {"up": up, "down": down, "agent": agent, "serve": serve, "smb": smb, "relay": relay, "rekey": rekey}[action](*args)

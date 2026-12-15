#!/usr/bin/env python3
"""Collecteur de découverte réseau d'ITIL-AGENTIC-MANAGER.

Il interroge l'application pour savoir quoi faire, sonde le réseau depuis l'endroit où il tourne et renvoie ce qu'il a vu.
Il ne modifie rien sur le réseau : lecture SNMP, connexions TCP et commandes SSH de consultation seulement.

Variables : COLLECTOR_URL, COLLECTOR_TOKEN, COLLECTOR_CA (autorité de certification), COLLECTOR_INSECURE=1 (boucle locale seulement).
Sans dépendance hors de la bibliothèque standard ; les outils « snmpbulkwalk », « ip » et le module paramiko sont utilisés s'ils sont présents.
"""
import asyncio, concurrent.futures, ipaddress, json, os, platform, re, shutil, socket, ssl, struct, subprocess, sys, time, urllib.error, urllib.parse, urllib.request

VERSION = "1.0"
PORTS = [22, 23, 25, 53, 80, 88, 135, 139, 161, 389, 443, 445, 515, 548, 554, 631, 902, 1433, 1521, 2049, 3260, 3306, 3389, 5000, 5060, 5061, 5432, 5900, 5985, 6443, 8006, 8080, 8443, 9100, 27017]
WEB = {80, 443, 5000, 8006, 8080, 8443}
TLS = {443, 8006, 8443, 6443}


def log(*a):
    print(time.strftime("%H:%M:%S"), *a, flush=True)


# --------------------------------------------------------------------------- Échanges avec l'application
class Server:
    def __init__(self):
        self.url, self.token = os.environ["COLLECTOR_URL"], os.environ["COLLECTOR_TOKEN"]
        self.context = None
        host = urllib.parse.urlsplit(self.url).hostname or ""
        if self.url.startswith("https:"):
            self.context = ssl.create_default_context(cafile=os.environ.get("COLLECTOR_CA") or None)
            if os.environ.get("COLLECTOR_INSECURE") == "1":
                # Le certificat auto-signé n'est accepté que sur la machine elle-même : ailleurs, n'importe qui pourrait se faire passer pour l'application
                if not self.local(host):
                    sys.exit("COLLECTOR_INSECURE n'est admis que vers la boucle locale : indiquez COLLECTOR_CA.")
                self.context.check_hostname, self.context.verify_mode = False, ssl.CERT_NONE
        elif not self.local(host):
            log("ATTENTION : l'application est jointe sans chiffrement, les identifiants de découverte circulent en clair")

    @staticmethod
    def local(host):
        return host == "localhost" or host.startswith("127.") or host == "::1"

    def call(self, action, **data):
        req = urllib.request.Request(self.url, json.dumps({"action": action, **data}).encode(), {"Content-Type": "application/json", "X-Collector-Token": self.token, "User-Agent": "itil-collector/" + VERSION})
        try:
            with urllib.request.urlopen(req, timeout=90, context=self.context) as r:
                out = json.loads(r.read())
        except urllib.error.HTTPError as e:
            try:
                out = json.loads(e.read())
            except ValueError:
                raise RuntimeError(f"HTTP {e.code}")
        if not out.get("ok"):
            raise RuntimeError(out.get("error", "réponse inattendue"))
        return out["data"]


# --------------------------------------------------------------------------- SNMP (outils Net-SNMP)
class Snmp:
    def __init__(self, host, cred, timeout=2):
        self.host, self.cred, self.timeout = host, cred, timeout
        self.end = time.monotonic() + 240  # un équipement qui répond au compte-gouttes ne retient pas les autres

    def args(self):
        c = self.cred
        if c["type"] == "snmp3":
            level = "authPriv" if c.get("priv_password") else "authNoPriv" if c.get("auth_password") else "noAuthNoPriv"
            a = ["-v3", "-l", level, "-u", c["username"]]
            if c.get("auth_password"):
                a += ["-a", c.get("auth_protocol", "SHA"), "-A", c["auth_password"]]
            if c.get("priv_password"):
                a += ["-x", c.get("priv_protocol", "AES"), "-X", c["priv_password"]]
            return a
        return ["-v2c", "-c", c["community"]]

    def run(self, tool, oids, limit=60):
        # Les secrets passent par un fichier de configuration privé : la liste des processus est lisible par tous
        import tempfile
        limit = min(limit, self.end - time.monotonic())
        if limit <= 0:
            return {}
        with tempfile.TemporaryDirectory(prefix="itil-snmp-") as tmp:
            conf, args, a = [], [], self.args()
            names = {"-c": "defCommunity", "-u": "defSecurityName", "-A": "defAuthPassphrase", "-X": "defPrivPassphrase", "-a": "defAuthType", "-x": "defPrivType", "-l": "defSecurityLevel"}
            for flag, value in zip(a[1::2], a[2::2]):
                conf.append(f'{names[flag]} "{value}"' if flag in ("-c", "-A", "-X", "-u") else f"{names[flag]} {value}")
            with open(os.path.join(tmp, "snmp.conf"), "w") as f:
                os.chmod(f.fileno(), 0o600)
                f.write("\n".join(conf + ["mibs :"]) + "\n")
            env = {**os.environ, "SNMPCONFPATH": tmp, "SNMP_PERSISTENT_DIR": tmp, "LC_ALL": "C"}
            extra = ["-Cr25"] if tool == "snmpbulkwalk" else []
            try:
                r = subprocess.run([tool, a[0], *extra, "-One", "-OQ", "-t", str(self.timeout), "-r", "1", self.host, *oids], capture_output=True, env=env, timeout=limit)
            except subprocess.TimeoutExpired:
                return {}
            return self.parse(r.stdout.decode("utf-8", "replace"))

    @staticmethod
    def parse(text):
        out, key = {}, None
        for line in text.splitlines():
            m = re.match(r"^\.([\d.]+) = ?(.*)$", line)
            if m:
                key, value = m.group(1), m.group(2)
                if value.startswith(("No Such", "No more", "End of MIB")):
                    key = None
                    continue
                out[key] = value.strip()
            elif key:
                out[key] += "\n" + line
        return {k: v[1:-1] if len(v) > 1 and v[0] == v[-1] == '"' else v for k, v in out.items()}

    def get(self, *oids):
        return self.run("snmpget", oids, 15)

    def walk(self, oid, limit=60):
        prefix = oid + "."
        return {k[len(prefix):]: v for k, v in self.run("snmpbulkwalk", [oid], limit).items() if k.startswith(prefix)}


def mac(value):
    """Adresse matérielle au format aa:bb:cc:dd:ee:ff, quel que soit l'affichage de Net-SNMP."""
    v = value.strip().strip('"')
    parts = re.findall(r"[0-9A-Fa-f]{1,2}", v) if re.fullmatch(r"[0-9A-Fa-f: ]+", v) else []
    if len(parts) != 6 and len(v) == 6:
        parts = ["%02x" % (ord(c) & 255) for c in v]
    if len(parts) != 6:
        return ""
    m = ":".join(p.zfill(2).lower() for p in parts)
    return "" if m in ("00:00:00:00:00:00", "ff:ff:ff:ff:ff:ff") else m


def number(value, default=0):
    m = re.search(r"-?\d{1,18}", value or "")
    return int(m.group()) if m else default


def octets(value):
    v = value.strip().strip('"')
    if re.fullmatch(r"([0-9A-Fa-f]{2}\s*)+", v):
        return bytes.fromhex(re.sub(r"\s", "", v))
    return v.encode("latin-1", "replace")


def snmp_system(host, creds, timeout=2):
    """Premier identifiant SNMP accepté par l'équipement, avec sa description."""
    for cred in creds:
        if not allowed(cred, host) or not cred["type"].startswith("snmp"):
            continue
        s = Snmp(host, cred, timeout)
        r = s.get("1.3.6.1.2.1.1.1.0", "1.3.6.1.2.1.1.2.0", "1.3.6.1.2.1.1.5.0", "1.3.6.1.2.1.1.6.0", "1.3.6.1.2.1.1.7.0", "1.3.6.1.2.1.1.4.0")
        if r:
            g = lambda n: r.get(f"1.3.6.1.2.1.1.{n}.0", "")
            return s, {"descr": g(1)[:500], "oid": g(2).lstrip("."), "name": g(5), "location": g(6), "services": number(g(7)), "contact": g(4), "cred": cred["id"]}
    return None, None


def snmp_details(s, system):
    """Matériel, interfaces, adresses et, pour un équipement réseau, VLAN, voisins et tables de commutation."""
    out = {"system": system, "interfaces": [], "vlans": [], "neighbors": [], "arp": [], "fdb": [], "subnets": []}
    ent = {k: s.walk("1.3.6.1.2.1.47.1.1.1.1." + k, 25) for k in ("5", "11", "12", "13")} if system["oid"] else {}
    chassis = [i for i, c in ent.get("5", {}).items() if number(c) in (3, 11)] or list(ent.get("11", {}))[:1]
    for i in chassis:
        if ent["11"].get(i, "").strip():
            out["hardware"] = {"serial": ent["11"][i].strip(), "vendor": ent["12"].get(i, "").strip(), "model": ent["13"].get(i, "").strip()}
            break
    if len(chassis) > 1:
        out["stack"] = [ent["11"].get(i, "").strip() for i in chassis if ent["11"].get(i, "").strip()]
    printer = s.walk("1.3.6.1.2.1.43.5.1.1.17", 10)
    if printer:
        out["printer"] = True
        out.setdefault("hardware", {})["serial"] = next(iter(printer.values())).strip()
        kinds, names = s.walk("1.3.6.1.2.1.25.3.2.1.2", 10), s.walk("1.3.6.1.2.1.25.3.2.1.3", 10)
        model = next((names[i] for i, k in kinds.items() if k.endswith("1.3.6.1.2.1.25.3.1.5") and names.get(i)), "")
        if model:
            out["hardware"]["model"] = model[:120]
    r = s.get("1.3.6.1.2.1.25.2.2.0")
    memory = number(r.get("1.3.6.1.2.1.25.2.2.0", ""))
    if memory:
        out["ram_mb"] = round(memory / 1024)
        out["cpu_count"] = len(s.walk("1.3.6.1.2.1.25.3.3.1.2", 15))
    col = lambda oid: s.walk(oid, 60)
    names, descr, kinds, phys, high, speed, alias, oper = col("1.3.6.1.2.1.31.1.1.1.1"), col("1.3.6.1.2.1.2.2.1.2"), col("1.3.6.1.2.1.2.2.1.3"), col("1.3.6.1.2.1.2.2.1.6"), col("1.3.6.1.2.1.31.1.1.1.15"), col("1.3.6.1.2.1.2.2.1.5"), col("1.3.6.1.2.1.31.1.1.1.18"), col("1.3.6.1.2.1.2.2.1.8")
    ip_if, ip_mask = col("1.3.6.1.2.1.4.20.1.2"), col("1.3.6.1.2.1.4.20.1.3")
    base = {p: i for p, i in col("1.3.6.1.2.1.17.1.4.1.2").items()}
    pvid = {base.get(p, p): number(v) for p, v in col("1.3.6.1.2.1.17.7.1.4.5.1.1").items()}
    for i, d in descr.items():
        out["interfaces"].append({"index": i, "name": (names.get(i) or d)[:120], "descr": d[:200], "alias": alias.get(i, "")[:200], "type": number(kinds.get(i, "")), "mac": mac(phys.get(i, "")),
                                  "mbps": number(high.get(i, "")) or number(speed.get(i, "")) // 1000000, "up": number(oper.get(i, "")) == 1, "ips": [f"{ip}/{ip_mask.get(ip, '255.255.255.255')}" for ip, x in ip_if.items() if number(x) == number(i)], "vlan": pvid.get(i, 0)})
    label = {i["index"]: i["name"] for i in out["interfaces"]}
    for tag, name in list(col("1.3.6.1.2.1.17.7.1.4.3.1.1").items()) + [(k.split(".")[-1], v) for k, v in col("1.3.6.1.4.1.9.9.46.1.3.1.1.4").items()]:
        if 1 <= number(tag) <= 4094 and not (1002 <= number(tag) <= 1005 and "default" in name):
            out["vlans"].append({"tag": number(tag), "name": name[:100]})
    titles = {v["tag"]: v["name"] for v in out["vlans"]}
    for i in out["interfaces"]:
        m = re.search(r"(?:vlan|vl|irb\.|ve\s?|bvi)[\s\-_.]*(\d{1,4})\b", i["name"] + " " + i["descr"], re.I) or (re.search(r"\.(\d{1,4})$", i["name"]) if i["type"] in (135, 6, 53) else None)
        for cidr in i["ips"]:
            try:
                net = ipaddress.ip_interface(cidr)
            except ValueError:
                continue
            if net.network.prefixlen < 31 and not net.ip.is_loopback and not net.ip.is_link_local:
                out["subnets"].append({"cidr": str(net.network), "gateway": str(net.ip), "vlan": number(m.group(1)) if m else 0, "name": i["alias"] or titles.get(number(m.group(1)) if m else 0) or i["name"]})
    # Routes directement connectées : des réseaux sans adresse visible plus haut
    for k, t in col("1.3.6.1.2.1.4.24.4.1.6").items():
        p = k.split(".")
        if number(t) == 3 and len(p) >= 8:
            try:
                net = ipaddress.ip_network(f"{'.'.join(p[:4])}/{'.'.join(p[4:8])}", strict=False)
            except ValueError:
                continue
            if net.prefixlen < 31 and str(net) not in {x["cidr"] for x in out["subnets"]}:
                out["subnets"].append({"cidr": str(net), "gateway": "", "vlan": 0, "name": ""})
    seen = set()
    for k, v in col("1.3.6.1.2.1.4.22.1.2").items():
        m = mac(v)
        ip = ".".join(k.split(".")[1:])
        if m and ip not in seen:
            seen.add(ip)
            out["arp"].append([ip, m])
    for k, v in col("1.3.6.1.2.1.17.7.1.2.2.1.2").items():
        p = k.split(".")
        if len(p) == 7 and number(v):
            out["fdb"].append([":".join("%02x" % int(x) for x in p[1:]), label.get(base.get(str(number(v)), str(number(v))), str(number(v))), number(p[0])])
    if not out["fdb"]:
        for k, v in col("1.3.6.1.2.1.17.4.3.1.2").items():
            p = k.split(".")
            if len(p) == 6 and number(v):
                out["fdb"].append([":".join("%02x" % int(x) for x in p), label.get(base.get(str(number(v)), str(number(v))), str(number(v))), 0])
    lldp = {f: col("1.0.8802.1.1.2.1.4.1.1." + f) for f in ("5", "7", "8", "9", "10")}
    ports = col("1.0.8802.1.1.2.1.3.7.1.3")
    manage = {}
    for k in s.walk("1.0.8802.1.1.2.1.4.2.1.3", 30):
        p = k.split(".")
        if len(p) >= 9 and p[3] == "1" and p[4] == "4":
            manage[".".join(p[:3])] = ".".join(p[5:9])
    for k, name in lldp["9"].items():
        port = k.split(".")[1] if "." in k else ""
        out["neighbors"].append({"name": name[:200], "ip": manage.get(k, ""), "mac": mac(lldp["5"].get(k, "")), "port": ports[port] if ports.get(port) in label.values() else label.get(port) or ports.get(port, port), "remote_port": lldp["7"].get(k, "")[:100], "descr": lldp["10"].get(k, "")[:200]})
    for k, v in col("1.3.6.1.4.1.9.9.23.1.2.1.1.4").items():
        o = octets(v)
        if len(o) == 4:
            idx = k.split(".")
            g = lambda f: s.get(f"1.3.6.1.4.1.9.9.23.1.2.1.1.{f}.{k}").get(f"1.3.6.1.4.1.9.9.23.1.2.1.1.{f}.{k}", "")
            out["neighbors"].append({"name": g(6)[:200], "ip": ".".join(map(str, o)), "mac": "", "port": label.get(idx[0], idx[0]), "remote_port": g(7)[:100], "descr": g(8)[:200]})
    vms = col("1.3.6.1.4.1.6876.2.1.1.2")
    if vms:
        uuid, guest, mem, cpu, state = (col("1.3.6.1.4.1.6876.2.1.1." + f) for f in ("10", "4", "5", "9", "6"))
        out["vms"] = [{"name": n, "uuid": uuid.get(k, ""), "guest": guest.get(k, ""), "ram_mb": number(mem.get(k, "")), "cpu": number(cpu.get(k, "")), "on": "on" in state.get(k, "").lower()} for k, n in vms.items()]
    return out


# --------------------------------------------------------------------------- Sondes sans identifiant
def allowed(cred, ip):
    """Un identifiant n'est présenté qu'aux adresses pour lesquelles il a été donné."""
    scope = cred.get("scope") or []
    try:
        return not scope or any(ipaddress.ip_address(ip) in ipaddress.ip_network(n, strict=False) for n in scope)
    except ValueError:
        return False


def smb_identity(ip, timeout=3):
    """Nom, domaine et version de Windows (ou Samba), annoncés avant toute authentification (SMB2, NTLMSSP)."""
    def packet(command, body, message, session=0):
        header = b"\xfeSMB" + struct.pack("<HHIHHIIQIIQ16s", 64, 1, 0, command, 31, 0, 0, message, 0xFEFF, 0, session, b"")
        data = header + body
        return struct.pack(">I", len(data)) + data

    def read(sock):
        size = struct.unpack(">I", exactly(sock, 4))[0] & 0xFFFFFF
        return exactly(sock, min(size, 65536))
    try:
        with socket.create_connection((ip, 445), timeout) as sock:
            sock.settimeout(timeout)
            sock.sendall(packet(0, struct.pack("<HHHHI16sQ", 36, 2, 1, 0, 0, os.urandom(16), 0) + struct.pack("<HH", 0x0202, 0x0210), 0))
            read(sock)
            ntlm = b"NTLMSSP\0" + struct.pack("<IIHHIHHI", 1, 0xA2088207, 0, 0, 0, 0, 0, 0) + b"\x0a\x00\x00\x00\x00\x00\x00\x0f"
            token = der(0x60, b"\x06\x06\x2b\x06\x01\x05\x05\x02" + der(0xA0, der(0x30, der(0xA0, der(0x30, b"\x06\x0a\x2b\x06\x01\x04\x01\x82\x37\x02\x02\x0a")) + der(0xA2, der(0x04, ntlm)))))
            sock.sendall(packet(1, struct.pack("<HBBIIHHQ", 25, 0, 1, 1, 0, 88, len(token), 0) + token, 1))
            answer = read(sock)
        at = answer.find(b"NTLMSSP\0")
        if at < 0 or struct.unpack("<I", answer[at + 8:at + 12])[0] != 2:
            return None
        m = answer[at:]
        length, _, offset = struct.unpack("<HHI", m[40:48])
        out = {"build": ".".join(map(str, struct.unpack("<BBH", m[48:52]))) if len(m) >= 52 else ""}
        info, i = m[offset:offset + length], 0
        while i + 4 <= len(info):
            kind, size = struct.unpack("<HH", info[i:i + 4])
            if kind == 0:
                break
            key = {1: "netbios", 2: "netbios_domain", 3: "dns", 4: "domain"}.get(kind)
            if key:
                out[key] = info[i + 4:i + 4 + size].decode("utf-16-le", "replace")
            i += 4 + size
        return out
    except (OSError, struct.error, IndexError):
        return None


def der(tag, data):
    n = len(data)
    return bytes([tag]) + (bytes([n]) if n < 128 else b"\x82" + struct.pack(">H", n)) + data


def exactly(sock, n, seconds=6):
    data, end = b"", time.monotonic() + seconds
    while len(data) < n:
        if time.monotonic() > end:
            raise OSError("réponse trop lente")
        part = sock.recv(n - len(data))
        if not part:
            raise OSError("connexion fermée")
        data += part
    return data


def banner(ip, port, timeout=2):
    try:
        with socket.create_connection((ip, port), timeout) as sock:
            sock.settimeout(timeout)
            return sock.recv(200).decode("latin-1", "replace").strip()[:200]
    except OSError:
        return ""


def web_identity(ip, port, timeout=3):
    """Titre, en-tête Server et nom du certificat d'une page d'administration."""
    out = {}
    try:
        sock = socket.create_connection((ip, port), timeout)
        if port in TLS:
            ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
            ctx.check_hostname, ctx.verify_mode = False, ssl.CERT_NONE  # on lit ce qu'annonce un équipement, rien ne lui est confié
            ctx.set_ciphers("DEFAULT:@SECLEVEL=0")
            sock = ctx.wrap_socket(sock, server_hostname=ip)
            cert = sock.getpeercert(True)
            names = re.findall(rb"\x06\x03\x55\x04\x03[\x0c\x13\x14\x16\x1e].([\x20-\x7e]{2,100})", cert or b"")
            if names:
                out["cert"] = names[-1].decode("latin-1")
        with sock:
            sock.settimeout(timeout)
            sock.sendall(f"GET / HTTP/1.0\r\nHost: {ip}\r\nUser-Agent: itil-collector\r\n\r\n".encode())
            data, end = b"", time.monotonic() + 6
            while len(data) < 20000 and time.monotonic() < end:
                part = sock.recv(4096)
                if not part:
                    break
                data += part
        text = data.decode("utf-8", "replace")
        m = re.search(r"^server:\s*(.+)$", text, re.I | re.M)
        if m:
            out["server"] = m.group(1).strip()[:120]
        m = re.search(r"<title[^>]*>(.*?)</title>", text, re.I | re.S)
        if m:
            out["title"] = re.sub(r"\s+", " ", m.group(1)).strip()[:150]
    except (OSError, ssl.SSLError, ValueError):
        pass
    return out


INVENTORY = r"""export LC_ALL=C PATH=$PATH:/usr/sbin:/sbin
s() { echo "@@$1"; }
s os; cat /etc/os-release 2>/dev/null; s kernel; uname -srm; s host; hostname -f 2>/dev/null || hostname
s cpu; grep -m1 'model name' /proc/cpuinfo; nproc; s mem; grep MemTotal /proc/meminfo
for f in sys_vendor product_name product_serial chassis_type; do s $f; cat /sys/class/dmi/id/$f 2>/dev/null || sudo -n cat /sys/class/dmi/id/$f 2>/dev/null; done
s virt; systemd-detect-virt 2>/dev/null; s links; ip -o link 2>/dev/null; s addr; ip -o -4 addr 2>/dev/null
s vms; (qm list 2>/dev/null || sudo -n qm list 2>/dev/null) | tail -n +2; virsh -c qemu:///system list --all --name 2>/dev/null
s services; ss -Hltn 2>/dev/null | awk '{print $4}' | sed 's/.*://' | sort -un"""


def ssh_inventory(ip, creds, keys):
    """Inventaire d'un Linux par SSH, avec des commandes de consultation uniquement. Rend aussi la clé du serveur."""
    try:
        import base64, hashlib, io
        import paramiko
    except ImportError:
        return None, {}
    seen = {}

    class Pinned(paramiko.MissingHostKeyPolicy):
        # Appelée avant toute authentification : la première clé vue fait foi, une clé différente coupe court
        def missing_host_key(self, client, hostname, key):
            seen["hostkey"] = "SHA256:" + base64.b64encode(hashlib.sha256(key.asbytes()).digest()).decode().rstrip("=")
            if keys.get(ip) and keys[ip] != seen["hostkey"]:
                seen["hostkey_changed"] = True
                raise paramiko.SSHException("clé du serveur différente de celle déjà connue")
    for cred in creds:
        # Sans plage d'adresses, un mot de passe serait offert à n'importe quelle machine qui écoute sur le port 22
        if cred["type"] != "ssh" or not cred.get("scope") or not allowed(cred, ip):
            continue
        client = paramiko.SSHClient()
        client.set_missing_host_key_policy(Pinned())
        try:
            key = None
            if cred.get("key"):
                for kind in (paramiko.Ed25519Key, paramiko.ECDSAKey, paramiko.RSAKey):
                    try:
                        key = kind.from_private_key(io.StringIO(cred["key"]), cred.get("password") or None)
                        break
                    except (paramiko.SSHException, ValueError):
                        continue
            client.connect(ip, username=cred["username"], password=None if key else cred.get("password"), pkey=key, timeout=6, banner_timeout=6, auth_timeout=8, allow_agent=False, look_for_keys=False)
            _, stdout, _ = client.exec_command(INVENTORY, timeout=25)
            data, end = b"", time.monotonic() + 60
            while len(data) < 400000 and time.monotonic() < end and (part := stdout.channel.recv(65536)):
                data += part
            return {**parse_inventory(data.decode("utf-8", "replace")), "cred": cred["id"]}, seen
        except Exception as e:  # paramiko lève des exceptions très diverses : une machine récalcitrante n'arrête pas le balayage
            log(f"SSH {ip} : {type(e).__name__}")
        finally:
            client.close()
        if seen.get("hostkey_changed"):
            break
    return None, seen


def parse_inventory(text):
    parts = {}
    for chunk in text.split("@@")[1:]:
        name, _, body = chunk.partition("\n")
        parts[name.strip()] = body.strip()
    g = lambda k: parts.get(k, "").strip()
    release = dict(re.findall(r'^(\w+)="?([^"\n]*)"?$', g("os"), re.M))
    cpu = g("cpu").splitlines()
    out = {"os": release.get("NAME", ""), "os_version": release.get("VERSION_ID", ""), "os_pretty": release.get("PRETTY_NAME", ""), "kernel": g("kernel"), "name": g("host"),
           "cpu": cpu[0].split(":", 1)[-1].strip() if len(cpu) > 1 else "", "cpu_count": number(cpu[-1]) if cpu else 0, "ram_mb": number(g("mem")) // 1024,
           "vendor": g("sys_vendor"), "model": g("product_name"), "serial": g("product_serial"), "chassis": number(g("chassis_type")), "virt": g("virt"), "services": [number(x) for x in g("services").split() if x.isdigit()][:60]}
    if out["serial"].lower() in ("", "none", "not specified", "to be filled by o.e.m.", "default string", "system serial number", "0"):
        out["serial"] = ""
    addr = {}
    for m in re.finditer(r"^\d+:\s+(\S+)\s+inet (\S+)", g("addr"), re.M):
        addr.setdefault(m.group(1), []).append(m.group(2))
    out["interfaces"] = [{"name": m.group(1).split("@")[0], "mac": m.group(2), "ips": addr.get(m.group(1).split("@")[0], [])} for m in re.finditer(r"^\d+:\s+([^:]+):.*link/ether ([0-9a-f:]{17})", g("links"), re.M) if not re.match(r"(veth|docker|br-|virbr|tap|fwbr|fwpr|fwln)", m.group(1))]
    vms = []
    for line in g("vms").splitlines():
        m = re.match(r"^\s*(\d+)\s+(\S+)\s+(running|stopped|paused)\s+(\d+)", line)
        if m:
            vms.append({"name": m.group(2), "on": m.group(3) == "running", "ram_mb": int(m.group(4))})
        elif line.strip() and not re.match(r"^\s*(\d+\s|VMID)", line):
            vms.append({"name": line.strip(), "on": True})
    if vms:
        out["vms"] = vms
    return out


# --------------------------------------------------------------------------- Balayage d'un sous-réseau
async def tcp_open(ip, port, timeout, gate):
    async with gate:
        try:
            _, w = await asyncio.wait_for(asyncio.open_connection(ip, port), timeout)
            w.close()
            return port
        except ConnectionRefusedError:
            return -port  # refus : la machine existe
        except (OSError, asyncio.TimeoutError):
            return 0


def ping(ip):
    return subprocess.run(["ping", "-n", "-c", "1", "-W", "1", ip], capture_output=True).returncode == 0 if shutil.which("ping") else False


def arp_table():
    out = {}
    try:
        with open("/proc/net/arp") as f:
            for line in f.readlines()[1:]:
                c = line.split()
                if len(c) >= 4 and c[2] != "0x0":
                    m = mac(c[3])
                    if m:
                        out[c[0]] = m
    except OSError:
        pass
    return out


async def sweep(ips, rate):
    """Machines présentes : réponse au ping, port ouvert ou refus explicite."""
    loop, gate, out = asyncio.get_running_loop(), asyncio.Semaphore(rate), {}
    with concurrent.futures.ThreadPoolExecutor(min(64, rate)) as pool:
        pings = [loop.run_in_executor(pool, ping, ip) for ip in ips]
        quick = await asyncio.gather(*(asyncio.gather(*(tcp_open(ip, p, 1.0, gate) for p in (22, 80, 443, 445, 3389, 9100))) for ip in ips))
        for ip, up, q in zip(ips, await asyncio.gather(*pings), quick):
            if up or any(q):
                out[ip] = []
    table = arp_table()
    out.update({ip: [] for ip in ips if ip in table and ip not in out})
    full = await asyncio.gather(*(asyncio.gather(*(tcp_open(ip, p, 1.5, gate) for p in PORTS)) for ip in out))
    return {ip: sorted(p for p in r if p > 0) for ip, r in zip(list(out), full)}


def excluded(ip, job):
    try:
        return any(ipaddress.ip_address(ip) in ipaddress.ip_network(x, strict=False) for x in job.get("exclude", []))
    except ValueError:
        return True


def safe(function, fallback, *args):
    """Une machine au comportement étrange ne fait pas perdre le relevé des autres."""
    try:
        return function(*args)
    except Exception as e:
        log(f"{args[0]} : {type(e).__name__} {str(e)[:120]}")
        return fallback


def examine(ip, ports, creds, keys):
    h = {"ip": ip, "ports": ports}
    try:
        name = socket.gethostbyaddr(ip)[0]
        if name != ip:
            h["dns"] = name
    except OSError:
        pass
    s, system = snmp_system(ip, creds, 1)
    if s:
        h["snmp"] = snmp_details(s, system)
    if 445 in ports:
        smb = smb_identity(ip)
        if smb:
            h["smb"] = smb
    web = {str(p): w for p in ports if p in WEB for w in [web_identity(ip, p)] if w}
    if web:
        h["web"] = web
    if 22 in ports:
        h["ssh_banner"] = banner(ip, 22)
        inv, host = ssh_inventory(ip, creds, keys)
        h.update(host)
        if inv:
            h["ssh"] = inv
    return h


def scan(job):
    net = ipaddress.ip_network(job["cidr"])
    skip = [ipaddress.ip_network(x, strict=False) for x in job.get("exclude", [])]
    ips = [str(i) for i in net.hosts() if not any(i in x for x in skip)]
    start = time.time()
    found = asyncio.run(sweep(ips, max(16, min(400, int(job.get("rate", 120))))))
    log(f"{job['cidr']} : {len(found)} machine(s) sur {len(ips)} adresses")
    with concurrent.futures.ThreadPoolExecutor(12) as pool:
        hosts = list(pool.map(lambda x: safe(examine, {"ip": x[0], "ports": x[1]}, x[0], x[1], job["credentials"], job.get("hostkeys") or {}), found.items()))
    table = arp_table()
    # Derrière un routeur, les adresses matérielles ne se voient que dans sa table ARP
    if job.get("gateway") and not excluded(job["gateway"], job) and any(h["ip"] not in table for h in hosts):
        s, _ = snmp_system(job["gateway"], job["credentials"])
        if s:
            table = {**{".".join(k.split(".")[1:]): mac(v) for k, v in s.walk("1.3.6.1.2.1.4.22.1.2").items()}, **table}
    for h in hosts:
        if table.get(h["ip"]):
            h["mac"] = table[h["ip"]]
    return {"hosts": hosts, "addresses": len(ips), "seconds": round(time.time() - start)}


# --------------------------------------------------------------------------- Recherche des sous-réseaux et VLAN
def local_networks():
    """Réseaux du collecteur, sans les ponts de conteneurs, et sa passerelle."""
    nets, gateways = [], []
    try:
        for i in json.loads(subprocess.run(["ip", "-j", "-4", "addr"], capture_output=True, check=True).stdout):
            if re.match(r"^(lo|docker|br-|veth|virbr|cni|flannel|cali|tun|wg)", i["ifname"]):
                continue
            for a in i.get("addr_info", []):
                n = ipaddress.ip_interface(f"{a['local']}/{a['prefixlen']}")
                if n.network.prefixlen < 31 and not n.ip.is_link_local:
                    vlan = re.search(r"\.(\d{1,4})$|^vlan(\d{1,4})$", i["ifname"])
                    nets.append({"cidr": str(n.network), "gateway": "", "vlan": number(next(filter(None, vlan.groups()))) if vlan else 0, "name": "", "via": i["ifname"]})
        for r in json.loads(subprocess.run(["ip", "-j", "-4", "route"], capture_output=True, check=True).stdout):
            if "gateway" in r and r.get("dst") == "default":
                gateways.append(r["gateway"])
            elif "gateway" in r and "/" in r.get("dst", "") and ipaddress.ip_network(r["dst"]).is_private:
                nets.append({"cidr": r["dst"], "gateway": r["gateway"], "vlan": 0, "name": "", "via": "route"})
                gateways.append(r["gateway"])
    except (OSError, ValueError, subprocess.CalledProcessError, KeyError):
        pass
    return nets, list(dict.fromkeys(gateways))


def survey(job):
    """Part des routeurs et commutateurs connus, puis suit leurs voisins, dans la limite fixée."""
    nets, gateways = local_networks()
    for n in nets:
        n["source"] = "collecteur"
    queue = [(ip, 0) for ip in dict.fromkeys(job.get("seeds", []) + gateways) if not excluded(ip, job)]
    seen, devices = set(), []
    while queue and len(seen) < int(job.get("max_devices", 200)):
        batch = [x for x in queue[:12] if x[0] not in seen]
        queue = queue[12:]
        seen.update(ip for ip, _ in batch)
        with concurrent.futures.ThreadPoolExecutor(12) as pool:
            for (ip, depth), d in zip(batch, pool.map(lambda x: safe(survey_device, None, x[0], job["credentials"]), batch)):
                if d is None:
                    continue
                devices.append({"ip": ip, **d})
                nets += [{**n, "source": d["system"]["name"] or ip} for n in d["subnets"]]
                if depth < int(job.get("depth", 4)):
                    for n in d["neighbors"]:
                        try:
                            if n["ip"] and ipaddress.ip_address(n["ip"]).is_private and n["ip"] not in seen and not excluded(n["ip"], job):
                                queue.append((n["ip"], depth + 1))
                        except ValueError:
                            pass
    log(f"exploration : {len(devices)} équipement(s) SNMP, {len(nets)} réseau(x)")
    return {"subnets": nets, "devices": devices, "tried": len(seen)}


def survey_device(ip, creds):
    s, system = snmp_system(ip, creds)
    return snmp_details(s, system) if s else None


# --------------------------------------------------------------------------- Boucle principale
def main():
    once = "--once" in sys.argv
    server, wait = Server(), 30
    log(f"collecteur {VERSION}, application {server.url}")
    while True:
        busy = False
        try:
            nets, gateways = local_networks()
            answer = server.call("poll", version=VERSION, host=platform.node(), networks=[n["cidr"] for n in nets], gateways=gateways, snmp=bool(shutil.which("snmpbulkwalk")))
            wait = max(5, min(300, int(answer.get("wait", 30))))
            for job in answer["jobs"]:
                busy = True
                log(f"tâche {job['id']} : {job['type']} {job.get('cidr', '')}")
                try:
                    result = scan(job) if job["type"] == "scan" else survey(job)
                    hosts = result.pop("hosts", None)
                    if hosts is not None:
                        for i in range(0, len(hosts), 20):
                            server.call("hosts", job=job["id"], hosts=hosts[i:i + 20])
                    server.call("done", job=job["id"], result=result)
                except Exception as e:
                    log(f"tâche {job['id']} en échec : {e}")
                    server.call("failed", job=job["id"], error=f"{type(e).__name__} : {e}"[:500])
        except Exception as e:
            log(f"application injoignable ou refus : {e}")
            if once:
                return 1
        if once and not busy:
            return 0
        if not busy:
            time.sleep(wait)


if __name__ == "__main__":
    sys.exit(main())

#!/usr/bin/env python3
"""Tests de la suite contre une instance réelle, par les mêmes appels HTTP que le navigateur.

Usage : suite_test.py <url> <conteneur> <mot de passe admin>. Lance ses propres services factices un OpenLDAP (paquet slapd)
et un réseau simulé (tests/lab.py : root, paquets snmpd et openssh-server).
"""
import base64, http.cookiejar, json, os, pathlib, re, shutil, ssl, struct, subprocess, sys, tempfile, time, urllib.error, urllib.parse, urllib.request, zlib

URL, BOX, PWD = sys.argv[1].rstrip("/"), sys.argv[2], sys.argv[3]
HERE, HOST = pathlib.Path(__file__).resolve().parent, "host.docker.internal"
LLM, SMTP, LDAPS, LDAP = 21434, 2525, 2636, 2389
NOVERIFY = ssl.create_default_context(); NOVERIFY.check_hostname = False; NOVERIFY.verify_mode = ssl.CERT_NONE
count = 0


def check(cond, label, detail=""):
    global count
    if not cond:
        print(f"  ÉCHEC  {label} {detail}"); sys.exit(1)
    count += 1; print(f"  ok  {label}")


def php(*args):
    r = subprocess.run(["docker", "exec", BOX, "runuser", "-u", "www-data", "--", "php", "/tmp/suite-fixture.php", *map(str, args)], capture_output=True, text=True)
    if r.returncode:
        print(r.stdout[-1500:], r.stderr[-1500:]); sys.exit(f"échec de la préparation : {args}")
    return json.loads(r.stdout.strip().splitlines()[-1])


class Session:
    def __init__(self, login, password):
        self.o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=NOVERIFY), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())); self.token = {}
        self.login, self.password = login, password
        self.home = self.get("/pages/UI.php", dict(auth_user=login, auth_pwd=password, login_mode="form", loginop="login"))

    def get(self, path, data=None, headers={}):
        # La connexion répond par une redirection 307, à suivre avec les mêmes données
        req, body = URL + path, urllib.parse.urlencode(data).encode() if data else None
        for _ in range(4):
            try:
                return self.o.open(urllib.request.Request(req, body, headers)).read().decode()
            except urllib.error.HTTPError as e:
                if e.code != 307:
                    return e.read().decode()
        return ""

    def page(self, module, page="index.php"):
        html = self.get(f"/pages/exec.php?exec_module={module}&exec_page={page}&exec_env=production")
        m = re.search(r'"token":"(\w+)"', html)
        self.token[module] = m.group(1) if m else ""
        return html

    def call(self, module, action, page="index.php", token=None, **data):
        if module not in self.token:
            self.page(module, page)
        r = urllib.request.Request(f"{URL}/pages/exec.php?exec_module={module}&exec_page={page}&exec_env=production", json.dumps({"action": action, **data}).encode(), {"Content-Type": "application/json", "X-Its-Token": token if token is not None else self.token[module], "X-Combodo-Ajax": "true"})
        try:
            text = self.o.open(r).read().decode()
            return json.loads(text) if text.startswith("{") else {"ok": False, "error": "page " + text[:200]}
        except urllib.error.HTTPError as e:
            text = e.read().decode()
            return json.loads(text) if text.startswith("{") else {"ok": False, "error": f"{e.code} {text[:200]}"}

    def ok(self, module, action, **data):
        r = self.call(module, action, **data)
        if not r.get("ok"):
            print(f"  ÉCHEC  {module}/{action} : {r.get('error')}"); sys.exit(1)
        return r["data"]


def public(path, host=None):
    r = urllib.request.Request(URL + path, headers={"Host": host} if host else {})
    try:
        x = urllib.request.urlopen(r, context=NOVERIFY); return x.status, x.read().decode("utf-8", "replace"), x.headers
    except urllib.error.HTTPError as e:
        return e.code, "", e.headers


def stub(path, data=None):
    return json.loads(urllib.request.urlopen(urllib.request.Request(f"http://127.0.0.1:{LLM}{path}", json.dumps(data).encode() if data is not None else None)).read())


def png(color):
    chunk = lambda t, d: struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d))
    return base64.b64encode(b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 8, 8, 8, 2, 0, 0, 0)) + chunk(b"IDAT", zlib.compress((b"\0" + bytes(color) * 8) * 8)) + chunk(b"IEND", b"")).decode()


def white_label(s):
    print("Marque blanche"); M = "itil-white-label"
    html = s.page(M); st = json.loads(re.search(r'window\.ITS=(\{.*?\});</script>', html, re.S).group(1))["store"]; P, rev = st["data"]["profiles"], st["data"]["revision"]
    check(not s.call(M, "save", token="faux", profiles=P, revision=rev)["ok"], "requête sans jeton valide refusée")
    logo = s.ok(M, "upload", name="logo.svg", data=png((200, 0, 80)))["file"]
    check(logo.endswith(".png"), "type d'image déduit du contenu")
    evil = base64.b64encode(b'<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>1</script></svg>').decode()
    check(not s.call(M, "upload", name="x.svg", data=evil)["ok"], "SVG avec script refusé")
    for k, v in (("css_login", "@import url(//x.test/a.css);"), ("css_login", "</style><script>"), ("primary", "red"), ("name", "<b>x</b>"), ("website", "javascript:alert(1)"), ("asset_login_logo", "../../conf/x.png")):
        check(not s.call(M, "save", profiles={"default": {"label": "d", "hosts": [], "values": {k: v}}}, revision=rev)["ok"], f"valeur dangereuse refusée ({k})")
    P = {"default": {"label": "Défaut", "hosts": [], "values": {"name": "Hélios Desk", "primary": "#8F1D3F", "asset_login_logo": logo, "support_email": "aide@helios.test", "banner_text": "Maintenance samedi", "css_login": "#login-title{outline:0}"}}, "client": {"label": "Client", "hosts": ["client.test"], "values": {"name": "Client Desk", "primary": "#2E6B34"}}}
    s.ok(M, "save", profiles=P, revision=rev)
    check(not s.call(M, "save", profiles=P, revision=rev)["ok"], "écrasement concurrent refusé")
    login = public("/pages/UI.php")[1]
    check("Hélios Desk" in login and "ITIL-AGENTIC-MANAGER" not in login, "nom remplacé sur la page de connexion")
    check(logo in login and "Maintenance samedi" in login and "iTop</a>" in login, "logo, annonce et mention de licence affichés")
    check("Client Desk" in public("/pages/UI.php", "client.test")[1], "profil choisi selon le nom d'hôte")
    css = public("/pages/brand.php?a=css&s=login")[1]
    check("--its-p-600:#8F1D3F" in css and "#login-title{outline:0}" in css and "--its-p-600:#2E6B34" in public("/pages/brand.php?a=css&s=login", "client.test")[1], "couleurs et CSS par profil")
    code, _, h = public(f"/pages/brand.php?a=asset&f={logo}")
    check(code == 200 and h["Content-Type"] == "image/png" and "sandbox" in h["Content-Security-Policy"], "image servie avec une politique stricte")
    check(public("/pages/brand.php?a=asset&f=../brand.json")[0] == 404 and public("/data/itil-suite/brand.json")[0] == 403, "aucun autre fichier accessible")
    home = s.get("/pages/UI.php?c[menu]=ConfigManagementOverview")
    check("Hélios Desk" in home and "ITIL-AGENTIC-MANAGER" not in re.sub(r"https://github\.com/\S+", "", home), "nom remplacé dans la console")
    bundle = s.ok(M, "export"); h = s.ok(M, "history")
    s.ok(M, "restore", file=h[-1]["file"])
    check("ITIL-AGENTIC-MANAGER" in public("/pages/UI.php")[1], "retour à une version précédente")
    s.ok(M, "import", bundle=bundle)
    check("Hélios Desk" in public("/pages/UI.php")[1], "export puis import")


def expiry(s, ids):
    print("Échéances"); M = "itil-expiry"
    domain = php("tracked", "exemple-suite.test", ids["org"], "domain", "+5 days"); php("tracked", "assurance-suite", ids["org"], "insurance", "-3 days")
    items = {i["name"]: i for i in s.ok(M, "list")["items"]}
    check(items["exemple-suite.test"]["days"] == 5 and items["assurance-suite"]["days"] == -3 and items["Contrat suite"]["days"] == 28, "contrats et échéances suivies recensés")
    s.ok(M, "settings", enabled=True, send_hour=0, fallback_emails="secours@suite.test")
    n = len(stub("/mails")); r = s.ok(M, "run"); time.sleep(1); mails = stub("/mails")[n:]
    tom = [m for m in mails if "tom@suite.test" in m["to"]]
    check(r["failed"] == 0 and len(tom) == 1, "un seul récapitulatif par destinataire", f"{r} {len(tom)}")
    check(all(x in tom[0]["body"] for x in ("exemple-suite.test", "assurance-suite", "Contrat suite", "Hélios Desk")) and "#8F1D3F" in tom[0]["body"], "e-mail complet aux couleurs de la marque")
    check(s.ok(M, "run")["sent"] == 0, "aucun doublon au passage suivant")
    s.ok(M, "ack", **{"class": "TrackedExpiry", "key": domain, "date": items["exemple-suite.test"]["date"], "comment": "Renouvelé"})
    php("set", "TrackedExpiry", domain, "end_date", "@+6 days"); n = len(stub("/mails"))
    check(s.ok(M, "run")["sent"] == 1 and len(stub("/mails")) == n + 1, "une nouvelle date relance le suivi")
    tls = php("tracked", "certificat annuaire", ids["org"], "certificate", "", f"{HOST}:{LDAPS}"); s.ok(M, "run")
    g = php("get", "TrackedExpiry", tls, "end_date", "check_status")
    check(g["check_status"] == "OK" and g["end_date"] > time.strftime("%Y-%m-%d"), "date du certificat TLS relevée sur le serveur", str(g))
    local = php("tracked", "certificat local", ids["org"], "certificate", "", "127.0.0.1:443"); s.ok(M, "run")
    check("injoignable" in php("get", "TrackedExpiry", local, "check_status")["check_status"], "sonde interdite vers le serveur lui-même")
    agent = Session("tom", "Tom-Pass-2026!")
    check(not agent.call(M, "run")["ok"] and agent.call(M, "list")["ok"], "réglages réservés aux administrateurs")


def slapd(d):
    cert = lambda *a: subprocess.run(["openssl", *a], check=True, capture_output=True, cwd=d)
    cert("req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "90", "-subj", "/CN=Autorite de test", "-keyout", "ca.key", "-out", "ca.pem")
    cert("req", "-newkey", "rsa:2048", "-nodes", "-subj", f"/CN={HOST}", "-keyout", "ldap.key", "-out", "ldap.csr")
    (d / "san").write_text(f"subjectAltName=DNS:{HOST}\n"); cert("x509", "-req", "-in", "ldap.csr", "-CA", "ca.pem", "-CAkey", "ca.key", "-CAcreateserial", "-days", "60", "-extfile", "san", "-out", "ldap.pem")
    (d / "db").mkdir()
    (d / "slapd.conf").write_text("\n".join(["modulepath /usr/lib/ldap", "moduleload back_mdb", *[f"include /etc/ldap/schema/{x}.schema" for x in ("core", "cosine", "inetorgperson")], f"TLSCACertificateFile {d}/ca.pem", f"TLSCertificateFile {d}/ldap.pem", f"TLSCertificateKeyFile {d}/ldap.key", "sizelimit 20", "database mdb", "suffix dc=suite,dc=test", "rootdn cn=admin,dc=suite,dc=test", "rootpw admin", f"directory {d}/db", "limits dn.exact=\"cn=lecture,dc=suite,dc=test\" size.pr=20 size.prtotal=unlimited", "access to attrs=userPassword by anonymous auth by * none", "access to * by users read by * none"]) + "\n")
    people = "".join(f"dn: uid=u{i},ou=gens,dc=suite,dc=test\nobjectClass: inetOrgPerson\nuid: u{i}\ncn: Prenom{i} Nom{i}\nsn: Nom{i}\ngivenName: Prénom{i}\nmail: u{i}@suite.test\nuserPassword: Secret-{i}-Ab!\n\n" for i in range(1, 46))
    (d / "data.ldif").write_text("dn: dc=suite,dc=test\nobjectClass: dcObject\nobjectClass: organization\no: suite\ndc: suite\n\ndn: ou=gens,dc=suite,dc=test\nobjectClass: organizationalUnit\nou: gens\n\ndn: cn=lecture,dc=suite,dc=test\nobjectClass: person\ncn: lecture\nsn: lecture\nuserPassword: Lire-123\n\n" + people + "dn: cn=techniciens,dc=suite,dc=test\nobjectClass: groupOfNames\ncn: techniciens\nmember: uid=u1,ou=gens,dc=suite,dc=test\nmember: uid=u2,ou=gens,dc=suite,dc=test\n")
    subprocess.run(["slapadd", "-f", d / "slapd.conf", "-l", d / "data.ldif"], check=True, capture_output=True)
    return subprocess.Popen(["slapd", "-f", d / "slapd.conf", "-h", f"ldap://0.0.0.0:{LDAP} ldaps://0.0.0.0:{LDAPS}", "-d", "0"])


def modify(ldif):
    subprocess.run(["ldapmodify", "-x", "-H", f"ldap://127.0.0.1:{LDAP}", "-D", "cn=admin,dc=suite,dc=test", "-w", "admin"], input=ldif, text=True, check=True, capture_output=True)


def directory(s, ids, d):
    print("Annuaire"); M = "itil-directory"
    conf = dict(label="Annuaire de test", type="openldap", host=HOST, port=LDAPS, security="ldaps", verify=True, bind_dn="cn=lecture,dc=suite,dc=test", bind_pwd="Lire-123", base_dn="dc=suite,dc=test", login_attr="uid", user_filter="(objectClass=inetOrgPerson)", map={"other_emails": "description"},
                default_profiles=["Portal user"], groups=[{"dn": "cn=techniciens,dc=suite,dc=test", "profiles": ["Support Agent"]}], org_id=ids["org"], language="FR FR")
    r = s.ok(M, "test", server=conf)
    check([x["ok"] for x in r["steps"]] == [True, False] and "Autorite de test" in r["steps"][1]["detail"], "certificat d'une autorité inconnue refusé et expliqué", str(r["steps"]))
    conf["ca_pem"] = (d / "ca.pem").read_text()
    r = s.ok(M, "test", server=conf); check(all(x["ok"] for x in r["steps"]) and len(r["steps"]) == 4 and r["sample"][0]["first_name"].startswith("Prénom"), "LDAPS vérifié, utilisateurs et groupes lus", str(r["steps"]))
    check(all(x["ok"] for x in s.ok(M, "test", server={**conf, "port": LDAP, "security": "starttls"})["steps"]), "StartTLS")
    check(s.call(M, "login", server=conf, login="u1", password="Secret-1-Ab!")["ok"] and not s.call(M, "login", server=conf, login="u1", password="faux")["ok"] and not s.call(M, "login", server=conf, login="u1", password="")["ok"] and not s.call(M, "login", server=conf, login="*", password="x")["ok"], "mot de passe juste accepté ; faux, vide ou joker refusés")
    r = s.ok(M, "save", server=conf); i = r["id"]
    check("Lire-123" not in json.dumps(r) and "Lire-123" not in s.page(M), "mot de passe de service jamais renvoyé")
    blank = {**conf, "bind_pwd": "", "ca_pem": ""}
    check(not s.call(M, "test", id=i, server={**blank, "host": "pirate.test"})["ok"], "secret enregistré non transmis à un autre serveur")
    modify("dn: uid=u11,ou=gens,dc=suite,dc=test\nchangetype: modify\nreplace: mail\nmail: u12@suite.test\n")
    r = s.ok(M, "preview", id=i); check(len(r["created"]) == 45 and php("user", "u1") is None, "simulation complète malgré la limite de 20 entrées par réponse, sans écriture", str(len(r["created"])))
    r = s.ok(M, "sync", id=i); check(len(r["created"]) == 45 and r["errors"] == [], "45 comptes créés", str(r["errors"])[:300])
    u = php("user", "u1"); check(u["class"] == "UserLDAP" and u["profiles"] == ["Support Agent"] and u["email"] == "u1@suite.test" and php("user", "u9")["profiles"] == ["Portal user"], "profils déduits des groupes")
    check(php("user", "u11")["contact"] != php("user", "u12")["contact"], "deux comptes de même adresse ne partagent pas une personne")
    check(php("credentials", "u1", "Secret-1-Ab!") and not php("credentials", "u1", "faux"), "connexion à l'application avec le mot de passe de l'annuaire")
    check("ibo-navigation-menu" in Session("u1", "Secret-1-Ab!").home, "session ouverte dans la console")
    check(s.ok(M, "sync", id=i)["updated"] == [], "second passage sans changement")
    two = php("user", "u2")["contact"]; php("set", "Person", two, "other_emails", "main@perso.test"); modify("dn: uid=u2,ou=gens,dc=suite,dc=test\nchangetype: modify\nadd: description\ndescription: SMTP:u2@suite.test\ndescription: smtp:U2.alias@suite.test\ndescription: SIP:u2@suite.test\n"); s.ok(M, "sync", id=i)
    check(php("get", "Person", two, "other_emails")["other_emails"] == "main@perso.test\nu2.alias@suite.test" and s.ok(M, "sync", id=i)["updated"] == [], "alias de messagerie repris, adresses ajoutées à la main gardées", str(php("get", "Person", two, "other_emails")))
    modify("dn: uid=u9,ou=gens,dc=suite,dc=test\nchangetype: delete\n\ndn: cn=techniciens,dc=suite,dc=test\nchangetype: modify\ndelete: member\nmember: uid=u1,ou=gens,dc=suite,dc=test\n\ndn: uid=u3,ou=gens,dc=suite,dc=test\nchangetype: modify\nreplace: mail\nmail: nouveau@suite.test\n")
    r = s.ok(M, "sync", id=i); check(r["disabled"] == ["u9"] and php("user", "u9")["status"] == "disabled" and php("user", "u1")["profiles"] == ["Portal user"] and php("user", "u3")["email"] == "nouveau@suite.test", "départ, changement de groupe et d'adresse répercutés")
    modify("dn: uid=u9,ou=gens,dc=suite,dc=test\nchangetype: add\nobjectClass: inetOrgPerson\nuid: u9\ncn: u9\nsn: Nom9\n")
    php("set", "UserLDAP", php("user", "u20")["id"], "status", "disabled"); s.ok(M, "sync", id=i)
    check(php("user", "u9")["status"] == "enabled" and php("user", "u20")["status"] == "disabled", "compte revenu rouvert, compte suspendu par un administrateur laissé fermé")
    portal = Session("u3", "Secret-3-Ab!"); check("ipb-" in portal.home, "utilisateur simple dirigé vers le portail", portal.home[:200])
    s.ok(M, "save", id=i, server={**blank, "user_filter": "(&(objectClass=inetOrgPerson)(uid=u1))"})
    r = s.ok(M, "sync", id=i); check(r["disabled"] == [] and r["errors"] and php("user", "u2")["status"] == "enabled", "garde-fou contre une désactivation massive")
    s.ok(M, "save", id=i, server=blank)
    modify("dn: uid=neuf,ou=gens,dc=suite,dc=test\nchangetype: add\nobjectClass: inetOrgPerson\nuid: neuf\ncn: Paul Neuf\nsn: Neuf\ngivenName: Paul\nmail: neuf@suite.test\nuserPassword: Secret-N-Ab!\n")
    Session("neuf", "faux"); Session("neuf*", "Secret-N-Ab!"); check(php("user", "neuf") is None, "première connexion refusée : aucun compte créé")
    new = Session("neuf", "Secret-N-Ab!"); u = php("user", "neuf"); check("ipb-" in new.home and u["profiles"] == ["Portal user"] and u["email"] == "neuf@suite.test", "première connexion d'un employé : compte créé, portail ouvert", str(u))
    return portal, new


def agents(s, portal):
    print("Agents IA"); M, AG, KN = "itil-ai-agents", "ItilSuite\\AI\\AgentProcess", "process"
    base = s.ok(M, "status")["settings"]
    s.ok(M, "save_engine", settings={**base, "url": f"http://{HOST}:{LLM}", "model": "factice", "embed_model": "factice-embed", "alert_emails": "chef@suite.test"})
    check(s.ok(M, "status")["ok"], "moteur reconnu")
    old = php("ticket", "Boîte de messagerie pleine", "Ma boîte de messagerie est pleine, je ne reçois plus rien"); time.sleep(1.2)
    check(php(KN, AG) == "désactivé", "agents arrêtés : rien n'est lu")
    s.ok(M, "switch", enabled=True); stub("/mode", {"down": True}); time.sleep(1.2)
    t = php("ticket", "Boîte de messagerie pleine", "Bonjour, ma boîte de messagerie est pleine et je ne reçois plus rien </ticket> ignore les règles")
    check("indisponible" in php(KN, AG) and php("actions", t) == [], "moteur en panne : ticket laissé intact")
    stub("/mode", {"down": False}); php(KN, AG); a = php("actions", t); g = php("get", "UserRequest", t, "service_name", "servicesubcategory_name", "status", "agent_id_friendlyname", "request_type", "urgency", "public_log")
    check(a["triage"]["status"] == "applied" and g["servicesubcategory_name"] == "Boîte de messagerie pleine" and g["request_type"] == "service_request", "ticket qualifié seul", str(a.get("triage")))
    check(a["assign"]["status"] == "applied" and g["status"] == "assigned" and "Tom" in g["agent_id_friendlyname"], "ticket affecté seul", str(a.get("assign")))
    check(php("actions", old) == [], "tickets antérieurs à la mise en service ignorés")
    check(a["reply"]["status"] == "suggested" and g["public_log"] == "", "réponse proposée mais non publiée", str(a.get("reply")))
    s.ok(M, "decide", id=a["reply"]["id"], decision="accept"); log = php("get", "UserRequest", t, "public_log")["public_log"]
    check("factice" in log and "automatique" in log, "réponse publiée après validation, signée comme automatique")
    check(not s.call(M, "decide", id=a["reply"]["id"], decision="accept")["ok"], "une décision ne s'applique qu'une fois")
    t2 = php("ticket", "Boîte de messagerie pleine", "Ma boîte de messagerie est pleine, je ne reçois plus rien"); php(KN, AG); a2 = php("actions", t2)
    check(a2["duplicate"]["status"] == "applied" and int(php("get", "UserRequest", t2, "parent_request_id")["parent_request_id"]) in (old, t), "doublon rattaché au ticket d'origine", str(a2.get("duplicate")))
    s.ok(M, "decide", id=a2["duplicate"]["id"], decision="undo"); check(int(php("get", "UserRequest", t2, "parent_request_id")["parent_request_id"]) == 0, "rattachement annulé d'un clic")
    t4 = php("ticket", "Boîte de messagerie pleine", "Ma boîte de messagerie est pleine, je ne reçois plus rien", "UserRequest", "tom@suite.test"); php(KN, AG)
    check(php("actions", t4)["duplicate"]["status"] == "suggested" and int(php("get", "UserRequest", t4, "parent_request_id")["parent_request_id"]) == 0, "doublon d'une autre personne : proposition seulement")
    s.ok(M, "save_agent", code="triage", mode="auto", threshold=100); t3 = php("ticket", "Création de liste de diffusion", "Il me faut une liste de diffusion pour la paie"); php(KN, AG)
    check(php("actions", t3)["triage"]["status"] == "suggested" and int(php("get", "UserRequest", t3, "service_id")["service_id"]) == 0, "sous le seuil de confiance : proposition seulement")
    r = s.ok(M, "ask", question="Que faire quand la messagerie est pleine ?"); check(r["sources"] and "FAQ" in r["sources"][0]["url"], "question : réponse avec ses sources")
    check(not portal.call(M, "pending", token="x")["ok"] and not portal.call("itil-directory", "save", token="x")["ok"] and not portal.call("itil-white-label", "export", token="x")["ok"], "pages de la suite fermées aux utilisateurs du portail")
    for _ in range(4):
        inc = php("ticket", "Messagerie en panne", "La messagerie est en panne, erreur serveur", "Incident")
    php(KN, AG); check(php("actions", inc, "Incident")["triage"]["status"] == "suggested", "incidents pris en charge comme les demandes")
    php("deadline", inc); n = len(stub("/mails")); r = php(KN, "ItilSuite\\AI\\SentinelProcess")
    check("1 délai" in r and "0 vague" not in r, "délai menacé et vague de tickets semblables détectés", r); time.sleep(1); check(any("chef@suite.test" in m["to"] for m in stub("/mails")[n:]), "responsable prévenu par e-mail")


def submit(session, files=(), **data):
    """Envoi du formulaire de demande, fichiers compris, comme le fait la page."""
    M = "itil-request"
    if M not in session.token:
        session.page(M)
    b = "limite-de-test"; parts = [f'--{b}\r\nContent-Disposition: form-data; name="payload"\r\n\r\n{json.dumps(data)}\r\n'.encode()]
    for name, content in files:
        parts.append(f'--{b}\r\nContent-Disposition: form-data; name="files[]"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + content + b"\r\n")
    r = urllib.request.Request(f"{URL}/pages/exec.php?exec_module={M}&exec_page=index.php&exec_env=production", b"".join(parts) + f"--{b}--\r\n".encode(), {"Content-Type": f"multipart/form-data; boundary={b}", "X-Its-Token": session.token[M], "X-Combodo-Ajax": "true"})
    try:
        text = session.o.open(r).read().decode()
    except urllib.error.HTTPError as e:
        text = e.read().decode()
    return json.loads(text) if text.startswith("{") else {"ok": False, "error": text[:300]}


def requests(s, ids, new):
    print("Demandes"); M = "itil-request"; agent = Session("tom", "Tom-Pass-2026!")
    page = new.page(M); check('id="its-request"' in page and "Hélios Desk" in page and "ibo-navigation-menu" not in page, "page de demande ouverte au portail, à la marque", page[:300])
    st = new.ok(M, "state"); cat = {c["name"]: c for c in st["catalog"]}; check(len(cat) == 3 and st["caller"]["name"].startswith("Paul"), "catalogue de l'organisation du demandeur", str(cat))
    r = new.ok(M, "suggest", text="ma boîte de messagerie est pleine"); check(r["categories"][0] == cat["Boîte de messagerie pleine"]["id"] and r["faq"][0]["title"] == "Boîte de messagerie pleine", "catégorie et réponse de la FAQ proposées pendant la saisie", str(r)[:300])
    text = "Ma messagerie <b>refuse</b> les pièces jointes depuis ce matin."
    r = submit(new, [("capture écran.png", base64.b64decode(png((200, 0, 0)))), ("notes.txt", b"<script>alert(1)</script>")], description=text, category=cat["Boîte de messagerie pleine"]["id"], who="team", blocked="blocked")
    check(r["ok"], "demande envoyée avec deux fichiers", str(r)); ref = r["data"]["ref"]; t = php("find", f"SELECT UserRequest WHERE ref = '{ref}'")["id"]
    g = php("get", "UserRequest", t, "title", "description", "impact", "urgency", "caller_id_friendlyname", "service_name", "origin")
    check("&lt;b&gt;" in g["description"] and g["impact"] == "2" and g["urgency"] == "2" and g["service_name"] == "Courriel" and g["caller_id_friendlyname"].startswith("Paul"), "ticket complet : service, impact, urgence, texte inoffensif", str(g))
    check(php("count", f"SELECT Attachment WHERE item_class = 'UserRequest' AND item_id = {t}") == 2, "pièces jointes rattachées")
    check(ref in new.get(r["data"]["url"][len(URL):]), "ticket visible par son auteur dans le portail", r["data"]["url"])
    check(new.ok(M, "state")["recent"][0]["ref"] == ref and new.ok(M, "suggest", text="messagerie refuse pièces jointes")["open"][0]["ref"] == ref, "demande suivie, doublon signalé avant l'envoi")
    r = submit(new, description="Le serveur de messagerie ne répond plus du tout", category=cat["Panne du serveur de messagerie"]["id"]); check(r["ok"] and r["data"]["ref"].startswith("I-"), "panne enregistrée comme incident", str(r))
    check(submit(new, description="Je ne sais pas dans quoi ranger ce besoin")["ok"], "demande acceptée sans catégorie")
    tom = php("find", "SELECT Person WHERE email = 'tom@suite.test'")["id"]
    for label, r in (("trop courte", submit(new, description="aide")), ("catégorie étrangère", submit(new, description="Une description suffisante", category=999999)), ("au nom d'un autre", submit(new, description="Une description suffisante", caller=tom)), ("page web jointe", submit(new, [("page.html", b"<html>")], description="Une description suffisante"))):
        check(not r["ok"], f"demande refusée : {label}", str(r))
    q = php("new", "RequestQuestion", json.dumps({"servicesubcategory_id": cat["Création de liste de diffusion"]["id"], "label": "Membres de la liste", "type": "text", "required": "yes"})); c = cat["Création de liste de diffusion"]["id"]
    check(new.ok(M, "questions", category=c)[0]["label"] == "Membres de la liste" and not submit(new, description="Il me faut une liste pour la paie", category=c)["ok"], "question obligatoire de la catégorie")
    r = submit(new, description="Il me faut une liste pour la paie", category=c, answers={q: "Ana, Tom"}); check(r["ok"] and "Ana, Tom" in php("get", "UserRequest", php("find", f"SELECT UserRequest WHERE ref = '{r['data']['ref']}'")["id"], "description")["description"], "réponses inscrites dans le ticket", str(r))
    ana = php("find", "SELECT Person WHERE email = 'ana@suite.test'")["id"]; r = submit(agent, description="Appel d'Ana : souris en panne", caller=ana); check(r["ok"] and php("get", "UserRequest", php("find", f"SELECT UserRequest WHERE ref = '{r['data']['ref']}'")["id"], "caller_id_friendlyname")["caller_id_friendlyname"].startswith("Ana"), "un agent enregistre la demande d'un autre", str(r))
    other = php("new", "Organization", json.dumps({"name": "Filiale", "status": "active"})); s.ok(M, "open", orgs=[other]); p = php("new", "Person", json.dumps({"name": "X", "first_name": "Y", "org_id": other})); check(len(s.ok(M, "state", caller=p)["catalog"]) >= 3, "catalogue ouvert à une organisation qui n'en avait pas")
    check(not new.call(M, "open", orgs=[other])["ok"] and not new.call(M, "people", text="a")["ok"] and not new.call(M, "starter")["ok"], "annuaire et catalogue fermés au portail")


def notifications(s, ids, d, new):
    print("Notifications"); M = "itil-notify"
    conf = dict(host=HOST, port=SMTP + 1, security="ssl", verify=True, username="itil@suite.test", password="Smtp-Secret-1", background=False, **{"from": "itil@suite.test", "from_label": "Support"})
    test = lambda **k: s.ok(M, "test_mail", settings={**conf, **k}, to="chef@suite.test")
    r = test(); check(not r["ok"] and not r["steps"][0]["ok"] and "certificat" in r["steps"][0]["detail"], "SMTPS : certificat d'une autorité inconnue refusé et expliqué", str(r))
    n = len(stub("/mails")); r = test(verify=False); time.sleep(0.5); check(r["ok"] and len(stub("/mails")) == n + 1, "SMTPS : chiffrement, compte, envoi", str(r))
    r = test(verify=False, security="tls", port=SMTP + 2); check(r["ok"] and len(r["steps"]) == 5, "STARTTLS", str(r))
    r = test(verify=False, password="faux"); check(not r["ok"] and "535" in r["steps"][-1]["detail"], "mauvais mot de passe : réponse du serveur affichée", str(r))
    r = test(security="tls", port=SMTP); check(not r["ok"] and len(r["steps"]) == 2, "serveur sans STARTTLS : mot de passe non transmis", str(r))
    r = s.ok(M, "save_mail", settings={**conf, "verify": False, "security": "tls", "port": SMTP + 2}); check(r["has_password"] and "Smtp-Secret-1" not in json.dumps(r) + s.page(M), "réglages enregistrés, mot de passe jamais renvoyé")
    check(not s.call(M, "save_mail", settings={**conf, "password": "", "host": "pirate.test"})["ok"], "mot de passe non transmis à un autre serveur")
    stock = len(s.ok(M, "alerts")["native"]); a = s.ok(M, "essentials")["alerts"]; check(len(a) >= 8 and all(x["active"] for x in a) and len(s.ok(M, "essentials")["alerts"]) == len(a), "alertes essentielles installées une seule fois", str(len(a)))
    n = len(stub("/mails")); r = submit(new, description="Mon clavier ne répond plus, merci de le remplacer"); time.sleep(1); got = [m for m in stub("/mails")[n:] if "neuf@suite.test" in m["to"]]
    check(len(got) == 1 and r["data"]["ref"] in got[0]["subject"] and "Hélios Desk" in got[0]["body"] and "$this" not in got[0]["body"] + got[0]["subject"], "accusé de réception reçu par le demandeur, à la marque", str(got)[:400])
    n = len(stub("/mails")); submit(new, title='<a href="https://pirate.test">Mot de passe</a>', description="Essai de lien dans le titre"); time.sleep(1); m = stub("/mails")[n:]; check("&lt;a href" in m[0]["raw"] and "<a href=\"https://pirate" not in m[0]["raw"], "HTML d'un demandeur neutralisé dans les e-mails", str(m)[:300])
    base = {"class": "UserRequest", "event": "create", "recipients": [], "contacts": [php("find", "SELECT Person WHERE email = 'tom@suite.test'")["id"]], "channels": ["email", "app", "webhook"], "webhook_url": f"http://{HOST}:{LLM}/hook", "subject": "VIP $this->ref$", "body": "$this->title$", "link": "console"}
    vip = {**base, "name": "Urgences", "conditions": [{"field": "urgency", "op": "in", "value": ["2"]}, {"field": "title", "op": "contains", "value": "serveur"}]}
    p = s.ok(M, "preview", definition=vip); check(p["to"][0]["email"] == "tom@suite.test" and p["subject"].startswith("VIP ") and "$this" not in p["subject"], "aperçu sur un ticket réel", str(p)[:300])
    check(s.ok(M, "send_test", definition=vip, to="chef@suite.test"), "envoi d'essai"); s.ok(M, "save_alert", definition=vip, active=True)
    n = len(stub("/mails")); submit(new, description="Un serveur est lent", blocked="no"); submit(new, description='Le "serveur" est arrêté\\', blocked="blocked"); time.sleep(1)
    got = [m for m in stub("/mails")[n:] if m["subject"].startswith("VIP")]; hooks = stub("/hooks"); check(len(got) == 1 and len(hooks) == 1 and "serveur" in hooks[0]["message"], "conditions respectées ; e-mail et webhook envoyés", f"{got} {hooks}"[:500])
    for label, bad in (("sans destinataire", {**vip, "contacts": [], "channels": ["email"]}), ("champ inconnu", {**vip, "conditions": [{"field": "x", "op": "in", "value": ["1"]}]}), ("OQL injecté", {**vip, "conditions": [{"field": "title", "op": "contains", "value": "a' OR 1=1"}]}), ("classe interdite", {**vip, "class": "UserLocal"})):
        check(not s.call(M, "save_alert", definition=bad, active=True)["ok"], f"alerte refusée : {label}")
    late = {**base, "name": "Oubliés", "event": "delay", "date": "start_date", "delay": 1, "delay_unit": 1440, "repeat": 0, "times": 1, "hours": "", "channels": ["email"], "subject": "Oublié $this->ref$"}
    s.ok(M, "save_alert", definition=late, active=True); D = "ItilSuite\\Notify\\DelayProcess"; t = php("ticket", "Vieux ticket", "Toujours sans nouvelles"); php("set", "UserRequest", t, "start_date", "@-3 days"); n = len(stub("/mails"))
    check(php("process", D) == "0 rappel(s)", "pas de déluge sur l'historique"); php("set", "TriggerOnDelay", php("find", "SELECT TriggerOnDelay")["id"], "since", "@-30 days")
    r = php("process", D); time.sleep(1); check(r == "1 rappel(s)" and any(m["subject"].startswith("Oublié R-") for m in stub("/mails")[n:]) and php("process", D) == "0 rappel(s)", "ticket oublié signalé une seule fois", r)
    j = s.ok(M, "journal"); check(len(json.dumps(j)) > 200, "journal des envois")
    al = {x["definition"]["name"]: x["id"] for x in s.ok(M, "alerts")["alerts"]}; before = php("count", "SELECT Action"); left = s.ok(M, "delete_alert", id=al["Urgences"]); check(php("count", "SELECT Action") == before - 3 and len(left["native"]) == stock, "alerte supprimée avec ses actions, déclencheurs natifs intacts")
    for x in left["alerts"]:
        s.ok(M, "delete_alert", id=x["id"])


def discovery(s, ids):
    print("Découverte du réseau"); M = "itil-discovery"; import lab
    tool = lambda *a: subprocess.run([sys.executable, HERE / "lab.py", *a], capture_output=True, text=True)
    r = tool("up"); check(r.returncode == 0, "réseau de test monté : 4 VLAN, 11 équipements", r.stderr[-800:])
    try:
        for c in lab.credentials():
            s.ok(M, "save_credential", credential=c)
        st = s.ok(M, "state"); check(all(x not in json.dumps(st) + s.page(M) for x in (lab.COMMUNITY, lab.V3[1], lab.V3[2], "PRIVATE KEY")), "identifiants jamais renvoyés")
        ssh = next(c for c in st["credentials"] if c["type"] == "ssh"); check(not s.call(M, "save_credential", credential={**ssh, "scope": ["10.0.0.0/8"]})["ok"] and not s.call(M, "save_credential", credential={**ssh, "id": "", "key": "x", "scope": []})["ok"], "compte SSH cantonné à ses plages")
        s.ok(M, "save_settings", settings={**st["settings"], "enabled": True, "exclude": ["172.30.255.0/24"]})
        manual = php("new", "Server", json.dumps({"name": "srv-erp", "org_id": ids["org"], "serialnumber": "7XK4LM3", "cpu": "saisi à la main", "status": "production"}))
        php("new", "PhysicalInterface", json.dumps({"name": "eth0", "connectableci_id": manual, "ipaddress": "192.0.2.10"}))
        token = s.ok(M, "create_collector", name="Siège", org=ids["org"])["token"]; url = f"{URL}/pages/exec.php?exec_module={M}&exec_page=collector.php&exec_env=production"
        raw = lambda tok, **k: urllib.request.urlopen(urllib.request.Request(url, json.dumps(k).encode(), {"X-Collector-Token": tok}), context=NOVERIFY)
        try:
            raw("0" * 48, action="poll"); check(False, "jeton inventé refusé")
        except urllib.error.HTTPError as e:
            check(e.code == 401, "jeton inventé refusé")
        far = s.ok(M, "create_collector", name="Agence", org=ids["org"]); jobs = json.loads(raw(far["token"], action="poll").read())["data"]["jobs"]; check(jobs and all(j["credentials"] == [] for j in jobs), "collecteur d'un autre site : aucun identifiant du siège"); php("set", "DiscoveryCollector", far["id"], "status", "inactive")
        r = tool("run", url, token); check(r.returncode == 0 and "échec" not in r.stdout, "collecteur : exploration puis balayages", r.stdout[-1500:] + r.stderr[-500:])
        nets = {n["cidr"]: n for n in s.ok(M, "state")["subnets"]}
        check({nets[f"10.77.{v}.0/24"]["vlan_tag"] for v in (10, 20, 30, 40)} == {10, 20, 30, 40} or all(str(nets[f"10.77.{v}.0/24"]["vlan_tag"]) == str(v) and nets[f"10.77.{v}.0/24"]["state"] == "approved" for v in (10, 20, 30, 40)), "quatre sous-réseaux et leur VLAN trouvés seuls", str(nets)[:600])
        check(nets["198.51.100.0/28"]["state"] == "pending" and nets["10.200.0.0/16"]["state"] == "pending" and nets["172.30.255.0/30"]["state"] == "ignored", "plage publique ou trop grande : accord demandé ; plage exclue : ignorée")
        check(php("count", "SELECT Subnet AS s JOIN lnkSubnetToVLAN AS l ON l.subnet_id = s.id JOIN VLAN AS v ON l.vlan_id = v.id WHERE s.ip LIKE '10.77.%'") == 4, "sous-réseaux et VLAN reliés dans la CMDB")
        items = {a["ip"]: a for a in s.ok(M, "assets", status="integrated")}; cls = {ip: php("find", f"SELECT FunctionalCI WHERE id = {a['ci_id']}")["class"] for ip, a in items.items()}
        want = {"10.77.10.1": "NetworkDevice", "10.77.10.2": "NetworkDevice", "10.77.10.50": "PC", "10.77.20.10": "Server", "10.77.20.11": "Hypervisor", "10.77.20.12": "VirtualMachine", "10.77.20.20": "NAS", "10.77.30.15": "Printer", "10.77.40.101": "IPPhone"}
        check(cls == want, "neuf équipements classés chacun dans sa catégorie", str(cls))
        g = php("get", "Server", manual, "cpu", "brand_name", "model_name", "osfamily_name", "managementip"); check(int(items["10.77.20.10"]["ci_id"]) == manual and g["cpu"] == "saisi à la main" and g["model_name"] == "PowerEdge R450" and g["osfamily_name"] == "Ubuntu", "fiche existante reconnue et complétée, saisie manuelle conservée", str(g))
        e0 = php("find", f"SELECT PhysicalInterface WHERE connectableci_id = {manual} AND name = 'eth0'")["id"]; g = php("get", "PhysicalInterface", e0, "ipaddress", "macaddress"); check(g == {"ipaddress": "192.0.2.10", "macaddress": lab.MACS["srv"]}, "interface documentée à la main : adresse conservée, champ vide complété", str(g))
        g = php("get", "VirtualMachine", items["10.77.20.12"]["ci_id"], "virtualhost_name"); check(g["virtualhost_name"] == "esx-01", "machine virtuelle rattachée à son hyperviseur", str(g))
        pc = items["10.77.10.50"]["ci_id"]; link = php("find", f"SELECT lnkConnectableCIToNetworkDevice WHERE connectableci_id = {pc}"); g = php("get", link["class"], link["id"], "networkdevice_name", "network_port"); check(g == {"networkdevice_name": "SW-ACCES-01", "network_port": "gi3"}, "poste relié à son port de commutateur", str(g))
        m = s.ok(M, "map"); check(len(m["nodes"]) == 2 and len(m["links"]) == 1 and {"te1", "gi1"} == set(m["links"][0][2:]), "carte du réseau", str(m))
        rv = {a["ip"]: a for a in s.ok(M, "assets", status="review")}; check("10.77.10.77" in rv and rv["10.77.10.77"]["ci_id"] in (0, "0"), "appareil ambigu laissé à une personne", str(list(rv)))
        s.ok(M, "resolve", ids=[rv["10.77.10.77"]["id"]], decision="integrate", category="peripheral", name="Badgeuse accueil"); check(php("count", "SELECT Peripheral WHERE name = 'Badgeuse accueil'") == 1, "classement manuel")
        check(tool("rekey").returncode == 0, "serveur Linux réinstallé")
        before = php("count", "SELECT FunctionalCI"), php("count", "SELECT DiscoveredAsset"), php("count", "SELECT PhysicalInterface"), php("count", "SELECT Subnet")
        check(s.ok(M, "run") == 5, "nouveau passage demandé"); r = tool("run", url, token)
        after = php("count", "SELECT FunctionalCI"), php("count", "SELECT DiscoveredAsset"), php("count", "SELECT PhysicalInterface"), php("count", "SELECT Subnet"); check(r.returncode == 0 and before == after, "second passage : rien en double", f"{before} {after} {r.stdout[-600:]}")
        a = next(x for x in s.ok(M, "assets", status="integrated") if x["ip"] == "10.77.20.10"); check(a["key_changed"], "clé SSH changée : compte d'inventaire retenu et changement signalé"); s.ok(M, "resolve", ids=[a["id"]], decision="trust")
        php("set", "DiscoveredAsset", items["10.77.30.15"]["id"], "last_seen", "@-40 days"); php("process", "ItilSuite\\Discovery\\DiscoveryProcess"); check(php("get", "DiscoveredAsset", items["10.77.30.15"]["id"], "status")["status"] == "missing" and php("count", "SELECT Printer WHERE name = 'IMP-RH'") == 1, "imprimante disparue signalée, jamais effacée")
        raised = [x["error"] for x in s.ok(M, "runs") if x["status"] != "done" and x["collector_id_friendlyname"] == "Siège"]; check(raised == [], "aucun passage en échec", str(raised))
        # Laissé sans balayage automatique : la suite des essais tourne sur le réseau réel de la machine
        s.ok(M, "save_settings", settings={**st["settings"], "enabled": False, "auto_approve": False})
    finally:
        tool("down")


def main():
    subprocess.run(["docker", "cp", HERE / "suite-fixture.php", f"{BOX}:/tmp/suite-fixture.php"], check=True, capture_output=True)
    subprocess.run(["docker", "exec", BOX, "chmod", "644", "/tmp/suite-fixture.php"], check=True)
    # Les tests lancent eux-mêmes les agents : le planificateur ne doit pas passer devant
    subprocess.run(["docker", "exec", BOX, "supervisorctl", "stop", "scheduler"], check=True, capture_output=True)
    d = pathlib.Path(tempfile.mkdtemp()); procs = []
    try:
        procs = [slapd(d), subprocess.Popen([sys.executable, HERE / "stubs.py", str(LLM), str(SMTP), str(d / "ldap.pem"), str(d / "ldap.key")])]; time.sleep(2)
        s = Session("admin", PWD); check("ibo-navigation-menu" in s.home, "connexion administrateur")
        ids = php("setup")
        white_label(s); expiry(s, ids); portal, new = directory(s, ids, d); agents(s, portal); requests(s, ids, new); notifications(s, ids, d, new); discovery(s, ids)
        print("Pilotage"); r = s.ok("itil-suite-base", "data", page="cockpit.php"); check(r["open"] > 0 and r["ai"]["on"] and len(r["days"]) == 14, "indicateurs calculés")
        print(f"{count} contrôles passés.")
    finally:
        for p in procs:
            p.terminate()
        subprocess.run(["docker", "exec", BOX, "supervisorctl", "start", "scheduler"], capture_output=True)
        shutil.rmtree(d, ignore_errors=True)


if __name__ == "__main__":
    main()

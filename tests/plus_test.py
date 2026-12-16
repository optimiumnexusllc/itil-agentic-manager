#!/usr/bin/env python3
"""Tests des modules de messagerie entrante, supervision, connexion unique et suivants. Même usage que suite_test.py.

Services réels : Dovecot (paquet dovecot-imapd). Fournisseur d'identité : tests/oidc.py.
"""
import email.message, email.utils, pathlib, shutil, subprocess, sys, tempfile, threading, time, urllib.error, urllib.parse, urllib.request, json, os, re

import suite_test as t
from suite_test import BOX, HERE, HOST, PWD, URL, Session, check, php

IMAPS, OIDC = 2993, 21500


def endpoint(module, page, token, data, headers=None):
    """Appel d'une machine : pas de session, un jeton."""
    r = urllib.request.Request(f"{URL}/pages/exec.php?exec_module={module}&exec_page={page}&exec_env=production", data if isinstance(data, bytes) else json.dumps(data).encode(), {"Content-Type": "application/json", "X-Token": token, **(headers or {})})
    try:
        return json.loads(urllib.request.urlopen(r, context=t.NOVERIFY).read())
    except urllib.error.HTTPError as e:
        return {"ok": False, "code": e.code, **json.loads(e.read() or b"{}")}


def dovecot(d):
    """Vrai serveur IMAP en TLS, une boîte, un compte."""
    d = d / "imap"; (d / "mail/new").mkdir(parents=True); (d / "mail/cur").mkdir(); (d / "mail/tmp").mkdir(); os.chmod(d.parent, 0o755)
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "30", "-subj", f"/CN={HOST}", "-keyout", d / "key.pem", "-out", d / "cert.pem"], check=True, capture_output=True)
    (d / "users").write_text("support@suite.test:{PLAIN}Boite-1-Secret:65534:65534::" + str(d) + "\n")
    subprocess.run(["chown", "-R", "65534:65534", d / "mail"], check=True)
    (d / "dovecot.conf").write_text(f"""base_dir = {d}/run
protocols = imap
listen = *
ssl = required
ssl_cert = <{d}/cert.pem
ssl_key = <{d}/key.pem
mail_location = maildir:{d}/mail
first_valid_uid = 0
log_path = {d}/log
default_internal_user = dovecot
default_login_user = dovenull
service imap-login {{
  chroot =
  inet_listener imap {{
    port = 0
  }}
  inet_listener imaps {{
    port = {IMAPS}
  }}
}}
service anvil {{
  chroot =
}}
service auth {{
  user = root
}}
passdb {{
  driver = passwd-file
  args = {d}/users
}}
userdb {{
  driver = passwd-file
  args = {d}/users
}}
""")
    return d, subprocess.Popen(["dovecot", "-F", "-c", d / "dovecot.conf"])


def inbox(s, ids, d):
    print("E-mails vers tickets"); M, n = "itil-inbox", [0]; box = d / "mail"

    def mail(sender, subject, text="", files=(), html=None, **head):
        n[0] += 1; m = email.message.EmailMessage(); m["From"], m["To"], m["Subject"], m["Date"] = sender, "support@suite.test", subject, email.utils.formatdate()
        m["Message-ID"] = head.pop("id", f"<m{n[0]}@suite.test>")
        for k, v in head.items(): m[k.replace("_", "-")] = v
        m.set_content(text or "\n")
        if html: m.clear_content(); m.set_content(html, subtype="html")
        for name, data in files: m.add_attachment(data, maintype="application", subtype="octet-stream", filename=name)
        (box / "new" / f"{time.time():.6f}.{n[0]}.test").write_bytes(m.as_bytes()); return m["Message-ID"]

    conf = {"label": "Support", "enabled": True, "host": HOST, "port": IMAPS, "security": "ssl", "verify": False, "auth": "password", "username": "support@suite.test", "password": "Boite-1-Secret", "folder": "INBOX", "done_folder": "Traités", "class": "UserRequest", "unknown": "domains", "domains": ["suite.test"], "org_id": ids["org"], "dmarc": True}
    r = s.call(M, "test", mailbox={**conf, "verify": True}); check("certificat" in r["error"], "certificat inconnu refusé", str(r))
    check(not s.call(M, "test", mailbox={**conf, "password": "faux"})["ok"], "mauvais mot de passe signalé")
    mail("Ana Diaz <ana@suite.test>", "Écran cassé", "Bonjour,\nmon écran est fendu.\n<b>Ana</b>", [("photo.png", t.base64.b64decode(t.png((9, 9, 9)))), ("outil.exe", b"MZ")])
    check(s.ok(M, "test", mailbox=conf)["unseen"] == 1, "connexion à un vrai serveur IMAP")
    st = s.ok(M, "save", mailbox=conf); b = st["mailboxes"][0]; check("Boite-1-Secret" not in json.dumps(st) + s.page(M) and b["has_password"], "mot de passe jamais renvoyé"); check(not s.call(M, "save", mailbox={**b, "host": "pirate.test"})["ok"], "mot de passe non transmis à un autre serveur")
    collect = lambda: s.ok(M, "collect", id=b["id"]); log = lambda: s.ok(M, "journal")
    check(collect() == 1, "message relevé"); j = log()[0]; check(j["outcome"] == "created" and "outil.exe" in j["reason"], "ticket créé, programme écarté", str(j)); tid = j["ticket_id"]
    g = php("get", "UserRequest", tid, "title", "description", "caller_id_friendlyname", "origin"); check(g["title"] == "Écran cassé" and "&lt;b&gt;" in g["description"] and g["origin"] == "mail" and "Diaz" in g["caller_id_friendlyname"], "demandeur reconnu, texte inoffensif", str(g))
    check(php("count", f"SELECT Attachment WHERE item_id = {tid}") == 1 and collect() == 0 and any("Trait" in x.name for x in box.iterdir()), "pièce jointe, message rangé")
    first = "<m1@suite.test>"
    mail("ana@suite.test", "Re: Écran cassé", "Il est vraiment inutilisable.\n\nLe mar. 16 déc. 2026 à 10:00, Support <support@suite.test> a écrit :\n> Secret cité\n", In_Reply_To=first); collect()
    log1 = php("get", "UserRequest", tid, "public_log")["public_log"]; check(log()[0]["outcome"] == "updated" and "inutilisable" in log1 and "Secret cité" not in log1, "réponse ajoutée au ticket, citation retirée", log1)
    ref = php("get", "UserRequest", tid, "ref")["ref"]
    mail("intrus@suite.test", f"Re: [{ref}] infos", "Je veux voir ce ticket"); collect(); j = log()[0]; check(j["outcome"] == "created" and j["ticket_id"] != tid, "référence devinée par un tiers : ticket à part"); check(php("find", "SELECT Person WHERE email = 'intrus@suite.test'") is not None, "personne créée pour un domaine accepté")
    mail("ana@suite.test", "Re: suite", "Toujours pareil", References=f"<iTop_UserRequest_{tid}@{php('envid')}.openitop.org>"); collect(); check(log()[0]["ticket_id"] == tid, "réponse à une notification rattachée à son ticket")
    php("stimulus", "UserRequest", tid, "ev_autoresolve"); check(php("get", "UserRequest", tid, "status")["status"] == "resolved", "ticket résolu"); mail("ana@suite.test", f"Re: {ref}", "Non, ça recommence"); collect(); check(php("get", "UserRequest", tid, "status")["status"] == "assigned", "réponse du demandeur : ticket rouvert")
    for who, subject, head, want in (("x@ailleurs.test", "Promo", {}, "refused"), ("ana@suite.test", "Absence", {"Auto_Submitted": "auto-replied"}, "ignored"), ("ana@suite.test", "Virement", {"Authentication_Results": "mx.suite.test; dmarc=fail"}, "refused"), ("support@suite.test", "Boucle", {}, "ignored")):
        mail(who, subject, "texte", **head); collect(); j = log()[0]; check(j["outcome"] == want, f"« {subject} » : {j['reason']}", str(j))
    mail("ana@suite.test", "Re: message", html="<p>Bonjour</p><style>p{}</style><p>Deuxième <b>ligne</b></p><script>alert(1)</script>"); collect(); g = php("get", "UserRequest", log()[0]["ticket_id"], "description")["description"]; check("Deuxième ligne" in g and "alert" not in g, "message HTML lu comme du texte", g)
    mail("ana@suite.test", "Doublon", "un", id=first); collect(); check(log()[0]["subject"] != "Doublon", "message déjà traité : rien de plus")
    for i in range(14): mail("bavard@suite.test", f"Salve {i}", "encore")
    collect(); collect(); check(php("count", "SELECT UserRequest WHERE title LIKE 'Salve%'") == 12 and "trop" in log()[0]["reason"], "robot emballé : arrêt à douze tickets par heure")
    mail("ana@suite.test", "Par le planificateur", "ok"); check(php("process", "ItilSuite\\Inbox\\InboxProcess") == "Support : 1", "relève automatique"); s.ok(M, "delete", id=b["id"])


def monitoring(s, ids):
    print("Supervision"); M = "itil-monitoring"; srv = php("new", "Server", json.dumps({"name": "srv-mon", "org_id": ids["org"], "status": "production", "managementip": "10.9.9.9"}))
    conf = {"label": "Zabbix", "tool": "zabbix", "enabled": True, "threshold": "major", "wait": 0, "reopen": 60, "resolve": True, "unplaced": True, "org_id": ids["org"]}
    r = s.ok(M, "save", source=conf); tok, sid = r["token"], r["id"]; check(len(tok) == 48 and tok not in json.dumps(r["sources"]) + s.page(M), "jeton montré une seule fois")
    send = lambda tk=tok, **k: endpoint(M, "receive.php", tk, k); check(send("0" * 48)["code"] == 401, "jeton inconnu refusé")
    z = lambda status="PROBLEM", **k: send(**{"event_id": "e1", "title": "Disque plein <img src=x>", "host": "srv-mon.suite.test", "ip": "10.9.9.9", "severity": "5", "status": status, "message": "95 %", **k})
    check(z()["ok"] and z()["ok"], "alerte Zabbix reçue deux fois"); a = s.ok(M, "alerts", state="open"); check(len(a) == 1 and a[0]["occurrences"] == 2 and a[0]["ci"]["name"] == "srv-mon" and a[0]["ticket"], "une alerte, un incident, le bon équipement", str(a)[:400])
    tk = php("find", "SELECT Incident WHERE title LIKE '%Disque plein%'")["id"]; g = php("get", "Incident", tk, "priority", "origin", "description", "caller_id_friendlyname"); check(g["priority"] == "1" and g["origin"] == "monitoring" and "<img" not in g["description"], "incident critique, texte inoffensif", str(g)); check(php("count", f"SELECT lnkFunctionalCIToTicket WHERE ticket_id = {tk} AND functionalci_id = {srv}") == 1, "équipement lié à l'incident")
    z(event_id="e2", title="Mémoire saturée", severity="4"); check(php("count", "SELECT Incident WHERE title LIKE '%Mémoire%'") == 0, "seconde alerte du même serveur : même incident")
    z("OK"); check(php("get", "Incident", tk, "status")["status"] == "new", "une alerte reste : incident maintenu"); z("OK", event_id="e2"); check(php("get", "Incident", tk, "status")["status"] == "resolved", "retour à la normale : incident résolu")
    z(); check(php("get", "Incident", tk, "status")["status"] == "assigned", "l'alerte revient : même incident rouvert")
    z(event_id="e3", title="Charge", severity="2", host="autre", ip=""); check(next(x for x in s.ok(M, "alerts", state="open") if x["title"] == "Charge")["handling"] == "minor", "alerte mineure : pas d'incident")
    r2 = s.ok(M, "save", source={**conf, "label": "Prometheus", "tool": "prometheus", "wait": 5}); P = {"alerts": [{"status": "firing", "labels": {"alertname": "InstanceDown", "instance": "http://srv-mon:9100/metrics", "severity": "critical"}, "annotations": {"summary": "srv-mon injoignable"}, "fingerprint": "f1"}]}
    r = endpoint(M, "receive.php", "", P, {"Authorization": f"Bearer {r2['token']}"}); check(r["ok"], "Alertmanager, jeton Bearer", str(r)); x = next(x for x in s.ok(M, "alerts", state="open") if x["title"] == "srv-mon injoignable"); check(x["ticket"] is None and x["ci"]["name"] == "srv-mon" and x["handling"] == "waiting", "en observation avant d'ouvrir", str(x))
    P["alerts"][0]["status"] = "resolved"; endpoint(M, "receive.php", r2["token"], P); check(next(x for x in s.ok(M, "alerts", state="resolved") if x["title"] == "srv-mon injoignable")["handling"] == "short", "alerte trop brève : rien d'ouvert")
    P["alerts"][0].update(status="firing", fingerprint="f2"); endpoint(M, "receive.php", r2["token"], P); php("set", "MonitoringAlert", php("find", "SELECT MonitoringAlert WHERE alert_key = 'f2'")["id"], "first_seen", "@-10 minutes"); php("process", "ItilSuite\\Monitoring\\MonitoringProcess"); check(next(x for x in s.ok(M, "alerts", state="open") if x["title"] == "srv-mon injoignable")["ticket"], "délai passé : incident")
    r3 = s.ok(M, "save", source={**conf, "label": "Centreon", "tool": "centreon"}); C = lambda h, st="DOWN": endpoint(M, "receive.php", r3["token"], {"host": h, "state": st, "type": "PROBLEM", "output": "PING CRITICAL", "ip": ""})
    n = php("count", "SELECT Incident"); [C(f"poste-{i}") for i in range(25)]; check(php("count", "SELECT Incident") - n == 15, "panne générale : vingt-cinq machines, quinze incidents au plus puis regroupement")
    ch = php("new", "RoutineChange", json.dumps({"title": "Mise à jour", "description": "x", "org_id": ids["org"], "caller_id": php("find", "SELECT Person WHERE email = 'ana@suite.test'")["id"]})); m2 = php("new", "Server", json.dumps({"name": "srv-maint", "org_id": ids["org"], "status": "production"})); php("new", "lnkFunctionalCIToTicket", json.dumps({"functionalci_id": m2, "ticket_id": ch})); php("change", ch); C("srv-maint"); check(next(x for x in s.ok(M, "alerts", state="open") if x["host"] == "srv-maint")["handling"] == "maintenance", "maintenance prévue : pas d'incident")
    check(endpoint(M, "receive.php", tok, b"pas du json")["code"] == 400, "message illisible refusé"); tom = Session("tom", "Tom-Pass-2026!"); check(tom.ok(M, "alerts", state="open") and not tom.call(M, "sources")["ok"], "technicien : alertes oui, sources non")


def sso(s, ids):
    print("Connexion unique"); M = "itil-sso"; issuer = f"http://{HOST}:{OIDC}"; conf = {"label": "Entreprise", "preset": "other", "enabled": True, "issuer": issuer, "client_id": "itil", "client_secret": "Sso-Secret-1", "login_claim": "email", "domains": ["suite.test"], "create": True, "org_id": ids["org"], "profiles": ["Portal user"], "group_claim": "groups", "groups": [{"name": "dsi", "profiles": ["Support Agent"]}], "link_local": False}
    check(not s.call(M, "save", provider={**conf, "issuer": "http://pirate.test"})["ok"] and not s.call(M, "save", provider={**conf, "issuer": "https://accounts.google.com", "domains": []})["ok"], "émetteur en clair ou ouvert à tous refusé")
    p = s.ok(M, "save", provider=conf)[0]; check("Sso-Secret-1" not in s.page(M) + json.dumps(p), "secret jamais renvoyé")

    def enter(claims=None, attack="", to="/pages/UI.php", follow=True):
        urllib.request.urlopen(f"http://127.0.0.1:{OIDC}/next?set=" + urllib.parse.quote(json.dumps({"attack": attack, "claims": claims or {"email": "lea.sso@suite.test", "given_name": "Léa", "family_name": "Morin"}})))
        x = Session.__new__(Session); x.token = {}; x.o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=t.NOVERIFY), urllib.request.HTTPCookieProcessor(t.http.cookiejar.CookieJar()), Local()); x.page_ = x.get(f"/pages/exec.php?exec_module={M}&exec_page=start.php&exec_env=production&provider={p['id']}&to={urllib.parse.quote(to)}"); return x

    class Local(urllib.request.HTTPRedirectHandler):
        """Le navigateur du test atteint le fournisseur par la boucle locale."""
        def redirect_request(self, req, fp, code, msg, headers, url):
            self.last = url; return super().redirect_request(req, fp, code, msg, headers, url.replace(issuer, f"http://127.0.0.1:{OIDC}"))

    home = urllib.request.urlopen(URL + "/pages/UI.php", context=t.NOVERIFY).read().decode(); check("Continuer avec Entreprise" in home or "Continue with Entreprise" in home, "bouton sur la page de connexion")
    x = enter(); u = php("user", "lea.sso@suite.test"); check(u and u["profiles"] == ["Portal user"] and "ipb-" in x.page_, "première entrée : compte créé, portail ouvert", x.page_[:300])
    x = enter({"email": "max.sso@suite.test", "name": "Max", "groups": ["dsi", "autre"]}); check(php("user", "max.sso@suite.test")["profiles"] == ["Support Agent"] and "ibo-navigation-menu" in x.page_, "profil donné par le groupe, console ouverte")
    enter({"email": "max.sso@suite.test", "groups": []}); check(php("user", "max.sso@suite.test")["profiles"] == ["Portal user"], "groupe retiré : profil retiré")
    for attack in ("none", "hs256", "key", "aud", "nonce", "expired", "iss"):
        check("Connexion refusée" in enter(attack=attack).page_ or "Sign-in refused" in enter(attack=attack).page_, f"jeton refusé : {attack}")
    for label, claims in (("autre domaine", {"email": "a@pirate.test"}), ("adresse non vérifiée", {"email": "lea.sso@suite.test", "email_verified": False}), ("compte local", {"email": "admin"})):
        check("ibo-navigation-menu" not in (y := enter(claims)).page_ and "ipb-" not in y.page_, f"entrée refusée : {label}")
    s.ok(M, "save", provider={**p, "domains": []}); check("ibo-navigation-menu" not in enter({"email": "admin"}).page_, "compte administrateur local hors de portée du fournisseur")
    check("pirate" not in enter(to="//pirate.test/").page_, "retour vers un autre site ignoré")
    z = Session.__new__(Session); z.token = {}; z.o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=t.NOVERIFY), urllib.request.HTTPCookieProcessor(t.http.cookiejar.CookieJar())); check("refus" in z.get(f"/pages/exec.php?exec_module={M}&exec_page=callback.php&exec_env=production&code=x&state=y").lower(), "retour sans demande préalable refusé")
    s.ok(M, "delete", id=p["id"])


def inventory(s, ids):
    print("Parc logiciel"); M = "itil-inventory"; stubs = f"http://{HOST}:{t.LLM}"; cvss = lambda v: php("cvss", v)
    for v, want in (("CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H", 9.8), ("CVSS:3.1/AV:N/AC:L/PR:N/UI:R/S:C/C:L/I:L/A:N", 6.1), ("CVSS:3.1/AV:L/AC:L/PR:L/UI:N/S:U/C:H/I:H/A:H", 7.8), ("CVSS:3.0/AV:N/AC:H/PR:N/UI:N/S:U/C:N/I:N/A:N", 0)):
        check(cvss(v) == want, f"score CVSS {want}", str(cvss(v)))
    key = s.ok(M, "create_key", label="Siège", org=ids["org"]); st = s.ok(M, "state"); check(key["token"] not in json.dumps(st) + s.page(M), "clé montrée une seule fois")
    script = s.get(f"/pages/exec.php?exec_module={M}&exec_page=agent.php&exec_env=production&platform=unix"); anon = urllib.request.urlopen(f"{URL}/pages/exec.php?exec_module={M}&exec_page=agent.php&exec_env=production&platform=unix", context=t.NOVERIFY).read().decode(); check(script == anon == (HERE.parent / "suite/modules/itil-inventory/agents/agent.sh").read_text(), "agent téléchargeable")
    post = lambda tok, d: endpoint(M, "report.php", tok, d); enroll = lambda mid, name, pf: post(key["token"], {"action": "enroll", "machine_id": mid, "name": name, "platform": pf})["data"]["token"]
    check(post("f" * 48, {"action": "enroll"})["code"] == 401 and not post(key["token"], {"action": "report"})["ok"], "clé inconnue refusée, clé d'installation sans droit d'envoi")

    def report(tok, pf, os_, hw, soft): return post(tok, {"action": "report", "agent": "1.0", "platform": pf, "machine_id": hw["name"] * 3, "ip": hw.pop("ip"), "user": "ana", "os": os_, "hardware": hw, "software": soft})
    W = {"id": "windows", "name": "Microsoft Windows 11 Professionnel", "version": "22631"}; nic = lambda m, ip: [{"name": "Ethernet", "mac": m, "ips": [ip + "/24"]}]
    pc = lambda **k: {"ip": "10.5.5.5", "name": "PC-INV-1", "serial": "SN-INV-1", "vendor": "Dell Inc.", "model": "Latitude 5450", "chassis": 10, "virt": "none", "cpu": "Core i5", "cpu_count": 8, "ram_mb": 16000, "interfaces": nic("00:1c:23:00:00:01", "10.5.5.5"), **k}
    w1 = enroll("machine-w1-guid", "PC-INV-1", "windows"); r = report(w1, "windows", W, pc(), [["Mozilla Firefox 128.0 (x64 fr)", "128.0", "Mozilla"], ["7-Zip 24.07 (x64)", "24.07", "Igor Pavlov"], ["Adobe Photoshop 2026", "27.1", "Adobe"], ["<img src=x>", "1", ""]]); check(r["ok"] and r["data"]["software"] == 4 and r["data"]["ci"], "relevé Windows accepté, machine dans la CMDB", str(r)); ci = php("find", f"SELECT FunctionalCI WHERE id = {r['data']['ci']}")["class"]; g = php("get", ci, r["data"]["ci"], "serialnumber", "osfamily_name", "model_name"); check(ci == "PC" and g == {"serialnumber": "SN-INV-1", "osfamily_name": "Windows 11", "model_name": "Latitude 5450"}, "portable reconnu avec sa série, son modèle et son système", f"{ci} {g}")
    L = {"id": "ubuntu", "name": "Ubuntu", "version": "24.04"}; l1 = enroll("machine-l1-id", "srv-inv", "linux"); lin = lambda v: report(l1, "linux", L, {"ip": "10.5.5.6", "name": "srv-inv.suite.test", "serial": "SN-INV-2", "vendor": "HPE", "model": "DL360", "chassis": 23, "virt": "none", "cpu": "Xeon", "cpu_count": 16, "ram_mb": 64000, "interfaces": nic("00:1c:23:00:00:02", "10.5.5.6")}, [["openssl", v, ""], ["bash", "5.2", ""]]); r = lin("3.0.13-0ubuntu3.1"); check(php("find", f"SELECT FunctionalCI WHERE id = {r['data']['ci']}")["class"] == "Server", "serveur Linux reconnu", str(r))
    check({x["name"] for x in s.ok(M, "titles", text="")} >= {"Mozilla Firefox", "7-Zip", "openssl", "Adobe Photoshop 2026"}, "versions retirées du nom des logiciels", str([x["name"] for x in s.ok(M, "titles", text="")]))
    conf = {**st["settings"], "flaws": True, "osv_url": stubs, "nvd_url": stubs, "kev_url": stubs + "/kev", "threshold": "critical", "tickets": True, "org_id": ids["org"]}; check(not s.call(M, "save_settings", settings={**conf, "org_id": 0})["ok"], "organisation des tickets exigée"); s.ok(M, "save_settings", settings=conf); r = s.ok(M, "check_now"); check(r["last"]["errors"] == [], "bases interrogées", str(r["last"]))
    f = {x["reference"]: x for x in s.ok(M, "flaws", state="open")}; check(set(f) == {"CVE-2026-1111", "CVE-2026-3333"}, "failles corrigeables seulement", str(f)); check(f["CVE-2026-1111"]["severity"] == "high" and f["CVE-2026-1111"]["fixed_in"] == "3.0.13-0ubuntu3.5" and f["CVE-2026-3333"]["exploited"] and f["CVE-2026-3333"]["fixed_in"] == "129.0", "gravité, version corrigée, faille exploitée")
    check(len(f["CVE-2026-3333"]["tickets"]) == 1 and f["CVE-2026-1111"]["tickets"] == [], "ticket pour la faille exploitée, pas sous le seuil"); tk = php("find", "SELECT UserRequest WHERE title LIKE '%Firefox%'")["id"]; s.ok(M, "check_now"); check(php("count", "SELECT UserRequest WHERE title LIKE '%Firefox%'") == 1, "pas de second ticket")
    s.ok(M, "save_settings", settings={**conf, "threshold": "high"}); s.ok(M, "check_now"); tl = php("find", "SELECT UserRequest WHERE title LIKE '%Ubuntu%'")["id"]; check("openssl" in php("get", "UserRequest", tl, "description")["description"], "ticket par distribution pour Linux")
    lin("3.0.13-0ubuntu3.5"); s.ok(M, "check_now"); check(php("get", "UserRequest", tl, "status")["status"] == "resolved" and "CVE-2026-1111" not in {x["reference"] for x in s.ok(M, "flaws", state="open")}, "paquet mis à jour : faille close, ticket résolu")
    x = f["CVE-2026-3333"]; check(not s.call(M, "flaw_state", flaw=x["flaw"], title=x["title"], state="accepted", reason="")["ok"], "risque accepté : motif exigé"); s.ok(M, "flaw_state", flaw=x["flaw"], title=x["title"], state="accepted", reason="Poste hors réseau"); s.ok(M, "check_now"); check([y["reference"] for y in s.ok(M, "flaws", state="accepted")] == ["CVE-2026-3333"], "risque accepté, conservé au passage suivant")
    q = s.ok(M, "save_licence", licence={"name": "Photoshop", "pattern": "Adobe Photoshop*", "purchased": 0, "unit_cost": 290}); check(q[0]["used"] == 1 and q[0]["gap"] == -1 and q[0]["missing_cost"] == 290, "licence manquante chiffrée", str(q)); q = s.ok(M, "save_licence", licence={"name": "7-Zip Pro", "pattern": "7-Zip*", "purchased": 5, "unit_cost": 10}); check(next(y for y in q if y["name"] == "7-Zip Pro")["unused_cost"] == 40, "licences inutilisées chiffrées")
    w2 = enroll("machine-w1-guid", "PC-INV-1", "windows"); check(report(w1, "windows", W, pc(), [])["code"] == 401 and php("count", "SELECT InventoryAgent WHERE name = 'PC-INV-1'") == 1, "réinstallation : même fiche, ancien jeton révoqué")
    spy = enroll("machine-espion", "ESPION", "windows"); r = report(spy, "windows", W, pc(name="ESPION", ip="10.5.5.9", interfaces=nic("00:1c:23:00:00:99", "10.5.5.9")), []); check(r["ok"] and r["data"]["ci"] == 0, "numéro de série recopié : fiche d'origine protégée, machine à classer", str(r))
    # L'agent lui-même, installé pour de vrai dans un conteneur
    run = lambda c: subprocess.run(["docker", "run", "--rm", "--network", "host", "-v", f"{HERE.parent}/suite/modules/itil-inventory/agents:/a:ro", "--entrypoint", "sh", os.environ.get("IMAGE", "itil-agentic-manager:test"), "-c", c], capture_output=True, text=True); local = URL.replace("localhost", "127.0.0.1"); out = run(f"printf 0123456789abcdef > /etc/machine-id; sh /a/agent.sh install '{local}/pages/exec.php?exec_module={M}&exec_page=report.php&exec_env=production' {key['token']} {'' if URL.startswith('http:') else '/ca'}; ls -l /etc/itil-agent.conf; sh /a/agent.sh run; sh /a/agent.sh remove; ls /etc/itil-agent.conf")
    if URL.startswith("http:"): check(out.stdout.count("relevé envoyé") == 2 and "-rw-------" in out.stdout and "retiré" in out.stdout and php("count", "SELECT InstalledSoftware") > 100, "agent Linux installé, relevé, retiré", out.stdout + out.stderr)


def qr(label):
    """Dessine le QR code et le fait lire par zbar, comme le ferait un téléphone."""
    n, k = label["size"] + 8, 6; dark = {(int(a), int(b)) for a, b in re.findall(r"M(\d+) (\d+)h1v1h-1z", label["path"])}
    rows = b"".join(b"".join((b"\0" if (x - 4, y - 4) in dark else b"\xff") * k for x in range(n)) * k for y in range(n))
    with tempfile.NamedTemporaryFile(suffix=".pgm") as f:
        f.write(b"P5 %d %d 255\n" % (n * k, n * k) + rows); f.flush()
        return subprocess.run(["zbarimg", "-q", "--raw", f.name], capture_output=True, text=True).stdout.strip()


def assets(s, ids):
    print("Matériel"); M = "itil-assets"; tom = Session("tom", "Tom-Pass-2026!"); day = lambda n: time.strftime("%Y-%m-%d", time.localtime(time.time() + 86400 * n))
    place = [php("new", "Location", json.dumps({"name": n, "org_id": ids["org"], "status": "active"})) for n in ("Siège 1er", "Atelier")]
    pcs = [php("new", "PC", json.dumps({"name": f"PC-PRET-{i}", "org_id": ids["org"], "status": "production", "serialnumber": f"PRET{i}", "location_id": place[0]})) for i in range(3)]
    ana = php("find", "SELECT Person WHERE email = 'ana@suite.test'")["id"]
    check([x["id"] for x in s.ok(M, "search", text="PRET1")] == [pcs[1]] and len(s.ok(M, "search", text="pc- PRET%")) == 0, "recherche par série, caractères spéciaux pris au mot")
    lab = s.ok(M, "labels", ids=pcs); url = qr(lab[0]); check(url.endswith(f"exec_page=scan.php&exec_env=production&ci={pcs[0]}") or f"ci={pcs[0]}" in url, "étiquette lue par un lecteur de QR code", url)
    check("PC-PRET-0" in json.dumps(s.call(M, "show", page="scan.php", ci=pcs[0])) and s.call(M, "show", page="scan.php", ci=999999)["ok"] is False, "fiche mobile ouverte par l'étiquette")
    check(not s.call(M, "lend", ci=pcs[0], person=ana, due=day(-1))["ok"], "date de retour passée refusée"); n = len(mails()); l = s.ok(M, "lend", ci=pcs[0], person=ana, due=day(5), note="démo"); check(l[0]["person"].startswith("Ana") and not s.call(M, "lend", ci=pcs[0], person=ana, due=day(9))["ok"], "prêt enregistré, pas deux fois"); check(php("count", f"SELECT lnkContactToFunctionalCI WHERE contact_id = {ana} AND functionalci_id = {pcs[0]}") == 1, "matériel rattaché à l'emprunteur")
    P = "ItilSuite\\Assets\\LoanProcess"; lid = l[0]["id"]; hour = php("hour")
    if hour >= 8:
        check(php("process", P) == "0 rappel(s)", "pas de rappel trop tôt"); php("set", "AssetLoan", lid, "due_date", "@+1 day"); check(php("process", P) == "1 rappel(s)" and php("process", P) == "0 rappel(s)", "rappel la veille, une fois"); time.sleep(1); check(any("À rendre demain" in m["subject"] for m in mails()[n:]), "e-mail reçu par l'emprunteur")
        php("set", "AssetLoan", lid, "due_date", "@-2 days"); php("set", "AssetLoan", lid, "reminded_at", "@-3 days"); check(php("process", P) == "1 rappel(s)" and php("process", P) == "0 rappel(s)", "relance du retard, une fois par semaine")
    s.ok(M, "give_back", id=lid); check(php("count", f"SELECT lnkContactToFunctionalCI WHERE contact_id = {ana} AND functionalci_id = {pcs[0]}") == 0 and s.ok(M, "lend", ci=pcs[0], person=ana, due=day(3)), "retour, puis nouveau prêt possible")
    it = s.ok(M, "save_item", item={"name": "Souris USB", "org_id": ids["org"], "quantity": 5, "minimum": 3})[0]; check(it["quantity"] in (5, "5"), "article créé avec son stock de départ"); check(not s.call(M, "move", id=it["id"], delta=-9)["ok"], "sortie au-delà du stock refusée")
    s.ok(M, "move", id=it["id"], delta=-2, reason="R-1"); s.ok(M, "move", id=it["id"], delta=-1); check(php("count", "SELECT UserRequest WHERE title LIKE '%Souris USB%'") == 1, "seuil atteint : une seule demande"); check(len(s.ok(M, "moves", id=it["id"])) == 3, "mouvements tracés")
    c = s.ok(M, "start", campaign={"name": "Siège 2026", "org_id": ids["org"], "location_id": place[0]})[0]; check(c["expected"] == 3, "périmètre calculé depuis la CMDB", str(c)); other = php("new", "PC", json.dumps({"name": "PC-ATELIER", "org_id": ids["org"], "status": "production", "location_id": place[1]}))
    for ci, where in ((pcs[0], place[0]), (pcs[1], place[1]), (other, place[0])): s.call(M, "seen", page="scan.php", ci=ci, campaign=c["id"], location=where)
    r = s.ok(M, "detail", id=c["id"]); names = lambda k: [x["name"] for x in r[k]]; check((names("missing"), names("moved"), names("extra")) == (["PC-PRET-2"], ["PC-PRET-1"], ["PC-ATELIER"]), "manquant, déplacé, en trop", str(r)); s.ok(M, "end", id=c["id"], apply=True); check(str(php("get", "PC", pcs[1], "location_id")["location_id"]) == str(place[1]), "lieux corrigés à la clôture"); check(not s.call(M, "seen", page="scan.php", ci=pcs[2], campaign=c["id"], location=0)["ok"], "inventaire clos : plus de pointage")
    check("refus" in tom.get(f"/pages/exec.php?exec_module={M}&exec_page=index.php&exec_env=production").lower() or "réservée" in tom.get(f"/pages/exec.php?exec_module={M}&exec_page=index.php&exec_env=production"), "page fermée à qui ne gère pas le matériel")
    a = urllib.request.urlopen(f"{URL}/pages/exec.php?exec_module=itil-suite-base&exec_page=app.php&exec_env=production&f=manifest", context=t.NOVERIFY); check(json.loads(a.read())["display"] == "standalone", "application installable sur téléphone")


def mails():
    return json.loads(urllib.request.urlopen(f"http://127.0.0.1:{t.LLM}/mails").read())


def main():
    subprocess.run(["docker", "cp", HERE / "suite-fixture.php", f"{BOX}:/tmp/suite-fixture.php"], check=True, capture_output=True); subprocess.run(["docker", "exec", BOX, "chmod", "644", "/tmp/suite-fixture.php"], check=True); subprocess.run(["docker", "exec", BOX, "supervisorctl", "stop", "scheduler"], check=True, capture_output=True)
    d = pathlib.Path(tempfile.mkdtemp(dir="/var/tmp")); procs = []; only = sys.argv[4].split(",") if len(sys.argv) > 4 else []
    try:
        box, p = dovecot(d); procs = [p, subprocess.Popen([sys.executable, HERE / "stubs.py", str(t.LLM), str(t.SMTP)]), subprocess.Popen([sys.executable, HERE / "oidc.py", str(OIDC), f"http://{HOST}:{OIDC}"])]; time.sleep(2)
        s = Session("admin", PWD); check("ibo-navigation-menu" in s.home, "connexion administrateur"); ids = php("ids") or php("setup")
        for name, run in (("inbox", lambda: inbox(s, ids, box)), ("monitoring", lambda: monitoring(s, ids)), ("sso", lambda: sso(s, ids)), ("inventory", lambda: inventory(s, ids)), ("assets", lambda: assets(s, ids))):
            if not only or name in only: run()
        print(f"{t.count} contrôles passés.")
    finally:
        for p in procs: p.terminate()
        subprocess.run(["docker", "exec", BOX, "supervisorctl", "start", "scheduler"], capture_output=True); shutil.rmtree(d, ignore_errors=True)


if __name__ == "__main__":
    main()

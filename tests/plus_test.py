#!/usr/bin/env python3
"""Tests des modules de messagerie entrante, supervision, connexion unique et suivants. Même usage que suite_test.py.

Services réels : Dovecot (paquet dovecot-imapd). Fournisseur d'identité : tests/oidc.py.
"""
import base64, email.message, email.utils, hmac, html, pathlib, shutil, subprocess, sys, tempfile, threading, time, zipfile, urllib.error, urllib.parse, urllib.request, json, os, re

import suite_test as t
from suite_test import BOX, HERE, HOST, PWD, URL, Session, check, php

IMAPS, OIDC, SSH = 2993, 21500, 20022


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
    mail("ana@suite.test", "Re: message", html="<p>Bonjour</p><style>p{}</style><p>Deuxième <b>ligne</b></p><script>alert(1)</script>"); collect(); g = php("get", "UserRequest", log()[0]["ticket_id"], "description")["description"]; check("Deuxième <b>ligne</b>" in g and "alert" not in g and "p{}" not in g, "message HTML seul : mise en forme gardée, script retiré", g)
    mail("ana@suite.test", "Doublon", "un", id=first); collect(); check(log()[0]["subject"] != "Doublon", "message déjà traité : rien de plus")
    raw = lambda n, text: ((box / "new" / n).write_bytes(text.encode()), os.chown(box / "new" / n, 65534, 65534)); raw("piege1", "From: ana@suite.test\r\nMessage-ID: <piege1@x>\r\nSubject: Date piegee\r\nDate: Fri, 31 Dec 9999 23:59:59 -1200\r\n\r\nx"); raw("piege2", "From: ana@suite.test\r\nMessage-ID: <piege2@x>\r\nSubject: Jeu piege\r\nContent-Type: text/plain; charset=unicode_escape\r\n\r\n\\ud800 fin")
    raw("piege3", 'Authentication-Results: mx.test; spf=pass smtp.mailfrom="dmarc=pass"@pirate.test; dmarc=fail header.from=suite.test\r\nFrom: ana@suite.test\r\nMessage-ID: <piege3@x>\r\nSubject: Usurpation\r\n\r\nx')
    collect(); collect(); check(php("count", "SELECT UserRequest WHERE title = 'Date piegee'") == 1 and php("count", "SELECT UserRequest WHERE title = 'Jeu piege'") == 1, "date et jeu de caractères piégés : un ticket, boîte non bloquée"); check(php("count", "SELECT UserRequest WHERE title = 'Usurpation'") == 0, "verdict DMARC contrefait dans un texte entre guillemets : refusé")
    for i in range(14): mail("bavard@suite.test", f"Salve {i}", "encore")
    collect(); collect(); check(php("count", "SELECT UserRequest WHERE title LIKE 'Salve%'") == 12 and "trop" in log()[0]["reason"], "robot emballé : arrêt à douze tickets par heure")
    mail("ana@suite.test", "Par le planificateur", "ok"); check(php("process", "ItilSuite\\Inbox\\InboxProcess") == "Support : 1", "relève automatique"); s.ok(M, "delete", id=b["id"])


def exchanges(s, ids, d):
    """Qui est le demandeur, qui est prévenu, et ce que montre le ticket."""
    print("Échanges par e-mail"); php("age_inbox"); M, n, box = "itil-inbox", [0], d / "mail"; PASS = {"Authentication-Results": "mx.suite.test; dmarc=pass header.from=x"}
    big = t.png((200, 30, 60)); big = base64.b64decode(big) + b"\0" * 300; tag = f"{int(time.time())}"

    def mail(sender, subject, text="", html=None, cid=(), files=(), inner=None, to="support@suite.test", **head):
        n[0] += 1; m = email.message.EmailMessage(); m["From"], m["To"], m["Subject"], m["Date"], m["Message-ID"] = sender, to, subject, email.utils.formatdate(), f"<x{tag}.{n[0]}@suite.test>"
        for k, v in {**PASS, **head}.items():
            if v: m[k.replace("_", "-")] = v
        m.set_content(text or "\n")
        if html:
            m.add_alternative(html, subtype="html")
            for c, data in cid: m.get_payload()[1].add_related(data, "image", "png", cid=f"<{c}>")
        for name, data in files: m.add_attachment(data, maintype="application", subtype="octet-stream", filename=name)
        if inner: m.add_attachment(inner)
        (box / "new" / f"{time.time():.6f}.x{n[0]}.test").write_bytes(m.as_bytes()); os.system(f"chown -R 65534:65534 {box}/new"); return m["Message-ID"]

    new = lambda cls, **v: php("new", cls, json.dumps(v)); who = lambda e: php("find", f"SELECT Person WHERE email = '{e}'"); get = lambda i, *a: php("get", "UserRequest", i, *a)
    ana, tom = who("ana@suite.test")["id"], who("tom@suite.test")["id"]; php("portaluser", "agent-mail", "Agent-Mail-2026!", tom, "Support Agent")
    client = new("Organization", name="Client Été", code="CLIETE"); conf = {"label": "Échanges", "enabled": True, "host": HOST, "port": IMAPS, "security": "ssl", "verify": False, "auth": "password", "username": "support@suite.test", "password": "Boite-1-Secret", "class": "UserRequest", "unknown": "domains", "domains": ["suite.test"], "org_id": ids["org"], "dmarc": True}
    r = s.call(M, "save", mailbox={**conf, "org_rules": ["client.test = Inconnue"]}); check(not r["ok"] and "Inconnue" in r["error"], "règle vers une organisation absente refusée", str(r))
    st = s.ok(M, "save", mailbox={**conf, "org_rules": ["client.test = CLIETE"]}); b = st["mailboxes"][0]; check(b["org_rules"] == ["client.test = Client Été"], "règle d'organisation relue", str(b["org_rules"])); check(any("itil@suite.test" in x for x in st["advice"]) and any("accusé" in x for x in st["advice"]), "réglages voisins manquants signalés", str(st["advice"]))
    s.ok("itil-notify", "essentials"); check(not any("accusé" in x for x in s.ok(M, "state")["advice"]), "conseil retiré une fois les alertes en service")
    collect = lambda: s.ok(M, "collect", id=b["id"]); log = lambda: s.ok(M, "journal")[0]; sent = lambda: len(mails())

    def since(k, addr):
        time.sleep(1); return [x for x in mails()[k:] if addr in str(x["to"])]

    def one():
        collect(); return log()

    k = sent(); mail("ana@suite.test", "Souris bloquée", "Elle ne bouge plus"); j = one(); tid = j["ticket_id"]; ref = get(tid, "ref")["ref"]; check(len(since(k, "ana@suite.test")) == 1, "accusé de réception envoyé au demandeur")
    php("set", "UserRequest", tid, "team_id", php("find", "SELECT Team WHERE name = 'Messagerie'")["id"]); php("set", "UserRequest", tid, "agent_id", tom); php("stimulus", "UserRequest", tid, "ev_assign"); time.sleep(1)
    k = sent(); mail("ana@suite.test", f"Re: {ref}", "Toujours bloquée"); one(); r = since(k, "tom@suite.test"); check(len(r) == 1 and "Toujours" in r[0]["raw"], "réponse par e-mail : l'agent est prévenu", str(mails()[k:])[:600]); check(since(k, "ana@suite.test") == [], "le demandeur ne reçoit pas sa propre réponse")
    k = sent(); mail("tom@suite.test", f"Re: {ref}", "Essayez un autre port USB"); one(); r = since(k, "ana@suite.test"); check(len(r) == 1 and "autre port" in r[0]["raw"] and since(k, "tom@suite.test") == [], "réponse de l'agent par e-mail : le demandeur la reçoit, l'agent non", str(mails()[k:])[:600])
    k = sent(); php("log_as", tid, "agent-mail", "Depuis la console"); check(len(since(k, "ana@suite.test")) == 1, "réponse de l'agent dans la console : le demandeur la reçoit")
    # Transferts
    body = "Peux-tu regarder ?\n\n-----Message d'origine-----\nDe : Léa Petit <lea@client.test>\nEnvoyé : lundi 14 décembre 2026 09:12\nÀ : Tom Roy\nObjet : Écran noir\n\nBonjour,\nmon écran reste noir.\n"
    mail("tom@suite.test", "TR: Écran noir", body); j = one(); g = get(j["ticket_id"], "title", "description", "private_log", "caller_id_friendlyname", "org_name"); check(g["title"] == "Écran noir" and "Petit" in g["caller_id_friendlyname"] and g["org_name"] == "Client Été" and "reste noir" in g["description"] and "Peux-tu" not in g["description"] and "Peux-tu" in g["private_log"], "transfert par un agent : l'auteur d'origine est le demandeur, dans l'organisation de son domaine", str(g))
    mail("ana@suite.test", "TR: Écran noir", body); j = one(); check("Diaz" in get(j["ticket_id"], "caller_id_friendlyname")["caller_id_friendlyname"], "transfert par un utilisateur : il reste le demandeur")
    mail("tom@suite.test", "TR: Écran noir", body, **{"Authentication-Results": "mx; dmarc=none"}); j = one(); check("Roy" in get(j["ticket_id"], "caller_id_friendlyname")["caller_id_friendlyname"], "agent à l'adresse non garantie : transfert non suivi")
    mail("tom@suite.test", "RE: Écran noir", body); j = one(); check("Roy" in get(j["ticket_id"], "caller_id_friendlyname")["caller_id_friendlyname"], "réponse qui cite un message : ce n'est pas un transfert")
    inner = email.message.EmailMessage(); inner["From"], inner["Subject"] = "Léa Petit <lea@client.test>", "Clavier"; inner.set_content("Touche A cassée"); inner.add_attachment(b"%PDF-1.4 x", maintype="application", subtype="pdf", filename="facture.pdf")
    mail("tom@suite.test", "Clavier", "À traiter", inner=inner); j = one(); g = get(j["ticket_id"], "description", "caller_id_friendlyname"); check("Petit" in g["caller_id_friendlyname"] and "Touche A" in g["description"] and php("count", f"SELECT Attachment WHERE item_id = {j['ticket_id']}") == 1, "message joint : même traitement, avec sa pièce jointe", str(g))
    # Copies
    mail("ana@suite.test", "Salle 3", "Projecteur en panne", to="support@suite.test, Tom Roy <tom@suite.test>, Max Neuf <max@suite.test>, x@ailleurs.test"); j = one(); c = j["ticket_id"]; check(php("count", f"SELECT lnkContactToTicket WHERE ticket_id = {c}") == 2 and who("max@suite.test") and not who("x@ailleurs.test"), "personnes en copie liées au ticket, domaine étranger écarté")
    mail("max@suite.test", f"Re: {get(c, 'ref')['ref']}", "Moi aussi", to="support@suite.test, Paul Neuf <paul@suite.test>"); j = one(); check(j["ticket_id"] == c and j["outcome"] == "updated" and not who("paul@suite.test"), "une personne en copie répond dans le ticket, sans pouvoir y inviter", str(j))
    k = sent(); mail("ana@suite.test", "Salle 4", "x", to="support@suite.test, Faux <faux@suite.test>", **{"Authentication-Results": "mx; dmarc=none"}); j = one(); check(j["outcome"] == "created" and not who("faux@suite.test"), "adresse non garantie : ses copies sont ignorées")
    # Autres adresses
    php("set", "Person", ana, "other_emails", "ana.diaz@perso.test\na_diaz@perso.test"); mail("ana.diaz@perso.test", "Depuis chez moi", "x"); j = one(); check("Diaz" in get(j["ticket_id"], "caller_id_friendlyname")["caller_id_friendlyname"] and not who("ana.diaz@perso.test"), "autre adresse : même personne, pas de seconde fiche")
    mail("aXdiaz@perso.test", "Presque", "x"); check(one()["outcome"] == "refused", "adresse approchante refusée")
    mail("adiaz@suite.test", "Alias inconnu", "x"); j = one(); old = who("adiaz@suite.test")["id"]; p = s.ok(M, "persons", q="Diaz"); check(ana in [x["id"] for x in p], "recherche d'une personne", str(p)); check(s.ok(M, "link", id=j["id"], person=ana) == 1 and "Ana" in get(j["ticket_id"], "caller_id_friendlyname")["caller_id_friendlyname"] and php("get", "Person", old, "status", "email") == {"status": "inactive", "email": ""}, "adresse rattachée : ticket repris, fiche en double fermée")
    mail("adiaz@suite.test", "Alias connu", "x"); check("Ana" in get(one()["ticket_id"], "caller_id_friendlyname")["caller_id_friendlyname"], "message suivant attribué à la bonne personne"); check(not s.call(M, "link", id=s.ok(M, "journal")[0]["id"], person=0)["ok"], "rattachement sans personne refusé")
    # Avis à l'expéditeur
    k = sent(); mail("inconnu@ailleurs.test", "Bonjour", "x"); j = one(); r = since(k, "inconnu@ailleurs.test"); check(j["outcome"] == "refused" and len(r) == 1 and r[0]["auto"] == "auto-replied" and "prévenu" in j["reason"], "refus : l'expéditeur est prévenu, par un message marqué automatique", str(r)[:400] + str(j))
    k = sent(); mail("inconnu@ailleurs.test", "Encore", "x"); one(); mail("victime@ailleurs.test", "Usurpé", "x", **{"Authentication-Results": "mx; dmarc=none"}); one(); mail("victime@ailleurs.test", "Usurpé", "x", **{"Authentication-Results": "mx; dmarc=fail"}); one(); check(since(k, "ailleurs.test") == [], "un seul avis par jour, aucun à une adresse non garantie")
    k = sent(); mail("ana@suite.test", "Outil", "voici", files=[("outil.exe", b"MZ")]); one(); r = since(k, "ana@suite.test"); check(any("outil.exe" in x["raw"] for x in r), "fichier écarté : l'expéditeur le sait", str(r)[:300])
    # Mise en forme
    html = f"""<html><head><style>p{{color:red}}</style></head><body><p onclick="vol()">Voici <b>l'erreur</b> :</p><p><img src="cid:capture" width="90"></p><table><tr><td>Code</td><td>42</td></tr></table><img src="https://espion.test/pixel.gif"><script>vol()</script><a href="javascript:vol()">ici</a> <a href="https://exemple.test/a?b=1&amp;c=2">là</a></body></html>"""
    mail("ana@suite.test", "Capture", "Voici l'erreur", html, [("capture", big)]); j = one(); i = j["ticket_id"]; g = get(i, "description")["description"]; check("<b>l'erreur</b>" in g.replace("&#039;", "'").replace("strong", "b") and "<td>42</td>" in g and "c=2" in g and not any(x in g for x in ("espion", "vol()", "onclick", "color:red")), "mise en forme gardée ; script, style et image distante retirés", g)
    m = re.search(r'src="([^"]+inlineimage[^"]+)"', g); check(m and php("count", f"SELECT InlineImage WHERE item_id = {i}") == 1 and php("count", f"SELECT Attachment WHERE item_id = {i}") == 0, "image à sa place dans le texte, pas en pièce jointe", g)
    url = html_unescape(m[1]); url = URL + "/pages/" + url.split("/pages/")[1]; r = s.o.open(url) if hasattr(s, "o") else s.open(url); check(r.read() == big, "image affichée dans le ticket")
    mail("ana@suite.test", f"Re: {get(i, 'ref')['ref']}", "", '<div>Oui, <i>corrigé</i></div><div class="gmail_quote">Le lun. 14 déc. 2026 à 10:00, Support a écrit :<blockquote>Ancien texte <img src="cid:capture"></blockquote></div>', [("capture", big)]); one(); L = get(i, "public_log")["public_log"]; check("corrig" in L and "Ancien" not in L and php("count", f"SELECT InlineImage WHERE item_id = {i}") == 1 and php("count", f"SELECT Attachment WHERE item_id = {i}") == 0, "réponse mise en forme, citation et image déjà reçue écartées", L)
    for a in s.ok("itil-notify", "alerts")["alerts"]: s.ok("itil-notify", "delete_alert", id=a["id"])
    s.ok(M, "delete", id=b["id"])


html_unescape = html.unescape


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
    x = report(enroll("machine-jumelle", "srv-jumeau", "linux"), "linux", L, {"ip": "10.5.5.7", "name": "srv-jumeau", "serial": "SN-INV-7", "vendor": "Dell Inc.", "model": "Latitude 5450", "chassis": 23, "virt": "none", "cpu": "x", "cpu_count": 2, "ram_mb": 4000, "interfaces": nic("00:1c:23:00:00:07", "10.5.5.7")}, [["bash", "5.2", ""]]); check(x["ok"] and x["data"]["ci"], "même modèle pour un poste et un serveur", str(x))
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


def sources(s, ids):
    """Vraies bases publiques, si l'environnement les joint (REAL_SOURCES=1) : une panne chez elles n'est qu'un avertissement."""
    print("Bases publiques de failles"); M = "itil-inventory"; subprocess.run(["docker", "exec", BOX, "rm", "-f", "/var/www/itil/data/itil-suite/kev.json"], check=True); D = json.loads(php("sources")); tok = s.ok(M, "create_key", label="Réel", org=ids["org"])["token"]; post = lambda k, d: endpoint(M, "report.php", k, d)
    s.ok(M, "save_settings", settings={**s.ok(M, "state")["settings"], **D, "flaws": True, "threshold": "critical", "tickets": False, "org_id": ids["org"]})
    for mid, pf, os_, soft in (("reel-linux", "linux", {"id": "debian", "name": "Debian GNU/Linux", "version": "12"}, [["openssl", "3.0.9-1", ""]]), ("reel-windows", "windows", {"id": "windows", "name": "Microsoft Windows 11", "version": "22631"}, [["Mozilla Firefox 115.0 (x64 fr)", "115.0", "Mozilla"]])):
        k = post(tok, {"action": "enroll", "machine_id": mid, "name": mid, "platform": pf})["data"]["token"]; x = post(k, {"action": "report", "agent": "1.0", "platform": pf, "machine_id": mid, "ip": "10.7.7.7", "user": "", "os": os_, "hardware": {"name": mid, "serial": mid, "vendor": "x", "model": "x", "chassis": 3, "virt": "none", "cpu": "x", "cpu_count": 1, "ram_mb": 2000, "interfaces": []}, "software": soft}); check(x["ok"] and x["data"]["software"] == 1, f"relevé {mid}", str(x))
    r = [s.ok(M, "check_now") for _ in range(2)][-1]; f = s.ok(M, "flaws", state="open"); deb = [x for x in f if x["software"].startswith("openssl") and x["fixed_in"]]; fox = [x for x in f if "Firefox" in x["software"] and x["fixed_in"]]
    for label, found in (("OSV : failles d'openssl sous Debian 12", deb), ("NVD : failles de Firefox 115", fox), ("liste CISA : faille exploitée", [x for x in fox if x["exploited"]])): print(f"  {'ok ' if found else 'AVERTISSEMENT '} {label} : {len(found)}"); t.count += bool(found)
    print("  erreurs :", r["last"]["errors"])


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


def sshd(d):
    """Vrai serveur SSH, un compte, une clé."""
    d = d / "ssh"; d.mkdir(); os.chmod(d, 0o755); run = lambda *a: subprocess.run(a, check=True, capture_output=True)
    run("ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", d / "host"); run("ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", d / "robot"); os.makedirs("/run/sshd", exist_ok=True)
    (d / "conf").write_text(f"Port {SSH}\nHostKey {d}/host\nAuthorizedKeysFile {d}/robot.pub\nStrictModes no\nPasswordAuthentication no\nPermitRootLogin yes\nUsePAM no\nPidFile {d}/pid\n")
    return d, subprocess.Popen(["/usr/sbin/sshd", "-D", "-f", d / "conf", "-E", d / "log"])


def automation(s, ids, d):
    print("Automatisation"); M = "itil-automation"; RUN = "ItilSuite\\Automation\\Runner"; key, srv = sshd(d); ana = php("find", "SELECT Person WHERE email = 'ana@suite.test'")["id"]; team = php("find", "SELECT Team WHERE name = 'Messagerie'")["id"]; tomid = php("find", "SELECT Person WHERE email = 'tom@suite.test'")["id"]
    (d / "ldap").mkdir(); slapd = t.slapd(d / "ldap")
    try:
        time.sleep(1); tom = Session("tom", "Tom-Pass-2026!"); php("portaluser", "ana", "Ana-Pass-2026!", ana); px = Session("ana", "Ana-Pass-2026!")
        conf = {"label": "Redémarrer un service", "kind": "ssh", "who": "agents", "approval": "team", "team_id": team, "host": HOST, "port": SSH, "username": "root", "key": (key / "robot").read_text(), "command": "echo redemarrage de {service} par {note}", "params": [{"key": "service", "label": "Service", "type": "choice", "choices": ["nginx", "apache2"]}, {"key": "note", "label": "Motif", "type": "text"}]}
        hk = s.ok(M, "hostkey", host=HOST, port=SSH); check(hk == subprocess.run(["ssh-keygen", "-lf", key / "host.pub"], capture_output=True, text=True).stdout.split()[1], "empreinte de la machine lue avant toute connexion")
        check(not s.call(M, "save", action_def=conf)["ok"], "clé de machine non acceptée : refus"); conf["hostkey"] = hk
        for bad in ("echo '{service}'", 'echo "a {note} b"', "echo \\{note}", "echo {inconnu}"): check(not s.call(M, "save", action_def={**conf, "command": bad})["ok"], f"commande refusée : {bad}")
        check(not s.call(M, "save", action_def={**conf, "who": "everyone", "approval": "none"})["ok"], "ouverte à tous sans approbation : refus")
        a = s.ok(M, "save", action_def=conf)[0]; check("PRIVATE KEY" not in json.dumps(a) + s.page(M) + tom.page(M) and hk not in tom.page(M), "clé privée jamais renvoyée, machine cachée au support")
        check(not s.call(M, "save", action_def={**a, "host": "pirate.test", "key": ""})["ok"], "clé enregistrée non transmise à une autre machine")
        ask = lambda who, act, **v: who.call(M, "request", id=act["id"], **v); check(not ask(px, a, values={"service": "nginx", "note": "x"})["ok"], "action du support fermée au portail")
        check(not ask(tom, a, values={"service": "sshd", "note": "x"})["ok"] and not ask(tom, a, values={"service": "nginx", "note": "-rf"})["ok"], "choix hors liste et option déguisée refusés")
        evil = "x'; touch /tmp/pirate-itil; echo '$(id)`id`"; r = ask(s, a, values={"service": "nginx", "note": evil})["data"]; check(r["state"] == "waiting", "demande en attente"); php("process", RUN); check(php("get", "AutomationRun", r["id"], "state")["state"] == "waiting", "rien ne s'exécute sans accord")
        check(not s.call(M, "decide", id=r["id"], yes=True)["ok"] and not px.call(M, "decide", id=r["id"], yes=True)["ok"], "le demandeur et un tiers ne peuvent pas approuver"); tom.ok(M, "decide", id=r["id"], yes=True); check(not tom.call(M, "decide", id=r["id"], yes=True)["ok"], "une seule décision")
        php("process", RUN); g = php("get", "AutomationRun", r["id"], "state", "output"); check(g["state"] == "done" and g["output"] == "redemarrage de nginx par " + evil and not os.path.exists("/tmp/pirate-itil"), "commande exécutée, injection inoffensive", str(g)); php("process", RUN)
        r = ask(s, a, values={"service": "nginx", "note": "y"})["data"]; check(not tom.call(M, "decide", id=r["id"], yes=False, why="")["ok"] and tom.ok(M, "decide", id=r["id"], yes=False, why="Pas maintenant") is not None, "refus motivé"); r = ask(tom, a, values={"service": "nginx", "note": "y"})["data"]; check(not tom.call(M, "decide", id=r["id"], yes=True)["ok"], "membre de l'équipe : pas sa propre demande")
        b = next(x for x in s.ok(M, "save", action_def={**a, "id": "", "label": "Échec", "approval": "none", "key": conf["key"], "command": "echo raté; exit 3", "params": []}) if x["label"] == "Échec"); tk = php("ticket", "Ticket automatisé", "x"); r = ask(s, b, ticket=tk)["data"]; php("process", RUN); g = php("get", "AutomationRun", r["id"], "state", "output"); check(g["state"] == "failed" and "3" in g["output"] and "raté" in g["output"], "code de retour signalé", str(g)); check("raté" in php("get", "UserRequest", tk, "private_log")["private_log"], "résultat noté dans le ticket")
        srv.terminate(); srv.wait(); (key / "host").unlink(); (key / "host.pub").unlink(); subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", key / "host"], check=True); srv = subprocess.Popen(["/usr/sbin/sshd", "-D", "-f", key / "conf", "-E", key / "log"]); time.sleep(1); r = ask(s, b)["data"]; php("process", RUN); check(php("get", "AutomationRun", r["id"], "state")["state"] == "failed", "machine remplacée : aucune connexion")
        w = next(x for x in s.ok(M, "save", action_def={"label": "Flux", "kind": "webhook", "who": "everyone", "approval": "manager", "url": f"http://{HOST}:{t.LLM}/hook", "secret": "Secret-Hook-1", "params": []}) if x["label"] == "Flux"); check(not ask(px, w)["ok"], "responsable inconnu : demande impossible"); php("set", "Person", ana, "manager_id", tomid); n = len(mails()); r = ask(px, w, person=tomid)["data"]; check(php("get", "AutomationRun", r["id"], "person_id")["person_id"] in (ana, str(ana)), "un utilisateur du portail n'agit que pour lui"); time.sleep(1); check(any("tom@suite.test" in m["to"] for m in mails()[n:]), "responsable prévenu")
        tom.ok(M, "decide", id=r["id"], yes=True); php("process", RUN); x = t.stub("/signed")[-1]; check(x["signature"] == "sha256=" + hmac.new(b"Secret-Hook-1", x["body"].encode(), "sha256").hexdigest() and json.loads(x["body"])["person"]["email"] == "ana@suite.test", "webhook signé")
        ld = dict(label="Annuaire", type="openldap", host=HOST, port=t.LDAPS, security="ldaps", verify=True, ca_pem=(d / "ldap/ca.pem").read_text(), bind_dn="cn=lecture,dc=suite,dc=test", bind_pwd="Lire-123", base_dn="dc=suite,dc=test", login_attr="uid", user_filter="(objectClass=inetOrgPerson)", default_profiles=["Portal user"], groups=[], org_id=ids["org"], language="FR FR"); did = s.ok("itil-directory", "save", server=ld)["id"]
        z = {"label": "Réinitialiser le mot de passe", "kind": "directory_reset", "who": "everyone", "approval": "manager", "directory": did, "username": "cn=admin,dc=suite,dc=test", "password": "admin"}; check(not s.call(M, "save", action_def={**z, "who": "everyone", "kind": "directory_disable"})["ok"], "fermer un compte : jamais ouvert à tous"); z = next(x for x in s.ok(M, "save", action_def=z) if x["kind"] == "directory_reset")
        subprocess.run(["ldapmodify", "-x", "-H", f"ldap://127.0.0.1:{t.LDAP}", "-D", "cn=admin,dc=suite,dc=test", "-w", "admin"], input="dn: uid=u5,ou=gens,dc=suite,dc=test\nchangetype: modify\nreplace: mail\nmail: ana@suite.test\n", text=True, check=True, capture_output=True)
        bind = lambda p: subprocess.run(["ldapwhoami", "-x", "-H", f"ldap://127.0.0.1:{t.LDAP}", "-D", "uid=u5,ou=gens,dc=suite,dc=test", "-w", p], capture_output=True).returncode == 0
        check(not s.call(M, "save", action_def={**z, "id": "", "who": "agents", "approval": "none"})["ok"], "réinitialisation sans approbation refusée au support"); adm = int(php("user", "admin")["contact"]); check(not ask(s, z, person=adm)["ok"], "compte d'un administrateur hors de portée"); r = ask(px, z)["data"]; tom.ok(M, "decide", id=r["id"], yes=True); php("process", RUN); g = php("get", "AutomationRun", r["id"], "state", "output"); check(g["state"] == "done", "mot de passe réinitialisé dans l'annuaire", str(g)); check(not tom.call(M, "secret", id=r["id"])["ok"] and not s.call(M, "secret", id=r["id"])["ok"], "mot de passe invisible pour l'approbateur et l'administrateur"); pw = px.ok(M, "secret", id=r["id"]); check(bind(pw) and not bind("Secret-5-Ab!") and not px.call(M, "secret", id=r["id"])["ok"] and pw not in json.dumps(s.ok(M, "runs")), "nouveau mot de passe valable, lu une seule fois")
        check(len(px.ok(M, "runs")) == 2 and not px.call(M, "save", action_def=conf)["ok"] and not tom.call(M, "delete", id=a["id"])["ok"] and not px.call(M, "find", what="person", text="a")["ok"], "chacun ne voit que ses demandes, réglages fermés")
    finally:
        srv.terminate(); slapd.terminate()


def journeys(s, ids):
    print("Arrivées et départs"); M = "itil-journeys"; P = "ItilSuite\\Journeys\\JourneyProcess"; day = lambda n: time.strftime("%Y-%m-%d", time.localtime(time.time() + 86400 * n)); tom = Session("tom", "Tom-Pass-2026!"); team = php("find", "SELECT Team WHERE name = 'Messagerie'")["id"]
    check("Page réservée" in tom.page(M), "page fermée hors de l'équipe choisie"); st = json.loads(re.search(r"window\.ITS=(\{.*?\});", s.page(M), re.S).group(1))["settings"]; check(not s.call(M, "start", journey={"kind": "arrival"})["ok"], "étapes à enregistrer d'abord")
    hr = php("new", "Team", json.dumps({"name": "RH", "org_id": ids["org"]})); st.update(team_id=hr, default_team=team); st["arrival"][0]["team_id"] = hr; s.ok(M, "save_settings", settings=st); rh = php("new", "Person", json.dumps({"name": "Humain", "first_name": "Rita", "email": "rita@suite.test", "org_id": ids["org"]})); php("new", "lnkPersonToTeam", json.dumps({"team_id": hr, "person_id": rh})); php("portaluser", "rita", "Rita-Pass-2026!", rh); r = Session("rita", "Rita-Pass-2026!"); check("Préparer" in r.get("/pages/exec.php?exec_module=itil-services&exec_page=status.php&exec_env=production") or r.ok(M, "all") == [], "équipe des ressources humaines admise, même au portail")
    new = {"kind": "arrival", "first_name": "Nora", "name": "Blanc", "email": "nora@suite.test", "org_id": ids["org"], "day": day(10), "needs": ["Ordinateur", "Pirate"], "note": "<script>x</script>", "manager": php("find", "SELECT Person WHERE email = 'tom@suite.test'")["id"]}; check(not r.call(M, "start", journey={**new, "day": "demain"})["ok"] and not r.call(M, "start", journey={**new, "email": "ana@suite.test"})["ok"], "date illisible et adresse déjà prise refusées")
    j = r.ok(M, "start", journey=new)[0]; labels = {x["label"] for x in j["tasks"]}; check("Préparer l'ordinateur" in labels and "Préparer le badge" not in labels and len(j["tasks"]) == 3, "une étape par besoin coché", str(j["tasks"])); x = next(x for x in j["tasks"] if x["label"] == "Préparer l'ordinateur"); check(x["due"] == day(7) and x["team"] == "Messagerie", "échéance et équipe de l'étape", str(x)); jid = j["id"]; tk = php("find", f"SELECT UserRequest WHERE ref = '{j['ref']}'")["id"]; check("<script" not in php("get", "UserRequest", tk, "description")["description"], "texte inoffensif")
    php("process", P); check(php("get", "Journey", jid, "state")["state"] == "open", "parcours ouvert tant qu'il reste une étape"); [php("set", "WorkOrder", w, "status", "closed") for w in php("ids_of", f"SELECT WorkOrder WHERE ticket_id = {tk}")]; php("process", P); check(php("get", "Journey", jid, "state")["state"] == "done" and php("get", "UserRequest", tk, "status")["status"] == "resolved", "tout est fait : ticket résolu")
    nora = php("find", "SELECT Person WHERE email = 'nora@suite.test'")["id"]; php("portaluser", "nora", "Nora-Pass-2026!", nora); pc = php("new", "PC", json.dumps({"name": "PC-NORA", "serialnumber": "NORA1", "org_id": ids["org"], "status": "production"})); php("new", "lnkContactToFunctionalCI", json.dumps({"contact_id": nora, "functionalci_id": pc}))
    j = next(x for x in r.ok(M, "start", journey={"kind": "departure", "person": nora, "day": day(1)}) if x["kind"] == "departure"); check(any("PC-NORA (NORA1)" in x["label"] for x in j["tasks"]), "matériel à récupérer ajouté d'office", str(j["tasks"])); check(not r.call(M, "start", journey={"kind": "departure", "person": nora, "day": day(1)})["ok"], "un seul départ à la fois"); adm = int(php("user", "admin")["contact"]); check(not r.call(M, "start", journey={"kind": "departure", "person": adm, "day": day(1)})["ok"] and not r.call(M, "start", journey={"kind": "departure", "person": rh, "day": day(-3)})["ok"], "départ d'un administrateur ou daté d'hier refusé"); php("process", P); check(php("user", "nora")["status"] == "enabled", "accès ouvert jusqu'au dernier jour"); php("set", "Journey", j["id"], "day", "@-1 day"); php("process", P); check(php("user", "nora")["status"] == "disabled" and php("get", "Person", nora, "status")["status"] == "inactive", "accès fermé le lendemain"); r.ok(M, "cancel", id=j["id"]); check(php("count", f"SELECT WorkOrder WHERE ticket_id = {php('get', 'Journey', j['id'], 'ticket_id')['ticket_id']} AND status = 'open'") == 0, "annulation : étapes fermées")
    check(not r.call(M, "save_settings", settings=st)["ok"], "réglages réservés aux administrateurs")


def services(s, ids):
    print("Services aux utilisateurs"); M = "itil-services"; tom = Session("tom", "Tom-Pass-2026!"); U = f"{URL}/pages/exec.php?exec_module={M}&exec_env=production&exec_page="; anon = lambda u, d=None: t.public(u.replace(URL, "")) if d is None else (lambda r: (r.status, r.read().decode()))(urllib.request.urlopen(urllib.request.Request(u, urllib.parse.urlencode(d).encode()), context=t.NOVERIFY))
    ana = php("find", "SELECT Person WHERE email = 'ana@suite.test'")["id"]; php("user", "ana") or php("portaluser", "ana", "Ana-Pass-2026!", ana); px = Session("ana", "Ana-Pass-2026!")
    s.ok(M, "save_settings", settings={"public": False, "components": ["Messagerie", "Réseau", "Messagerie", ""]}); check(not tom.call(M, "save_settings", settings={})["ok"], "réglages fermés au support"); check('"components"' not in anon(U + "status.php&format=json")[1], "page d'état fermée sans compte")
    n = tom.ok(M, "publish", notice={"kind": "outage", "title": "Messagerie <b>coupée</b>", "message": "Retour prévu à midi", "services": ["Messagerie", "Pirate"], "org_id": 0})[0]; check(n["services"] == ["Messagerie"] and not px.call(M, "publish", notice={"title": "x"})["ok"], "annonce publiée par le support, pas par un utilisateur"); check("coupée" in px.get("/pages/exec.php?exec_module=itil-request&exec_page=index.php&exec_env=production"), "bandeau sur la page de demande")
    tom.ok(M, "publish", notice={"kind": "degraded", "title": "Annonce privée", "message": "Suite SA seulement", "services": ["Réseau"], "org_id": ids["org"]}); j = json.loads(px.get("/pages/exec.php?exec_module=itil-services&exec_page=status.php&exec_env=production&format=json")); check([c["state"] for c in j["components"]] == ["outage", "degraded"], "état de chaque service", str(j)[:400]); s.ok(M, "save_settings", settings={"public": True, "components": ["Messagerie", "Réseau"]}); j = json.loads(anon(U + "status.php&format=json")[1]); check([c["state"] for c in j["components"]] == ["outage", "ok"] and "privée" not in json.dumps(j, ensure_ascii=False) and "coupée" in anon(U + "status.php")[1], "page publique sans les annonces internes", str(j)[:300])
    check(not tom.call(M, "publish", notice={"kind": "maintenance", "title": "x"})["ok"], "maintenance sans dates refusée"); tom.ok(M, "update", id=n["id"], message="Tout est revenu", end=True); check(json.loads(anon(U + "status.php&format=json")[1])["components"][0]["state"] == "ok", "fin annoncée")
    s.ok(M, "save_settings", page="satisfaction.php", settings={"ask": True, "rest_days": 7, "alert": 2}); P = "ItilSuite\\Services\\SatisfactionProcess"
    def solved(title):
        i = php("ticket", title, "x"); tid = php("find", "SELECT Person WHERE email = 'tom@suite.test'")["id"]; team = php("find", "SELECT Team WHERE name = 'Messagerie'")["id"]; php("set", "UserRequest", i, "team_id", team); php("set", "UserRequest", i, "agent_id", tid); php("stimulus", "UserRequest", i, "ev_autoresolve"); php("resolved_at", i, "-2 hours"); return i
    php("config", M, "since", "@-3 hours"); a, b = solved("Écran noir"), solved("Souris cassée"); m = len(mails()); check(php("process", P) == "1 question(s)" and php("process", P) == "0 question(s)", "une question, pas deux la même semaine"); time.sleep(1); mail = next(x for x in mails()[m:] if "ana@suite.test" in x["to"]); link = html.unescape(re.search(r'href="([^"]+answer\.php[^"]+s=1)"', mail["body"]).group(1))
    page = anon(link)[1]; aid = php("find", "SELECT SatisfactionAnswer")["id"]; check("checked" in page and php("get", "SatisfactionAnswer", aid, "score")["score"] in (0, "0"), "ouvrir le lien ne répond pas à la place de la personne"); check(anon(re.sub(r"k=\w{4}", "k=0000", link))[0] == 400 and anon(re.sub(r"a=\d+", "a=999", link))[0] == 400, "lien modifié refusé")
    m = len(mails()); r = anon(link, {"s": 1, "comment": "Trop <i>long</i>"})[1]; check("Merci" in r or "Thank you" in r, "réponse enregistrée sans mot de passe"); time.sleep(1); check(php("get", "SatisfactionAnswer", aid, "score")["score"] in (1, "1") and any("tom@suite.test" in x["to"] for x in mails()[m:]), "mauvaise note : agent prévenu"); rep = tom.ok(M, "report", page="satisfaction.php", days=30); check(rep["average"] == 1 and rep["teams"][0]["name"] == "Messagerie" and rep["comments"][0]["comment"] == "Trop <i>long</i>", "tableau de satisfaction", str(rep)[:400])
    key = base64.b64encode(b"k" * 32).decode(); check(not s.call(M, "teams", secret="court")["ok"], "jeton Teams mal copié refusé"); s.ok(M, "teams", secret=key)
    def ask(text, k=b"k" * 32):
        d = json.dumps({"type": "message", "text": text}).encode(); r = urllib.request.Request(U + "teams.php", d, {"Content-Type": "application/json", "Authorization": "HMAC " + base64.b64encode(hmac.new(k, d, "sha256").digest()).decode()})
        try: return json.loads(urllib.request.urlopen(r, context=t.NOVERIFY).read())["text"]
        except urllib.error.HTTPError as e: return e.code
    x = ask("<at>Support</at> ma boîte de messagerie est pleine"); check("archiver la messagerie" in x and "text=ma%20bo" in x and "privée" not in x, "Teams : réponse de la FAQ et demande préremplie", str(x)); check(ask("x", b"z" * 32) == 401, "Teams : mauvaise signature refusée"); check("ma boîte" in px.get("/pages/exec.php?exec_module=itil-request&exec_page=index.php&exec_env=production&text=ma%20bo%C3%AEte"), "demande préremplie")


def binary(session, path):
    r = session.o.open(urllib.request.Request(URL + path)); return r.headers.get("Content-Type", ""), r.read()


def pdftext(data):
    return subprocess.run(["pdftotext", "-q", "-layout", "-", "-"], input=data, capture_output=True).stdout.decode()


def reports(s, ids):
    print("Rapports"); M = "itil-reports"; P = "ItilSuite\\Reports\\ReportProcess"; tom = Session("tom", "Tom-Pass-2026!"); month = time.strftime("%Y-%m"); last = php("last_month")
    for c, f, want in (("1 200,50 €", "mensuel", 1200.5), ("12,000.00", "", 1000), ("3000", "trimestrielle", 1000), ("gratuit", "", None)): check(php("monthly", c, f) == want, f"coût lu : {c} {f}", str(php("monthly", c, f)))
    s.ok(M, "save_costs", costs={"hourly_rate": "40", "minutes_request": 30, "minutes_incident": 60, "currency": "€"}); svc = ids["service"]; [php("set", "UserRequest", php("ticket", f"Coût {i}", "x"), "service_id", svc) for i in range(3)]
    c = php("new", "ProviderContract", json.dumps({"name": "Hébergement courriel", "org_id": ids["org"], "provider_id": ids["org"], "cost": "2400", "billing_frequency": "annuelle", "end_date": time.strftime("%Y-%m-%d", time.localtime(time.time() + 40 * 86400))})); php("new", "lnkProviderContractToService", json.dumps({"providercontract_id": c, "service_id": svc})); php("new", "ProviderContract", json.dumps({"name": "Contrat offert", "org_id": ids["org"], "provider_id": ids["org"], "cost": "offert"}))
    r = s.ok(M, "month", month=month, org=0); x = next(x for x in r["costs"]["rows"] if x["name"] == "Courriel"); check(x["labour"] >= 60 and x["contracts"] == 200 and x["total"] == x["labour"] + 200, "coût par service", str(x)); check(any("offert" in y for y in r["costs"]["ignored"]), "contrat illisible signalé, pas compté zéro"); check(r["opened"] >= 3 and sum(r["days"]["opened"]) == r["opened"], "tickets du mois"); check(not s.call(M, "month", month="2026-13", org=0)["ok"], "mois invalide refusé")
    kind, pdf = binary(s, f"/pages/exec.php?exec_module={M}&exec_page=index.php&exec_env=production&pdf={month}&org=0"); txt = pdftext(pdf); check(kind == "application/pdf" and "Courriel" in txt and ("Coût par service" in txt or "Cost per service" in txt) and re.search(r"1\s*/\s*\d", txt), "rapport PDF lisible", txt[:600])
    check(not tom.call(M, "save_costs", costs={})["ok"] and tom.call(M, "month", month=month, org=0)["ok"], "réglages fermés au support")
    php("history", "Incident", 20, 2, 12); php("history", "Incident", 20, 30, 12); t1 = php("ticket", "Délai menacé", "x", "Incident"); php("deadline", t1); php("start_at", t1, "-1 hour"); f = s.ok(M, "forecast"); x = next(x for x in f["deadlines"] if x["title"] == "Délai menacé"); check(not x["late"] and x["sample"] == 24 and x["risk"] >= 90, "risque calculé sur les tickets comparables", str(x)); php("deadline_past", t1); check(next(x for x in s.ok(M, "forecast")["deadlines"] if x["title"] == "Délai menacé")["late"], "délai dépassé reconnu"); check(len(f["volume"]["weeks"]) == 26 and len(f["volume"]["labels"]) == 30, "volume par semaine")
    late = php("ticket", "Engagement tenu", "x", "Incident"); php("sla", ids["org"], ids["service"], ids["contract"]); php("set", "Incident", late, "service_id", svc); php("set", "Incident", late, "impact", "1"); php("stimulus", "Incident", late, "ev_autoresolve"); x = s.ok(M, "month", month=month, org=0)["ttr"]; check(x[1] >= 1 and x[0] >= 1, "délai tenu compté comme tenu", str(x))
    check(not s.call(M, "save", schedule={"label": "x", "emails": "pas une adresse"})["ok"], "envoi sans destinataire refusé"); q = s.ok(M, "save", schedule={"label": "Direction", "org_id": 0, "day": 1, "emails": "chef@suite.test, dg@suite.test", "enabled": True})["schedules"][0]; php("schedule_since", q["id"], last); n = len(mails())
    if php("hour") >= 6:
        check(php("process", P) == "1 rapport(s)" and php("process", P) == "0 rapport(s)", "rapport envoyé une seule fois"); time.sleep(1); m = [m for m in mails()[n:] if "chef@suite.test" in m["to"]]; check(m and m[0]["files"] and m[0]["files"][0][0].endswith(".pdf") and m[0]["files"][0][1] > 5000, "PDF joint", str(m)[:300])
    s.ok(M, "delete", id=q["id"])


def compliance(s, ids):
    print("Conformité"); M = "itil-compliance"; tom = Session("tom", "Tom-Pass-2026!"); tomid = php("find", "SELECT Person WHERE email = 'tom@suite.test'")["id"]
    check("réservée" in tom.page(M), "page fermée hors de l'équipe de sécurité"); check(not tom.call(M, "save_risk", token="x", risk={})["ok"], "écriture fermée")
    R = {"name": "Rançongiciel <b>", "org_id": ids["org"], "likelihood": 4, "impact": 5, "residual_likelihood": 2, "residual_impact": 4, "treatment": "reduce", "plan": "Sauvegardes hors ligne"}; r = s.ok(M, "save_risk", risk=R)[0]; check(r["likelihood"] * r["impact"] == 20, "risque enregistré"); check(not s.call(M, "save_risk", risk={**R, "residual_impact": 5, "residual_likelihood": 5})["ok"] and not s.call(M, "save_risk", risk={**R, "treatment": "accept"})["ok"], "résiduel incohérent et acceptation anonyme refusés")
    l = s.ok(M, "controls", framework="iso27001"); check(len(l) == 93 and len(s.ok(M, "controls", framework="nis2")) == 12, "93 mesures ISO, 12 mesures NIS2"); check(any("CMDB" in m[1] for m in next(x for x in l if x["reference"] == "5.9")["measures"]), "constat chiffré sur l'inventaire"); C = {"framework": "iso27001", "reference": "5.9"}
    check(not s.call(M, "save_control", control={**C, "state": "excluded", "justification": ""})["ok"] and not s.call(M, "save_control", control={"framework": "iso27001", "reference": "9.99", "state": "done"})["ok"], "exclusion sans motif et mesure inconnue refusées"); l = s.ok(M, "save_control", control={**C, "state": "done", "justification": "Découverte et agents", "owner_id": tomid}); check(next(x for x in l if x["reference"] == "5.9")["owner"].startswith("Tom"), "mesure en place")
    check(not s.call(M, "add_evidence", evidence={**C, "label": "x", "url": "javascript:alert(1)"})["ok"], "adresse dangereuse refusée"); s.ok(M, "add_evidence", evidence={**C, "label": "Procédure", "url": "https://intranet.test/p"}); l = s.ok(M, "snapshot", framework="iso27001"); e = next(x for x in l if x["reference"] == "5.9")["evidence"]; check({x["kind"] for x in e} == {"measure", "link"}, "preuves"); check(not s.call(M, "delete_evidence", framework="iso27001", id=next(x for x in e if x["kind"] == "measure")["id"])["ok"], "relevé daté conservé")
    txt = pdftext(binary(s, f"/pages/exec.php?exec_module={M}&exec_page=index.php&exec_env=production&pdf=iso27001")[1]); check("8.34" in txt and "Découverte et agents" in txt and "Rançongiciel" in txt, "déclaration d'applicabilité en PDF", txt[:500])
    inc = php("ticket", "Intrusion", "x", "Incident"); ref = php("get", "Incident", inc, "ref")["ref"]; s.ok(M, "save_settings", settings={"iso27001": True, "nis2": True, "team_id": php("find", "SELECT Team WHERE name = 'Messagerie'")["id"], "emails": "rssi@suite.test"}); ago = lambda h: php("ago", h); x = s.ok(M, "declare", incident={"ref": ref, "aware": ago(20)})[0]; check(not s.call(M, "declare", incident={"ref": ref, "aware": ago(20)})["ok"], "suivi une seule fois"); P = "ItilSuite\\Compliance\\ComplianceProcess"; n = len(mails()); check(php("process", P) == "1 rappel(s)" and php("process", P) == "0 rappel(s)", "rappel avant les 24 heures"); time.sleep(1); check(any("rssi@suite.test" in m["to"] for m in mails()[n:]), "responsable de la sécurité prévenu")
    check(not s.call(M, "step", id=x["id"], step="final_at", when=ago(1))["ok"] and not s.call(M, "step", id=x["id"], step="early_at", when=ago(30))["ok"], "ordre et dates vérifiés"); s.ok(M, "step", id=x["id"], step="early_at", when=ago(2)); x = s.ok(M, "step", id=x["id"], step="notified_at", when=ago(1))[0]; check(x["clock"]["final_at"]["due"] > time.strftime("%Y-%m-%d", time.localtime(time.time() + 26 * 86400)), "rapport final un mois après la notification", str(x["clock"])); tom.page(M); check(tom.call(M, "controls", framework="nis2")["ok"] and not tom.call(M, "save_settings", settings={})["ok"], "équipe de sécurité admise, réglages aux administrateurs")


def ai(s, ids):
    print("Agents IA, suite"); M, AG = "itil-ai-agents", "ItilSuite\\AI\\AgentProcess"; base = s.ok(M, "status")["settings"]; s.ok(M, "save_engine", settings={**base, "url": f"http://{HOST}:{t.LLM}", "model": "factice", "embed_model": "factice-embed"}); s.ok(M, "switch", enabled=True)
    for code in ("triage", "assign", "duplicate", "reply", "knowledge", "summary"): s.ok(M, "save_agent", code=code, mode="off", threshold=90)
    docx = tempfile.SpooledTemporaryFile(); z = zipfile.ZipFile(docx, "w"); z.writestr("word/document.xml", "<w:document><w:p><w:t>Procédure de bascule du pare-feu : couper le lien principal puis basculer.</w:t></w:p></w:document>"); z.close(); docx.seek(0)
    pdf = subprocess.run(["docker", "exec", BOX, "php", "-r", "require '/var/www/itil/approot.inc.php'; require APPROOT.'lib/autoload.php'; $o = new TCPDF(); $o->AddPage(); $o->SetFont('dejavusans'); $o->Write(5, 'Remplacement du toner : ouvrir la trappe de l imprimante laser.'); echo $o->Output('', 'S');"], capture_output=True).stdout
    a = php("document", "bascule.docx", "Bascule réseau", ids["org"], base64.b64encode(docx.read()).decode()); b = php("document", "toner.pdf", "Imprimantes", ids["org"], base64.b64encode(pdf).decode()); php("document", "", "Brouillon secret", ids["org"], "<p>Licorne violette</p>", "draft"); c = php("document", "", "Procédure badge", ids["org"], "<p>Le badge perdu se bloque au poste de garde.</p>"); php("forget_documents"); php("process", AG)
    check(php("count", "SELECT AIVector WHERE kind = 'document'") == 3 and all(x in "".join(php("excerpts")) for x in ("pare-feu", "toner", "poste de garde")) and "Licorne" not in "".join(php("excerpts")), "Word, PDF et note indexés, brouillon écarté", str(php("excerpts"))); r = s.ok(M, "ask", question="Comment basculer le pare-feu sur le lien de secours ?"); check("Bascule" in r["sources"][0]["name"], "réponse tirée d'une procédure interne", str(r)); php("set", "DocumentNote", c, "status", "obsolete"); php("forget_documents"); php("process", AG); check(php("count", "SELECT AIVector WHERE kind = 'document'") == 2, "document retiré : oublié")
    key = [php("ticket", "Imprimante du hall bloquée", "Bourrage papier sur l'imprimante du hall", "Incident") for _ in range(6)]; [php("start_at", k, f"-{i} days") for i, k in enumerate(key)]; php("since", "@-30 days"); [php("process", AG) for _ in range(8)]; L = [x for x in s.ok(M, "pending") if x["agent"] == "problem" and "Imprimante" in x["name"]]; check(len(L) == 1 and L[0]["text"].count("I-") >= 5, "incident récurrent : un seul problème proposé", str(L)[:500])
    s.ok(M, "decide", id=L[0]["id"], decision="accept"); p = php("find", "SELECT Problem"); check(p and php("count", f"SELECT Incident WHERE parent_problem_id = {p['id']}") >= 5, "problème ouvert, incidents rattachés"); s.ok(M, "decide", id=L[0]["id"], decision="undo"); check(php("find", "SELECT Problem") is None and php("count", "SELECT Incident WHERE parent_problem_id > 0") == 0, "annulation complète")
    ci = php("new", "Server", json.dumps({"name": "srv-critique", "org_id": ids["org"], "status": "production", "business_criticity": "high"})); ana = php("find", "SELECT Person WHERE email = 'ana@suite.test'")["id"]; ch = php("new", "EmergencyChange", json.dumps({"title": "Mise à jour du noyau", "description": "Redémarrage", "org_id": ids["org"], "caller_id": ana})); php("new", "lnkFunctionalCIToTicket", json.dumps({"functionalci_id": ci, "ticket_id": ch})); php("process", AG); A = php("actions", ch, "EmergencyChange")["change"]; check(A["proposal"]["level"] == "high" and any("criticité" in x or "critical" in x for x in A["proposal"]["facts"]), "changement urgent sur un serveur critique : risque élevé", str(A)); n = php("count", "SELECT AIAction WHERE agent = 'change'"); php("process", AG); check(php("count", "SELECT AIAction WHERE agent = 'change'") == n, "pas réévalué sans modification")
    s.ok(M, "switch", enabled=False)


def mails():
    return json.loads(urllib.request.urlopen(f"http://127.0.0.1:{t.LLM}/mails").read())


def main():
    subprocess.run(["docker", "cp", HERE / "suite-fixture.php", f"{BOX}:/tmp/suite-fixture.php"], check=True, capture_output=True); subprocess.run(["docker", "exec", BOX, "chmod", "644", "/tmp/suite-fixture.php"], check=True); subprocess.run(["docker", "exec", BOX, "supervisorctl", "stop", "scheduler"], check=True, capture_output=True)
    d = pathlib.Path(tempfile.mkdtemp(dir="/var/tmp")); procs = []; only = sys.argv[4].split(",") if len(sys.argv) > 4 else []
    try:
        box, p = dovecot(d); procs = [p, subprocess.Popen([sys.executable, HERE / "stubs.py", str(t.LLM), str(t.SMTP)]), subprocess.Popen([sys.executable, HERE / "oidc.py", str(OIDC), f"http://{HOST}:{OIDC}"])]; time.sleep(2)
        s = Session("admin", PWD); check("ibo-navigation-menu" in s.home, "connexion administrateur"); ids = php("ids") or php("setup"); php("plain_mail")
        for name, run in (("inbox", lambda: inbox(s, ids, box)), ("exchanges", lambda: exchanges(s, ids, box)), ("monitoring", lambda: monitoring(s, ids)), ("sso", lambda: sso(s, ids)), ("inventory", lambda: inventory(s, ids)), ("sources", lambda: os.environ.get("REAL_SOURCES") and sources(s, ids)), ("assets", lambda: assets(s, ids)), ("automation", lambda: automation(s, ids, d)), ("journeys", lambda: journeys(s, ids)), ("services", lambda: services(s, ids)), ("reports", lambda: reports(s, ids)), ("compliance", lambda: compliance(s, ids)), ("ai", lambda: ai(s, ids))):
            if not only or name in only: run()
        print(f"{t.count} contrôles passés.")
    finally:
        for p in procs: p.terminate()
        subprocess.run(["docker", "exec", BOX, "supervisorctl", "start", "scheduler"], capture_output=True); shutil.rmtree(d, ignore_errors=True)


if __name__ == "__main__":
    main()

document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, button, form, tabs, dialog, confirm, table, tag } = window.Suite;
	const app = document.getElementById('its-app');
	const B = window.ITS;
	let servers = B.servers;
	const clone = (o) => JSON.parse(JSON.stringify(o));
	const PRESETS = {
		ad: { port: 636, security: 'ldaps', login_attr: 'sAMAccountName', user_filter: '(&(objectCategory=person)(objectClass=user))', map: { ...B.defaults.map } },
		openldap: { port: 636, security: 'ldaps', login_attr: 'uid', user_filter: '(objectClass=inetOrgPerson)', map: { ...B.defaults.map, employee_number: 'employeeNumber', other_emails: 'mailAlternateAddress' } },
	};

	function home() {
		const ids = Object.keys(servers);
		if (!ids.length) {
			app.replaceChildren(el('div', { class: 'its-start' }, el('h2', {}, T('Quel annuaire utilisez-vous ?', 'Which directory do you use?')), el('div', { class: 'its-choices' },
				choice('ad', 'Active Directory', T('Contrôleur de domaine Windows', 'Windows domain controller')), choice('openldap', 'OpenLDAP', T('Ou tout annuaire LDAP v3', 'Or any LDAP v3 directory')))));
			return;
		}
		app.replaceChildren(table([
			{ label: T('Annuaire', 'Directory'), render: (id) => el('span', {}, servers[id].label, el('small', {}, `${servers[id].host}:${servers[id].port}`)) },
			{ label: T('Sécurité', 'Security'), render: (id) => ({ ldaps: servers[id].verify ? tag('LDAPS', 'ok') : tag(T('LDAPS sans vérification', 'LDAPS unverified'), 'warning'), starttls: servers[id].verify ? tag('StartTLS', 'ok') : tag(T('StartTLS sans vérification', 'StartTLS unverified'), 'warning'), none: tag(T('Non chiffré', 'Not encrypted'), 'error') }[servers[id].security]) },
			{ label: T('Synchronisation', 'Synchronization'), render: (id) => (servers[id].sync ? T(`Toutes les ${servers[id].interval} h`, `Every ${servers[id].interval} h`) : T('Manuelle', 'Manual')) },
			{ label: '', render: (id) => button(T('Ouvrir', 'Open'), 'soft', () => edit(id)) },
		], ids, ''), el('div', { class: 'its-actions' }, button(T('Ajouter un Active Directory', 'Add an Active Directory'), 'primary', () => edit(null, 'ad')), button(T('Ajouter un annuaire LDAP', 'Add an LDAP directory'), 'soft', () => edit(null, 'openldap'))));
	}
	const choice = (type, title, text) => el('button', { type: 'button', class: 'its-choice', onclick: () => edit(null, type) }, el('strong', {}, title), text);

	function edit(id, type) {
		const v = id ? clone(servers[id]) : { ...clone(B.defaults), ...clone(PRESETS[type]), type, org_id: Object.keys(B.orgs)[0] || 0, default_profiles: ['Portal user'].filter((p) => B.profiles.includes(p)), ca_pem: '' };
		v.ca_clear = false;
		const m = v.map;
		const result = el('div', { 'aria-live': 'polite' });
		const send = (action, extra = {}) => api(action, { id, server: v, ...extra });
		const f = (key, label, t, x = {}) => ({ key, label, type: t, ...x });

		const connection = () => el('div', {}, form([
			{ title: T('Serveur', 'Server'), fields: [f('label', T('Nom de cet annuaire', 'Name of this directory'), 'text', { placeholder: 'Siège' }), f('host', T('Hôte ou adresse IP', 'Host or IP address'), 'text', { placeholder: 'dc01.exemple.local' }),
				f('security', T('Sécurité', 'Security'), 'select', { options: { ldaps: 'LDAPS (636)', starttls: 'StartTLS (389)', none: T('Aucune : mots de passe en clair sur le réseau', 'None: passwords in clear on the network') } }), f('port', 'Port', 'number', { min: 1, max: 65535 }),
				f('verify', T('Vérifier le certificat', 'Verify the certificate'), 'toggle', { when: (x) => x.security !== 'none', help: T('Sans vérification, un intermédiaire peut lire les mots de passe.', 'Without it, someone in the middle can read passwords.') }),
				f('ca_pem', T('Certificat de votre autorité (PEM)', 'Your authority certificate (PEM)'), 'code', { rows: 4, wide: true, when: (x) => x.security !== 'none' && x.verify, placeholder: '-----BEGIN CERTIFICATE-----', help: v.has_ca ? T('Un certificat est enregistré. En coller un autre le remplace.', 'A certificate is stored. Pasting another replaces it.') : T('Nécessaire si le certificat vient d\'une autorité interne.', 'Needed if the certificate comes from an internal authority.') })] },
			{ title: T('Compte de service', 'Service account'), help: T('Un compte en lecture seule suffit.', 'A read-only account is enough.'), fields: [f('bind_dn', T('Compte', 'Account'), 'text', { placeholder: v.type === 'ad' ? 'svc-itil@exemple.local' : 'cn=lecture,dc=exemple,dc=fr' }), f('bind_pwd', T('Mot de passe', 'Password'), 'password', { placeholder: v.has_pwd ? T('Enregistré, laisser vide pour le garder', 'Stored, leave empty to keep it') : '' })] },
			{ title: T('Utilisateurs', 'Users'), fields: [f('base_dn', T('Base de recherche', 'Search base'), 'text', { placeholder: 'OU=Utilisateurs,DC=exemple,DC=local', wide: true }), f('login_attr', T('Attribut servant d\'identifiant', 'Attribute used as login'), 'text'), f('user_filter', T('Filtre', 'Filter'), 'text', { wide: true })] }], v, (key) => {
			if (key === 'security') { v.port = v.security === 'ldaps' ? 636 : 389; const p = app.querySelector('[data-key=port] input'); if (p) p.value = v.port; }
		}), el('div', { class: 'its-actions' }, button(T('Tester la connexion', 'Test the connection'), 'soft', async () => {
			const r = await send('test');
			result.replaceChildren(el('ul', { class: 'its-steps' }, r.steps.map((s) => el('li', { class: s.ok ? 'ok' : 'ko' }, el('strong', {}, s.label), ' ', s.detail))), r.sample.length ? table([
				{ label: T('Identifiant', 'Login'), key: 'login' }, { label: T('Prénom', 'First name'), key: 'first_name' }, { label: T('Nom', 'Last name'), key: 'name' }, { label: 'E-mail', key: 'email' }, { label: T('État', 'Status'), render: (u) => (u.disabled ? tag(T('Désactivé', 'Disabled'), 'warning') : tag(T('Actif', 'Active'), 'ok')) }], r.sample, '') : '');
		}), button(T('Tester un utilisateur', 'Test a user'), 'ghost', () => {
			const t = { login: '', password: '' };
			const d = dialog(T('Tester un utilisateur', 'Test a user'), form([{ title: T('Identifiants', 'Credentials'), help: T('Le mot de passe n\'est ni enregistré ni journalisé.', 'The password is neither stored nor logged.'), fields: [f('login', T('Identifiant', 'Login')), f('password', T('Mot de passe', 'Password'), 'password')] }], t), [button(T('Vérifier', 'Check'), 'primary', async () => { toast(T('Mot de passe accepté pour ', 'Password accepted for ') + await send('login', t)); d.close(); })]);
		})), result);

		const profilesPicker = (list, changed) => el('div', { class: 'its-checks' }, B.profiles.map((p) => { const cid = 'p' + Math.random().toString(36).slice(2); return el('span', {}, el('input', { type: 'checkbox', id: cid, checked: list.includes(p), onchange: (e) => { if (e.target.checked) list.push(p); else list.splice(list.indexOf(p), 1); changed(); } }), el('label', { for: cid }, p)); }));
		function rights() {
			const root = el('div', {});
			const draw = () => root.replaceChildren(
				el('p', {}, T('Un utilisateur reçoit les profils de tous ses groupes ou, s\'il n\'est dans aucun, les profils par défaut. Sans aucun profil, il n\'est pas importé.', 'A user gets the profiles of all their groups or, if they are in none, the default profiles. Without any profile, they are not imported.')),
				el('fieldset', {}, el('legend', {}, T('Profils par défaut', 'Default profiles')), profilesPicker(v.default_profiles, () => {})),
				...v.groups.map((g, i) => el('fieldset', {}, el('legend', {}, g.dn.split(',')[0] || T('Nouveau groupe', 'New group')),
					el('div', { class: 'its-filters' }, el('input', { type: 'text', value: g.dn, 'aria-label': T('DN du groupe', 'Group DN'), placeholder: 'CN=Support,OU=Groupes,DC=exemple,DC=local', oninput: (e) => { g.dn = e.target.value; } }), button(T('Retirer', 'Remove'), 'ghost', () => { v.groups.splice(i, 1); draw(); })), profilesPicker(g.profiles, () => {}))),
				el('div', { class: 'its-actions' }, button(T('Chercher un groupe', 'Find a group'), 'soft', () => {
					const q = { text: '' }; const found = el('div', {});
					const d = dialog(T('Chercher un groupe', 'Find a group'), el('div', {}, form([{ title: T('Groupe', 'Group'), fields: [f('text', T('Nom ou début du nom', 'Name or start of name'))] }], q), found), [button(T('Chercher', 'Search'), 'primary', async () => {
						const dns = await send('groups', q);
						found.replaceChildren(dns.length ? el('ul', { class: 'its-picklist' }, dns.map((dn) => el('li', {}, el('button', { type: 'button', onclick: () => { v.groups.push({ dn, profiles: [] }); d.close(); draw(); } }, dn)))) : el('p', { class: 'its-empty' }, T('Aucun groupe trouvé.', 'No group found.')));
					})]);
				}), button(T('Saisir un DN', 'Type a DN'), 'ghost', () => { v.groups.push({ dn: '', profiles: [] }); draw(); })));
			draw();
			return root;
		}

		const mapping = () => form([{ title: T('Attributs de l\'annuaire', 'Directory attributes'), help: T('Laissez vide ce que l\'annuaire ne contient pas.', 'Leave empty what the directory does not hold.'), fields: [f('first_name', T('Prénom', 'First name')), f('name', T('Nom', 'Last name')), f('email', 'E-mail'), f('phone', T('Téléphone', 'Phone')), f('mobile_phone', T('Mobile', 'Mobile')), f('function', T('Fonction', 'Function')), f('employee_number', T('Matricule', 'Employee number')), f('other_emails', T('Autres adresses e-mail', 'Other email addresses'), 'text', { help: T('Alias de messagerie : un e-mail envoyé depuis l\'un d\'eux est attribué à la bonne personne.', 'Mail aliases: a message sent from one of them is attributed to the right person.') }), f('organization', T('Organisation', 'Organization'), 'text', { help: T('Comparée au nom ou au code des organisations ; à défaut, organisation par défaut.', 'Compared with organization names or codes; otherwise the default organization.') })] }], m);

		function sync() {
			const out = el('div', { 'aria-live': 'polite' });
			const report = (r, dry) => el('div', {}, el('p', {}, T(`${r.found} comptes lus dans l'annuaire.`, `${r.found} accounts read from the directory.`)), r.errors.map((e) => el('p', { class: 'its-note its-error' }, e)),
				[['created', dry ? T('À créer', 'To create') : T('Créés', 'Created')], ['updated', dry ? T('À mettre à jour', 'To update') : T('Mis à jour', 'Updated')], ['disabled', dry ? T('À désactiver', 'To disable') : T('Désactivés', 'Disabled')], ['skipped', T('Ignorés', 'Skipped')]].map(([k, l]) => el('details', { open: r[k].length > 0 && r[k].length <= 15 }, el('summary', {}, `${l} : ${r[k].length}`), el('ul', {}, r[k].slice(0, 300).map((x) => el('li', {}, x))))));
			const hist = el('div', {});
			const loadHist = () => id && api('history', { id }).then((h) => hist.replaceChildren(el('h3', {}, T('Historique', 'History')), table([{ label: 'Date', key: 'at' }, { label: T('Résultat', 'Result'), render: (r) => tag(r.label, { ok: 'ok', partial: 'warning', failed: 'error', running: 'info' }[r.status]) }, { label: T('Trouvés', 'Found'), num: true, key: 'found' }, { label: T('Créés', 'Created'), num: true, key: 'created' }, { label: T('Mis à jour', 'Updated'), num: true, key: 'updated' }, { label: T('Désactivés', 'Disabled'), num: true, key: 'disabled' }, { label: '', render: (r) => (r.details ? button(T('Détail', 'Details'), 'ghost', () => dialog(r.at, el('pre', {}, r.details))) : null) }], h, T('Aucune synchronisation pour l\'instant.', 'No synchronization yet.'))));
			loadHist();
			return el('div', {}, form([
				{ title: T('Comptes et synchronisation', 'Accounts and synchronization'), fields: [f('jit', T('Créer le compte à la première connexion', 'Create the account at first login'), 'toggle', { help: T('Toute personne de l\'annuaire peut se connecter et faire une demande sans attendre la synchronisation.', 'Anyone in the directory can sign in and make a request without waiting for synchronization.') }), f('sync', T('Synchroniser automatiquement', 'Synchronize automatically'), 'toggle'), f('interval', T('Toutes les (heures)', 'Every (hours)'), 'number', { min: 1, max: 168 }), f('org_id', T('Organisation par défaut', 'Default organization'), 'select', { options: B.orgs }), f('language', T('Langue des nouveaux comptes', 'Language of new accounts'), 'select', { options: B.languages })] },
				{ title: T('Ce que l\'annuaire décide', 'What the directory decides'), fields: [f('manage_profiles', T('Profils', 'Profiles'), 'toggle', { help: T('Remplace à chaque passage les profils donnés à la main.', 'Replaces profiles given by hand at every run.') }), f('deactivate', T('Désactivation des comptes disparus', 'Disabling of missing accounts'), 'toggle'), f('guard', T('Seuil d\'arrêt', 'Stop threshold'), 'range', { min: 0, max: 100, step: 5, unit: ' %', help: T('Si davantage de comptes devaient être désactivés d\'un coup, aucun ne l\'est.', 'If more accounts than this would be disabled at once, none is.') })] }], v),
			id ? el('div', { class: 'its-actions' }, button(T('Simuler', 'Simulate'), 'soft', async () => { await save(false); out.replaceChildren(report(await api('preview', { id }), true)); }), button(T('Synchroniser maintenant', 'Synchronize now'), 'ghost', async () => { await save(false); out.replaceChildren(report(await api('sync', { id }), false)); loadHist(); })) : el('p', { class: 'its-help' }, T('Enregistrez l\'annuaire pour simuler une synchronisation.', 'Save the directory to simulate a synchronization.')), out, hist);
		}

		async function save(reload = true) {
			const r = await send('save');
			servers = r.servers; id = r.id; Object.assign(v, { bind_pwd: '', has_pwd: servers[id].has_pwd, ca_pem: '', has_ca: servers[id].has_ca });
			if (reload) { toast(T('Annuaire enregistré.', 'Directory saved.')); edit(id); }
		}
		app.replaceChildren(
			el('div', { class: 'its-subhead' }, button(T('Tous les annuaires', 'All directories'), 'ghost', () => { history.replaceState(null, '', '#'); home(); }, 'fas fa-arrow-left'), el('h2', {}, v.label || T('Nouvel annuaire', 'New directory'))),
			tabs([{ id: 'connexion', label: T('Connexion', 'Connection'), render: connection }, { id: 'droits', label: T('Groupes et profils', 'Groups and profiles'), render: rights }, { id: 'attributs', label: T('Attributs', 'Attributes'), render: mapping }, { id: 'synchronisation', label: T('Synchronisation', 'Synchronization'), render: sync }]),
			el('div', { class: 'its-actions its-sticky' }, button(T('Enregistrer', 'Save'), 'primary', () => save()), id ? button(T('Supprimer', 'Delete'), 'ghost', async () => {
				if (!await confirm(T('Supprimer cet annuaire ?', 'Delete this directory?'), v.label, T('Supprimer', 'Delete'))) return;
				servers = (await api('delete', { id })).servers; home();
			}) : null));
	}
	home();
});

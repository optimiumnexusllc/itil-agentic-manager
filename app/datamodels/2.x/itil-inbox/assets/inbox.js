document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, button, form, tabs, dialog, confirm, table, tag } = window.Suite;
	const B = window.ITS; let S = B.state;
	const PRESETS = { other: T('Autre serveur IMAP', 'Other IMAP server'), ms: 'Microsoft 365', google: 'Google Workspace' };
	const OUT = { created: [T('Ticket créé', 'Ticket created'), 'ok'], updated: [T('Réponse ajoutée', 'Reply added'), 'ok'], refused: [T('Refusé', 'Refused'), 'warning'], ignored: [T('Ignoré', 'Ignored'), 'info'], failed: [T('Échec', 'Failed'), 'error'] };
	function boxes() {
		const root = el('div', {});
		const edit = (b) => {
			const v = { label: '', enabled: true, host: '', port: 993, security: 'ssl', verify: true, auth: 'password', username: '', password: '', tenant: '', client_id: '', client_secret: '', service_key: '', folder: 'INBOX', done_folder: '', class: 'UserRequest', unknown: 'domains', domains: [], org_id: Object.keys(B.orgs)[0], team_id: 0, dmarc: true, ...JSON.parse(JSON.stringify(b || {})) };
			v.preset = v.auth === 'oauth_ms' ? 'ms' : v.auth === 'oauth_google' ? 'google' : 'other';
			const kept = (k) => (v['has_' + k] ? T('Enregistré', 'Saved') : '');
			const is = (a) => (x) => x.auth === a;
			const body = el('div', {}); const result = el('div', { role: 'status' });
			const draw = () => body.replaceChildren(form([
				{ title: T('Boîte', 'Mailbox'), fields: [
					{ key: 'preset', label: T('Messagerie', 'Mail service'), type: 'select', options: PRESETS }, { key: 'username', label: T('Adresse de la boîte', 'Mailbox address'), placeholder: 'support@exemple.fr' }, { key: 'label', label: T('Nom affiché', 'Display name') }, { key: 'enabled', label: T('Relever cette boîte', 'Collect this mailbox'), type: 'toggle' },
					{ key: 'host', label: T('Serveur', 'Server'), when: is('password') }, { key: 'security', label: T('Sécurité', 'Security'), type: 'select', options: { ssl: 'IMAPS', tls: 'STARTTLS' }, when: is('password') }, { key: 'port', label: 'Port', type: 'number', min: 1, max: 65535, when: is('password') }, { key: 'password', label: T('Mot de passe', 'Password'), type: 'password', placeholder: kept('password'), when: is('password') }, { key: 'verify', label: T('Vérifier le certificat', 'Verify the certificate'), type: 'toggle', when: is('password') },
					{ key: 'tenant', label: T('Identifiant de l\'annuaire (tenant)', 'Directory (tenant) ID'), when: is('oauth_ms') }, { key: 'client_id', label: T('Identifiant de l\'application', 'Application ID'), when: is('oauth_ms') }, { key: 'client_secret', label: T('Secret de l\'application', 'Application secret'), type: 'password', placeholder: kept('client_secret'), when: is('oauth_ms'), help: T('Dans Entra ID : droit d\'application IMAP.AccessAsApp, puis accès donné à cette seule boîte dans Exchange. Le guide est dans la documentation.', 'In Entra ID: application permission IMAP.AccessAsApp, then access granted to this mailbox only in Exchange. The guide is in the documentation.') },
					{ key: 'service_key', label: T('Clé JSON du compte de service', 'Service account JSON key'), type: 'code', rows: 5, wide: true, placeholder: kept('service_key'), when: is('oauth_google'), help: T('Compte de service avec délégation au domaine pour https://mail.google.com/.', 'Service account with domain-wide delegation for https://mail.google.com/.') },
					{ key: 'folder', label: T('Dossier relevé', 'Collected folder') }, { key: 'done_folder', label: T('Ranger ensuite dans', 'Then move to'), placeholder: T('laisser sur place, marqué lu', 'leave in place, marked read') },
				] },
				{ title: T('Tickets', 'Tickets'), fields: [
					{ key: 'class', label: T('Créer', 'Create'), type: 'select', options: { UserRequest: T('une demande', 'a user request'), Incident: T('un incident', 'an incident') } }, { key: 'team_id', label: T('Équipe', 'Team'), type: 'select', options: { 0: T('à affecter', 'to assign'), ...B.teams } },
					{ key: 'unknown', label: T('Expéditeur inconnu', 'Unknown sender'), type: 'select', options: { domains: T('accepté s\'il vient de ces domaines', 'accepted if from these domains'), create: T('toujours accepté', 'always accepted'), refuse: T('toujours refusé', 'always refused') } }, { key: 'domains', label: T('Domaines acceptés', 'Accepted domains'), type: 'lines', placeholder: 'exemple.fr', when: (x) => x.unknown === 'domains' },
					{ key: 'org_id', label: T('Son organisation', 'Their organization'), type: 'select', options: B.orgs, when: (x) => x.unknown !== 'refuse' }, { key: 'dmarc', label: T('Refuser les adresses usurpées', 'Refuse forged addresses'), type: 'toggle', help: T('D\'après le contrôle DMARC fait par votre messagerie.', 'Based on the DMARC check done by your mail service.') },
				] },
			], v, (k) => { if (k === 'preset') { v.auth = { ms: 'oauth_ms', google: 'oauth_google', other: 'password' }[v.preset]; v.host = { ms: 'outlook.office365.com', google: 'imap.gmail.com', other: '' }[v.preset]; v.port = 993; v.security = 'ssl'; v.verify = true; draw(); } }), result);
			draw();
			const d = dialog(b ? v.label : T('Nouvelle boîte', 'New mailbox'), body, [button(T('Enregistrer', 'Save'), 'primary', async () => { S = await api('save', { mailbox: v }); d.close(); list(); }), button(T('Tester', 'Test'), 'soft', async () => { result.replaceChildren(); try { const r = await api('test', { mailbox: v }); result.replaceChildren(el('p', { class: 'its-note its-ok' }, T(`Connexion réussie, ${r.unseen} message(s) non lu(s).`, `Connected, ${r.unseen} unread message(s).`))); } catch (e) { result.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)); } })]);
		};
		const list = () => root.replaceChildren(
			table([{ label: T('Boîte', 'Mailbox'), render: (b) => el('div', {}, el('strong', {}, b.label), el('small', {}, b.username)) }, { label: T('Crée', 'Creates'), render: (b) => (b.class === 'Incident' ? T('un incident', 'an incident') : T('une demande', 'a user request')) }, { label: T('État', 'Status'), render: (b) => el('div', {}, !b.enabled ? tag(T('Arrêtée', 'Stopped'), 'info') : !b.state ? tag(T('En attente', 'Waiting'), 'info') : b.state.error ? tag(T('En échec', 'Failing'), 'error') : tag(T('Relevée', 'Collected'), 'ok'), b.state?.error ? el('small', {}, b.state.error) : b.state ? el('small', {}, new Date(b.state.at * 1000).toLocaleTimeString()) : null) },
				{ label: '', render: (b) => el('div', { class: 'its-actions' }, button(T('Relever maintenant', 'Collect now'), 'soft', async () => { const n = await api('collect', { id: b.id }); toast(T(`${n} message(s) traité(s).`, `${n} message(s) processed.`)); }), button(T('Modifier', 'Edit'), 'ghost', () => edit(b)), button(T('Supprimer', 'Delete'), 'ghost', async () => { if (await confirm(T('Ne plus relever cette boîte ?', 'Stop collecting this mailbox?'), b.username, T('Supprimer', 'Delete'))) { S = await api('delete', { id: b.id }); list(); } })) }],
			S.mailboxes, T('Aucune boîte. Ajoutez l\'adresse où vos utilisateurs écrivent au support.', 'No mailbox. Add the address your users write to for support.')),
			el('div', { class: 'its-actions' }, button(T('Ajouter une boîte', 'Add a mailbox'), 'primary', () => edit(null))));
		list();
		return root;
	}
	function journal() {
		const root = el('div', {}, el('p', {}, T('Chargement…', 'Loading…')));
		api('journal').then((l) => root.replaceChildren(table([{ label: T('Traité', 'Processed'), key: 'processed_at' }, { label: T('Message', 'Message'), render: (m) => el('div', {}, m.subject, el('small', {}, m.sender)) }, { label: T('Résultat', 'Outcome'), render: (m) => el('div', {}, tag(...OUT[m.outcome]), m.reason ? el('small', {}, m.reason) : null) }, { label: 'Ticket', render: (m) => (m.url ? el('a', { href: m.url }, m.ticket_ref) : '-') }], l, T('Aucun message traité.', 'No message processed.')))).catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		return root;
	}
	document.getElementById('its-app').replaceChildren(tabs([{ id: 'boites', label: T('Boîtes', 'Mailboxes'), render: boxes }, { id: 'messages', label: T('Messages', 'Messages'), render: journal }]));
});

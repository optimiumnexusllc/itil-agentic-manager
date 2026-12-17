document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, run, button, form, tabs, dialog, confirm, table, tag } = window.Suite;
	const app = document.getElementById('its-app');
	const B = window.ITS;
	const clone = (x) => JSON.parse(JSON.stringify(x));
	const loading = () => el('p', {}, T('Chargement…', 'Loading…'));
	const steps = (r) => el('ul', { class: 'its-steps' }, r.steps.map((s) => el('li', { class: s.ok ? 'ok' : 'ko' }, el('strong', {}, s.label), s.detail ? el('span', {}, s.detail) : null)));
	const describes = {};
	const describe = async (cls) => (describes[cls] ??= await api('describe', { class: cls }));

	/* --- Messagerie --- */
	const PROVIDERS = {
		custom: [T('Autre serveur', 'Other server'), {}],
		m365: ['Microsoft 365', { host: 'smtp.office365.com', port: 587, security: 'tls' }],
		google: ['Google Workspace / Gmail', { host: 'smtp.gmail.com', port: 465, security: 'ssl' }],
		ovh: ['OVHcloud', { host: 'ssl0.ovh.net', port: 465, security: 'ssl' }],
		ionos: ['IONOS', { host: 'smtp.ionos.fr', port: 465, security: 'ssl' }],
		brevo: ['Brevo', { host: 'smtp-relay.brevo.com', port: 587, security: 'tls' }],
		ses: ['Amazon SES (Paris)', { host: 'email-smtp.eu-west-3.amazonaws.com', port: 465, security: 'ssl' }],
	};
	const PORTS = { ssl: 465, tls: 587, none: 25 };
	function mailTab() {
		const root = el('div', {});
		const v = clone(B.mail);
		v.provider = Object.keys(PROVIDERS).find((k) => PROVIDERS[k][1].host && PROVIDERS[k][1].host === v.host) || 'custom';
		if (!v.host) Object.assign(v, { security: 'tls', port: 587, verify: true });
		const target = { to: B.me };
		const draw = () => {
			const result = el('div', {});
			root.replaceChildren(
				B.mail.ready ? el('p', { class: 'its-note its-ok' }, T(`Les messages partent par ${B.mail.host}, port ${B.mail.port}, au nom de ${B.mail.from}.`, `Messages go through ${B.mail.host}, port ${B.mail.port}, as ${B.mail.from}.`)) : el('p', { class: 'its-note its-warning' }, T('Aucun serveur n\'est réglé : aucun message ne part.', 'No server is set: no message is sent.')),
				form([
					{ title: T('Serveur', 'Server'), fields: [
						{ key: 'provider', label: T('Fournisseur', 'Provider'), type: 'select', options: Object.fromEntries(Object.entries(PROVIDERS).map(([k, [l]]) => [k, l])) },
						{ key: 'host', label: T('Adresse du serveur', 'Server address'), placeholder: 'smtp.exemple.fr' },
						{ key: 'security', label: T('Sécurité', 'Security'), type: 'select', options: { ssl: 'SMTPS (TLS)', tls: 'STARTTLS', none: T('Aucune', 'None') }, help: T('SMTPS chiffre dès la connexion (port 465). STARTTLS passe au chiffrement ensuite (port 587).', 'SMTPS encrypts from the start (port 465). STARTTLS switches to encryption afterwards (port 587).') },
						{ key: 'port', label: 'Port', type: 'number', min: 1, max: 65535 },
						{ key: 'verify', label: T('Vérifier le certificat du serveur', 'Verify the server certificate'), type: 'toggle', when: (x) => x.security !== 'none' },
					] },
					{ title: T('Compte', 'Account'), help: T('Laissez vide pour un relais interne qui n\'en demande pas.', 'Leave empty for an internal relay that needs none.'), fields: [
						{ key: 'username', label: T('Identifiant', 'User name') },
						{ key: 'password', label: T('Mot de passe', 'Password'), type: 'password', placeholder: B.mail.has_password ? T('Enregistré', 'Saved') : '' },
					] },
					{ title: T('Expéditeur', 'Sender'), fields: [
						{ key: 'from', label: T('Adresse', 'Address'), type: 'email', placeholder: 'support@exemple.fr', help: T('Doit être autorisée par le serveur.', 'Must be allowed by the server.') },
						{ key: 'from_label', label: T('Nom affiché', 'Display name') },
						{ key: 'background', label: T('Envoyer en arrière-plan', 'Send in the background'), type: 'toggle', help: T('La page n\'attend pas le serveur, et un envoi raté est repris.', 'Pages do not wait for the server, and a failed message is retried.') },
					] },
				], v, (key) => {
					if (key === 'provider' && PROVIDERS[v.provider][1].host) { Object.assign(v, PROVIDERS[v.provider][1]); draw(); }
					if (key === 'security') { v.port = PORTS[v.security]; draw(); }
				}),
				v.security === 'none' ? el('p', { class: 'its-note its-warning' }, T('Sans chiffrement, messages et mot de passe circulent en clair sur le réseau.', 'Without encryption, messages and password travel in clear text.')) : '',
				el('div', { class: 'its-filters' }, el('input', { type: 'email', value: target.to, 'aria-label': T('Adresse de l\'essai', 'Test address'), placeholder: T('Adresse qui recevra l\'essai', 'Address to receive the test'), oninput: (e) => { target.to = e.target.value; } }), button(T('Tester ces réglages', 'Test these settings'), 'soft', async () => {
					result.replaceChildren(loading());
					try { const r = await api('test_mail', { settings: v, to: target.to }); result.replaceChildren(steps(r), el('p', { class: r.ok ? 'its-note its-ok' : 'its-note its-error' }, r.ok ? T('Tout est bon. Vérifiez la réception, courrier indésirable compris.', 'All good. Check delivery, junk folder included.') : T('Corrigez l\'étape en rouge, puis recommencez.', 'Fix the red step, then try again.'))); } catch (e) { result.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)); }
				})),
				result,
				el('div', { class: 'its-actions its-sticky' }, button(T('Enregistrer', 'Save'), 'primary', async () => { B.mail = await api('save_mail', { settings: v }); toast(T('Messagerie enregistrée.', 'Mail server saved.')); root.replaceWith(mailTab()); })));
		};
		draw();
		return root;
	}

	/* --- Sélecteur d'objets --- */
	function picker(cls, ids, changed) {
		const names = {};
		const chips = el('div', { class: 'ntf-chips' });
		const list = el('ul', { class: 'its-picklist', hidden: true });
		const drawChips = () => chips.replaceChildren(...ids.map((id) => el('span', { class: 'ntf-chip' }, names[id] || '#' + id, el('button', { type: 'button', 'aria-label': T('Retirer', 'Remove'), onclick: () => { ids.splice(ids.indexOf(id), 1); drawChips(); changed(); } }, '×'))));
		let timer;
		const input = el('input', { type: 'search', placeholder: T('Chercher…', 'Search…'), 'aria-label': T('Chercher', 'Search'), oninput: () => {
			clearTimeout(timer);
			timer = setTimeout(() => run(null, async () => {
				if (input.value.trim().length < 2) { list.hidden = true; return; }
				const found = await api('lookup', { class: cls, text: input.value });
				list.replaceChildren(...(found.length ? found.map((f) => el('li', {}, el('button', { type: 'button', onclick: () => { names[f.id] = f.name; if (!ids.includes(f.id)) ids.push(f.id); input.value = ''; list.hidden = true; drawChips(); changed(); } }, f.name, f.detail ? el('small', {}, f.detail) : null))) : [el('li', { class: 'its-empty' }, T('Aucun résultat.', 'No result.'))]));
				list.hidden = false;
			}), 250);
		} });
		if (ids.length) api('lookup', { class: cls, ids }).then((r) => { r.forEach((f) => { names[f.id] = f.name; }); drawChips(); }).catch(() => {});
		drawChips();
		return el('div', { class: 'ntf-picker' }, chips, input, list);
	}

	/* --- Éditeur d'alerte --- */
	const OPS = {
		enum: { in: T('est', 'is'), notin: T('n\'est pas', 'is not'), empty: T('est vide', 'is empty') },
		key: { in: T('est', 'is'), notin: T('n\'est pas', 'is not'), empty: T('est vide', 'is empty'), notempty: T('est renseigné', 'is set') },
		text: { contains: T('contient', 'contains'), notcontains: T('ne contient pas', 'does not contain'), equals: T('est exactement', 'is exactly') },
		number: { '>=': '≥', '<=': '≤', '=': '=' },
	};
	const CHANNELS = { email: 'E-mail', app: T('Dans l\'application', 'In the application'), teams: 'Microsoft Teams', slack: 'Slack', gchat: 'Google Chat', webhook: 'Webhook' };
	const ICONS = { email: 'fas fa-envelope', app: 'fas fa-bell', teams: 'fas fa-users', slack: 'fab fa-slack', gchat: 'fas fa-comments', webhook: 'fas fa-plug' };
	const BLANK = { name: '', class: Object.keys(B.classes)[0], event: 'create', match: 'all', conditions: [], states: [], attributes: [], watch: '', threshold: '', date: 'last_update', delay: 4, delay_unit: 60, repeat: 0, times: 1, hours: '', channels: ['email'], recipients: [], contacts: [], webhook_url: '', subject: '', body: '', link: 'console', importance: 'normal' };
	const choices = (options, list, changed, type = 'checkbox') => el('div', { class: 'ntf-choices' }, Object.entries(options).map(([k, l]) => { const name = 'n' + Math.random().toString(36).slice(2); return el('label', { class: 'ntf-choice' }, el('input', { type, name, checked: list.includes(k), onchange: (e) => { if (e.target.checked) list.push(k); else list.splice(list.indexOf(k), 1); changed(); } }), el('span', {}, l)); }));

	function editor(alert, back) {
		const root = el('div', { class: 'ntf-editor' });
		const v = { ...clone(BLANK), ...clone(alert.definition || {}) };
		let model; let focus;
		const preview = el('div', { class: 'ntf-preview' });
		let timer;
		const refresh = () => { clearTimeout(timer); timer = setTimeout(async () => {
			try {
				const p = await api('preview', { definition: { ...v, name: v.name || '-' } });
				const frame = el('iframe', { sandbox: '', title: T('Aperçu du message', 'Message preview') });
				preview.replaceChildren(
					el('p', {}, el('strong', {}, T(`${p.count} élément(s) actuels remplissent les conditions.`, `${p.count} current item(s) match the conditions.`)), p.object ? T(p.fallback ? ` Exemple pris hors conditions : ${p.object}.` : ` Exemple : ${p.object}.`, p.fallback ? ` Example taken outside the conditions: ${p.object}.` : ` Example: ${p.object}.`) : ''),
					el('p', { class: 'its-help' }, p.to.length ? T('Destinataires pour cet exemple : ', 'Recipients for this example: ') + p.to.map((r) => r.name + (r.email ? ` (${r.email}${r.muted ? T(', notifications coupées', ', notifications off') : ''})` : T(' (sans adresse)', ' (no address)'))).join(', ') : T('Personne à prévenir pour cet exemple.', 'Nobody to notify for this example.')),
					el('p', { class: 'ntf-subject' }, p.subject), frame);
				frame.srcdoc = p.html;
			} catch (e) { preview.replaceChildren(el('p', { class: 'its-help' }, e.message)); }
		}, 500); };

		const sel = (value, options, onchange, label) => el('select', { 'aria-label': label, onchange: (e) => onchange(e.target.value) }, Object.entries(options).map(([k, l]) => el('option', { value: k, selected: String(value) === String(k) }, l)));
		function conditionRow(c, i) {
			const f = model.fields[c.field];
			let value = null;
			if (!['empty', 'notempty'].includes(c.op)) {
				if (f.type === 'enum') { c.value = Array.isArray(c.value) ? c.value.map(String) : []; value = choices(f.values, c.value, refresh); } else if (f.type === 'key') { c.value = Array.isArray(c.value) ? c.value : []; value = picker(f.target, c.value, refresh); } else value = el('input', { type: f.type === 'number' ? 'number' : 'text', value: c.value ?? '', 'aria-label': T('Valeur', 'Value'), oninput: (e) => { c.value = e.target.value; refresh(); } });
			}
			return el('div', { class: 'ntf-condition' },
				sel(c.field, Object.fromEntries(Object.entries(model.fields).map(([k, x]) => [k, x.label])), (k) => { v.conditions[i] = { field: k, op: Object.keys(OPS[model.fields[k].type])[0], value: null }; draw(); }, T('Champ', 'Field')),
				sel(c.op, OPS[f.type], (k) => { c.op = k; draw(); }, T('Opérateur', 'Operator')), value || el('span', {}),
				button(T('Retirer', 'Remove'), 'ghost', () => { v.conditions.splice(i, 1); draw(); }));
		}
		const insert = (code) => { const t = focus || root.querySelector('textarea'); const at = t.selectionStart ?? t.value.length; t.setRangeText(code, at, t.selectionEnd ?? at, 'end'); t.dispatchEvent(new Event('input')); t.focus(); };
		const section = (title, ...kids) => el('section', { class: 'ntf-section' }, el('h3', {}, title), ...kids);

		async function draw() {
			model = await describe(v.class);
			v.recipients = v.recipients.filter((r) => model.recipients[r]);
			v.conditions = v.conditions.filter((c) => model.fields[c.field]);
			if (v.event === 'threshold' && !model.watches[v.watch]) { v.watch = Object.keys(model.watches)[0] || ''; v.threshold = model.watches[v.watch]?.thresholds[0] || ''; }
			if (!model.dates[v.date]) v.date = Object.keys(model.dates)[0] || '';
			const events = Object.fromEntries(Object.entries(B.events).filter(([k]) => (!['state', 'leave'].includes(k) || Object.keys(model.states).length) && (k !== 'threshold' || Object.keys(model.watches).length) && (!['portal', 'answer'].includes(k) || model.fields.caller_id)));
			const chat = v.channels.some((c) => !['email', 'app'].includes(c));
			root.replaceChildren(
				el('div', { class: 'its-subhead' }, button(T('Toutes les alertes', 'All alerts'), 'ghost', back), el('h2', {}, alert.id ? v.name : T('Nouvelle alerte', 'New alert'))),
				el('div', { class: 'ntf-grid' }, el('div', {},
					section(T('Nom', 'Name'), el('input', { type: 'text', value: v.name, maxlength: 200, 'aria-label': T('Nom', 'Name'), placeholder: T('Par exemple : incident critique du siège', 'For example: critical incident at headquarters'), oninput: (e) => { v.name = e.target.value; } })),
					section(T('Quand', 'When'),
						el('div', { class: 'ntf-sentence' }, sel(v.class, B.classes, (k) => { v.class = k; v.states = []; v.attributes = []; v.conditions = []; draw(); }, T('Objet', 'Object')), sel(v.event, events, (k) => { v.event = k; draw(); }, T('Événement', 'Event'))),
						['state', 'leave'].includes(v.event) ? choices(model.states, v.states, refresh) : '',
						v.event === 'update' ? el('details', { open: v.attributes.length > 0 }, el('summary', {}, T('Seulement si ces champs changent', 'Only when these fields change')), choices(Object.fromEntries(Object.entries(model.fields).map(([k, x]) => [k, x.label])), v.attributes, refresh)) : '',
						v.event === 'threshold' ? el('div', { class: 'ntf-sentence' }, sel(v.watch, Object.fromEntries(Object.entries(model.watches).map(([k, x]) => [k, x.label])), (k) => { v.watch = k; v.threshold = model.watches[k].thresholds[0]; draw(); }, T('Délai', 'Deadline')), T('à', 'at'), sel(v.threshold, Object.fromEntries(model.watches[v.watch].thresholds.map((x) => [x, x + ' %'])), (k) => { v.threshold = k; refresh(); }, T('Seuil', 'Threshold'))) : '',
						v.event === 'delay' ? el('div', { class: 'ntf-sentence' }, T('plus de', 'more than'), el('input', { type: 'number', min: 1, value: v.delay, 'aria-label': T('Délai', 'Delay'), oninput: (e) => { v.delay = Number(e.target.value); refresh(); } }), sel(v.delay_unit, { 1: 'minutes', 60: T('heures', 'hours'), 1440: T('jours', 'days') }, (k) => { v.delay_unit = Number(k); refresh(); }, T('Unité', 'Unit')), T('après', 'after'), sel(v.date, model.dates, (k) => { v.date = k; refresh(); }, T('Date', 'Date'))) : '',
						v.event === 'delay' ? el('div', { class: 'ntf-sentence' }, T('rappeler', 'remind'), sel(v.repeat, { 0: T('jamais', 'never'), 60: T('toutes les heures', 'every hour'), 240: T('toutes les quatre heures', 'every four hours'), 1440: T('chaque jour', 'every day'), 10080: T('chaque semaine', 'every week') }, (k) => { v.repeat = Number(k); if (v.repeat && v.times < 2) v.times = 5; draw(); }, T('Rappel', 'Reminder')), v.repeat ? [T('au plus', 'at most'), el('input', { type: 'number', min: 1, max: 50, value: v.times, 'aria-label': T('Nombre', 'Number'), oninput: (e) => { v.times = Number(e.target.value); } }), T('fois', 'times')] : '', sel(v.hours, { '': T('à toute heure', 'at any time'), '1-5 08:00-18:00': T('du lundi au vendredi, 8 h à 18 h', 'Monday to Friday, 8 am to 6 pm'), '1-6 07:00-20:00': T('du lundi au samedi, 7 h à 20 h', 'Monday to Saturday, 7 am to 8 pm') }, (k) => { v.hours = k; }, T('Plage horaire', 'Time range'))) : ''),
					section(T('Si', 'If'),
						v.conditions.length > 1 ? el('div', { class: 'ntf-sentence' }, sel(v.match, { all: T('toutes les conditions sont vraies', 'all conditions are true'), any: T('au moins une condition est vraie', 'at least one condition is true') }, (k) => { v.match = k; refresh(); }, T('Combinaison', 'Combination'))) : '',
						v.conditions.length ? '' : el('p', { class: 'its-help' }, T('Sans condition, l\'alerte vaut pour tous.', 'Without a condition, the alert applies to all.')),
						...v.conditions.map(conditionRow),
						button(T('Ajouter une condition', 'Add a condition'), 'soft', () => { const k = model.fields.priority ? 'priority' : Object.keys(model.fields)[0]; v.conditions.push({ field: k, op: Object.keys(OPS[model.fields[k].type])[0], value: null }); draw(); })),
					section(T('Par quel moyen', 'How'),
						el('div', { class: 'ntf-choices' }, Object.entries(CHANNELS).map(([k, l]) => el('label', { class: 'ntf-choice' }, el('input', { type: 'checkbox', checked: v.channels.includes(k), onchange: (e) => { if (e.target.checked) { if (!['email', 'app'].includes(k)) v.channels = v.channels.filter((c) => ['email', 'app'].includes(c)); v.channels.push(k); } else v.channels = v.channels.filter((c) => c !== k); draw(); } }), el('i', { class: ICONS[k], 'aria-hidden': 'true' }), el('span', {}, l)))),
						chat ? el('input', { type: 'url', value: v.webhook_url, placeholder: 'https://…', 'aria-label': T('Adresse du webhook', 'Webhook address'), oninput: (e) => { v.webhook_url = e.target.value; } }) : '',
						chat ? el('p', { class: 'its-help' }, T('Adresse fournie par Teams, Slack, Google Chat ou votre outil. Le message y est publié tel quel.', 'Address given by Teams, Slack, Google Chat or your tool. The message is posted there as is.')) : ''),
					v.channels.some((c) => ['email', 'app'].includes(c)) ? section(T('À qui', 'To whom'), choices(Object.fromEntries(Object.entries(model.recipients).map(([k, x]) => [k, x[0]])), v.recipients, refresh), el('p', { class: 'its-help' }, T('Personnes ou équipes précises :', 'Specific people or teams:')), picker('Contact', v.contacts, refresh)) : '',
					section('Message',
						el('input', { type: 'text', value: v.subject, 'aria-label': T('Objet', 'Subject'), placeholder: T('Objet', 'Subject'), onfocus: (e) => { focus = e.target; }, oninput: (e) => { v.subject = e.target.value; refresh(); } }),
						(() => { const t = el('textarea', { rows: 7, 'aria-label': T('Texte', 'Text'), placeholder: T('Texte', 'Text'), onfocus: (e) => { focus = e.target; }, oninput: (e) => { v.body = e.target.value; refresh(); } }); t.value = v.body; return t; })(),
						el('div', { class: 'ntf-variables' }, Object.entries(model.variables).map(([code, l]) => el('button', { type: 'button', title: code, onclick: () => insert(code) }, l))),
						el('div', { class: 'ntf-sentence' }, T('Bouton vers', 'Button to'), sel(v.link, { console: T('la console', 'the console'), portal: T('le portail', 'the portal'), none: T('rien', 'nothing') }, (k) => { v.link = k; refresh(); }, T('Lien', 'Link')), T('importance', 'importance'), sel(v.importance, { low: T('basse', 'low'), normal: T('normale', 'normal'), high: T('haute', 'high') }, (k) => { v.importance = k; }, T('Importance', 'Importance'))))),
				el('aside', { class: 'ntf-aside' }, el('h3', {}, T('Aperçu', 'Preview')), preview, el('div', { class: 'its-filters' }, el('input', { type: 'email', value: B.me, 'aria-label': T('Adresse de l\'essai', 'Test address'), placeholder: T('Votre adresse', 'Your address'), oninput: (e) => { B.me = e.target.value; } }), button(T('M\'envoyer un essai', 'Send me a test'), 'soft', async () => { await api('send_test', { definition: { ...v, name: v.name || '-' }, to: B.me }); toast(T('Essai envoyé.', 'Test sent.')); })))),
				el('div', { class: 'its-actions its-sticky' }, button(alert.id && !alert.active ? T('Enregistrer et activer', 'Save and activate') : T('Enregistrer', 'Save'), 'primary', async () => { B.alerts = await api('save_alert', { id: alert.id || 0, definition: v, active: true }); toast(T('Alerte enregistrée.', 'Alert saved.')); back(); }), button(T('Enregistrer sans activer', 'Save without activating'), 'ghost', async () => { B.alerts = await api('save_alert', { id: alert.id || 0, definition: v, active: false }); back(); })));
			refresh();
		}
		draw().catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		return root;
	}

	function alertsTab() {
		const root = el('div', {}, loading());
		const open = (a) => root.replaceChildren(editor(a, draw));
		const gallery = () => { const d = dialog(T('Partir d\'un modèle', 'Start from a template'), el('ul', { class: 'its-picklist ntf-gallery' }, B.templates.map((t) => el('li', {}, el('button', { type: 'button', onclick: () => { d.close(); open({ definition: t }); } }, el('strong', {}, t.name), el('small', {}, `${B.classes[t.class]} ${B.events[t.event]}`)))))); };
		function draw() {
			const a = B.alerts;
			const missing = B.templates.filter((t) => t.essential && !a.alerts.some((x) => x.definition?.name === t.name)).length;
			root.replaceChildren(
				B.mail.ready ? '' : el('p', { class: 'its-note its-warning' }, T('Réglez d\'abord la messagerie : sans elle, aucun e-mail ne part.', 'Set the mail server first: without it, no e-mail is sent.')),
				missing ? el('div', { class: 'ntf-essential' }, el('div', {}, el('strong', {}, T('L\'essentiel en un clic', 'The essentials in one click')), el('p', {}, T(`${missing} alertes prêtes : accusé de réception, affectation, délai menacé, réponse du demandeur, résolution.`, `${missing} ready alerts: acknowledgement, assignment, deadline at risk, caller's reply, resolution.`))), button(T('Tout activer', 'Activate all'), 'primary', async () => { B.alerts = await api('essentials'); toast(T('Alertes en service.', 'Alerts active.')); draw(); })) : '',
				table([
					{ label: T('Alerte', 'Alert'), render: (x) => el('div', {}, el('strong', {}, x.definition?.name), el('small', {}, `${x.class_label} ${x.when}`)) },
					{ label: T('Moyens', 'Channels'), render: (x) => el('span', { class: 'ntf-icons' }, (x.definition?.channels || []).map((c) => el('i', { class: ICONS[c], title: CHANNELS[c], role: 'img', 'aria-label': CHANNELS[c] }))) },
					{ label: T('Envois en 30 jours', 'Sent in 30 days'), num: true, key: 'sent' },
					{ label: T('Active', 'Active'), render: (x) => el('input', { type: 'checkbox', class: 'its-switch', role: 'switch', 'aria-label': T('Active', 'Active') + ' : ' + x.definition?.name, checked: x.active, onchange: (e) => run(null, async () => { B.alerts = await api('save_alert', { id: x.id, definition: x.definition, active: e.target.checked }); draw(); }) }) },
					{ label: '', render: (x) => el('div', { class: 'its-actions' }, button(T('Modifier', 'Edit'), 'ghost', () => open(x)), button(T('Dupliquer', 'Duplicate'), 'ghost', () => open({ definition: { ...x.definition, name: x.definition.name + T(' (copie)', ' (copy)') } })), button(T('Supprimer', 'Delete'), 'ghost', async () => { if (await confirm(T('Supprimer cette alerte ?', 'Delete this alert?'), x.definition.name, T('Supprimer', 'Delete'))) { B.alerts = await api('delete_alert', { id: x.id }); draw(); } })) },
				], a.alerts, T('Aucune alerte. Partez d\'un modèle ou créez la vôtre.', 'No alert yet. Start from a template or create your own.')),
				el('div', { class: 'its-actions' }, button(T('Créer une alerte', 'Create an alert'), 'primary', () => open({})), button(T('Partir d\'un modèle', 'Start from a template'), 'soft', gallery)),
				a.native.length ? el('details', { class: 'ntf-native' }, el('summary', {}, T(`${a.native.length} déclencheur(s) créés hors de cette page`, `${a.native.length} trigger(s) created outside this page`)), el('ul', {}, a.native.map((n) => el('li', {}, el('a', { href: n.url }, n.name || n.type), ` ${n.type}, ${n.actions} action(s)`)))) : '');
		}
		(B.alerts ? Promise.resolve() : api('alerts').then((r) => { B.alerts = r; })).then(draw).catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		return root;
	}

	function journalTab() {
		const root = el('div', {}, loading());
		const filter = { text: '', failed: false };
		api('journal').then((j) => {
			const list = el('div', {});
			const draw = () => list.replaceChildren(table([
				{ label: T('Date', 'Date'), key: 'at' }, { label: T('Moyen', 'Channel'), render: (r) => el('i', { class: r.channel === 'email' ? ICONS.email : ICONS.webhook, role: 'img', 'aria-label': r.channel }) },
				{ label: 'Message', render: (r) => el('div', {}, el('a', { href: r.url }, r.subject || '-'), el('small', {}, r.to || T('aucun destinataire', 'no recipient'))) },
				{ label: T('Résultat', 'Result'), render: (r) => el('div', {}, tag(r.failed ? T('À vérifier', 'To check') : T('Parti', 'Sent'), r.failed ? 'error' : 'ok'), r.failed ? el('small', {}, r.message) : null) },
			], j.items.filter((r) => (!filter.failed || r.failed) && (r.subject + r.to).toLowerCase().includes(filter.text.toLowerCase())), T('Aucun envoi.', 'Nothing sent.')));
			root.replaceChildren(
				j.queue.planned || j.queue.error ? el('div', { class: 'its-note ' + (j.queue.error ? 'its-error' : '') }, T(`${j.queue.planned} message(s) en attente, ${j.queue.error} abandonné(s) après plusieurs essais. `, `${j.queue.planned} message(s) waiting, ${j.queue.error} given up after several tries. `), j.queue.error ? button(T('Réessayer', 'Retry'), 'soft', async () => { const n = await api('retry'); toast(T(`${n} message(s) remis en file.`, `${n} message(s) queued again.`)); root.replaceWith(journalTab()); }) : '') : '',
				el('div', { class: 'its-filters' }, el('input', { type: 'search', placeholder: T('Chercher un objet ou une adresse', 'Search a subject or an address'), 'aria-label': T('Chercher', 'Search'), oninput: (e) => { filter.text = e.target.value; draw(); } }), el('label', { class: 'ntf-choice' }, el('input', { type: 'checkbox', onchange: (e) => { filter.failed = e.target.checked; draw(); } }), el('span', {}, T('À vérifier seulement', 'Only to check')))), list);
			draw();
		}).catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		return root;
	}

	app.replaceChildren(tabs([
		{ id: 'alertes', label: T('Alertes', 'Alerts'), render: alertsTab },
		{ id: 'messagerie', label: T('Messagerie', 'Mail server'), render: mailTab },
		{ id: 'envois', label: T('Envois', 'Deliveries'), render: journalTab },
	]));
});

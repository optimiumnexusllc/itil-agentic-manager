document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, button, form, tabs, dialog, table, tag, link } = window.Suite;
	const app = document.getElementById('its-app');
	let data = null;
	let filter = { text: '', type: '', bucket: '' };
	const date = (s) => new Date(s + 'T12:00:00').toLocaleDateString(window.ITS.fr ? 'fr-FR' : 'en-GB');
	const delay = (d) => (d === 0 ? T('Aujourd\'hui', 'Today') : d > 0 ? T(`${d} j`, `${d} d`) : T(`Dépassée de ${-d} j`, `${-d} d overdue`));
	const level = (d) => (d < 0 ? 'error' : d <= 7 ? 'warning' : d <= 30 ? 'info' : 'ok');
	const BUCKETS = [['late', T('Dépassées', 'Overdue'), (d) => d < 0], ['week', T('Sous 7 jours', 'Within 7 days'), (d) => d >= 0 && d <= 7], ['month', T('Sous 30 jours', 'Within 30 days'), (d) => d > 7 && d <= 30], ['quarter', T('Sous 90 jours', 'Within 90 days'), (d) => d > 30 && d <= 90]];

	function timeline(items) {
		const now = new Date(); const months = [];
		for (let i = 0; i < 12; i++) { const m = new Date(now.getFullYear(), now.getMonth() + i, 1); months.push({ key: `${m.getFullYear()}-${String(m.getMonth() + 1).padStart(2, '0')}`, label: m.toLocaleDateString(window.ITS.fr ? 'fr-FR' : 'en-GB', { month: 'short' }), n: 0 }); }
		items.forEach((i) => { const m = months.find((x) => i.date.startsWith(x.key)); if (m && i.days >= 0) m.n++; });
		const max = Math.max(1, ...months.map((m) => m.n));
		return el('figure', { class: 'its-bars' }, el('figcaption', {}, T('Échéances des douze prochains mois', 'Expirations over the next twelve months')),
			el('ol', {}, months.map((m) => el('li', {}, el('span', { class: 'its-barval' }, m.n || ''), el('span', { class: 'its-bar', style: `height:${Math.round(m.n / max * 100)}%` }), el('span', {}, m.label)))));
	}

	function overview() {
		const root = el('div', {});
		const draw = () => {
			const { items, errors } = data;
			const open = items.filter((i) => i.ack === null);
			const types = [...new Set(items.map((i) => i.type))].sort();
			const shown = items.filter((i) => (!filter.type || i.type === filter.type) && (!filter.bucket || BUCKETS.find((b) => b[0] === filter.bucket)[2](i.days)) && (!filter.text || (i.name + ' ' + i.org).toLowerCase().includes(filter.text.toLowerCase())));
			const list = table([
				{ label: T('Élément', 'Item'), render: (i) => el('span', {}, link(i.url, i.name), el('small', {}, [i.type, i.org].filter(Boolean).join(', '))) },
				{ label: T('Échéance', 'Expires'), render: (i) => date(i.date) },
				{ label: T('Reste', 'Left'), render: (i) => tag(delay(i.days), level(i.days)) },
				{ label: T('Prochain rappel', 'Next reminder'), render: (i) => (i.ack !== null ? T('Aucun', 'None') : i.next === null ? T('Relances en cours', 'Follow-ups') : i.next === 0 ? T('Aujourd\'hui', 'Today') : T(`dans ${i.next} j`, `in ${i.next} d`)) },
				{ label: '', render: (i) => (i.ack !== null ? el('span', { title: i.ack }, tag(T('Pris en charge', 'Acknowledged'), 'ok')) : button(T('Je m\'en occupe', 'I will handle it'), 'ghost', () => ack(i))) },
			], shown.slice(0, 300), items.length ? T('Aucune échéance ne correspond à ces filtres.', 'No expiration matches these filters.') : T('Rien n\'expire dans l\'année. Renseignez les dates de fin de vos licences, contrats et équipements, ou ajoutez une échéance suivie.', 'Nothing expires this year. Fill in the end dates of your licenses, contracts and devices, or add a tracked expiration.'));
			root.replaceChildren(
				...errors.map((e) => el('p', { class: 'its-note its-error' }, e)),
				el('div', { class: 'its-buckets' }, BUCKETS.map(([id, label, test]) => el('button', { type: 'button', class: 'its-bucket its-b-' + id, 'aria-pressed': filter.bucket === id, onclick: () => { filter.bucket = filter.bucket === id ? '' : id; draw(); } }, el('strong', {}, String(open.filter((i) => test(i.days)).length)), label))),
				timeline(open),
				el('div', { class: 'its-filters' },
					el('input', { type: 'search', 'aria-label': T('Rechercher', 'Search'), placeholder: T('Rechercher un élément ou une organisation', 'Search an item or an organization'), value: filter.text, onchange: (e) => { filter.text = e.target.value; draw(); } }),
					el('select', { 'aria-label': 'Type', onchange: (e) => { filter.type = e.target.value; draw(); } }, el('option', { value: '' }, T('Tous les types', 'All types')), types.map((t) => el('option', { value: t, selected: filter.type === t }, t))),
					el('a', { class: 'its-btn its-btn-soft', href: window.ITS.newTracked }, T('Ajouter une échéance suivie', 'Add a tracked expiration'))),
				list);
		};
		if (data) draw(); else { root.append(el('p', {}, T('Chargement…', 'Loading…'))); api('list').then((d) => { data = d; draw(); }).catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message))); }
		return root;
	}

	function ack(i) {
		const v = { comment: '' };
		const d = dialog(i.name, form([{ title: T('Prise en charge', 'Acknowledgment'), help: T('Plus aucun rappel ne sera envoyé pour cette date. Une nouvelle date relancera le suivi.', 'No more reminders will be sent for this date. A new date restarts the follow-up.'), fields: [{ key: 'comment', label: T('Commentaire', 'Comment'), wide: true, placeholder: T('Devis demandé au fournisseur', 'Quote requested from the provider') }] }], v),
			[button(T('Je m\'en occupe', 'I will handle it'), 'primary', async () => { await api('ack', { class: i.class, key: i.key, date: i.date, comment: v.comment }); d.close(); data = null; render(); toast(T('Échéance prise en charge.', 'Expiration acknowledged.')); })]);
	}

	function lazy(action, draw) {
		const root = el('div', {}, T('Chargement…', 'Loading…'));
		api(action).then((r) => root.replaceChildren(draw(r))).catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		return root;
	}
	const rules = () => lazy('rules', (rows) => el('div', {},
		table([
			{ label: T('Règle', 'Rule'), render: (r) => el('span', {}, link(r.url, r.name), r.error ? el('small', { class: 'its-errtext' }, r.error) : null) },
			{ label: T('État', 'Status'), render: (r) => tag(r.active ? T('Active', 'Active') : T('Inactive', 'Inactive'), r.active ? 'ok' : 'info') },
			{ label: T('Rappels (jours avant)', 'Reminders (days before)'), key: 'milestones' }, { label: T('Envoi', 'Sending'), key: 'mode' },
			{ label: T('Éléments datés', 'Dated items'), num: true, key: 'count' },
			{ label: T('Sans destinataire', 'Without recipient'), num: true, render: (r) => (r.orphans ? tag(String(r.orphans), 'warning') : '0') },
		], rows, T('Aucune règle.', 'No rule.')), el('a', { class: 'its-btn its-btn-primary', href: window.ITS.newRule }, T('Ajouter une règle', 'Add a rule'))));
	const history = () => lazy('history', (rows) => table([
		{ label: T('Date', 'Date'), key: 'at' }, { label: T('Élément', 'Item'), key: 'name' }, { label: T('Palier', 'Milestone'), render: (r) => delay(r.milestone) },
		{ label: T('Destinataires', 'Recipients'), render: (r) => r.to.replace(/\n/g, ', ') }, { label: T('Demande', 'Request'), key: 'ticket' },
		{ label: T('Résultat', 'Result'), render: (r) => el('span', {}, tag(r.label, r.status === 'failed' ? 'error' : 'ok'), r.error ? el('small', { class: 'its-errtext' }, r.error) : null) },
	], rows, T('Aucun rappel envoyé pour l\'instant.', 'No reminder sent yet.')));
	function settings() {
		const v = { ...window.ITS.settings }; const t = { to: window.ITS.mail };
		return el('div', {},
			window.ITS.sender ? null : el('p', { class: 'its-note its-warning' }, T('Aucune adresse d\'expédition : renseignez SMTP_HOST et MAIL_FROM dans .env, puis lancez ./itilctl restart.', 'No sender address: set SMTP_HOST and MAIL_FROM in .env, then run ./itilctl restart.')),
			form([{ title: T('Envoi', 'Sending'), fields: [{ key: 'enabled', label: T('Envoyer les rappels', 'Send reminders'), type: 'toggle' }, { key: 'send_hour', label: T('Heure d\'envoi', 'Sending hour'), type: 'number', min: 0, max: 23 }, { key: 'fallback_emails', label: T('Destinataires de secours', 'Fallback recipients'), type: 'textarea', help: T('Prévenus quand un élément n\'a aucun contact.', 'Told when an item has no contact.') }] }], v),
			button(T('Enregistrer', 'Save'), 'primary', async () => { await api('settings', v); window.ITS.settings = { ...v }; toast(T('Réglages enregistrés.', 'Settings saved.')); }),
			form([{ title: T('Essai', 'Test'), help: T('Envoie un récapitulatif réel, sans rien inscrire dans l\'historique.', 'Sends a real digest, without writing to the history.'), fields: [{ key: 'to', label: T('Adresse', 'Address'), type: 'email' }] }], t),
			el('div', { class: 'its-actions' }, button(T('Envoyer un essai', 'Send a test'), 'soft', async () => toast(T('Essai envoyé à ', 'Test sent to ') + await api('test', t))),
				button(T('Traiter les échéances maintenant', 'Process expirations now'), 'ghost', async () => { const r = await api('run'); data = null; toast(T(`${r.sent} rappel(s) envoyé(s), ${r.failed} échec(s), ${r.checked} certificat(s) contrôlé(s).`, `${r.sent} reminder(s) sent, ${r.failed} failure(s), ${r.checked} certificate(s) checked.`), r.failed ? 'error' : 'ok'); })));
	}
	function render() {
		const items = [{ id: 'suivi', label: T('Suivi', 'Overview'), render: overview }];
		if (window.ITS.admin) items.push({ id: 'regles', label: T('Règles', 'Rules'), render: rules }, { id: 'historique', label: T('Historique', 'History'), render: history }, { id: 'reglages', label: T('Réglages', 'Settings'), render: settings });
		app.replaceChildren(tabs(items));
	}
	render();
});

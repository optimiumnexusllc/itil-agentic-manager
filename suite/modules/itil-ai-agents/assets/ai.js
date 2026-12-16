document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, run, button, form, tabs, tag } = window.Suite;
	const LEVEL = { suggested: 'warning', applied: 'ok', rejected: 'info', reverted: 'info', failed: 'error', ignored: 'info' };

	function card(a, after) {
		const box = el('article', { class: 'ai-card' });
		const decide = (decision, done) => async () => { const r = await api('decide', { id: a.id, decision }); toast(done); Object.assign(a, r); draw(); if (after) after(); };
		const draw = () => box.replaceChildren(...[
			el('header', {}, el('strong', {}, a.agent_label), tag(a.status_label, LEVEL[a.status]), a.confidence && a.agent !== 'summary' ? el('span', { class: 'ai-conf', title: T('Confiance', 'Confidence') }, el('meter', { min: 0, max: 100, low: 50, high: 75, optimum: 100, value: a.confidence }), `${a.confidence} %`) : null, el('time', {}, a.at)),
			window.ITS.ticketActions ? null : el('a', { href: a.url }, a.name),
			a.text ? el('p', { class: 'ai-text' }, a.text) : null, a.reason ? el('p', { class: 'its-help' }, a.reason) : null,
			el('div', { class: 'its-actions' },
				a.status === 'suggested' ? [button(T('Appliquer', 'Apply'), 'primary', decide('accept', T('Proposition appliquée.', 'Suggestion applied.'))), button(T('Refuser', 'Reject'), 'ghost', decide('reject', T('Proposition refusée.', 'Suggestion rejected.')))] : null,
				a.undo ? button(T('Annuler cette action', 'Undo this action'), 'ghost', decide('undo', T('Action annulée.', 'Action undone.'))) : null,
				a.by && a.status !== 'suggested' ? el('small', {}, T('Par ', 'By ') + a.by) : null)].filter(Boolean));
		draw();
		return box;
	}

	const panel = document.getElementById('its-ticket-ai');
	if (panel) {
		const list = window.ITS.ticketActions;
		panel.replaceChildren(...(list.length ? list.map((a) => card(a)) : [el('p', { class: 'its-empty' }, T('Les agents n\'ont encore rien proposé pour ce ticket.', 'Agents have not suggested anything for this ticket yet.'))]));
		return;
	}

	const app = document.getElementById('its-app');
	if (!app) return;
	const loading = () => el('p', {}, T('Chargement…', 'Loading…'));
	const lazy = (action, draw) => { const root = el('div', {}, loading()); const go = () => api(action).then((r) => root.replaceChildren(...[draw(r, go)].flat())).catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message))); go(); return root; };

	const list = (action, empty) => () => lazy(action, (rows) => (rows.length ? rows.map((a) => card(a)) : el('p', { class: 'its-empty' }, empty)));

	const agents = () => lazy('status', (s, again) => {
		const MODES = { off: T('Arrêté', 'Off'), suggest: T('Propose', 'Suggests'), auto: T('Autonome', 'Autonomous') };
		return [
			s.ok ? null : el('p', { class: 'its-note its-error' }, s.error ? T('Le moteur ne répond pas : ', 'The engine does not answer: ') + s.error : T('Modèles à télécharger : ', 'Models to download: ') + s.missing.join(', ')),
			el('div', { class: 'ai-master' }, el('div', {}, el('h2', {}, s.settings.enabled ? T('Les agents travaillent', 'Agents are working') : T('Les agents sont arrêtés', 'Agents are stopped')), el('p', {}, s.settings.enabled ? T(`Tickets créés depuis le ${new Date(s.settings.since.replace(" ", "T")).toLocaleString("fr-FR", { dateStyle: "long", timeStyle: "short" })}. ${s.indexed} documents connus.`, `Tickets created since ${s.settings.since}. ${s.indexed} known documents.`) : T('Aucun ticket n\'est lu ni modifié.', 'No ticket is read or changed.'))),
				window.ITS.admin ? button(s.settings.enabled ? T('Tout arrêter', 'Stop everything') : T('Mettre en service', 'Start'), s.settings.enabled ? 'danger' : 'primary', async () => { await api('switch', { enabled: !s.settings.enabled }); again(); }) : null),
			el('div', { class: 'ai-agents' }, s.agents.map((a) => {
				const v = { mode: a.mode, threshold: a.threshold };
				const save = async () => { await api('save_agent', { code: a.code, ...v }); toast(T(`${a.label} : réglage enregistré.`, `${a.label}: setting saved.`)); };
				const name = 'm-' + a.code;
				return el('section', { class: 'ai-agent ai-mode-' + v.mode }, el('h3', {}, a.label), el('p', {}, a.text),
					a.tripped ? el('p', { class: 'its-note its-warning' }, a.tripped + T(' : cet agent ne fait plus que proposer.', ': this agent only suggests for now.')) : null,
					el('div', { class: 'its-segment', role: 'radiogroup', 'aria-label': T('Autonomie', 'Autonomy') }, Object.entries(MODES).map(([m, l]) => el('label', {}, el('input', { type: 'radio', name, value: m, checked: v.mode === m, disabled: !window.ITS.admin, onchange: (e) => { v.mode = m; e.target.closest('.ai-agent').className = 'ai-agent ai-mode-' + m; run(null, save); } }), el('span', {}, l)))),
					a.threshold > 0 ? el('label', { class: 'ai-threshold' }, T('Agit seul à partir de ', 'Acts alone from '), el('output', {}, `${v.threshold} %`), el('input', { type: 'range', min: 50, max: 100, step: 5, value: v.threshold, disabled: !window.ITS.admin, oninput: (e) => { v.threshold = Number(e.target.value); e.target.previousSibling.textContent = `${v.threshold} %`; }, onchange: () => run(null, save) })) : null,
					el('p', { class: 'its-help' }, T(`30 derniers jours : ${a.done} appliquées, ${a.undone} refusées ou annulées.`, `Last 30 days: ${a.done} applied, ${a.undone} rejected or undone.`)));
			}))].filter(Boolean);
	});

	function chat() {
		const log = el('div', { class: 'ai-chat', 'aria-live': 'polite' });
		const input = el('textarea', { rows: 2, 'aria-label': T('Question', 'Question'), placeholder: T('Comment réinitialiser un jeton VPN ?', 'How do I reset a VPN token?') });
		const ask = button(T('Demander', 'Ask'), 'primary', async () => {
			const question = input.value.trim(); if (!question) return;
			const answer = el('div', { class: 'ai-answer' }, el('span', { class: 'ai-wait' }, T('Recherche dans vos documents…', 'Searching your documents…')));
			log.append(el('div', { class: 'ai-question' }, question), answer); input.value = '';
			try { const r = await api('ask', { question }); answer.replaceChildren(el('p', { class: 'ai-text' }, r.answer), r.sources.length ? el('ul', {}, r.sources.map((s) => el('li', {}, `[${s.id}] `, el('a', { href: s.url }, s.name)))) : ''); } catch (e) { answer.replaceChildren(el('p', { class: 'its-errtext' }, e.message)); }
			answer.scrollIntoView({ block: 'nearest' });
		});
		input.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask.click(); } });
		return el('div', {}, el('p', {}, T('Les réponses viennent de la FAQ, des erreurs connues, des documents publiés et des tickets que vous avez le droit de lire. Vérifiez les sources avant d\'agir.', 'Answers come from the FAQ, known errors, published documents and the tickets you may read. Check the sources before acting.')), log, el('div', { class: 'ai-ask' }, input, ask));
	}

	const engine = () => lazy('status', (s, again) => {
		const v = { ...s.settings };
		const f = (key, label, type, x = {}) => ({ key, label, type, ...x });
		return [
			el('p', { class: 'its-note its-' + (s.ok ? 'ok' : 'error') }, s.ok ? T('Le moteur répond et les deux modèles sont présents.', 'The engine answers and both models are present.') : s.error ? T('Le moteur ne répond pas : ', 'The engine does not answer: ') + s.error + T('. Sur le serveur, lancez ./itilctl ai on', '. On the server, run ./itilctl ai on') : T('Modèles absents : ', 'Missing models: ') + s.missing.join(', ') + T('. Sur le serveur, lancez ./itilctl ai pull', '. On the server, run ./itilctl ai pull')),
			form([
				{ title: T('Moteur', 'Engine'), fields: [f('provider', 'Type', 'select', { options: { ollama: T('Ollama, sur votre serveur', 'Ollama, on your server'), openai: T('Autre, compatible OpenAI', 'Other, OpenAI compatible') } }), f('url', T('Adresse', 'Address'), 'text', { help: T('Le contenu des tickets est envoyé à cette adresse.', 'Ticket content is sent to this address.') }), f('model', T('Modèle de langage', 'Language model')), f('embed_model', T('Modèle de recherche', 'Search model'), 'text', { help: T('En changer relance l\'indexation.', 'Changing it restarts indexing.') }), f('api_key', T('Clé d\'accès', 'Access key'), 'password', { when: (x) => x.provider === 'openai', placeholder: v.has_key ? T('Enregistrée', 'Stored') : '' }), f('timeout', T('Attente maximale (s)', 'Maximum wait (s)'), 'number', { min: 10, max: 900 })] },
				{ title: T('Garde-fous', 'Safeguards'), fields: [f('daily_limit', T('Actions autonomes par agent et par jour', 'Autonomous actions per agent per day'), 'number', { min: 1 })] },
				{ title: T('Vigie', 'Watch'), help: T('Prévient l\'agent, son équipe et les adresses ci-dessous.', 'Warns the agent, their team and the addresses below.'), fields: [f('sentinel', T('Surveiller les délais et les pannes probables', 'Watch deadlines and likely failures'), 'toggle'), f('deadline_minutes', T('Alerter avant la fin du délai (min)', 'Warn before the deadline (min)'), 'number', { min: 5, max: 1440 }), f('surge_size', T('Tickets semblables en deux heures', 'Similar tickets within two hours'), 'number', { min: 3 }), f('alert_emails', T('Adresses à prévenir', 'Addresses to warn'), 'textarea')] }], v),
			button(T('Enregistrer', 'Save'), 'primary', async () => { await api('save_engine', { settings: v }); toast(T('Réglages enregistrés.', 'Settings saved.')); again(); })];
	});

	const items = [{ id: 'agents', label: 'Agents', render: agents }, { id: 'a-valider', label: T('À valider', 'To review'), render: list('pending', T('Aucune proposition en attente.', 'No suggestion waiting.')) }, { id: 'activite', label: T('Activité', 'Activity'), render: list('activity', T('Les décisions des agents apparaîtront ici.', 'Agent decisions will show here.')) }, { id: 'question', label: T('Poser une question', 'Ask a question'), render: chat }];
	if (window.ITS.admin) items.push({ id: 'moteur', label: T('Moteur', 'Engine'), render: engine });
	app.replaceChildren(tabs(items));
});

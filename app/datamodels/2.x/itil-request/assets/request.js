document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, run, button } = window.Suite;
	const B = window.ITS;
	const app = document.getElementById('its-request');
	const icon = (c) => el('i', { class: c, 'aria-hidden': 'true' });
	const DRAFT = 'its-request-draft';
	const store = { get() { try { return JSON.parse(localStorage.getItem(DRAFT)) || {}; } catch (e) { return {}; } }, set(v) { try { localStorage.setItem(DRAFT, JSON.stringify(v)); } catch (e) { /* navigation privée */ } }, clear() { try { localStorage.removeItem(DRAFT); } catch (e) { /* idem */ } } };
	const size = (n) => (n > 1048576 ? (n / 1048576).toFixed(1) + T(' Mo', ' MB') : Math.max(1, Math.round(n / 1024)) + T(' Ko', ' KB'));
	const when = (s) => { const d = new Date(s.replace(' ', 'T')); return isNaN(d) ? '' : d.toLocaleDateString(B.fr ? 'fr-FR' : 'en-GB', { day: 'numeric', month: 'long' }); };
	const STEPS = [T('Reçue', 'Received'), T('En cours', 'In progress'), T('Résolue', 'Resolved')];
	const track = (t) => el('ol', { class: 'req-track', 'aria-label': t.status_label }, STEPS.map((s, i) => el('li', { class: i + 1 <= t.step ? 'done' : '' }, s)));
	const segment = (name, options, value, set) => el('div', { class: 'its-segment', role: 'radiogroup', 'aria-label': name }, Object.entries(options).map(([k, l]) => el('label', {}, el('input', { type: 'radio', name: 'seg-' + name, value: k, checked: value === k, onchange: () => set(k) }), el('span', {}, l))));

	function start(state) {
		const draft = B.text ? { description: B.text } : store.get();
		const v = { description: draft.description || '', category: 0, who: 'me', blocked: 'no', answers: {}, equipment: [], files: [], caller: state.caller.id };
		const byId = Object.fromEntries(state.catalog.map((c) => [c.id, c]));
		if (byId[draft.category]) v.category = draft.category;
		const save = () => store.set({ description: v.description, category: v.category });

		const suggestions = el('div', { class: 'req-suggest', 'aria-live': 'polite' });
		const categories = el('div', {});
		const questions = el('div', {});
		const files = el('ul', { class: 'req-files' });
		let showAll = !state.catalog.length ? false : state.catalog.length <= 6;
		let proposed = [];

		const card = (c) => el('button', { type: 'button', class: 'req-card', 'aria-pressed': String(v.category === c.id), onclick: () => { v.category = v.category === c.id ? 0 : c.id; save(); drawCategories(); drawQuestions(); } }, icon(c.icon), el('span', {}, el('strong', {}, c.name), el('small', {}, c.description || c.service)));
		function drawCategories() {
			if (!state.catalog.length) { categories.replaceChildren(el('p', { class: 'its-help' }, T('Votre demande sera orientée par l\'équipe de support.', 'The support team will route your request.'))); return; }
			const groups = {};
			state.catalog.forEach((c) => (groups[c.service] ??= []).push(c));
			const picked = byId[v.category];
			const short = [...new Set([...(picked ? [picked.id] : []), ...proposed])].slice(0, 4).map((i) => byId[i]).filter(Boolean);
			categories.replaceChildren(
				!showAll && short.length ? el('div', { class: 'req-cards' }, short.map(card)) : '',
				!showAll && !short.length ? el('p', { class: 'its-help' }, T('Des catégories sont proposées dès que vous écrivez.', 'Categories are suggested as you type.')) : '',
				showAll ? el('div', {}, Object.entries(groups).map(([s, l]) => el('div', { class: 'req-service' }, el('h4', {}, s), el('div', { class: 'req-cards' }, l.map(card))))) : '',
				button(showAll ? T('Réduire la liste', 'Shorten the list') : T('Voir toutes les catégories', 'See all categories'), 'ghost', () => { showAll = !showAll; drawCategories(); }));
		}
		async function drawQuestions() {
			v.answers = {};
			const list = v.category ? await api('questions', { category: v.category, caller: v.caller }).catch(() => []) : [];
			questions.replaceChildren(...list.map((q) => {
				const id = 'q' + q.id; const set = (x) => { v.answers[q.id] = x; };
				const common = { id, required: q.required, 'aria-describedby': q.help ? id + 'h' : null };
				const input = { long: () => el('textarea', { ...common, rows: 3, oninput: (e) => set(e.target.value) }), choice: () => el('select', { ...common, onchange: (e) => set(e.target.value) }, el('option', { value: '' }, T('Choisir…', 'Choose…')), q.choices.map((c) => el('option', { value: c }, c))), yesno: () => segment(q.label, { yes: T('Oui', 'Yes'), no: T('Non', 'No') }, '', set), date: () => el('input', { ...common, type: 'date', oninput: (e) => set(e.target.value) }), number: () => el('input', { ...common, type: 'number', step: 'any', oninput: (e) => set(e.target.value) }) }[q.type] || (() => el('input', { ...common, type: 'text', oninput: (e) => set(e.target.value) }));
				return el('div', { class: 'its-field' }, el('label', { for: id }, q.label, q.required ? el('span', { class: 'req-must' }, T(' (obligatoire)', ' (required)')) : null), input(), q.help ? el('p', { id: id + 'h', class: 'its-help' }, q.help) : null);
			}));
			questions.hidden = !list.length;
		}

		let timer; let last = '';
		function suggest() {
			clearTimeout(timer);
			timer = setTimeout(async () => {
				const text = v.description.trim();
				if (text.length < 8 || text === last) { if (!text) { proposed = []; suggestions.replaceChildren(); drawCategories(); } return; }
				last = text;
				try {
					const r = await api('suggest', { text, caller: v.caller });
					if (text !== v.description.trim()) return;
					proposed = r.categories;
					drawCategories();
					suggestions.replaceChildren(
						r.open.length ? el('div', { class: 'req-known' }, el('strong', {}, T('Vous avez déjà une demande proche', 'You already have a similar request')), r.open.map((t) => el('a', { href: t.url }, `${t.ref} ${t.title}`, el('small', {}, t.status_label)))) : '',
						r.faq.length ? el('div', { class: 'req-faq' }, el('strong', {}, T('Peut-être la réponse', 'This may be the answer')), r.faq.map((f) => {
							const frame = el('iframe', { sandbox: '', title: f.title });
							const d = el('details', { ontoggle: () => { if (!frame.srcdoc) frame.srcdoc = `<body style="font:15px/1.55 system-ui;margin:0;color:#102A30">${f.html}</body>`; } }, el('summary', {}, f.title, f.summary ? el('small', {}, f.summary) : null), frame, button(T('C\'est réglé, merci', 'Solved, thank you'), 'soft', () => { store.clear(); solved(); }));
							return d;
						})) : '');
				} catch (e) { /* les suggestions sont facultatives */ }
			}, 450);
		}
		function solved() { app.replaceChildren(el('div', { class: 'req-done' }, icon('fas fa-check-circle'), el('h2', {}, T('Tant mieux !', 'Glad to hear it!')), el('p', {}, T('Aucune demande n\'a été envoyée.', 'No request was sent.')), button(T('Décrire un autre besoin', 'Describe another need'), 'primary', () => start(state)))); }

		function addFiles(list) {
			for (const f of list) {
				if (v.files.length >= B.max_files) { toast(T(`${B.max_files} fichiers au plus.`, `${B.max_files} files at most.`), 'error'); break; }
				if (v.files.reduce((n, x) => n + x.size, f.size) > B.max_total) { toast(T(`${size(B.max_total)} au plus pour l'ensemble des fichiers.`, `${size(B.max_total)} at most for all files.`), 'error'); break; }
				if (f.size > B.max_size) { toast(T(`${f.name} dépasse ${size(B.max_size)}.`, `${f.name} is over ${size(B.max_size)}.`), 'error'); continue; }
				v.files.push(f);
			}
			files.replaceChildren(...v.files.map((f, i) => el('li', {}, f.type.startsWith('image/') ? el('img', { src: URL.createObjectURL(f), alt: '' }) : icon('fas fa-file'), el('span', {}, f.name, el('small', {}, size(f.size))), el('button', { type: 'button', 'aria-label': T('Retirer ', 'Remove ') + f.name, onclick: () => { v.files.splice(i, 1); addFiles([]); } }, '×'))));
		}
		const drop = el('label', { class: 'req-drop', ondragover: (e) => { e.preventDefault(); drop.classList.add('over'); }, ondragleave: () => drop.classList.remove('over'), ondrop: (e) => { e.preventDefault(); drop.classList.remove('over'); addFiles(e.dataTransfer.files); } }, icon('fas fa-paperclip'), el('span', {}, T('Ajouter des fichiers, les déposer ici ou coller une capture d\'écran', 'Add files, drop them here or paste a screenshot')), el('input', { type: 'file', multiple: true, class: 'its-sr', onchange: (e) => { addFiles(e.target.files); e.target.value = ''; } }));
		const text = el('textarea', { id: 'req-text', rows: 5, maxlength: 20000, placeholder: T('Par exemple : mon imprimante du deuxième étage n\'imprime plus depuis ce matin, elle affiche « erreur 49 ».', 'For example: my second floor printer has not printed since this morning, it shows "error 49".'), oninput: (e) => { v.description = e.target.value; save(); suggest(); }, onpaste: (e) => { const f = [...(e.clipboardData?.files || [])]; if (f.length) { e.preventDefault(); addFiles(f.map((x, i) => (x.name && x.name !== 'image.png' ? x : new File([x], `capture-${Date.now()}-${i}.png`, { type: x.type })))); } } });
		text.value = v.description;

		async function submit() {
			const data = new FormData();
			data.append('payload', JSON.stringify({ description: v.description, category: v.category, who: v.who, blocked: v.blocked, answers: v.answers, equipment: v.equipment, caller: v.caller }));
			v.files.forEach((f) => data.append('files[]', f, f.name));
			const res = await fetch(B.url, { method: 'POST', credentials: 'same-origin', body: data, headers: { 'X-Its-Token': B.token, 'X-Combodo-Ajax': 'true' } });
			const r = await res.json().catch(() => { throw new Error(res.status === 413 ? T('Fichiers trop lourds au total.', 'Files are too large in total.') : T('Le serveur n\'a pas répondu correctement. Votre texte est conservé.', 'The server did not answer properly. Your text is kept.')); });
			if (!r.ok) throw new Error(r.error);
			store.clear();
			app.replaceChildren(el('div', { class: 'req-done' }, icon('fas fa-check-circle'), el('h2', {}, T(`C'est envoyé. Votre référence : ${r.data.ref}`, `Sent. Your reference: ${r.data.ref}`)), track(r.data), el('p', {}, T('Vous serez prévenu de chaque étape. Vous pouvez ajouter un message ou un fichier à tout moment depuis la demande.', 'You will be told at each step. You can add a message or a file at any time from the request.')), el('div', { class: 'its-actions' }, el('a', { class: 'its-btn its-btn-primary', href: r.data.url }, T('Voir ma demande', 'See my request')), button(T('Nouvelle demande', 'New request'), 'ghost', async () => start(await api('state', { caller: v.caller }))))));
			app.scrollIntoView({ block: 'start' });
		}

		const other = () => {
			const results = el('ul', { class: 'its-picklist', hidden: true }); let t;
			return el('div', { class: 'ntf-picker req-for' }, el('label', { for: 'req-for' }, T('Pour : ', 'For: '), el('strong', {}, state.caller.name), state.caller.org ? `, ${state.caller.org}` : ''), el('input', { id: 'req-for', type: 'search', placeholder: T('Demander pour quelqu\'un d\'autre', 'Request for someone else'), oninput: (e) => { clearTimeout(t); t = setTimeout(() => run(null, async () => { if (e.target.value.trim().length < 2) { results.hidden = true; return; } const l = await api('people', { text: e.target.value }); results.replaceChildren(...(l.length ? l.map((p) => el('li', {}, el('button', { type: 'button', onclick: () => run(null, async () => { save(); start(await api('state', { caller: p.id })); }) }, p.name, el('small', {}, p.detail)))) : [el('li', { class: 'its-empty' }, T('Personne trouvé.', 'Nobody found.'))])); results.hidden = false; }), 250); } }), results);
		};

		app.replaceChildren(el('div', { class: 'req-grid' },
			el('form', { class: 'req-form', novalidate: true, onsubmit: (e) => e.preventDefault() },
				(B.notices || []).length ? el('div', { class: 'svc-banner', role: 'status' }, B.notices.map((n) => el('p', {}, icon(n.kind === 'maintenance' ? 'fas fa-tools' : 'fas fa-exclamation-triangle'), el('span', {}, el('strong', {}, n.title), n.message ? ` ${n.message}` : '')))) : '',
				B.portal ? el('h1', {}, T(`Bonjour ${state.caller.name.split(' ')[0]}, de quoi avez-vous besoin ?`, `Hello ${state.caller.name.split(' ')[0]}, what do you need?`)) : other(),
				B.admin && B.empty ? el('div', { class: 'ntf-essential' }, el('div', {}, el('strong', {}, T('Le catalogue de services est vide', 'The service catalog is empty')), el('p', {}, T('Un catalogue de départ crée douze catégories courantes, ouvertes à toutes vos organisations. Vous le modifierez ensuite.', 'A starter catalog creates twelve common categories, open to all your organizations. You can change it later.'))), button(T('Créer le catalogue', 'Create the catalog'), 'primary', async () => { await api('starter'); location.reload(); })) : '',
				B.closed && Object.keys(B.closed).length ? el('details', { class: 'its-note its-warning req-closed' }, el('summary', {}, T(`${Object.keys(B.closed).length} organisation(s) sans service ouvert : leurs membres ne voient aucune catégorie`, `${Object.keys(B.closed).length} organization(s) without open service: their members see no category`)), el('div', { class: 'ntf-choices' }, Object.entries(B.closed).map(([id, name]) => el('label', { class: 'ntf-choice' }, el('input', { type: 'checkbox', value: id, checked: true }), el('span', {}, name)))), button(T('Leur ouvrir le catalogue', 'Open the catalog to them'), 'soft', async () => { await api('open', { orgs: [...app.querySelectorAll('.req-closed input:checked')].map((i) => Number(i.value)) }); location.reload(); })) : '',
				el('div', { class: 'req-main' }, el('label', { class: B.portal ? 'its-sr' : '', for: 'req-text' }, T('Votre besoin', 'Your need')), text, suggestions),
				el('section', {}, el('h3', {}, T('Catégorie', 'Category')), categories, questions),
				el('section', { class: 'req-impact' }, el('div', {}, el('h3', {}, T('Qui est concerné ?', 'Who is affected?')), segment('who', { me: T('Moi', 'Me'), team: T('Mon équipe', 'My team'), all: T('Tout le monde', 'Everyone') }, v.who, (k) => { v.who = k; })), el('div', {}, el('h3', {}, T('Pouvez-vous travailler ?', 'Can you work?')), segment('blocked', { no: T('Oui', 'Yes'), slow: T('Difficilement', 'With difficulty'), blocked: T('Non', 'No') }, v.blocked, (k) => { v.blocked = k; }))),
				state.equipment.length ? el('section', {}, el('h3', {}, T('Équipement concerné', 'Equipment concerned')), el('div', { class: 'ntf-choices' }, state.equipment.map((c) => el('label', { class: 'ntf-choice' }, el('input', { type: 'checkbox', onchange: (e) => { if (e.target.checked) v.equipment.push(c.id); else v.equipment.splice(v.equipment.indexOf(c.id), 1); } }), el('span', {}, `${c.name} (${c.type})`))))) : '',
				el('section', {}, el('h3', {}, T('Pièces jointes', 'Attachments')), drop, files),
				el('div', { class: 'its-actions its-sticky' }, button(T('Envoyer la demande', 'Send the request'), 'primary', submit), el('span', { class: 'its-help' }, T('Votre texte est gardé sur cet appareil tant qu\'il n\'est pas envoyé.', 'Your text is kept on this device until it is sent.')))),
			el('aside', { class: 'req-aside' }, el('h3', {}, B.portal ? T('Mes demandes en cours', 'My open requests') : T('Ses demandes en cours', 'Their open requests')), state.recent.length ? el('ul', { class: 'req-recent' }, state.recent.map((t) => el('li', {}, el('a', { href: t.url }, el('strong', {}, t.title), el('small', {}, `${t.ref}, ${when(t.updated)}${t.agent ? T(', suivi par ', ', handled by ') + t.agent : ''}`)), track(t)))) : el('p', { class: 'its-help' }, T('Aucune demande en cours.', 'No open request.')))));
		drawCategories(); drawQuestions(); addFiles([]);
		if (v.description) suggest();
		if (B.portal) text.focus();
	}

	if (B.me) start(B.me);
	else app.replaceChildren(el('p', { class: 'its-note its-warning' }, T('Votre compte n\'est relié à aucune fiche de personne. Demandez à un administrateur de renseigner le champ Personne de votre compte.', 'Your account is not linked to a person. Ask an administrator to fill the Person field of your account.')));
});

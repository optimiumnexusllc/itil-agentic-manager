document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api } = window.Suite;
	const app = document.getElementById('its-app');
	const NS = 'http://www.w3.org/2000/svg';
	const svg = (tag, attrs, ...kids) => { const n = document.createElementNS(NS, tag); Object.entries(attrs).forEach(([k, v]) => n.setAttribute(k, v)); n.append(...kids); return n; };
	let first = true;

	/* La boucle de la marque sert de jauge : part des tickets ouverts encore dans les délais */
	function ring(d) {
		const ratio = d.tracked ? (d.tracked - d.late) / d.tracked : 1;
		const c = 2 * Math.PI * 84;
		const s = svg('svg', { viewBox: '0 0 200 200', class: 'ck-ring' + (first ? ' ck-draw' : ''), role: 'img', 'aria-label': T(`${d.tracked - d.late} tickets sur ${d.tracked} dans les délais`, `${d.tracked - d.late} of ${d.tracked} tickets on time`) },
			svg('circle', { cx: 100, cy: 100, r: 84, class: 'ck-late' }), svg('circle', { cx: 100, cy: 100, r: 84, class: 'ck-ok', 'stroke-dasharray': `${c * ratio} ${c}`, transform: 'rotate(-90 100 100)' }));
		return el('section', { class: 'ck-sla' }, s, el('div', { class: 'ck-center' }, el('strong', {}, d.tracked ? Math.round(ratio * 100) + ' %' : '–'), el('span', {}, d.tracked ? T('dans les délais', 'on time') : T('aucun délai suivi', 'no tracked deadline'))),
			d.late ? el('p', { class: 'ck-alert' }, T(`${d.late} hors délai`, `${d.late} late`)) : null);
	}
	const left = (m) => { const a = Math.abs(m); const t = a < 60 ? `${a} min` : a < 2880 ? `${Math.round(a / 60)} h` : `${Math.round(a / 1440)} ${T('j', 'd')}`; return m < 0 ? T(`Dépassé de ${t}`, `${t} late`) : t; };

	function flow(days) {
		const max = Math.max(1, ...days.flatMap((d) => [d.in, d.out]));
		const x = (i) => 8 + i * (584 / 13); const y = (v) => 150 - v / max * 132;
		const line = (k) => days.map((d, i) => `${i ? 'L' : 'M'}${x(i)} ${y(d[k])}`).join('');
		const sum = (k) => days.reduce((a, d) => a + d[k], 0);
		return el('section', { class: 'ck-flow' }, el('h2', {}, T('Arrivées et résolutions sur deux semaines', 'Arrivals and resolutions over two weeks')),
			svg('svg', { viewBox: '0 0 600 172', role: 'img', 'aria-label': T(`${sum('in')} arrivés, ${sum('out')} résolus`, `${sum('in')} arrived, ${sum('out')} resolved`) },
				svg('path', { d: `${line('in')}L592 150L8 150Z`, class: 'ck-area' }), svg('path', { d: line('in'), class: 'ck-in' }), svg('path', { d: line('out'), class: 'ck-out' }), svg('path', { d: 'M8 150H592', class: 'ck-axis' }),
				...days.map((d, i) => { const g = svg('g', {}, svg('rect', { x: x(i) - 20, y: 0, width: 40, height: 172, class: 'ck-hit' })); const t = svg('title', {}); t.textContent = T(`${d.day} : ${d.in} arrivés, ${d.out} résolus`, `${d.day}: ${d.in} arrived, ${d.out} resolved`); g.append(t); return g; }),
				...[0, 13].map((i) => { const t = svg('text', { x: x(i), y: 168, 'text-anchor': i ? 'end' : 'start' }); t.textContent = new Date(days[i].day + 'T12:00').toLocaleDateString(window.ITS.fr ? 'fr-FR' : 'en-GB', { day: 'numeric', month: 'short' }); return t; })),
			el('p', { class: 'ck-legend' }, el('span', { class: 'in' }, T(`${sum('in')} arrivés`, `${sum('in')} arrived`)), el('span', { class: 'out' }, T(`${sum('out')} résolus`, `${sum('out')} resolved`))));
	}

	function draw(d) {
		const oql = (w) => `${window.ITS.ui}?c[menu]=${w}`;
		app.replaceChildren(
			el('div', { class: 'ck-top' }, ring(d),
				el('dl', { class: 'ck-counts' }, [[d.open, T('tickets ouverts', 'open tickets')], [d.unassigned, T('sans responsable', 'without owner')], [d.mine, T('à votre charge', 'assigned to you')], [d.pending, T('en attente', 'pending')]].map(([n, l]) => el('div', {}, el('dt', {}, l), el('dd', {}, String(n))))), flow(d.days)),
			el('div', { class: 'ck-cols' },
				el('section', {}, el('h2', {}, T('Prochains délais', 'Next deadlines')), d.next.length ? el('ol', { class: 'ck-list' }, d.next.map((t) => el('li', {}, el('a', { href: t.url }, el('b', {}, t.ref), ' ', t.title), el('span', { class: t.minutes < 0 ? 'late' : t.minutes < 120 ? 'soon' : null }, left(t.minutes)), el('small', {}, t.agent || t.team || T('Sans responsable', 'No owner'))))) : el('p', { class: 'its-empty' }, T('Aucun délai en cours. Les délais viennent des SLA de vos contrats.', 'No running deadline. Deadlines come from the SLAs of your contracts.'))),
				el('div', {},
					d.expiry ? el('section', {}, el('h2', {}, el('a', { href: d.expiry.url }, T(`${d.expiry.count} échéances sous 30 jours`, `${d.expiry.count} expirations within 30 days`))), d.expiry.items.length ? el('ol', { class: 'ck-list' }, d.expiry.items.map((i) => el('li', {}, el('a', { href: i.url }, i.name), el('span', { class: i.days < 0 ? 'late' : i.days <= 7 ? 'soon' : null }, i.days < 0 ? T('Dépassée', 'Overdue') : i.days === 0 ? T('Aujourd\'hui', 'Today') : `${i.days} ${T('j', 'd')}`), el('small', {}, i.type)))) : el('p', { class: 'its-empty' }, T('Rien n\'expire ce mois-ci.', 'Nothing expires this month.'))) : null,
					d.ai ? el('section', { class: 'ck-ai' }, el('h2', {}, el('a', { href: d.ai.url }, T('Agents IA', 'AI agents'))), el('p', {}, d.ai.on ? T(`${d.ai.today} actions autonomes aujourd'hui, ${d.ai.pending} propositions à valider.`, `${d.ai.today} autonomous actions today, ${d.ai.pending} suggestions to review.`) : T('Les agents sont arrêtés.', 'Agents are stopped.'))) : null)),
			el('p', { class: 'its-help' }, T('Actualisé à ', 'Updated at ') + new Date().toLocaleTimeString(window.ITS.fr ? 'fr-FR' : 'en-GB')));
		first = false;
	}
	async function refresh() {
		if (document.hidden) return;
		try { draw(await api('data')); } catch (e) { if (first) app.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)); }
	}
	refresh(); setInterval(refresh, 30000); document.addEventListener('visibilitychange', refresh);
});

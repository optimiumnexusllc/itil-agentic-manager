document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, run, button, form, tabs, table } = window.Suite;
	const B = window.ITS; const num = (n) => n.toLocaleString(B.fr ? 'fr-FR' : 'en-GB', { maximumFractionDigits: 1 });
	const LABEL = { 1: T('Très mal', 'Very badly'), 2: T('Mal', 'Badly'), 3: T('Moyen', 'So-so'), 4: T('Bien', 'Well'), 5: T('Très bien', 'Very well') };
	const SCORE = [{ label: T('Note moyenne', 'Average score'), num: true, render: (x) => num(x.average) }, { key: 'answers', label: T('Réponses', 'Answers'), num: true }];
	function results() {
		const root = el('div', {}); let days = 90;
		const draw = (r) => root.replaceChildren(el('div', { class: 'its-actions' }, el('label', {}, T('Période ', 'Period '), el('select', { onchange: (e) => run(null, async () => { days = Number(e.target.value); draw(await api('report', { days })); }) }, [[30, T('30 jours', '30 days')], [90, T('90 jours', '90 days')], [365, T('12 mois', '12 months')]].map(([k, l]) => el('option', { value: k, selected: k === days }, l))))),
			r.answers === 0 ? el('p', { class: 'its-empty' }, B.settings.ask ? T('Aucune réponse sur cette période.', 'No answer in this period.') : T('La question n\'est pas encore posée. Activez-la dans l\'onglet Réglages.', 'The question is not asked yet. Enable it in the Settings tab.')) : el('div', {},
				el('div', { class: 'sat-top' }, el('p', { class: 'sat-mean' }, el('strong', {}, num(r.average)), T(' sur 5', ' out of 5'), el('small', {}, T(`${r.answers} réponses pour ${r.asked} questions envoyées`, `${r.answers} answers to ${r.asked} questions sent`))), el('div', { class: 'sat-bars' }, [5, 4, 3, 2, 1].map((k) => el('div', {}, el('span', {}, LABEL[k]), el('div', { class: 'sat-bar' }, el('i', { style: `width:${(r.scores[k] / r.answers) * 100}%` })), el('span', {}, r.scores[k]))))),
				el('h2', {}, T('Par équipe', 'By team')), table([{ key: 'name', label: T('Équipe', 'Team') }, ...SCORE], r.teams.sort((a, b) => a.average - b.average)),
				r.months.length > 1 ? el('div', {}, el('h2', {}, T('Par mois', 'By month')), table([{ label: T('Mois', 'Month'), render: (x) => new Date(`${x.month}-15T12:00`).toLocaleDateString(B.fr ? 'fr-FR' : 'en-GB', { month: 'long', year: 'numeric' }) }, ...SCORE], r.months)) : '',
				r.comments.length ? el('div', {}, el('h2', {}, T('Commentaires', 'Comments')), r.comments.map((c) => el('article', { class: 'sat-comment' }, el('strong', { class: c.score <= 2 ? 'sat-low' : '' }, `${c.score}/5`), el('div', {}, el('p', {}, c.comment || T('Sans commentaire', 'No comment')), el('small', {}, c.who, ', ', el('a', { href: c.url }, c.ref)))))) : ''));
		draw(B.report);
		return root;
	}
	function settings() {
		const v = { ...B.settings };
		return el('div', {}, form([{ title: '', fields: [{ key: 'ask', label: T('Poser la question après chaque résolution', 'Ask after each resolution'), type: 'toggle', help: T('Seuls les tickets résolus après l\'activation sont concernés.', 'Only tickets resolved after enabling are concerned.') }, { key: 'rest_days', label: T('Jours de répit par personne', 'Rest days per person'), type: 'number', min: 0, max: 90, help: T('Une même personne n\'est pas sollicitée plus souvent.', 'The same person is not asked more often.') }, { key: 'alert', label: T('Prévenir l\'agent jusqu\'à la note de', 'Tell the agent up to a score of'), type: 'number', min: 0, max: 5 }] }], v), el('div', { class: 'its-actions' }, button(T('Enregistrer', 'Save'), 'primary', async () => { B.settings = await api('save_settings', { settings: v }); toast(T('Réglages enregistrés.', 'Settings saved.')); })));
	}
	document.getElementById('its-app').replaceChildren(B.admin ? tabs([{ id: 'resultats', label: T('Résultats', 'Results'), render: results }, { id: 'reglages', label: T('Réglages', 'Settings'), render: settings }]) : results());
});

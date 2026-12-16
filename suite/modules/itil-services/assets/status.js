document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el } = window.Suite; const S = window.ITS.status;
	const LABEL = { ok: T('Fonctionne', 'Working'), outage: T('Panne', 'Outage'), degraded: T('Perturbé', 'Degraded'), maintenance: T('Maintenance', 'Maintenance') };
	const ICON = { ok: 'fas fa-check-circle', outage: 'fas fa-times-circle', degraded: 'fas fa-exclamation-triangle', maintenance: 'fas fa-tools' };
	const icon = (k) => el('i', { class: ICON[k], 'aria-hidden': 'true' });
	const at = (s) => new Date(s.replace(' ', 'T')).toLocaleString(window.ITS.fr ? 'fr-FR' : 'en-GB', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
	const over = (n) => n.state !== 'open' || (n.kind === 'maintenance' && n.end && n.end <= S.at);
	const notice = (n) => el('article', { class: `svc-notice svc-${over(n) ? 'ok' : n.kind}` }, el('h3', {}, icon(over(n) ? 'ok' : n.kind), n.title), el('p', { class: 'its-help' }, n.kind === 'maintenance' && n.end ? T(`Du ${at(n.start)} au ${at(n.end)}`, `From ${at(n.start)} to ${at(n.end)}`) : n.end ? T(`Du ${at(n.start)} au ${at(n.end)}`, `From ${at(n.start)} to ${at(n.end)}`) : T(`Depuis le ${at(n.start)}`, `Since ${at(n.start)}`), n.services.length ? `. ${n.services.join(', ')}` : ''), n.updates.map((u) => el('p', {}, el('time', {}, at(u.posted_at)), u.message)));
	const now = S.notices.filter((n) => !over(n) && n.start <= S.at); const next = S.notices.filter((n) => !over(n) && n.start > S.at); const past = S.notices.filter(over);
	const worst = ['outage', 'degraded', 'maintenance'].find((k) => now.some((n) => n.kind === k)) || 'ok';
	document.getElementById('its-app').replaceChildren(
		el('header', { class: `svc-head svc-${worst}` }, icon(worst), el('h1', {}, { ok: T('Tout fonctionne', 'Everything works'), outage: T('Une panne est en cours', 'An outage is in progress'), degraded: T('Un service est perturbé', 'A service is degraded'), maintenance: T('Une maintenance est en cours', 'Maintenance is in progress') }[worst])),
		...now.map(notice),
		S.components.length ? el('ul', { class: 'svc-list' }, S.components.map((c) => el('li', { class: `svc-${c.state}` }, el('span', {}, c.name), el('span', {}, icon(c.state), LABEL[c.state])))) : '',
		next.length ? el('section', {}, el('h2', {}, T('À venir', 'Coming up')), next.map(notice)) : '',
		past.length ? el('section', {}, el('h2', {}, T('Trente derniers jours', 'Last thirty days')), past.map(notice)) : '');
	setTimeout(() => location.reload(), 120000);
});

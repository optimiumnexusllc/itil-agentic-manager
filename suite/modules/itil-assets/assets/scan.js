document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, run, button } = window.Suite;
	const B = window.ITS; const app = document.getElementById('its-app');
	let store = {}; try { store = JSON.parse(localStorage.getItem('its-scan') || '{}'); } catch (e) { /* stockage fermé */ }
	const keep = (k, v) => { store[k] = v; try { localStorage.setItem('its-scan', JSON.stringify(store)); } catch (e) { /* idem */ } };
	const box = el('div', {}); const results = el('div', {}); let stream = null;
	const stop = () => { stream?.getTracks().forEach((t) => t.stop()); stream = null; };
	const day = (s) => new Date(s).toLocaleDateString(B.fr ? 'fr-FR' : 'en-GB');

	async function camera() {
		stop();
		const video = el('video', { playsinline: true, muted: true, class: 'sc-video' }); box.replaceChildren(video);
		stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
		video.srcObject = stream; await video.play();
		const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
		const tick = async () => {
			if (!stream) return;
			const found = await detector.detect(video).catch(() => []);
			const id = found.map((c) => /[?&]ci=(\d+)/.exec(c.rawValue)?.[1]).find(Boolean);
			if (id) { stop(); navigator.vibrate?.(60); run(null, () => open(Number(id))); } else setTimeout(tick, 200);
		};
		tick();
	}

	async function open(ci) { draw(await api('show', { ci })); }

	function draw(a) {
		results.replaceChildren();
		const campaign = a.campaigns.find((c) => c.id === store.campaign) || a.campaigns[0];
		const place = el('select', { 'aria-label': T('Lieu', 'Location') }, el('option', { value: 0 }, T('Lieu non précisé', 'Location not set')), a.locations.map((l) => el('option', { value: l.id, selected: l.id === (campaign && a.locations.some((x) => x.id === store.location) ? store.location : a.location_id) }, l.name)));
		box.replaceChildren(el('article', { class: 'sc-card' },
			el('h1', {}, a.name), el('p', { class: 'its-help' }, [a.class, a.model, a.status].filter(Boolean).join(', ')),
			el('dl', {}, [[T('Série', 'Serial'), a.serial], [T('Numéro d\'inventaire', 'Asset number'), a.tag], [T('Lieu enregistré', 'Recorded location'), a.location]].filter(([, v]) => v).flatMap(([k, v]) => [el('dt', {}, k), el('dd', {}, v)])),
			a.loan ? el('p', { class: 'its-note ' + (a.loan.late ? 'its-error' : 'its-warning') }, T(`Prêté à ${a.loan.person}, à rendre le ${day(a.loan.due)}. `, `On loan to ${a.loan.person}, due ${day(a.loan.due)}. `), button(T('Rendu', 'Returned'), 'soft', async () => { draw(await api('give_back', { ci: a.id, id: a.loan.id })); toast(T('Retour enregistré.', 'Return recorded.')); })) : '',
			el('label', { class: 'sc-label' }, T('Où est-il ?', 'Where is it?'), place),
			campaign ? el('div', {}, a.campaigns.length > 1 ? el('select', { 'aria-label': T('Inventaire', 'Inventory'), onchange: (e) => keep('campaign', Number(e.target.value)) }, a.campaigns.map((c) => el('option', { value: c.id, selected: c.id === campaign.id }, c.name))) : el('p', {}, T('Inventaire : ', 'Inventory: '), el('strong', {}, campaign.name), ` (${campaign.seen}/${campaign.expected})`), button(T('Vu ici', 'Seen here'), 'primary', async () => { const id = a.campaigns.some((c) => c.id === store.campaign) ? store.campaign : campaign.id; keep('location', Number(place.value)); const r = await api('seen', { ci: a.id, campaign: id, location: Number(place.value) }); toast(T('Pointé.', 'Checked.')); if (window.BarcodeDetector) run(null, camera); else draw(r); })) : button(T('Enregistrer ce lieu', 'Save this location'), 'primary', async () => { draw(await api('place', { ci: a.id, location: Number(place.value) })); toast(T('Lieu enregistré.', 'Location saved.')); }),
			el('p', { class: 'sc-links' }, el('a', { href: a.url }, T('Ouvrir la fiche', 'Open the record')), a.request ? el('a', { href: a.request }, T('Signaler une panne', 'Report a problem')) : '')));
	}

	let timer;
	app.append(el('div', { class: 'sc-top' }, el('input', { type: 'search', placeholder: T('Nom, série ou numéro d\'inventaire', 'Name, serial or asset number'), 'aria-label': T('Chercher', 'Search'), oninput: (e) => { clearTimeout(timer); timer = setTimeout(() => run(null, async () => { const q = e.target.value.trim(); results.replaceChildren(...(q.length < 2 ? [] : (await api('search', { text: q })).map((a) => el('button', { type: 'button', class: 'sc-hit', onclick: () => run(null, () => open(a.id)) }, el('strong', {}, a.name), el('small', {}, [a.class, a.serial, a.location].filter(Boolean).join(', ')))))); }), 250); } }),
		window.BarcodeDetector && navigator.mediaDevices ? button(T('Scanner', 'Scan'), 'primary', camera) : ''), results, box);
	if (B.ci) run(null, () => open(B.ci)); else if (!window.BarcodeDetector) box.append(el('p', { class: 'its-help' }, T('Visez une étiquette avec l\'appareil photo de votre téléphone : elle ouvre directement la fiche ici.', 'Point your phone camera at a label: it opens the record right here.')));
});

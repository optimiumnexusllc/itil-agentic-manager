/* Outils partagés des pages de la suite : appels JSON, formulaires décrits par schéma, messages. */
(() => {
	'use strict';
	const T = (fr, en) => (window.ITS.fr ? fr : en);

	function el(tag, attrs = {}, ...children) {
		const node = document.createElement(tag);
		for (const [k, v] of Object.entries(attrs)) {
			if (v === null || v === undefined || v === false) continue;
			if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
			else if (k === 'value' || k === 'checked' || k === 'disabled') node[k] = v;
			else node.setAttribute(k, v === true ? '' : v);
		}
		for (const c of children.flat()) if (c !== null && c !== undefined && c !== false) node.append(c);
		return node;
	}

	async function api(action, data = {}) {
		let res;
		try {
			res = await fetch(window.ITS.url || location.href, {
				method: 'POST', credentials: 'same-origin', body: JSON.stringify({ action, ...data }),
				headers: { 'Content-Type': 'application/json', 'X-Its-Token': window.ITS.token, 'X-Combodo-Ajax': 'true' },
			});
		} catch (e) {
			throw new Error(T('Serveur injoignable.', 'Server unreachable.'));
		}
		let body;
		try { body = await res.json(); } catch (e) { throw new Error(T('Réponse inattendue du serveur (', 'Unexpected server response (') + res.status + ').'); }
		if (!body.ok) throw new Error(body.error);
		return body.data;
	}

	function toast(message, level = 'ok') {
		let zone = document.getElementById('its-toasts');
		if (!zone) { zone = el('div', { id: 'its-toasts', role: 'status', 'aria-live': 'polite' }); document.body.append(zone); }
		const t = el('div', { class: 'its-toast its-' + level }, message);
		zone.append(t);
		setTimeout(() => t.remove(), level === 'error' ? 9000 : 4000);
	}

	/* Exécute une action en désactivant le bouton, et affiche l'erreur éventuelle */
	async function run(button, fn) {
		if (button) { button.disabled = true; button.classList.add('its-busy'); }
		try { return await fn(); } catch (e) { toast(e.message, 'error'); return undefined; } finally {
			if (button) { button.disabled = false; button.classList.remove('its-busy'); }
		}
	}

	function button(label, kind, onclick, icon) {
		const b = el('button', { type: 'button', class: 'its-btn its-btn-' + kind }, icon ? el('i', { class: icon, 'aria-hidden': 'true' }) : null, label);
		b.addEventListener('click', () => run(b, () => onclick(b)));
		return b;
	}

	let uid = 0;
	/* Champ : {key,label,type,help,options,min,max,step,unit,placeholder,when(values)} */
	function field(f, values, changed) {
		const id = 'its-f' + (++uid);
		const set = (v) => { values[f.key] = v; changed(f.key); };
		const val = values[f.key];
		let input;
		const common = { id, 'aria-describedby': f.help ? id + '-h' : null, placeholder: f.placeholder };
		switch (f.type) {
			case 'select':
				input = el('select', { ...common, onchange: (e) => set(e.target.value) }, Object.entries(typeof f.options === 'function' ? f.options() : f.options).map(([k, l]) => el('option', { value: k, selected: String(val) === k }, l)));
				break;
			case 'toggle':
				input = el('input', { ...common, type: 'checkbox', class: 'its-switch', role: 'switch', checked: !!val, onchange: (e) => set(e.target.checked) });
				break;
			case 'textarea': case 'code':
				input = el('textarea', { ...common, rows: f.rows || (f.type === 'code' ? 10 : 3), class: f.type === 'code' ? 'its-code' : null, spellcheck: f.type === 'code' ? 'false' : null, oninput: (e) => set(e.target.value) });
				input.value = val ?? '';
				break;
			case 'lines':
				input = el('textarea', { ...common, rows: f.rows || 3, oninput: (e) => set(e.target.value.split('\n').map((s) => s.trim()).filter(Boolean)) });
				input.value = (val || []).join('\n');
				break;
			case 'color': {
				const text = el('input', { id, type: 'text', value: val, maxlength: 7, class: 'its-hex', oninput: (e) => { if (/^#[0-9a-f]{6}$/i.test(e.target.value)) { pick.value = e.target.value; set(e.target.value.toUpperCase()); } } });
				const pick = el('input', { type: 'color', value: val, 'aria-label': f.label, oninput: (e) => { text.value = e.target.value.toUpperCase(); set(text.value); } });
				input = el('span', { class: 'its-color' }, pick, text);
				break;
			}
			case 'range': {
				const out = el('output', {}, val + (f.unit || ''));
				input = el('span', { class: 'its-range' }, el('input', { ...common, type: 'range', min: f.min, max: f.max, step: f.step || 1, value: val, oninput: (e) => { out.textContent = e.target.value + (f.unit || ''); set(Number(e.target.value)); } }), out);
				break;
			}
			case 'number':
				input = el('input', { ...common, type: 'number', min: f.min, max: f.max, step: f.step, value: val, oninput: (e) => set(Number(e.target.value)) });
				break;
			default:
				input = el('input', { ...common, type: f.type || 'text', value: val ?? '', autocomplete: f.type === 'password' ? 'new-password' : 'off', oninput: (e) => set(e.target.value) });
		}
		return el('div', { class: 'its-field its-field-' + (f.type || 'text') + (f.wide ? ' its-wide' : ''), 'data-key': f.key },
			el('label', { for: id }, f.label), input, f.help ? el('p', { id: id + '-h', class: 'its-help' }, f.help) : null);
	}

	function form(groups, values, onchange = () => {}) {
		const root = el('div', { class: 'its-form' });
		const refresh = () => groups.forEach((g) => g.fields.forEach((f) => { if (f.when) root.querySelector(`[data-key="${f.key}"]`).hidden = !f.when(values); }));
		const changed = (key) => { refresh(); onchange(key); };
		groups.forEach((g) => root.append(el('fieldset', {}, el('legend', {}, g.title), g.help ? el('p', { class: 'its-help' }, g.help) : null, el('div', { class: 'its-fields' }, g.fields.map((f) => field(f, values, changed))))));
		refresh();
		return root;
	}

	function tabs(items) {
		const bar = el('div', { class: 'its-tabs', role: 'tablist' });
		const body = el('div', { class: 'its-tabbody' });
		const show = (i) => {
			[...bar.children].forEach((b, j) => { b.setAttribute('aria-selected', j === i); b.tabIndex = j === i ? 0 : -1; });
			body.replaceChildren(items[i].render());
			try { history.replaceState(null, '', '#' + items[i].id); } catch (e) { /* adresse inchangée */ }
		};
		items.forEach((it, i) => bar.append(el('button', { type: 'button', role: 'tab', onclick: () => show(i), onkeydown: (e) => {
			const d = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
			if (d) { const n = (i + d + items.length) % items.length; show(n); bar.children[n].focus(); }
		} }, it.label)));
		const start = Math.max(0, items.findIndex((it) => '#' + it.id === location.hash));
		show(start);
		return el('div', {}, bar, body);
	}

	function dialog(title, content, actions = []) {
		const d = el('dialog', { class: 'its-dialog' }, el('h2', {}, title), content, el('div', { class: 'its-actions' }, actions, button(T('Fermer', 'Close'), 'ghost', () => d.close())));
		d.addEventListener('close', () => d.remove());
		document.body.append(d);
		d.showModal();
		return d;
	}

	function confirmDialog(title, text, label) {
		return new Promise((resolve) => {
			const d = dialog(title, el('p', {}, text), [button(label, 'danger', () => { resolve(true); d.close(); })]);
			d.addEventListener('close', () => resolve(false));
		});
	}

	function table(columns, rows, empty) {
		if (!rows.length) return el('p', { class: 'its-empty' }, empty);
		return el('div', { class: 'its-tablewrap' }, el('table', { class: 'its-table' },
			el('thead', {}, el('tr', {}, columns.map((c) => el('th', { scope: 'col', class: c.num ? 'its-num' : null }, c.label)))),
			el('tbody', {}, rows.map((r) => el('tr', {}, columns.map((c) => el('td', { class: c.num ? 'its-num' : null }, c.render ? c.render(r) : String(r[c.key] ?? ''))))))));
	}

	const tag = (label, level) => el('span', { class: 'its-tag its-' + level }, label);
	const link = (url, label) => el('a', { href: url }, label);

	window.Suite = { T, el, api, toast, run, button, field, form, tabs, dialog, confirm: confirmDialog, table, tag, link };
})();

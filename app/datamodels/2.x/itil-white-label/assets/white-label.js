document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, run, button, form, tabs, dialog, confirm, table } = window.Suite;
	let S = window.ITS.store;
	let profile = 'default';
	let dirty = false;
	let values;
	const app = document.getElementById('its-app');
	const frame = el('div', { class: 'wl-preview', 'aria-label': T('Aperçu', 'Preview') });

	const PRESETS = [
		{ label: T('Pétrole (origine)', 'Petrol (original)'), primary: S.defaults.primary, accent: S.defaults.accent, nav_bg: S.defaults.nav_bg, login_bg: S.defaults.login_bg },
		{ label: T('Bleu marine', 'Navy'), primary: '#1F4E9E', accent: '#E8A13A', nav_bg: '#12254A', login_bg: '#12254A' },
		{ label: T('Bordeaux', 'Burgundy'), primary: '#8F1D3F', accent: '#3E9C93', nav_bg: '#3B1020', login_bg: '#3B1020' },
		{ label: T('Forêt', 'Forest'), primary: '#2E6B34', accent: '#D98A2B', nav_bg: '#16331B', login_bg: '#16331B' },
		{ label: T('Prune', 'Plum'), primary: '#6A3D94', accent: '#E0A72E', nav_bg: '#2C1B40', login_bg: '#2C1B40' },
		{ label: T('Ardoise', 'Slate'), primary: '#3D5566', accent: '#E06A3B', nav_bg: '#1D2A33', login_bg: '#1D2A33' },
	];
	const FONTS = { instrument: 'Instrument Sans', hanken: 'Hanken Grotesk', raleway: 'Raleway', system: T('Police du système', 'System font') };
	const SLOTS = [
		['main_logo_full', T('Logo du menu déplié', 'Expanded menu logo'), T('Sur fond sombre, environ 1400 × 600.', 'On dark background, about 1400 × 600.'), 'nav'],
		['main_logo_compact', T('Logo du menu replié', 'Collapsed menu logo'), T('Carré, 250 × 250.', 'Square, 250 × 250.'), 'nav'],
		['portal_logo', T('Logo du portail', 'Portal logo'), T('Sur fond sombre.', 'On dark background.'), 'nav'],
		['login_logo', T('Logo de connexion', 'Sign-in logo'), T('Sur fond clair.', 'On light background.'), 'light'],
		['mail_logo', T('Logo des e-mails', 'E-mail logo'), T('PNG conseillé, les messageries affichent mal le SVG.', 'PNG advised, mail clients render SVG poorly.'), 'light'],
		['main_favicon', 'Favicon', T('Icône de l\'onglet, carrée.', 'Tab icon, square.'), 'light'],
		['login_background', T('Image de fond de connexion', 'Sign-in background'), T('Remplace l\'illustration, 1600 × 1200 ou plus.', 'Replaces the illustration, 1600 × 1200 or more.'), 'light'],
	];

	/* Valeurs effectives du profil : origine, puis profil par défaut, puis profil choisi */
	const load = () => { values = { ...S.defaults, ...S.data.profiles.default.values, ...S.data.profiles[profile].values }; dirty = false; };
	const touched = () => { dirty = true; preview(); };

	function store() {
		const base = profile === 'default' ? S.defaults : { ...S.defaults, ...S.data.profiles.default.values };
		const own = {};
		for (const k of Object.keys(S.defaults)) if (values[k] !== base[k]) own[k] = values[k];
		S.data.profiles[profile].values = own;
	}

	async function save() {
		store();
		S = await api('save', { profiles: S.data.profiles, revision: S.data.revision });
		load(); render();
		toast(T('Marque enregistrée. Rechargez les autres onglets pour la voir.', 'Brand saved. Reload other tabs to see it.'));
	}

	let timer;
	function preview() {
		clearTimeout(timer);
		timer = setTimeout(async () => {
			let p;
			try { p = await api('palette', values); } catch (e) { return; }
			const img = (slot, fallback) => (values['asset_' + slot] ? S.assetUrl + values['asset_' + slot] : window.ITS.root + fallback);
			const font = { instrument: "'Instrument Sans'", hanken: "'Hanken Grotesk'", raleway: 'Raleway', system: 'system-ui' }[values.font];
			const vars = `--p:${values.primary};--p2:${p.palette['200']};--p7:${p.palette['700']};--ink:${p.ink};--a:${values.accent};--nav:${values.nav_bg};--navt:${values.nav_text};--bg:${values.page_bg};--lbg:${values.login_bg};--link:${p.login_ink};--r:${values.radius}px;font-family:${font},sans-serif;font-size:${13 * values.font_scale / 100}px`;
			const bad = [];
			if (p.contrast.primary < 4.5) bad.push(T(`Texte blanc sur la couleur principale : contraste ${p.contrast.primary}, en dessous de 4,5. Le texte des boutons passe en sombre si c'est plus lisible.`, `White text on the primary color: contrast ${p.contrast.primary}, below 4.5. Button text turns dark when more readable.`));
			if (p.contrast.nav < 4.5) bad.push(T(`Texte du menu : contraste ${p.contrast.nav}, en dessous de 4,5. Choisissez des couleurs plus éloignées.`, `Menu text: contrast ${p.contrast.nav}, below 4.5. Pick colors further apart.`));
			frame.replaceChildren(
				el('div', { class: 'wl-console', style: vars },
					el('div', { class: 'wl-nav' }, el('img', { src: img('main_logo_full', 'images/itop-logo.png'), alt: values.name }), ['Accueil', 'CMDB', 'Support', 'Services'].map((t, i) => el('span', { class: i === 2 ? 'on' : null }, t))),
					el('div', { class: 'wl-main' },
						values.banner_text ? el('div', { class: 'its-banner its-' + values.banner_level }, values.banner_text) : null,
						el('strong', {}, T('Demandes ouvertes', 'Open requests')),
						el('div', { class: 'wl-row' }, el('b', {}, 'R-000412'), T('Imprimante du 3e étage', 'Third floor printer'), el('em', {}, T('En cours', 'Ongoing'))),
						el('div', { class: 'wl-row' }, el('b', {}, 'R-000415'), T('Accès VPN', 'VPN access'), el('em', { class: 'alt' }, T('Échéance proche', 'Due soon'))),
						el('span', { class: 'wl-btn' }, T('Créer une demande', 'New request')))),
				el('div', { class: 'wl-login wl-' + values.login_layout, style: vars },
					el('div', { class: 'wl-art', style: values.asset_login_background ? `background-image:url('${S.assetUrl + values.asset_login_background}')` : null }, values.login_title || values.tagline || values.name),
					el('div', { class: 'wl-card' }, el('img', { src: img('login_logo', 'images/itop-logo-external.png'), alt: values.name }), el('i', {}), el('i', {}), el('span', { class: 'wl-btn' }, T('Se connecter', 'Sign in')))),
				...bad.map((b) => el('p', { class: 'its-note its-warning' }, b)));
		}, 180);
	}

	const F = (key, label, type, extra = {}) => ({ key, label, type, ...extra });
	const pane = (groups) => () => form(groups, values, touched);

	function images() {
		return el('div', { class: 'wl-slots' }, SLOTS.map(([slot, label, help, bg]) => {
			const key = 'asset_' + slot;
			const box = el('div', { class: 'wl-slot' });
			const draw = () => box.replaceChildren(
				el('h3', {}, label), el('p', { class: 'its-help' }, help),
				el('div', { class: 'wl-thumb wl-' + bg, style: bg === 'nav' ? 'background:' + values.nav_bg : null }, values[key] ? el('img', { src: S.assetUrl + values[key], alt: label }) : el('span', {}, T('Image d\'origine', 'Original image'))),
				el('div', { class: 'its-actions' },
					el('label', { class: 'its-btn its-btn-soft' }, T('Choisir une image', 'Choose an image'), el('input', { type: 'file', class: 'its-sr', accept: 'image/png,image/jpeg,image/webp,image/gif,image/svg+xml,image/x-icon', onchange: (e) => run(null, async () => {
						const f = e.target.files[0]; if (!f) return;
						const data = await new Promise((ok, ko) => { const r = new FileReader(); r.onload = () => ok(r.result.split(',')[1]); r.onerror = ko; r.readAsDataURL(f); });
						values[key] = (await api('upload', { name: f.name, data })).file; draw(); touched();
					}) })),
					values[key] ? button(T('Retirer', 'Remove'), 'ghost', () => { values[key] = ''; draw(); touched(); }) : null));
			draw();
			return box;
		}));
	}

	function profiles() {
		const box = el('div', {});
		box.append(el('p', {}, T('Un profil donne une autre apparence à certains noms d\'hôte, par exemple un par client. Ce qu\'il ne redéfinit pas vient du profil par défaut.', 'A profile gives some host names another look, for instance one per customer. Whatever it does not redefine comes from the default profile.')));
		box.append(table([
			{ label: T('Profil', 'Profile'), render: ([id, p]) => p.label || id },
			{ label: T('Noms d\'hôte', 'Host names'), render: ([id, p]) => (id === 'default' ? T('Tous les autres', 'All others') : p.hosts.join(', ') || T('Aucun : profil inactif', 'None: inactive profile')) },
			{ label: T('Réglages propres', 'Own settings'), num: true, render: ([, p]) => String(Object.keys(p.values).length) },
			{ label: '', render: ([id, p]) => el('span', { class: 'its-actions' },
				id === profile ? window.Suite.tag(T('En cours de modification', 'Being edited'), 'ok') : button(T('Modifier', 'Edit'), 'soft', () => switchTo(id)),
				id !== 'default' ? button(T('Hôtes', 'Hosts'), 'ghost', () => hosts(id, p)) : null,
				id !== 'default' ? button(T('Supprimer', 'Delete'), 'ghost', async () => {
					if (!await confirm(T('Supprimer le profil ?', 'Delete the profile?'), p.label, T('Supprimer', 'Delete'))) return;
					delete S.data.profiles[id]; if (profile === id) { profile = 'default'; } load(); await save();
				}) : null) },
		], Object.entries(S.data.profiles), ''));
		box.append(button(T('Ajouter un profil', 'Add a profile'), 'primary', () => hosts(null, { label: '', hosts: [], values: {} })));
		return box;
	}
	function hosts(id, p) {
		const v = { label: p.label, hosts: p.hosts };
		const d = dialog(id ? p.label : T('Nouveau profil', 'New profile'), form([{ title: T('Profil', 'Profile'), fields: [F('label', T('Nom du profil', 'Profile name')), F('hosts', T('Noms d\'hôte, un par ligne', 'Host names, one per line'), 'lines', { placeholder: 'support.client.fr', help: T('Ces noms doivent pointer vers ce serveur et figurer dans son certificat.', 'These names must point to this server and be in its certificate.') })] }], v),
			[button(T('Enregistrer', 'Save'), 'primary', async () => {
				const key = id || v.label.toLowerCase().normalize('NFD').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 40);
				if (!key || (!id && S.data.profiles[key])) throw new Error(T('Choisissez un nom de profil différent.', 'Choose a different profile name.'));
				const previous = S.data.profiles[key];
				S.data.profiles[key] = { ...p, ...v };
				try { await save(); } catch (e) { if (previous) S.data.profiles[key] = previous; else delete S.data.profiles[key]; throw e; }
				d.close();
			})]);
	}
	async function switchTo(id) {
		if (dirty && !await confirm(T('Abandonner les changements non enregistrés ?', 'Discard unsaved changes?'), T('Le profil en cours a été modifié.', 'The current profile was changed.'), T('Abandonner', 'Discard'))) return;
		profile = id; load(); render();
	}

	function exchange() {
		const list = el('div', {}, T('Chargement…', 'Loading…'));
		api('history').then((h) => list.replaceChildren(table([
			{ label: 'Version', num: true, render: (r) => String(r.revision) }, { label: T('Date', 'Date'), key: 'at' }, { label: T('Par', 'By'), key: 'by' }, { label: T('Nom', 'Name'), key: 'name' },
			{ label: '', render: (r) => button(T('Rétablir', 'Restore'), 'soft', async () => { S = await api('restore', { file: r.file }); load(); render(); toast(T('Version rétablie.', 'Version restored.')); }) },
		], h, T('Les versions précédentes apparaîtront ici après le premier enregistrement.', 'Earlier versions will show here after the first save.')))).catch((e) => list.replaceChildren(e.message));
		return el('div', {},
			el('h3', {}, T('Transférer la marque', 'Move the brand')),
			el('p', {}, T('L\'export contient tous les profils et leurs images.', 'The export holds all profiles and their images.')),
			el('div', { class: 'its-actions' },
				button(T('Exporter', 'Export'), 'soft', async () => {
					const a = el('a', { href: URL.createObjectURL(new Blob([JSON.stringify(await api('export'), null, 1)], { type: 'application/json' })), download: 'marque-blanche.json' });
					a.click(); URL.revokeObjectURL(a.href);
				}),
				el('label', { class: 'its-btn its-btn-soft' }, T('Importer', 'Import'), el('input', { type: 'file', class: 'its-sr', accept: 'application/json', onchange: (e) => run(null, async () => {
					const f = e.target.files[0]; if (!f) return;
					let bundle; try { bundle = JSON.parse(await f.text()); } catch (x) { throw new Error(T('Fichier JSON illisible.', 'Unreadable JSON file.')); }
					if (!await confirm(T('Remplacer la marque actuelle ?', 'Replace the current brand?'), T('La version actuelle restera dans l\'historique.', 'The current version stays in the history.'), T('Importer', 'Import'))) return;
					S = await api('import', { bundle }); profile = 'default'; load(); render(); toast(T('Marque importée.', 'Brand imported.'));
				}) })),
				button(T('Revenir à l\'apparence d\'origine', 'Back to the original look'), 'ghost', async () => {
					if (!await confirm(T('Effacer les réglages de ce profil ?', 'Clear this profile\'s settings?'), T('La version actuelle restera dans l\'historique.', 'The current version stays in the history.'), T('Effacer', 'Clear'))) return;
					values = { ...S.defaults, ...(profile === 'default' ? {} : S.data.profiles.default.values) }; await save();
				})),
			el('h3', {}, T('Versions précédentes', 'Earlier versions')), list);
	}

	function render() {
		const presets = el('div', { class: 'wl-presets' }, PRESETS.map((p) => el('button', { type: 'button', onclick: () => { const { label, ...c } = p; Object.assign(values, c); touched(); render.tab(); } },
			el('span', { style: `background:linear-gradient(90deg,${p.nav_bg} 0 40%,${p.primary} 40% 78%,${p.accent} 78%)` }), p.label)));
		const items = [
			{ id: 'identite', label: T('Identité', 'Identity'), render: pane([
				{ title: T('Produit', 'Product'), fields: [F('name', T('Nom affiché', 'Displayed name'), 'text', { help: T('Remplace le nom du produit dans toutes les langues.', 'Replaces the product name in every language.') }), F('tagline', T('Phrase d\'accroche', 'Tagline')), F('company', T('Société', 'Company')), F('website', T('Lien du logo', 'Logo link'), 'url', { placeholder: 'https://' }), F('help_url', T('Lien de l\'aide', 'Help link'), 'url', { placeholder: 'https://' })] },
				{ title: 'Support', fields: [F('support_email', T('E-mail de support', 'Support e-mail'), 'email'), F('support_phone', T('Téléphone', 'Phone')), F('footer', T('Pied de la page de connexion', 'Sign-in page footer'), 'text', { help: T('Le lien vers le code source et la mention d\'iTop restent affichés : la licence AGPL l\'exige.', 'The source code link and the iTop credit stay visible: the AGPL license requires it.') })] }]) },
			{ id: 'couleurs', label: T('Couleurs et formes', 'Colors and shapes'), render: () => el('div', {}, presets, form([
				{ title: T('Couleurs', 'Colors'), fields: [F('primary', T('Principale', 'Primary'), 'color', { help: T('Les dix nuances sont calculées.', 'All ten shades are computed.') }), F('accent', 'Accent', 'color'), F('nav_bg', T('Fond du menu', 'Menu background'), 'color'), F('nav_text', T('Texte du menu', 'Menu text'), 'color'), F('page_bg', T('Fond des pages', 'Page background'), 'color'), F('login_bg', T('Fond de connexion', 'Sign-in background'), 'color'), F('mail_bg', T('Fond des e-mails', 'E-mail background'), 'color')] },
				{ title: T('Formes et texte', 'Shapes and text'), fields: [F('font', T('Police', 'Font'), 'select', { options: FONTS }), F('font_scale', T('Taille du texte', 'Text size'), 'range', { min: 85, max: 125, step: 5, unit: ' %' }), F('radius', T('Arrondi', 'Corner radius'), 'range', { min: 0, max: 24, unit: ' px' }), F('density', T('Densité', 'Density'), 'select', { options: { compact: T('Compacte', 'Compact'), normal: T('Normale', 'Normal'), airy: T('Aérée', 'Airy') } }), F('motion', T('Animations', 'Animations'), 'toggle')] }], values, touched)) },
			{ id: 'images', label: 'Images', render: images },
			{ id: 'connexion', label: T('Connexion', 'Sign-in'), render: pane([{ title: T('Page de connexion', 'Sign-in page'), fields: [F('login_layout', T('Disposition', 'Layout'), 'select', { options: { split: T('Illustration à gauche', 'Illustration on the left'), reverse: T('Illustration à droite', 'Illustration on the right'), centered: T('Formulaire centré', 'Centered form') } }), F('login_title', T('Titre', 'Title')), F('login_message', T('Texte', 'Text'), 'textarea')] }]) },
			{ id: 'annonce', label: T('Annonce', 'Announcement'), render: pane([{ title: T('Bandeau d\'annonce', 'Announcement banner'), help: T('Affiché en haut des pages pendant la période choisie.', 'Shown at the top of pages during the chosen period.'), fields: [F('banner_text', T('Message', 'Message'), 'textarea', { wide: true }), F('banner_level', T('Niveau', 'Level'), 'select', { options: { info: 'Information', warning: T('Avertissement', 'Warning'), error: T('Incident', 'Incident') } }), F('banner_scope', T('Où', 'Where'), 'select', { options: { all: T('Partout', 'Everywhere'), console: 'Console', portal: T('Portail', 'Portal'), login: T('Connexion', 'Sign-in') } }), F('banner_from', T('Du', 'From'), 'date'), F('banner_to', T('Au', 'To'), 'date')] }]) },
			{ id: 'emails', label: 'E-mails', render: pane([{ title: 'E-mails', fields: [F('mail_footer', T('Signature', 'Signature'), 'textarea', { rows: 5, wide: true, help: T('Suivie de la société et des coordonnées de support.', 'Followed by the company and support contacts.') })] }]) },
			{ id: 'css', label: 'CSS', render: pane([{ title: T('Styles avancés', 'Advanced styles'), help: T('Ajoutés après tous les autres. Ni @import ni ressource externe.', 'Added after all others. No @import nor external resource.'), fields: [F('css_console', 'Console', 'code', { wide: true }), F('css_portal', T('Portail', 'Portal'), 'code', { wide: true }), F('css_login', T('Connexion', 'Sign-in'), 'code', { wide: true })] }]) },
			{ id: 'profils', label: T('Profils', 'Profiles'), render: profiles },
			{ id: 'versions', label: T('Versions et transfert', 'Versions and transfer'), render: exchange },
		];
		render.tab = () => app.querySelector('[role=tab][aria-selected=true]').click();
		app.replaceChildren(el('div', { class: 'wl-grid' }, el('section', {}, tabs(items)), el('aside', {},
			el('div', { class: 'wl-side' }, el('h2', {}, T('Aperçu', 'Preview'), profile === 'default' ? '' : ' : ' + S.data.profiles[profile].label), frame, el('div', { class: 'its-actions' }, button(T('Enregistrer', 'Save'), 'primary', save), button(T('Annuler', 'Cancel'), 'ghost', () => { load(); render(); }))))));
		preview();
	}
	window.addEventListener('beforeunload', (e) => { if (dirty) e.preventDefault(); });
	load(); render();
});

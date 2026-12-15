document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, toast, run, button, form, tabs, dialog, confirm, table, tag } = window.Suite;
	const app = document.getElementById('its-app');
	const B = window.ITS;
	let S = B.state;
	const clone = (x) => JSON.parse(JSON.stringify(x));
	const loading = () => el('p', {}, T('Chargement…', 'Loading…'));
	const ICONS = { server: 'fa-server', pc: 'fa-laptop', network: 'fa-network-wired', printer: 'fa-print', phone: 'fa-phone', hypervisor: 'fa-layer-group', vm: 'fa-clone', nas: 'fa-hdd', storage: 'fa-database', peripheral: 'fa-video' };
	const icon = (c) => el('i', { class: 'fas ' + (ICONS[c] || 'fa-question'), 'aria-hidden': 'true' });
	const ago = (s) => { if (!s) return T('jamais', 'never'); const m = Math.max(0, Math.round((Date.now() - new Date(s.replace(' ', 'T'))) / 60000)); return m < 2 ? T('à l\'instant', 'just now') : m < 90 ? T(`il y a ${m} min`, `${m} min ago`) : m < 2880 ? T(`il y a ${Math.round(m / 60)} h`, `${Math.round(m / 60)} h ago`) : T(`il y a ${Math.round(m / 1440)} jours`, `${Math.round(m / 1440)} days ago`); };
	const ORDER = { approved: 0, pending: 1, ignored: 2 };
	const STATES = { approved: [T('Balayé', 'Scanned'), 'ok'], pending: [T('À valider', 'To validate'), 'warning'], ignored: [T('Ignoré', 'Ignored'), 'info'] };

	/* --- Vue d'ensemble --- */
	function overview() {
		const root = el('div', {});
		const draw = () => {
			const online = S.collectors.filter((c) => c.online);
			const working = S.running.filter((r) => r.status === 'running');
			const total = Object.values(S.counts).reduce((a, b) => a + b, 0);
			const pending = S.subnets.filter((n) => n.state === 'pending').length;
			root.replaceChildren(
				!S.collectors.length ? el('div', { class: 'ntf-essential' }, el('div', {}, el('strong', {}, T('Un collecteur à démarrer', 'A collector to start')), el('p', {}, T('Sur le serveur, lancez la commande ci-contre. Le collecteur voit le réseau depuis cette machine et trouve seul les sous-réseaux voisins.', 'On the server, run the command on the right. The collector sees the network from this machine and finds neighbouring subnets by itself.'))), el('code', { class: 'dsc-command' }, 'sudo ./itilctl discovery on')) : '',
				S.collectors.length && !online.length ? el('p', { class: 'its-note its-error' }, T('Aucun collecteur ne répond. Sur le serveur : ./itilctl discovery logs', 'No collector answers. On the server: ./itilctl discovery logs')) : '',
				S.collectors.length && !S.settings.enabled ? el('p', { class: 'its-note its-warning' }, T('La découverte est arrêtée : rien n\'est sondé.', 'Discovery is stopped: nothing is probed.')) : '',
				el('div', { class: 'its-buckets dsc-buckets' },
					[[total, T('actifs dans la CMDB', 'assets in the CMDB'), 'actifs'], [S.review, T('à classer', 'to sort'), 'actifs', S.review ? 'its-b-week' : ''], [S.subnets.filter((n) => n.state === 'approved').length, T('sous-réseaux balayés', 'subnets scanned'), 'reseaux'], [S.vlans, 'VLAN', 'reseaux'], [S.missing, T('disparus', 'missing'), 'actifs', S.missing ? 'its-b-late' : '']].map(([n, l, to, c]) => el('button', { type: 'button', class: 'its-bucket ' + (c || ''), onclick: () => { location.hash = to; location.reload(); } }, el('strong', {}, String(n)), l))),
				pending ? el('p', { class: 'its-note its-warning' }, T(`${pending} sous-réseau(x) trouvés attendent votre accord avant d'être balayés.`, `${pending} subnet(s) found are waiting for your approval before being scanned.`)) : '',
				el('div', { class: 'dsc-cats' }, Object.entries(B.categories).filter(([k]) => S.counts[k]).map(([k, l]) => el('div', { class: 'dsc-cat' }, icon(k), el('strong', {}, String(S.counts[k])), el('span', {}, l)))),
				el('div', { class: 'its-actions' }, S.collectors.length ? button(T('Lancer maintenant', 'Run now'), 'primary', async () => { const n = await api('run'); toast(n ? T('Passage demandé : le collecteur le prend dans la minute.', 'Run requested: the collector takes it within a minute.') : T('Un passage est déjà en cours.', 'A run is already in progress.')); await refresh(); }) : '', B.has_directory && S.collectors.length ? button(T('Importer les ordinateurs d\'Active Directory', 'Import Active Directory computers'), 'soft', async () => { const n = await api('directory'); toast(T(`${n} ordinateur(s) lus dans l'annuaire.`, `${n} computer(s) read from the directory.`)); await refresh(); }) : '',
					el('span', { class: 'its-help', role: 'status' }, working.length ? T('En cours : ', 'Running: ') + working.map((r) => r.cidr || T('recherche des réseaux', 'network search')).join(', ') : S.running.length ? T(`${S.running.length} tâche(s) en attente`, `${S.running.length} task(s) waiting`) : '')),
				el('h2', {}, T('Équipements réseau et liaisons', 'Network devices and links')), mapBox);
		};
		const mapBox = el('div', { class: 'dsc-map' }, loading());
		const refresh = async () => { S = await api('state'); draw(); };
		draw();
		api('map').then((m) => mapBox.replaceChildren(drawMap(m))).catch((e) => mapBox.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		const timer = setInterval(() => { if (!root.isConnected) { clearInterval(timer); return; } if (!document.hidden) refresh().catch(() => {}); }, 15000);
		return root;
	}

	/* Disposition en arbre : le cœur en haut, ses voisins dessous, les actifs sous leur commutateur */
	const GLYPHS = { server: '', pc: '', printer: '', phone: '', hypervisor: '', vm: '', nas: '', storage: '', peripheral: '' };
	function drawMap({ nodes, links, leaves }) {
		if (!nodes.length) return el('p', { class: 'its-empty' }, T('La carte apparaît dès qu\'un équipement réseau répond en SNMP. Ajoutez un identifiant dans l\'onglet Identifiants.', 'The map appears as soon as a network device answers SNMP. Add a credential in the Credentials tab.'));
		const byId = Object.fromEntries(nodes.map((n) => [n.id, n]));
		const near = Object.fromEntries(nodes.map((n) => [n.id, []]));
		links.forEach(([a, b]) => { near[a].push(b); near[b].push(a); });
		const weight = (n) => near[n.id].length * 100 + n.devices;
		const seen = new Set(); const at = {}; let right = 0; let depth = 0;
		const STEP = 104; const ROW = 128;
		const place = (id, level) => {
			seen.add(id); depth = Math.max(depth, level);
			const mine = leaves.filter((l) => l.on === id);
			const kids = near[id].filter((k) => !seen.has(k)); kids.forEach((k) => seen.add(k));
			const start = right; const xs = [];
			kids.forEach((k) => xs.push(place(k, level + 1)));
			mine.forEach((l) => { right += STEP; xs.push(right - STEP / 2); at['f' + l.id + '-' + id] = [right - STEP / 2, level + 1]; depth = Math.max(depth, level + 1); });
			if (right - start < STEP * 1.4) right = start + STEP * 1.4;
			const x = xs.length ? (xs[0] + xs[xs.length - 1]) / 2 : (start + right) / 2;
			at[id] = [x, level];
			if (level) right = Math.max(right, x + 45 + byId[id].name.length * 8); // place du nom, à droite du nœud
			return x;
		};
		[...nodes].sort((a, b) => weight(b) - weight(a)).forEach((n) => { if (!seen.has(n.id)) place(n.id, 0); });
		const W = Math.max(700, right); const shift = (W - right) / 2; const H = (depth + 1) * ROW + 20;
		const pos = (k) => [at[k][0] + shift, 40 + at[k][1] * ROW];
		const NS = 'http://www.w3.org/2000/svg';
		const svg = (t, a, ...k) => { const n = document.createElementNS(NS, t); Object.entries(a).forEach(([x, y]) => n.setAttribute(x, y)); n.append(...k); return n; };
		const line = (p, q, label, thin) => svg('g', {}, svg('line', { x1: p[0], y1: p[1], x2: q[0], y2: q[1], class: 'dsc-link' + (thin ? ' dsc-thin' : '') }), svg('text', { x: p[0] * 0.3 + q[0] * 0.7, y: p[1] * 0.3 + q[1] * 0.7 + (thin ? 0 : 4), class: 'dsc-port' }, label));
		const short = (s) => (s.length > 16 ? s.slice(0, 15) + '…' : s);
		return svg('svg', { viewBox: `0 0 ${W} ${H}`, style: `max-height:${Math.max(300, H)}px`, role: 'img', 'aria-label': T('Carte du réseau : ', 'Network map: ') + nodes.map((n) => n.name).join(', ') },
			...links.map(([a, b, p, q]) => (pos(a)[1] <= pos(b)[1] ? line(pos(a), pos(b), [p, q].filter(Boolean).join(' / ')) : line(pos(b), pos(a), [q, p].filter(Boolean).join(' / ')))),
			...leaves.map((l) => line(pos(l.on), pos('f' + l.id + '-' + l.on), l.port, true)),
			...nodes.map((n) => { const [x, y] = pos(n.id); return svg('a', { href: n.url }, svg('title', {}, `${n.name}, ${byId[n.id].type}, ${n.ip}`), svg('circle', { cx: x, cy: y, r: 21, class: 'dsc-node' }), svg('circle', { cx: x, cy: y, r: 7, class: 'dsc-core' }), svg('text', { x: x + 30, y: y - 2, class: 'dsc-name', style: 'text-anchor:start' }, n.name), svg('text', { x: x + 30, y: y + 14, class: 'dsc-sub', style: 'text-anchor:start' }, n.type)); }),
			...leaves.map((l) => { const [x, y] = pos('f' + l.id + '-' + l.on); return svg('a', { href: l.url }, svg('title', {}, `${l.name}, ${B.categories[l.category] || ''}`), svg('circle', { cx: x, cy: y, r: 17, class: 'dsc-leaf' }), svg('text', { x, y: y + 5, class: 'dsc-glyph' }, GLYPHS[l.category] || ''), svg('text', { x, y: y + 34, class: 'dsc-name', style: 'font-size:12px' }, short(l.name))); }));
	}

	/* --- Réseaux --- */
	function networks() {
		const root = el('div', {});
		const filter = { text: '', state: '' };
		const list = el('div', {});
		const set = (n, state) => run(null, async () => { S = await api('subnet_state', { id: n.id, state }); rows(); });
		const rows = () => list.replaceChildren(table([
			{ label: T('Plage', 'Range'), render: (n) => el('div', {}, n.url ? el('a', { href: n.url }, n.cidr) : el('strong', {}, n.cidr), el('small', {}, n.name || '')) },
			{ label: 'VLAN', num: true, render: (n) => (n.vlan_tag > 0 ? String(n.vlan_tag) : '-') },
			{ label: T('Passerelle', 'Gateway'), key: 'gateway' },
			{ label: T('Machines', 'Hosts'), num: true, render: (n) => `${n.hosts} / ${n.size}` },
			{ label: T('Trouvé par', 'Found by'), render: (n) => el('div', {}, n.source || '-', S.collectors.length > 1 ? el('small', {}, n.collector_id_friendlyname) : null) },
			{ label: T('Dernier passage', 'Last scan'), render: (n) => (n.state === 'approved' ? ago(n.last_scan) : '-') },
			{ label: T('État', 'Status'), render: (n) => el('div', {}, tag(...STATES[n.state]), n.reason ? el('small', {}, n.reason) : null) },
			{ label: '', render: (n) => el('div', { class: 'its-actions' }, n.state !== 'approved' ? button(T('Balayer', 'Scan'), 'soft', () => set(n, 'approved')) : '', n.state !== 'ignored' ? button(T('Ignorer', 'Ignore'), 'ghost', () => set(n, 'ignored')) : '') },
		], [...S.subnets].sort((a, b) => ORDER[a.state] - ORDER[b.state]).filter((n) => (!filter.state || n.state === filter.state) && `${n.cidr} ${n.name} ${n.vlan_tag}`.toLowerCase().includes(filter.text.toLowerCase())), T('Aucun sous-réseau. Le premier passage du collecteur les trouvera.', 'No subnet yet. The collector\'s first run will find them.')));
		const add = { cidr: '', name: '', vlan: 0, collector: S.collectors[0]?.id || 0 };
		root.replaceChildren(
			el('div', { class: 'its-filters' }, el('input', { type: 'search', placeholder: T('Chercher une plage, un nom, un VLAN', 'Search a range, a name, a VLAN'), 'aria-label': T('Chercher', 'Search'), oninput: (e) => { filter.text = e.target.value; rows(); } }), el('select', { 'aria-label': T('État', 'Status'), onchange: (e) => { filter.state = e.target.value; rows(); } }, el('option', { value: '' }, T('Tous les états', 'All statuses')), Object.entries(STATES).map(([k, [l]]) => el('option', { value: k }, l))), S.collectors.length ? button(T('Ajouter un sous-réseau', 'Add a subnet'), 'soft', () => { const d = dialog(T('Ajouter un sous-réseau', 'Add a subnet'), form([{ title: '', fields: [{ key: 'cidr', label: T('Plage', 'Range'), placeholder: '192.168.10.0/24' }, { key: 'name', label: T('Nom', 'Name') }, { key: 'vlan', label: 'VLAN', type: 'number', min: 0, max: 4094 }, { key: 'collector', label: T('Collecteur', 'Collector'), type: 'select', options: Object.fromEntries(S.collectors.map((c) => [c.id, c.name])) }] }], add), [button(T('Ajouter', 'Add'), 'primary', async () => { S = await api('add_subnet', add); d.close(); rows(); })]); }) : ''), list);
		rows();
		return root;
	}

	/* --- Actifs --- */
	function assets() {
		const root = el('div', {});
		const v = { status: 'review', text: '', picked: new Set() };
		const list = el('div', {}, loading());
		const bar = el('div', {});
		let items = [];
		const act = async (ids, decision, more = {}) => { await api('resolve', { ids, decision, ...more }); S = await api('state'); await load(); };
		const load = async () => { v.picked.clear(); items = await api('assets', { status: v.status }); rows(); };
		const categorySelect = (value, set) => el('select', { 'aria-label': T('Catégorie', 'Category'), onchange: (e) => set(e.target.value) }, el('option', { value: '' }, T('Choisir…', 'Choose…')), Object.entries(B.categories).map(([k, l]) => el('option', { value: k, selected: value === k }, l)));
		function integrate(a) {
			const x = { category: a.category, name: a.name };
			const found = el('ul', { class: 'its-picklist' }); let t;
			const d = dialog(a.name, el('div', {},
				el('p', { class: 'its-help' }, a.evidence.join(' ; ')),
				form([{ title: T('Créer dans la CMDB', 'Create in the CMDB'), fields: [{ key: 'name', label: T('Nom', 'Name') }, { key: 'category', label: T('Catégorie', 'Category'), type: 'select', options: { '': T('Choisir…', 'Choose…'), ...B.categories } }] }], x),
				button(T('Créer', 'Create'), 'primary', async () => { await act([a.id], 'integrate', x); d.close(); }),
				el('h3', {}, T('Ou relier à un élément existant', 'Or link to an existing item')),
				el('input', { type: 'search', placeholder: T('Nom de l\'élément', 'Item name'), 'aria-label': T('Nom de l\'élément', 'Item name'), oninput: (e) => { clearTimeout(t); t = setTimeout(() => run(null, async () => { if (e.target.value.trim().length < 2) return; const l = await api('find_ci', { text: e.target.value }); found.replaceChildren(...l.map((c) => el('li', {}, el('button', { type: 'button', onclick: () => run(null, async () => { await act([a.id], 'merge', { ci: c.id }); d.close(); }) }, `${c.name} (${c.detail})`)))); }), 250); } }), found));
		}
		const rows = () => {
			const shown = items.filter((a) => `${a.name} ${a.ip} ${a.mac} ${a.mac_vendor} ${a.system} ${a.model} ${a.serial} ${B.categories[a.category] || ''}`.toLowerCase().includes(v.text.toLowerCase()));
			bar.replaceChildren(v.status === 'review' && v.picked.size ? el('div', { class: 'its-actions' }, el('strong', {}, T(`${v.picked.size} choisi(s) : `, `${v.picked.size} selected: `)), categorySelect('', (k) => { if (k) run(null, () => act([...v.picked], 'integrate', { category: k })); }), button(T('Ignorer', 'Ignore'), 'ghost', () => act([...v.picked], 'ignore'))) : '');
			list.replaceChildren(table([
				...(v.status === 'review' ? [{ label: '', render: (a) => el('input', { type: 'checkbox', checked: v.picked.has(a.id), 'aria-label': T('Choisir ', 'Select ') + a.name, onchange: (e) => { if (e.target.checked) v.picked.add(a.id); else v.picked.delete(a.id); rows(); } }) }] : []),
				{ label: T('Actif', 'Asset'), render: (a) => el('div', { class: 'dsc-asset' }, icon(a.chosen || a.category), el('div', {}, a.url ? el('a', { href: a.url }, a.ci_id_friendlyname || a.name) : el('strong', {}, a.name), el('small', {}, [a.model, a.system].filter(Boolean).join(', ') || a.mac_vendor))) },
				{ label: T('Catégorie', 'Category'), render: (a) => el('div', { title: a.evidence.join('\n') }, B.categories[a.chosen || a.category] || T('Inconnue', 'Unknown'), a.chosen ? null : el('span', { class: 'ai-conf' }, el('meter', { min: 0, max: 100, low: 50, high: 70, optimum: 100, value: a.confidence }), `${a.confidence} %`)) },
				{ label: T('Adresse', 'Address'), render: (a) => el('div', {}, a.ip, el('small', {}, a.mac)) },
				{ label: T('Sous-réseau', 'Subnet'), key: 'network_id_friendlyname' },
				{ label: T('Vu', 'Seen'), render: (a) => ago(a.last_seen) },
				{ label: v.status === 'review' ? T('Pourquoi ici', 'Why here') : '', render: (a) => el('div', {}, v.status === 'review' ? el('small', {}, a.reason) : null, el('div', { class: 'its-actions' }, v.status === 'review' ? [button(T('Intégrer', 'Integrate'), 'soft', () => integrate(a)), button(T('Ignorer', 'Ignore'), 'ghost', () => act([a.id], 'ignore'))] : a.key_changed ? button(T('Accepter la nouvelle clé SSH', 'Accept the new SSH key'), 'soft', async () => { if (await confirm(T('La clé SSH de ce serveur a changé', 'This server\'s SSH key has changed'), T('C\'est normal après une réinstallation. Sinon, une autre machine a pu prendre sa place : le compte d\'inventaire ne lui est plus présenté.', 'This is normal after a reinstallation. Otherwise another machine may have taken its place: the inventory account is no longer offered to it.'), T('Accepter', 'Accept'))) await act([a.id], 'trust'); }) : v.status === 'ignored' ? button(T('Reprendre', 'Restore'), 'ghost', () => act([a.id], 'restore')) : '')) },
			], shown, { review: T('Rien à classer : tout ce qui a été vu est dans la CMDB.', 'Nothing to sort: everything seen is in the CMDB.'), integrated: T('Aucun actif intégré pour l\'instant.', 'No integrated asset yet.'), ignored: T('Aucun actif ignoré.', 'No ignored asset.'), missing: T('Aucun actif disparu.', 'No missing asset.') }[v.status]));
		};
		root.replaceChildren(el('div', { class: 'its-filters' }, el('select', { 'aria-label': T('État', 'Status'), onchange: (e) => { v.status = e.target.value; run(null, load); } }, Object.entries({ review: T(`À classer (${S.review})`, `To sort (${S.review})`), integrated: T('Dans la CMDB', 'In the CMDB'), missing: T(`Disparus (${S.missing})`, `Missing (${S.missing})`), ignored: T('Ignorés', 'Ignored') }).map(([k, l]) => el('option', { value: k }, l))), el('input', { type: 'search', placeholder: T('Nom, adresse, modèle, série…', 'Name, address, model, serial…'), 'aria-label': T('Chercher', 'Search'), oninput: (e) => { v.text = e.target.value; rows(); } })), bar, list);
		if (!S.review) { v.status = 'integrated'; root.querySelector('select').value = 'integrated'; }
		load().catch((e) => list.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		return root;
	}

	/* --- Identifiants --- */
	const TYPES = { snmp2: 'SNMP v2c', snmp3: 'SNMP v3', ssh: 'SSH (Linux)' };
	function credentials() {
		const root = el('div', {});
		const edit = (c) => {
			const v = { type: 'snmp2', label: '', scope: [], collectors: [], community: '', username: '', auth_protocol: 'SHA', auth_password: '', priv_protocol: 'AES', priv_password: '', password: '', key: '', ...clone(c || {}) };
			const kept = (k) => (v['has_' + k] ? T('Enregistré', 'Saved') : '');
			const is = (...t) => (x) => t.includes(x.type);
			const who = S.collectors.length < 2 ? '' : el('fieldset', { class: 'dsc-who' }, el('legend', {}, T('Collecteurs qui le reçoivent', 'Collectors that receive it')), el('div', { class: 'ntf-choices' }, S.collectors.map((k) => el('label', { class: 'ntf-choice' }, el('input', { type: 'checkbox', checked: v.collectors.includes(k.id), onchange: (e) => { v.collectors = e.target.checked ? [...v.collectors, k.id] : v.collectors.filter((x) => x !== k.id); } }), el('span', {}, k.name)))), el('p', { class: 'its-help' }, T('Aucun choisi : réservé au premier collecteur, celui de ce serveur.', 'None selected: reserved to the first collector, the one on this server.')));
			const d = dialog(c ? v.label : T('Nouvel identifiant', 'New credential'), el('div', {}, form([{ title: '', fields: [
				{ key: 'type', label: 'Type', type: 'select', options: TYPES }, { key: 'label', label: T('Nom', 'Name'), placeholder: T('Commutateurs du siège', 'Headquarters switches') },
				{ key: 'community', label: T('Communauté (lecture seule)', 'Community (read only)'), type: 'password', placeholder: kept('community'), when: is('snmp2') },
				{ key: 'username', label: T('Utilisateur', 'User'), when: is('snmp3', 'ssh') },
				{ key: 'auth_protocol', label: T('Authentification', 'Authentication'), type: 'select', options: { SHA: 'SHA', 'SHA-256': 'SHA-256', 'SHA-512': 'SHA-512', MD5: 'MD5' }, when: is('snmp3') }, { key: 'auth_password', label: T('Mot de passe d\'authentification', 'Authentication password'), type: 'password', placeholder: kept('auth_password'), when: is('snmp3') },
				{ key: 'priv_protocol', label: T('Chiffrement', 'Privacy'), type: 'select', options: { AES: 'AES', DES: 'DES' }, when: is('snmp3') }, { key: 'priv_password', label: T('Mot de passe de chiffrement', 'Privacy password'), type: 'password', placeholder: kept('priv_password'), when: is('snmp3') },
				{ key: 'password', label: T('Mot de passe (ou phrase de la clé)', 'Password (or key passphrase)'), type: 'password', placeholder: kept('password'), when: is('ssh') }, { key: 'key', label: T('Clé privée', 'Private key'), type: 'code', rows: 5, placeholder: kept('key'), wide: true, when: is('ssh') },
				{ key: 'scope', label: T('Plages où l\'utiliser', 'Ranges where to use it'), type: 'lines', placeholder: '10.1.0.0/16', wide: true, help: T('Une par ligne. Obligatoire pour SSH ; vide, un identifiant SNMP est essayé partout.', 'One per line. Required for SSH; when empty, an SNMP credential is tried everywhere.') },
			] }], v), who), [button(T('Enregistrer', 'Save'), 'primary', async () => { S = await api('save_credential', { credential: v }); d.close(); draw(); })]);
		};
		const draw = () => root.replaceChildren(
			el('p', { class: 'its-help' }, T('Les commutateurs et routeurs décrivent par SNMP leurs sous-réseaux, VLAN et voisins : un identifiant de lecture suffit à dérouler tout le réseau. SSH complète l\'inventaire des serveurs Linux. Créez des comptes dédiés, en lecture seule, et préférez une clé à un mot de passe pour SSH.', 'Switches and routers describe their subnets, VLANs and neighbours through SNMP: one read credential is enough to unroll the whole network. SSH completes the inventory of Linux servers. Create dedicated read-only accounts, and prefer a key to a password for SSH.')),
			table([{ label: T('Nom', 'Name'), render: (c) => el('strong', {}, c.label) }, { label: 'Type', render: (c) => TYPES[c.type] }, { label: T('Plages', 'Ranges'), render: (c) => (c.scope || []).join(', ') || T('partout', 'everywhere') }, { label: '', render: (c) => el('div', { class: 'its-actions' }, button(T('Modifier', 'Edit'), 'ghost', () => edit(c)), button(T('Supprimer', 'Delete'), 'ghost', async () => { if (await confirm(T('Supprimer cet identifiant ?', 'Delete this credential?'), c.label, T('Supprimer', 'Delete'))) { S = await api('delete_credential', { id: c.id }); draw(); } })) }], S.credentials, T('Aucun identifiant : la découverte se limite au réseau du collecteur et à ce que les machines annoncent d\'elles-mêmes.', 'No credential: discovery is limited to the collector\'s network and to what machines announce by themselves.')),
			el('div', { class: 'its-actions' }, button(T('Ajouter un identifiant', 'Add a credential'), 'primary', () => edit(null))));
		draw();
		return root;
	}

	/* --- Réglages --- */
	function settings() {
		const v = clone(S.settings);
		const root = el('div', {});
		const collector = () => {
			const x = { name: '', org: Object.keys(B.orgs)[0] };
			const d = dialog(T('Collecteur pour un autre site', 'Collector for another site'), el('div', {}, el('p', {}, T('Il tourne sur une machine du site distant et n\'a besoin que de joindre cette application en HTTPS.', 'It runs on a machine at the remote site and only needs to reach this application over HTTPS.')), form([{ title: '', fields: [{ key: 'name', label: T('Nom du site', 'Site name') }, { key: 'org', label: T('Organisation propriétaire des actifs', 'Organization owning the assets'), type: 'select', options: B.orgs }] }], x)), [button(T('Créer', 'Create'), 'primary', async () => {
				const r = await api('create_collector', x);
				d.close();
				const image = 'ghcr.io/optimiumnexusllc/itil-agentic-manager:latest';
				const command = `docker run -d --name itil-decouverte --restart unless-stopped --network host --read-only --tmpfs /tmp --cap-drop ALL --cap-add NET_RAW -e COLLECTOR_URL='${B.collector_url}' -e COLLECTOR_TOKEN=${r.token} --entrypoint python3 ${image} -u /opt/itil/deploy/collector/collector.py`;
				dialog(T('À lancer sur le site distant', 'To run at the remote site'), el('div', {}, el('p', {}, T('Le jeton n\'est affiché qu\'une fois.', 'The token is shown only once.')), el('pre', {}, command), el('p', { class: 'its-help' }, T('Avec un certificat auto-signé, ajoutez -v /chemin/server.crt:/ca.crt:ro -e COLLECTOR_CA=/ca.crt.', 'With a self-signed certificate, add -v /path/server.crt:/ca.crt:ro -e COLLECTOR_CA=/ca.crt.'))));
				S = await api('state'); draw();
			})]);
		};
		const draw = () => root.replaceChildren(
			form([
				{ title: T('Fonctionnement', 'Operation'), fields: [
					{ key: 'enabled', label: T('Découverte en service', 'Discovery active'), type: 'toggle' },
					{ key: 'auto_approve', label: T('Balayer d\'office les sous-réseaux privés trouvés', 'Scan private subnets found, without asking'), type: 'toggle', help: T('Les adresses publiques et les grandes plages attendent toujours votre accord.', 'Public addresses and large ranges always wait for your approval.') },
					{ key: 'auto_integrate', label: T('Créer d\'office les actifs dans la CMDB', 'Create assets in the CMDB without asking'), type: 'toggle' },
					{ key: 'threshold', label: T('Confiance nécessaire pour classer seul', 'Confidence needed to sort alone'), type: 'range', min: 40, max: 100, unit: ' %', when: (x) => x.auto_integrate },
					...(B.has_directory ? [{ key: 'directory', label: T('Lire aussi les ordinateurs et sous-réseaux d\'Active Directory', 'Also read Active Directory computers and subnets'), type: 'toggle' }] : []),
				] },
				{ title: T('Rythme', 'Pace'), fields: [
					{ key: 'survey_hours', label: T('Chercher de nouveaux réseaux toutes les (heures)', 'Look for new networks every (hours)'), type: 'number', min: 1, max: 720 }, { key: 'scan_hours', label: T('Balayer chaque sous-réseau toutes les (heures)', 'Scan each subnet every (hours)'), type: 'number', min: 1, max: 720 },
					{ key: 'rate', label: T('Connexions simultanées', 'Simultaneous connections'), type: 'number', min: 16, max: 400, help: T('À baisser sur une liaison lente.', 'Lower it on a slow link.') },
					{ key: 'missing_days', label: T('Signaler un actif disparu après (jours)', 'Report an asset missing after (days)'), type: 'number', min: 1, max: 730 }, { key: 'obsolete', label: T('Passer alors sa fiche à « obsolète »', 'Then set its record to "obsolete"'), type: 'toggle' },
				] },
				{ title: T('Étendue', 'Extent'), fields: [
					{ key: 'seeds', label: T('Équipements de départ', 'Starting devices'), type: 'lines', placeholder: '10.0.0.1', help: T('La passerelle du collecteur est toujours interrogée. Ajoutez un cœur de réseau si besoin.', 'The collector\'s gateway is always queried. Add a core switch if needed.') },
					{ key: 'exclude', label: T('Plages à ne jamais sonder', 'Ranges never to probe'), type: 'lines', placeholder: '10.9.0.0/24', help: T('Automates industriels, équipements médicaux, réseaux de tiers.', 'Industrial controllers, medical equipment, third-party networks.') },
					{ key: 'depth', label: T('Voisins suivis de proche en proche', 'Neighbour hops followed'), type: 'number', min: 0, max: 10 }, { key: 'max_prefix', label: T('Plus grande plage balayée d\'office', 'Largest range scanned without asking'), type: 'select', options: { 20: '/20 (4094)', 21: '/21 (2046)', 22: '/22 (1022)', 23: '/23 (510)', 24: '/24 (254)' } },
				] },
			], v),
			el('div', { class: 'its-actions its-sticky' }, button(T('Enregistrer', 'Save'), 'primary', async () => { v.max_prefix = Number(v.max_prefix); S = await api('save_settings', { settings: v }); toast(T('Réglages enregistrés.', 'Settings saved.')); })),
			el('h2', {}, T('Collecteurs', 'Collectors')),
			table([{ label: T('Nom', 'Name'), render: (c) => el('div', {}, el('a', { href: `${B.root}pages/UI.php?operation=details&class=DiscoveryCollector&id=${c.id}` }, c.name), el('small', {}, c.host || '')) }, { label: T('Organisation', 'Organization'), key: 'org_id_friendlyname' }, { label: T('Réseaux vus directement', 'Networks seen directly'), render: (c) => (c.networks || '').split('\n').join(', ') }, { label: T('État', 'Status'), render: (c) => el('div', {}, tag(c.online ? T('En ligne', 'Online') : T('Muet', 'Silent'), c.online ? 'ok' : 'error'), el('small', {}, ago(c.last_seen))) }], S.collectors, T('Aucun collecteur. Sur le serveur : sudo ./itilctl discovery on', 'No collector. On the server: sudo ./itilctl discovery on')),
			el('div', { class: 'its-actions' }, button(T('Ajouter un site distant', 'Add a remote site'), 'soft', collector)));
		draw();
		return root;
	}

	function history() {
		const root = el('div', {}, loading());
		api('runs').then((l) => root.replaceChildren(table([{ label: T('Début', 'Start'), render: (r) => r.started_at || T('en attente', 'waiting') }, { label: T('Tâche', 'Task'), render: (r) => el('div', {}, r.type === 'survey' ? T('Recherche des réseaux', 'Network search') : T('Balayage ', 'Scan ') + r.cidr, el('small', {}, r.collector_id_friendlyname)) }, { label: T('Trouvés', 'Found'), num: true, key: 'found' }, { label: T('Créés', 'Created'), num: true, key: 'created' }, { label: T('Complétés', 'Completed'), num: true, key: 'updated' }, { label: T('Résultat', 'Result'), render: (r) => el('div', {}, tag({ planned: T('Prévu', 'Planned'), running: T('En cours', 'Running'), done: T('Terminé', 'Done'), failed: T('Échec', 'Failed') }[r.status], { planned: 'info', running: 'info', done: 'ok', failed: 'error' }[r.status]), r.error ? el('small', {}, r.error) : null) }], l, T('Aucun passage.', 'No run.')))).catch((e) => root.replaceChildren(el('p', { class: 'its-note its-error' }, e.message)));
		return root;
	}

	app.replaceChildren(tabs([
		{ id: 'ensemble', label: T('Vue d\'ensemble', 'Overview'), render: overview }, { id: 'reseaux', label: T('Sous-réseaux et VLAN', 'Subnets and VLANs'), render: networks }, { id: 'actifs', label: T('Actifs', 'Assets'), render: assets },
		{ id: 'identifiants', label: T('Identifiants', 'Credentials'), render: credentials }, { id: 'reglages', label: T('Réglages', 'Settings'), render: settings }, { id: 'passages', label: T('Passages', 'Runs'), render: history },
	]));
});

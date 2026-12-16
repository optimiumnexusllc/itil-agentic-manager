document.addEventListener('DOMContentLoaded', () => {
	'use strict';
	const { T, el, api, button, form, tabs, dialog, confirm, table, tag } = window.Suite;
	const B = window.ITS; let sources = B.sources;
	const TOOLS = { zabbix: 'Zabbix', centreon: 'Centreon, Nagios, Icinga', prometheus: 'Prometheus, Grafana', other: T('Autre outil', 'Other tool') };
	const LEVELS = { info: T('Information', 'Information'), warning: T('Avertissement', 'Warning'), major: T('Majeure', 'Major'), critical: T('Critique', 'Critical') };
	const COLOR = { info: 'info', warning: 'warning', major: 'warning', critical: 'error' };
	const since = (s) => { const m = Math.max(0, Math.round((Date.now() - new Date(s.replace(' ', 'T'))) / 60000)); return m < 90 ? `${m} min` : m < 2880 ? `${Math.round(m / 60)} h` : T(`${Math.round(m / 1440)} jours`, `${Math.round(m / 1440)} days`); };

	function alerts(state) {
		return () => {
			const root = el('div', {});
			const draw = (l) => root.replaceChildren(
				state === 'open' ? el('div', { class: 'its-buckets' }, ['critical', 'major', 'warning', 'info'].map((k) => { const n = l.filter((a) => a.severity === k).length; return el('div', { class: 'its-bucket' + (n && k === 'critical' ? ' its-b-late' : n && k === 'major' ? ' its-b-week' : '') }, el('strong', {}, String(n)), LEVELS[k]); })) : '',
				table([
					{ label: T('Gravité', 'Severity'), render: (a) => tag(a.severity_label, COLOR[a.severity]) },
					{ label: T('Alerte', 'Alert'), render: (a) => el('div', {}, a.link ? el('a', { href: a.link, rel: 'noreferrer' }, a.title) : el('strong', {}, a.title), el('small', {}, [a.message.slice(0, 160), a.source_name].filter(Boolean).join(' - '))) },
					{ label: T('Équipement', 'Equipment'), render: (a) => (a.ci ? el('a', { href: a.ci.url }, a.ci.name) : el('span', {}, a.host || '-')) },
					{ label: state === 'open' ? T('Depuis', 'Since') : T('Durée', 'Duration'), render: (a) => (state === 'open' ? since(a.first_seen) : `${Math.max(1, Math.round((new Date(a.ended_at.replace(' ', 'T')) - new Date(a.first_seen.replace(' ', 'T'))) / 60000))} min`) },
					{ label: T('Fois', 'Times'), num: true, key: 'occurrences' },
					{ label: T('Suite donnée', 'Handling'), render: (a) => (a.ticket ? el('a', { href: a.ticket.url }, a.ticket.ref) : a.handling_label) },
				], l, state === 'open' ? (B.admin && !sources.length ? T('Aucune source reliée. Ajoutez votre outil de supervision dans l\'onglet Sources.', 'No source connected. Add your monitoring tool in the Sources tab.') : T('Aucune alerte en cours.', 'No open alert.')) : T('Aucune alerte terminée.', 'No resolved alert.')));
			const load = () => api('alerts', { state }).then(draw);
			if (state === 'open') draw(B.alerts);
			load().catch(() => {});
			const timer = setInterval(() => { if (!root.isConnected) clearInterval(timer); else if (!document.hidden) load().catch(() => {}); }, 20000);
			return root;
		};
	}

	function guide(tool, token) {
		const url = B.receive;
		if (tool === 'prometheus') return [el('p', {}, T('Dans alertmanager.yml, puis rechargez Alertmanager :', 'In alertmanager.yml, then reload Alertmanager:')), el('pre', {}, `receivers:\n  - name: itil\n    webhook_configs:\n      - url: '${url}'\n        send_resolved: true\n        http_config:\n          authorization:\n            type: Bearer\n            credentials: '${token}'`), el('p', { class: 'its-help' }, T('Grafana : point de contact « Webhook », même adresse, en-tête Authorization « Bearer », même jeton.', 'Grafana: "Webhook" contact point, same address, "Bearer" Authorization header, same token.'))];
		if (tool === 'centreon') return [el('p', {}, T('Déclarez cette commande de notification, pour les hôtes et pour les services, puis affectez-la à un contact :', 'Declare this notification command, for hosts and services, then assign it to a contact:')), el('pre', {}, `# ${T('Services', 'Services')}\ncurl -fsS -m 15 '${url}' -H 'X-Token: ${token}' -H 'Content-Type: application/json' --data-binary "$(jq -nc --arg h '$HOSTNAME$' --arg i '$HOSTADDRESS$' --arg s '$SERVICEDESC$' --arg e '$SERVICESTATE$' --arg t '$NOTIFICATIONTYPE$' --arg o '$SERVICEOUTPUT$' '{host:$h,ip:$i,service:$s,state:$e,type:$t,output:$o}')"\n\n# ${T('Hôtes', 'Hosts')}\ncurl -fsS -m 15 '${url}' -H 'X-Token: ${token}' -H 'Content-Type: application/json' --data-binary "$(jq -nc --arg h '$HOSTNAME$' --arg i '$HOSTADDRESS$' --arg e '$HOSTSTATE$' --arg t '$NOTIFICATIONTYPE$' --arg o '$HOSTOUTPUT$' '{host:$h,ip:$i,state:$e,type:$t,output:$o}')"`), el('p', { class: 'its-help' }, T('La commande jq doit être installée sur le collecteur Centreon.', 'The jq command must be installed on the Centreon poller.'))];
		if (tool === 'zabbix') {
			const script = `var p = JSON.parse(value), r = new HttpRequest();\nr.addHeader('Content-Type: application/json');\nr.addHeader('X-Token: ' + p.token);\nvar b = r.post(p.url, JSON.stringify({ event_id: p.event_id, title: p.title, host: p.host, ip: p.ip, severity: p.severity, status: p.status === '0' ? 'OK' : 'PROBLEM', message: p.message, url: p.link }));\nif (r.getStatus() !== 200) { throw 'HTTP ' + r.getStatus() + ' ' + b; }\nreturn 'OK';`;
			return [el('p', {}, T('Alertes > Types de média > Créer, type Webhook. Paramètres :', 'Alerts > Media types > Create, type Webhook. Parameters:')), el('pre', {}, `url = ${url}\ntoken = ${token}\nevent_id = {EVENT.ID}\ntitle = {EVENT.NAME}\nhost = {HOST.HOST}\nip = {HOST.IP}\nseverity = {EVENT.NSEVERITY}\nstatus = {EVENT.VALUE}\nmessage = {EVENT.OPDATA}\nlink = {$ZABBIX.URL}/tr_events.php?triggerid={TRIGGER.ID}&eventid={EVENT.ID}`), el('p', {}, 'Script :'), el('pre', {}, script), el('p', { class: 'its-help' }, T('Affectez ce média à un utilisateur, puis ajoutez-le à l\'action de déclencheur, opérations de récupération comprises.', 'Assign this media to a user, then add it to the trigger action, recovery operations included.'))];
		}
		return [el('p', {}, T('Envoyez ce message à l\'ouverture, puis avec « status » à « OK » au retour à la normale. La clé relie les deux.', 'Send this message on opening, then with "status" set to "OK" when back to normal. The key links both.')), el('pre', {}, `curl '${url}' -H 'X-Token: ${token}' -H 'Content-Type: application/json' \\\n  -d '{"key":"disque-srv-erp","host":"srv-erp","ip":"10.0.0.5","title":"Disque plein","severity":"critical","status":"PROBLEM","message":"95 %"}'`)];
	}

	function connect() {
		const root = el('div', {});
		const show = (tool, token) => dialog(T('Relier votre outil', 'Connect your tool'), el('div', {}, el('p', { class: 'its-note its-warning' }, T('Le jeton n\'est affiché qu\'une fois.', 'The token is shown only once.')), ...guide(tool, token)));
		const edit = (s) => {
			const v = { label: '', tool: 'zabbix', enabled: true, threshold: 'major', wait: 2, reopen: 60, resolve: true, unplaced: true, any_org: false, org_id: Object.keys(B.orgs)[0], team_id: 0, ...JSON.parse(JSON.stringify(s || {})) };
			const save = (renew) => async () => { const r = await api('save', { source: { ...v, renew } }); sources = r.sources; d.close(); draw(); if (r.token) show(v.tool, r.token); };
			const d = dialog(s ? v.label : T('Nouvelle source', 'New source'), form([
				{ title: '', fields: [{ key: 'label', label: T('Nom', 'Name'), placeholder: 'Zabbix production' }, { key: 'tool', label: T('Outil', 'Tool'), type: 'select', options: TOOLS }, { key: 'enabled', label: T('Active', 'Active'), type: 'toggle' }] },
				{ title: T('Ouverture', 'Opening'), fields: [{ key: 'threshold', label: T('Ouvrir un incident à partir de', 'Open an incident from'), type: 'select', options: LEVELS }, { key: 'wait', label: T('Attendre avant d\'ouvrir (minutes)', 'Wait before opening (minutes)'), type: 'number', min: 0, max: 120, help: T('Une alerte plus brève n\'ouvre rien.', 'A shorter alert opens nothing.') }, { key: 'team_id', label: T('Équipe', 'Team'), type: 'select', options: { 0: T('à affecter', 'to assign'), ...B.teams } }, { key: 'unplaced', label: T('Ouvrir même si la machine n\'est pas dans la CMDB', 'Open even if the host is not in the CMDB'), type: 'toggle' }, { key: 'any_org', label: T('Reconnaître les équipements de toutes les organisations', 'Match equipment of every organization'), type: 'toggle', help: T('Sinon, seuls ceux de l\'organisation choisie et de ses filiales.', 'Otherwise, only those of the chosen organization and its subsidiaries.') }, { key: 'org_id', label: T('Dans ce cas, pour l\'organisation', 'In that case, for organization'), type: 'select', options: B.orgs }] },
				{ title: T('Fermeture', 'Closing'), fields: [{ key: 'resolve', label: T('Résoudre au retour à la normale si personne n\'a pris l\'incident', 'Resolve when back to normal if nobody took the incident'), type: 'toggle' }, { key: 'reopen', label: T('Rouvrir le même incident si l\'alerte revient avant (minutes)', 'Reopen the same incident if the alert returns within (minutes)'), type: 'number', min: 0, max: 1440 }] },
			], v), [button(T('Enregistrer', 'Save'), 'primary', save(false)), s ? button(T('Renouveler le jeton', 'Renew the token'), 'ghost', save(true)) : '']);
		};
		const draw = () => root.replaceChildren(table([{ label: T('Source', 'Source'), render: (s) => el('div', {}, el('strong', {}, s.label), el('small', {}, TOOLS[s.tool])) }, { label: T('Incident à partir de', 'Incident from'), render: (s) => LEVELS[s.threshold] }, { label: T('État', 'Status'), render: (s) => tag(s.enabled ? T('Active', 'Active') : T('Arrêtée', 'Stopped'), s.enabled ? 'ok' : 'info') }, { label: '', render: (s) => el('div', { class: 'its-actions' }, button(T('Modifier', 'Edit'), 'ghost', () => edit(s)), button(T('Supprimer', 'Delete'), 'ghost', async () => { if (await confirm(T('Supprimer cette source ?', 'Delete this source?'), T('Son jeton ne sera plus accepté.', 'Its token will no longer be accepted.'), T('Supprimer', 'Delete'))) { sources = await api('delete', { id: s.id }); draw(); } })) }], sources, T('Aucune source.', 'No source.')), el('div', { class: 'its-actions' }, button(T('Ajouter une source', 'Add a source'), 'primary', () => edit(null))));
		draw();
		return root;
	}

	document.getElementById('its-app').replaceChildren(tabs([{ id: 'cours', label: T('En cours', 'Open'), render: alerts('open') }, { id: 'terminees', label: T('Terminées', 'Resolved'), render: alerts('resolved') }, ...(B.admin ? [{ id: 'sources', label: 'Sources', render: connect }] : [])]));
});

<?php

use ItilSuite\AI\Agent;
use ItilSuite\AI\AgentRunner;
use ItilSuite\AI\Knowledge;
use ItilSuite\AI\Llm;
use ItilSuite\Config;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
$bAdmin = UserRights::IsAdministrator();
if (UserRights::IsPortalUser() || (!$bAdmin && UserRights::IsActionAllowed('UserRequest', UR_ACTION_MODIFY) === UR_ALLOWED_NO)) {
	http_response_code(403);
	die(Ui::T('Page réservée aux équipes de support.', 'Support teams only.'));
}
$fnAdmin = static fn (callable $fn): callable => static fn (array $a) => $bAdmin ? $fn($a) : throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
// Le journal est une donnée de service : il est lu en entier, mais chaque ticket est vérifié avant d'être montré
$fnActions = static function (string $sWhere, array $aArgs, int $iMax): array {
	$oSearch = DBObjectSearch::FromOQL("SELECT AIAction WHERE $sWhere");
	$oSearch->AllowAllData();
	$oSet = new DBObjectSet($oSearch, ['created_at' => false], $aArgs);
	$oSet->SetLimit($iMax * 3);
	$aOut = [];
	while (count($aOut) < $iMax && ($o = $oSet->Fetch())) {
		if (MetaModel::IsValidClass($o->Get('object_class')) && MetaModel::GetObject($o->Get('object_class'), $o->Get('object_key'), false) !== null) {
			$aOut[] = AgentRunner::ForUi($o);
		}
	}

	return $aOut;
};
$fnSettings = static fn (): array => [
	'enabled' => AgentRunner::Enabled(), 'provider' => Llm::Setting('provider', 'ollama'), 'url' => Llm::Url(), 'model' => Llm::Setting('model', ''), 'embed_model' => Llm::Setting('embed_model', ''), 'api_key' => '', 'has_key' => (string) Llm::Setting('api_key', '') !== '',
	'timeout' => (int) Llm::Setting('timeout', 180), 'daily_limit' => (int) Llm::Setting('daily_limit', 500), 'sentinel' => (bool) Llm::Setting('sentinel', true), 'deadline_minutes' => (int) Llm::Setting('deadline_minutes', 60), 'surge_size' => (int) Llm::Setting('surge_size', 4), 'alert_emails' => (string) Llm::Setting('alert_emails', ''), 'since' => (string) Llm::Setting('since', ''),
];
$fnAgents = static function (): array {
	$aOut = [];
	foreach (Agent::All() as $sCode => $oAgent) {
		$aOut[] = ['code' => $sCode] + Agent::Conf($sCode) + $oAgent::Info() + ['tripped' => AgentRunner::Tripped($sCode),
			'done' => Ui::Count("SELECT AIAction WHERE agent = :a AND status = 'applied' AND created_at > :d", ['a' => $sCode, 'd' => date('Y-m-d H:i:s', time() - 30 * 86400)]),
			'undone' => Ui::Count("SELECT AIAction WHERE agent = :a AND status IN ('reverted', 'rejected') AND created_at > :d", ['a' => $sCode, 'd' => date('Y-m-d H:i:s', time() - 30 * 86400)])];
	}

	return $aOut;
};
Ui::HandleActions([
	'pending' => static fn () => $fnActions("status = 'suggested'", [], 60),
	'activity' => static fn () => $fnActions("status != 'ignored'", [], 100),
	'decide' => static fn (array $a) => AgentRunner::ForUi(AgentRunner::Decide((int) ($a['id'] ?? 0), (string) ($a['decision'] ?? ''))),
	'ask' => static fn (array $a) => AgentRunner::Enabled() ? AgentRunner::Answer((string) ($a['question'] ?? '')) : throw new UserError(Ui::T('Les agents sont arrêtés.', 'Agents are stopped.')),
	'status' => static fn () => Llm::Health() + ['indexed' => Ui::Count('SELECT AIVector'), 'agents' => $fnAgents(), 'settings' => $fnSettings()],
	'save_engine' => $fnAdmin(static function (array $a) use ($fnSettings): array {
		$s = (array) ($a['settings'] ?? []);
		if (!in_array($s['provider'] ?? '', ['ollama', 'openai'], true) || !preg_match('#^https?://[^\s]+$#i', (string) ($s['url'] ?? ''))) {
			throw new UserError(Ui::T('Adresse du moteur invalide, par exemple http://ollama:11434', 'Invalid engine address, for example http://ollama:11434'));
		}
		foreach (['model', 'embed_model'] as $sKey) {
			if (!preg_match('#^[\w.:/-]{1,120}$#', (string) ($s[$sKey] ?? ''))) {
				throw new UserError(Ui::T('Nom de modèle invalide.', 'Invalid model name.'));
			}
		}
		$sKey = (string) ($s['api_key'] ?? '');
		if ($sKey === '' && rtrim((string) $s['url'], '/') === rtrim(Llm::Url(), '/')) {
			$sKey = (string) Llm::Setting('api_key', '');
		}
		$aEmails = preg_split('/[\s,;]+/', (string) ($s['alert_emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
		Config::Save([Llm::MODULE => [
			'provider' => $s['provider'], 'url' => $s['url'], 'model' => $s['model'], 'embed_model' => $s['embed_model'], 'api_key' => $sKey,
			'timeout' => max(10, min(900, (int) $s['timeout'])), 'daily_limit' => max(1, (int) $s['daily_limit']), 'sentinel' => (bool) $s['sentinel'],
			'deadline_minutes' => max(5, min(1440, (int) $s['deadline_minutes'])), 'surge_size' => max(3, (int) $s['surge_size']),
			'alert_emails' => implode(', ', array_filter($aEmails, static fn ($m) => filter_var($m, FILTER_VALIDATE_EMAIL) !== false)),
		]]);

		return $fnSettings();
	}),
	'switch' => $fnAdmin(static function (array $a) use ($fnSettings): array {
		$aNew = ['enabled' => (bool) ($a['enabled'] ?? false)];
		if ($aNew['enabled'] && (string) Llm::Setting('since', '') === '') {
			$aNew['since'] = date('Y-m-d H:i:s'); // les tickets antérieurs ne sont pas repris
		}
		Config::Save([Llm::MODULE => $aNew]);

		return $fnSettings();
	}),
	'save_agent' => $fnAdmin(static function (array $a) use ($fnAgents): array {
		$sCode = (string) ($a['code'] ?? '');
		if (!isset(Agent::All()[$sCode]) || !in_array($a['mode'] ?? '', Agent::MODES, true)) {
			throw new UserError(Ui::T('Agent inconnu.', 'Unknown agent.'));
		}
		Config::Save([Llm::MODULE => ['agents' => [$sCode => ['mode' => $a['mode'], 'threshold' => max(0, min(100, (int) ($a['threshold'] ?? 75)))]] + (array) Llm::Setting('agents', [])]]);

		return $fnAgents();
	}),
]);
Ui::Page(
	Ui::T('Agents IA', 'AI agents'),
	Ui::T('Ils qualifient, affectent, rapprochent et résument les tickets, sur votre serveur. Vous fixez leur autonomie et chaque décision reste lisible.', 'They triage, assign, match and summarize tickets, on your server. You set their autonomy and every decision stays readable.'),
	'<div id="its-app"></div>',
	'itil-ai-agents',
	'assets/ai.js',
	['admin' => $bAdmin]
);

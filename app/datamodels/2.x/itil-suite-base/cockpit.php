<?php

use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
if (UserRights::IsPortalUser()) {
	http_response_code(403);
	die(Ui::T('Page réservée à la console.', 'Console users only.'));
}
Ui::HandleActions(['data' => static function (): array {
	$aClasses = array_values(array_filter(['UserRequest', 'Incident'], MetaModel::IsValidClass(...)));
	$fnCount = static fn (string $sWhere, array $aArgs = []): int => array_sum(array_map(static fn ($c) => Ui::Count("SELECT $c WHERE $sWhere", $aArgs), $aClasses));
	$sOpen = "status NOT IN ('resolved', 'closed')";
	$aDays = [];
	for ($i = 13; $i >= 0; $i--) {
		$sDay = date('Y-m-d', strtotime("-$i days"));
		$aArgs = ['a' => "$sDay 00:00:00", 'b' => "$sDay 23:59:59"];
		$aDays[] = ['day' => $sDay, 'in' => $fnCount('start_date >= :a AND start_date <= :b', $aArgs), 'out' => $fnCount('resolution_date >= :a AND resolution_date <= :b', $aArgs)];
	}
	$aNext = [];
	foreach ($aClasses as $sClass) {
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE $sOpen AND status != 'pending' AND ttr_escalation_deadline > '2000-01-01'"), ['ttr_escalation_deadline' => true]);
		$oSet->SetLimit(8);
		while ($o = $oSet->Fetch()) {
			$aNext[] = ['ref' => $o->GetRawName(), 'title' => $o->Get('title'), 'agent' => $o->Get('agent_name'), 'team' => $o->Get('team_name'), 'minutes' => (int) round((Ui::Timestamp($o->Get('ttr_escalation_deadline')) - time()) / 60), 'url' => Ui::ObjectUrl($sClass, $o->GetKey())];
		}
	}
	usort($aNext, static fn ($a, $b) => $a['minutes'] <=> $b['minutes']);
	$iTracked = $fnCount("$sOpen AND ttr_escalation_deadline > '2000-01-01'");
	$iLate = $fnCount("$sOpen AND ttr_escalation_deadline > '2000-01-01' AND ttr_escalation_deadline < NOW()");
	$aOut = [
		'open' => $fnCount($sOpen), 'unassigned' => $fnCount("$sOpen AND agent_id = 0"), 'mine' => $fnCount("$sOpen AND agent_id = :me", ['me' => UserRights::GetContactId() ?: -1]), 'pending' => $fnCount("status = 'pending'"),
		'tracked' => $iTracked, 'late' => $iLate, 'days' => $aDays, 'next' => array_slice($aNext, 0, 8), 'expiry' => null, 'ai' => null,
	];
	if (class_exists('ItilSuite\Expiry\ExpiryEngine')) {
		$aItems = array_values(array_filter(ItilSuite\Expiry\ExpiryEngine::Upcoming(30, 90)['items'], static fn ($a) => $a['ack'] === null));
		$aOut['expiry'] = ['count' => count($aItems), 'items' => array_slice($aItems, 0, 5), 'url' => Ui::PageUrl('itil-expiry', 'index.php')];
	}
	if (class_exists('ItilSuite\AI\AgentRunner')) {
		$aOut['ai'] = ['on' => ItilSuite\AI\AgentRunner::Enabled(), 'today' => Ui::Count("SELECT AIAction WHERE status = 'applied' AND created_at > :d", ['d' => date('Y-m-d 00:00:00')]), 'pending' => Ui::Count("SELECT AIAction WHERE status = 'suggested'"), 'url' => Ui::PageUrl('itil-ai-agents', 'index.php')];
	}

	return $aOut;
}]);
Ui::Page(
	Ui::T('Pilotage', 'Cockpit'),
	Ui::T('Ce qui demande une décision maintenant.', 'What needs a decision now.'),
	'<div id="its-app" class="ck"></div>',
	'itil-suite-base',
	'assets/cockpit.js',
	['ui' => utils::GetAbsoluteUrlAppRoot().'pages/UI.php']
);

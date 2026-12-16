<?php

use ItilSuite\Db;
use ItilSuite\Monitoring\Monitoring;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
if (UserRights::IsPortalUser() || !UserRights::IsActionAllowed('Incident', UR_ACTION_READ)) {
	http_response_code(403);
	die(Ui::T('Page réservée au support.', 'Support only.'));
}
$bAdmin = UserRights::IsAdministrator();
$fnAdmin = static function () use ($bAdmin): void {
	$bAdmin || throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
};
$fnAlerts = static function (string $sState): array {
	// Droits de la personne respectés : un technicien limité à une organisation ne voit que ses équipements
	$oSet = Db::Set('SELECT MonitoringAlert WHERE state = :s', ['s' => $sState], ['last_seen' => false], 300);
	$aOut = [];
	$aOrgs = Db::AllowedOrgs();
	$aSources = Monitoring::Store()->All();
	while ($o = $oSet->Fetch()) {
		// Sans équipement reconnu, c'est l'organisation de la source qui dit à qui l'alerte appartient
		if ($aOrgs !== null && (int) $o->Get('ci_id') === 0 && !in_array((int) ($aSources[$o->Get('source_id')]['org_id'] ?? -1), $aOrgs, true)) {
			continue;
		}
		$a = ['id' => (int) $o->GetKey(), 'ci' => null, 'ticket' => null];
		foreach (['source_name', 'title', 'host', 'ip', 'severity', 'state', 'handling', 'occurrences', 'first_seen', 'last_seen', 'ended_at', 'message', 'link'] as $sAtt) {
			$a[$sAtt] = $o->Get($sAtt);
		}
		$a['handling_label'] = Ui::EnumLabel($o, 'handling');
		$a['severity_label'] = Ui::EnumLabel($o, 'severity');
		if ((int) $o->Get('ci_id') > 0) {
			$oCi = MetaModel::GetObject('FunctionalCI', $o->Get('ci_id'), false);
			if ($oCi === null) {
				continue;
			}
			$a['ci'] = ['name' => $oCi->GetRawName(), 'url' => Ui::ObjectUrl(get_class($oCi), $oCi->GetKey())];
		}
		if ((int) $o->Get('ticket_id') > 0 && ($oTicket = MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false)) !== null) {
			$a['ticket'] = ['ref' => $oTicket->Get('ref'), 'url' => Ui::ObjectUrl(get_class($oTicket), $oTicket->GetKey())];
		}
		$aOut[] = $a;
	}

	return $aOut;
};
Ui::HandleActions([
	'alerts' => static fn (array $a) => $fnAlerts(($a['state'] ?? '') === 'resolved' ? 'resolved' : 'open'),
	'sources' => static function () use ($fnAdmin): array {
		$fnAdmin();

		return Monitoring::Store()->ForUi();
	},
	'save' => static function (array $a) use ($fnAdmin): array {
		$fnAdmin();

		return Monitoring::SaveSource((array) ($a['source'] ?? [])) + ['sources' => Monitoring::Store()->ForUi()];
	},
	'delete' => static function (array $a) use ($fnAdmin): array {
		$fnAdmin();
		Monitoring::Store()->Delete((string) ($a['id'] ?? ''));

		return Monitoring::Store()->ForUi();
	},
]);
Ui::Page(
	Ui::T('Supervision', 'Monitoring'),
	Ui::T('Les alertes de vos outils ouvrent un incident sur le bon équipement et le ferment au retour à la normale.', 'Alerts from your tools open an incident on the right equipment and close it when things are back to normal.'),
	'<div id="its-app"></div>',
	'itil-monitoring',
	'assets/monitoring.js',
	['alerts' => $fnAlerts('open'), 'admin' => $bAdmin, 'sources' => $bAdmin ? Monitoring::Store()->ForUi() : [], 'orgs' => Db::Options("SELECT Organization WHERE status = 'active'"), 'teams' => Db::Options("SELECT Team WHERE status = 'active'"), 'receive' => Ui::PageUrl('itil-monitoring', 'receive.php')]
);

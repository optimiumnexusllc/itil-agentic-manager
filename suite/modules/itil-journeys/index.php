<?php

use ItilSuite\Automation\Automation;
use ItilSuite\Db;
use ItilSuite\Journeys\Journeys;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLoginEx(); // les ressources humaines utilisent souvent le portail
if (!Journeys::MayUse()) {
	http_response_code(403);
	die(Ui::T('Page réservée aux personnes chargées des arrivées et des départs.', 'Page reserved for people in charge of joiners and leavers.'));
}
$bAdmin = UserRights::IsAdministrator();
$fnSettings = static function (): array {
	$s = Journeys::Settings();
	$s['saved'] = $s['arrival'] !== [];

	return $s['saved'] ? $s : Journeys::Example() + $s;
};
Ui::HandleActions([
	'all' => static fn () => Journeys::All(),
	'start' => static function (array $a): array {
		Journeys::Start((array) ($a['journey'] ?? []));

		return Journeys::All();
	},
	'cancel' => static function (array $a): array {
		Journeys::Cancel((int) ($a['id'] ?? 0));

		return Journeys::All();
	},
	'people' => static function (array $a): array {
		$oSearch = DBObjectSearch::FromOQL("SELECT Person WHERE status = 'active'");
		$oSearch->AllowAllData();
		$oSearch->AddCondition('friendlyname', mb_substr(trim((string) ($a['text'] ?? '')), 0, 80), 'Contains');
		$oSet = new DBObjectSet($oSearch, ['friendlyname' => true]);
		$oSet->SetLimit(200);
		$aOut = [];
		$aOrgs = Journeys::Orgs();
		while ($o = $oSet->Fetch()) {
			if ($aOrgs !== null && !in_array((int) $o->Get('org_id'), $aOrgs, true)) {
				continue;
			}
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'detail' => trim($o->Get('org_name').' '.$o->Get('email'))];
		}

		return array_slice($aOut, 0, 8);
	},
	'save_settings' => static function (array $a) use ($bAdmin, $fnSettings): array {
		$bAdmin || throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
		Journeys::SaveSettings((array) ($a['settings'] ?? []));

		return $fnSettings();
	},
]);
$s = $fnSettings();
$aBoot = ['journeys' => Journeys::All(), 'needs' => array_values(array_unique(array_filter(array_column($s['arrival'], 'need')))), 'orgs' => (object) array_filter(Db::Options("SELECT Organization WHERE status = 'active'"), static fn ($i) => Journeys::Orgs() === null || in_array((int) $i, Journeys::Orgs(), true), ARRAY_FILTER_USE_KEY), 'locations' => (object) Db::Options('SELECT Location'), 'admin' => $bAdmin, 'saved' => $s['saved'], 'settings' => $bAdmin ? $s : null, 'url' => Ui::PageUrl('itil-journeys', 'index.php')];
if ($bAdmin) {
	$aBoot += ['teams' => (object) Db::Options("SELECT Team WHERE status = 'active'"), 'actions' => (object) array_map(static fn ($a) => $a['label'], array_filter(Automation::Store()->All(), Journeys::Fits(...)))];
}
if (UserRights::IsPortalUser()) {
	Ui::Standalone(Ui::T('Arrivées et départs', 'Joiners and leavers'), 'itil-journeys', 'assets/journeys.js', $aBoot, [utils::GetAbsoluteUrlModulePage('itop-portal', 'index.php', ['portal_id' => 'itop-portal']) => Ui::T('Mes demandes', 'My requests')]);
	exit;
}
Ui::Page(Ui::T('Arrivées et départs', 'Joiners and leavers'), Ui::T('Un formulaire, et chaque équipe reçoit sa part du travail à la bonne date.', 'One form, and each team gets its share of the work on the right date.'), '<div id="its-app"></div>', 'itil-journeys', 'assets/journeys.js', $aBoot);

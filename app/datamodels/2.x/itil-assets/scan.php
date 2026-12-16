<?php

/** Fiche mobile d'un matériel : ouverte par l'étiquette, ou par l'appareil photo de la page */

use ItilSuite\Assets\Assets;
use ItilSuite\Db;
use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
Assets::RequireStaff();
$fnLocations = static function (int $iOrg): array {
	$aOut = [];
	$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT Location WHERE org_id = :o'), ['name' => true], ['o' => $iOrg]);
	$oSet->SetLimit(500);
	while ($o = $oSet->Fetch()) {
		$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName()];
	}

	return $aOut;
};
$fnShow = static function (int $i) use ($fnLocations): array {
	$a = Assets::Describe(Assets::Ci($i));

	return $a + ['locations' => $fnLocations($a['org_id']), 'campaigns' => array_values(array_filter(Assets::Campaigns(), static fn ($c) => $c['ended_at'] === null)), 'request' => class_exists('ItilSuite\Request\Catalog') ? Ui::PageUrl('itil-request', 'index.php') : null];
};
Ui::HandleActions([
	'show' => static fn (array $a) => $fnShow((int) ($a['ci'] ?? 0)),
	'search' => static fn (array $a) => Assets::Search((string) ($a['text'] ?? ''), 15),
	'seen' => static function (array $a) use ($fnShow): array {
		Assets::Scan((int) ($a['ci'] ?? 0), (int) ($a['campaign'] ?? 0), (int) ($a['location'] ?? 0));

		return $fnShow((int) $a['ci']);
	},
	'place' => static function (array $a) use ($fnShow): array {
		$o = Assets::Ci((int) ($a['ci'] ?? 0));
		CMDBObject::SetTrackInfo(UserRights::GetUserFriendlyName());
		$o->Set('location_id', (int) ($a['location'] ?? 0));
		$o->DBWrite();

		return $fnShow((int) $a['ci']);
	},
	'give_back' => static function (array $a) use ($fnShow): array {
		Assets::GiveBack((int) ($a['id'] ?? 0));

		return $fnShow((int) ($a['ci'] ?? 0));
	},
]);
Ui::Standalone(Ui::T('Matériel', 'Equipment'), 'itil-assets', 'assets/scan.js', ['ci' => (int) ($_GET['ci'] ?? 0), 'url' => Ui::PageUrl('itil-assets', 'scan.php')], [Ui::PageUrl('itil-assets', 'index.php') => Ui::T('Console', 'Console')]);

<?php

use ItilSuite\Assets\Assets;
use ItilSuite\Db;
use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
Assets::RequireStaff();
$fnOptions = static function (string $sOql): array {
	$aOut = [];
	$oSet = new DBObjectSet(DBObjectSearch::FromOQL($sOql), ['friendlyname' => true]);
	$oSet->SetLimit(1000);
	while ($o = $oSet->Fetch()) {
		$aOut[$o->GetKey()] = $o->GetRawName();
	}

	return $aOut;
};
$aOrgs = $fnOptions("SELECT Organization WHERE status = 'active'");
$fnLoans = static function (): array {
	$aOut = [];
	foreach ([...Db::Set('SELECT AssetLoan WHERE ISNULL(returned_at)', [], ['due_date' => true], 5000)->ToArray(), ...Db::Set("SELECT AssetLoan WHERE returned_at > '1990-01-01'", [], ['returned_at' => false], 50)->ToArray()] as $o) {
		// Seul le matériel que la personne a le droit de voir
		if (MetaModel::GetObject('PhysicalDevice', $o->Get('ci_id'), false) !== null) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'ci' => $o->Get('ci_id_friendlyname'), 'url' => Ui::ObjectUrl('PhysicalDevice', $o->Get('ci_id')), 'person' => $o->Get('person_id_friendlyname'), 'start' => $o->Get('start_date'), 'due' => $o->Get('due_date'), 'returned' => $o->Get('returned_at') ?: null, 'note' => $o->Get('note')];
		}
	}

	return $aOut;
};
$fnStock = static function () use ($aOrgs): array {
	return array_values(array_filter(array_map(static fn ($a) => $a + ['ticket' => (int) $a['ticket_id'] > 0 ? Ui::ObjectUrl('Ticket', $a['ticket_id']) : null], Db::Rows('SELECT StockItem', ['name', 'org_id', 'location_id', 'location_id_friendlyname', 'quantity', 'minimum', 'unit', 'ticket_id'], ['name' => true], 2000)), static fn ($a) => isset($aOrgs[$a['org_id']])));
};
Ui::HandleActions([
	'search' => static fn (array $a) => Assets::Search((string) ($a['text'] ?? ''), 200),
	'labels' => static fn (array $a) => Assets::Labels((array) ($a['ids'] ?? [])),
	'people' => static function (array $a): array {
		$oSearch = DBObjectSearch::FromOQL("SELECT Person WHERE status = 'active'");
		$oSearch->AddCondition('friendlyname', mb_substr(trim((string) ($a['text'] ?? '')), 0, 80), 'Contains');
		$oSet = new DBObjectSet($oSearch, ['friendlyname' => true]);
		$oSet->SetLimit(10);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'detail' => $o->Get('org_name')];
		}

		return $aOut;
	},
	'loans' => $fnLoans,
	'lend' => static function (array $a) use ($fnLoans): array {
		Assets::Lend((int) ($a['ci'] ?? 0), (int) ($a['person'] ?? 0), (string) ($a['due'] ?? ''), (string) ($a['note'] ?? ''));

		return $fnLoans();
	},
	'give_back' => static function (array $a) use ($fnLoans): array {
		Assets::GiveBack((int) ($a['id'] ?? 0));

		return $fnLoans();
	},
	'stock' => $fnStock,
	'save_item' => static function (array $a) use ($fnStock): array {
		Assets::SaveItem((array) ($a['item'] ?? []));

		return $fnStock();
	},
	'move' => static function (array $a) use ($fnStock): array {
		Assets::Move((int) ($a['id'] ?? 0), (int) ($a['delta'] ?? 0), (string) ($a['reason'] ?? ''));

		return $fnStock();
	},
	'moves' => static fn (array $a) => Assets::Item((int) ($a['id'] ?? 0)) === null ? [] : Db::Rows('SELECT StockMove WHERE item_id = :i', ['delta', 'moved_at', 'who', 'reason'], ['id' => false], 200, ['i' => (int) ($a['id'] ?? 0)]),
	'campaigns' => static fn () => Assets::Campaigns(),
	'start' => static function (array $a): array {
		Assets::StartCampaign((array) ($a['campaign'] ?? []));

		return Assets::Campaigns();
	},
	'detail' => static fn (array $a) => Assets::CampaignDetail((int) ($a['id'] ?? 0)),
	'end' => static function (array $a): array {
		Assets::EndCampaign((int) ($a['id'] ?? 0), (bool) ($a['apply'] ?? false));

		return Assets::Campaigns();
	},
]);
Ui::Page(
	Ui::T('Matériel', 'Equipment'),
	Ui::T('Étiqueter, prêter, approvisionner, et vérifier sur place que tout est bien là.', 'Label, lend, restock, and check on site that everything is there.'),
	'<div id="its-app"></div>',
	'itil-assets',
	'assets/assets.js',
	['orgs' => (object) $aOrgs, 'locations' => (object) $fnOptions('SELECT Location'), 'scan' => Ui::PageUrl('itil-assets', 'scan.php'), 'brand' => ItilBrand::Name()]
);

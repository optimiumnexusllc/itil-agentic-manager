<?php

use ItilSuite\Db;
use ItilSuite\Inventory\Inventory;
use ItilSuite\Inventory\Licences;
use ItilSuite\Inventory\Vulnerabilities;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
Ui::RequireAdmin();
$fnSettings = static function (): array {
	$a = Inventory::Settings();
	$a['has_nvd_key'] = $a['nvd_key'] !== '';
	$a['nvd_key'] = '';

	return $a;
};
$fnFlaws = static function (string $sState): array {
	$aOut = [];
	foreach (Db::Set('SELECT FlawExposure WHERE state = :s', ['s' => $sState], [], 20000)->ToArray() as $o) {
		$iFlaw = (int) $o->Get('flaw_id');
		$sKey = $iFlaw.'-'.$o->Get('title_id');
		if (!isset($aOut[$sKey])) {
			$f = MetaModel::GetObject('SoftwareFlaw', $iFlaw);
			$aOut[$sKey] = ['flaw' => $iFlaw, 'title' => (int) $o->Get('title_id'), 'reference' => $f->Get('reference'), 'summary' => $f->Get('summary'), 'severity' => $f->Get('severity'), 'score' => $f->Get('score'), 'exploited' => $f->Get('exploited') === 'yes', 'link' => $f->Get('link'), 'software' => $o->Get('title_id_friendlyname'), 'fixed_in' => $o->Get('fixed_in'), 'reason' => $o->Get('reason'), 'machines' => [], 'count' => 0, 'tickets' => []];
		}
		$aOut[$sKey]['count']++;
		count($aOut[$sKey]['machines']) < 60 && $aOut[$sKey]['machines'][] = $o->Get('agent_id_friendlyname').' ('.$o->Get('installed').')';
		(int) $o->Get('ticket_id') > 0 && $aOut[$sKey]['tickets'][$o->Get('ticket_id')] = ['ref' => MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false)?->Get('ref'), 'url' => Ui::ObjectUrl('Ticket', $o->Get('ticket_id'))];
	}
	$aOut = array_map(static fn ($a) => ['tickets' => array_values($a['tickets'])] + $a, array_values($aOut));
	usort($aOut, static fn ($a, $b) => [$b['exploited'], Vulnerabilities::LEVELS[$b['severity']], (float) $b['score'], $b['count']] <=> [$a['exploited'], Vulnerabilities::LEVELS[$a['severity']], (float) $a['score'], $a['count']]);

	return array_slice($aOut, 0, 600);
};
$fnState = static function () use ($fnSettings): array {
	$aCounts = [];
	foreach (array_keys(Vulnerabilities::LEVELS) as $sLevel) {
		$aCounts[$sLevel] = count(array_unique(Db::Set("SELECT FlawExposure AS e JOIN SoftwareFlaw AS f ON e.flaw_id = f.id WHERE e.state = 'open' AND f.severity = :l", ['l' => $sLevel])->GetColumnAsArray('flaw_id', false)));
	}

	return ['settings' => $fnSettings(), 'keys' => Inventory::Keys()->ForUi(), 'counts' => $aCounts, 'machines' => Ui::Count('SELECT InventoryAgent'), 'silent' => Ui::Count('SELECT InventoryAgent WHERE last_seen < :d', ['d' => date('Y-m-d H:i:s', time() - 14 * 86400)]), 'titles' => Ui::Count('SELECT SoftwareTitle WHERE machines > 0'), 'last' => json_decode((string) @file_get_contents(ItilBrand::Dir().'/flaws.json'), true)];
};
Ui::HandleActions([
	'state' => $fnState,
	'agents' => static fn () => array_map(static fn ($a) => $a + ['url' => (int) $a['ci_id'] > 0 ? Ui::ObjectUrl('FunctionalCI', $a['ci_id']) : null, 'software' => Ui::Count('SELECT InstalledSoftware WHERE agent_id = :a', ['a' => $a['id']]), 'flaws' => Ui::Count("SELECT FlawExposure WHERE agent_id = :a AND state = 'open'", ['a' => $a['id']])], Db::Rows('SELECT InventoryAgent', ['name', 'platform', 'os', 'version', 'user', 'last_seen', 'ci_id', 'ci_id_friendlyname', 'org_id_friendlyname'], ['last_seen' => false], 2000)),
	'agent_software' => static fn (array $a) => Db::Rows('SELECT InstalledSoftware WHERE agent_id = :a', ['title_id_friendlyname', 'version', 'first_seen'], ['title_id_friendlyname' => true], 8000, ['a' => (int) ($a['id'] ?? 0)]),
	'forget' => static function (array $a): bool {
		$o = MetaModel::GetObject('InventoryAgent', (int) ($a['id'] ?? 0), false) ?? throw new UserError(Ui::T('Machine introuvable.', 'Machine not found.'));
		$o->DBDelete();
		foreach (Db::Set('SELECT SoftwareTitle WHERE machines > 0')->ToArray() as $t) {
			$i = count(array_unique(Db::Set('SELECT InstalledSoftware WHERE title_id = :t', ['t' => $t->GetKey()])->GetColumnAsArray('agent_id', false)));
			if ($i !== (int) $t->Get('machines')) {
				$t->Set('machines', $i);
				$t->DBWrite();
			}
		}

		return true;
	},
	'titles' => static function (array $a): array {
		$oSearch = DBObjectSearch::FromOQL('SELECT SoftwareTitle WHERE machines > 0');
		trim((string) ($a['text'] ?? '')) !== '' && $oSearch->AddCondition('name', mb_substr(trim((string) $a['text']), 0, 80), 'Contains');
		$oSet = new DBObjectSet($oSearch, ['machines' => false, 'name' => true]);
		$oSet->SetLimit(400);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->Get('name'), 'publisher' => $o->Get('publisher'), 'ecosystem' => $o->Get('ecosystem'), 'cpe' => $o->Get('cpe'), 'machines' => (int) $o->Get('machines')];
		}

		return $aOut;
	},
	'title' => static fn (array $a) => Db::Rows('SELECT InstalledSoftware WHERE title_id = :t', ['agent_id_friendlyname', 'version', 'first_seen'], ['version' => true], 2000, ['t' => (int) ($a['id'] ?? 0)]),
	'cpe' => static function (array $a): bool {
		$sCpe = strtolower(trim((string) ($a['cpe'] ?? '')));
		$sCpe === '' || preg_match('/^[a-z0-9_.\-\\\\+]+:[a-z0-9_.\-\\\\+]+$/', $sCpe) || throw new UserError(Ui::T('Forme attendue : éditeur:produit, par exemple mozilla:firefox.', 'Expected form: vendor:product, for example mozilla:firefox.'));
		$o = MetaModel::GetObject('SoftwareTitle', (int) ($a['id'] ?? 0));
		$o->Set('cpe', $sCpe);
		$o->DBWrite();

		return true;
	},
	'flaws' => static fn (array $a) => $fnFlaws(in_array($a['state'] ?? '', ['open', 'accepted', 'fixed'], true) ? $a['state'] : 'open'),
	'flaw_state' => static function (array $a): bool {
		$bAccept = ($a['state'] ?? '') === 'accepted';
		$sReason = mb_substr(trim((string) ($a['reason'] ?? '')), 0, 250);
		!$bAccept || mb_strlen($sReason) >= 5 || throw new UserError(Ui::T('Indiquez pourquoi ce risque est accepté.', 'Say why this risk is accepted.'));
		CMDBObject::SetTrackInfo(UserRights::GetUserFriendlyName());
		foreach (Db::Set('SELECT FlawExposure WHERE flaw_id = :f AND title_id = :t AND state = :s', ['f' => (int) ($a['flaw'] ?? 0), 't' => (int) ($a['title'] ?? 0), 's' => $bAccept ? 'open' : 'accepted'])->ToArray() as $o) {
			$o->Set('state', $bAccept ? 'accepted' : 'open');
			$o->Set('reason', $bAccept ? $sReason.' ('.UserRights::GetUserFriendlyName().')' : '');
			$o->DBWrite();
		}

		return true;
	},
	'check_now' => static function () use ($fnState): array {
		Inventory::Settings()['flaws'] || throw new UserError(Ui::T('Activez d\'abord la recherche de failles dans les réglages.', 'First enable flaw search in the settings.'));
		set_time_limit(300);
		Vulnerabilities::Run(time() + 100);

		return $fnState();
	},
	'licences' => static fn () => Licences::Report(),
	'save_licence' => static function (array $a): array {
		Licences::Save((array) ($a['licence'] ?? []));

		return Licences::Report();
	},
	'delete_licence' => static function (array $a): array {
		MetaModel::GetObject('LicencePool', (int) ($a['id'] ?? 0))->DBDelete();

		return Licences::Report();
	},
	'save_settings' => static function (array $a) use ($fnState): array {
		Inventory::SaveSettings((array) ($a['settings'] ?? []));

		return $fnState();
	},
	'create_key' => static fn (array $a) => Inventory::CreateKey((string) ($a['label'] ?? ''), (int) ($a['org'] ?? 0)) + ['keys' => Inventory::Keys()->ForUi()],
	'delete_key' => static function (array $a) use ($fnState): array {
		Inventory::Keys()->Delete((string) ($a['id'] ?? ''));

		return $fnState();
	},
]);
Ui::Page(
	Ui::T('Parc logiciel', 'Software estate'),
	Ui::T('Ce qui est installé sur chaque machine, ce qui est vulnérable, et ce que vous payez sans l\'utiliser.', 'What is installed on each machine, what is vulnerable, and what you pay for without using.'),
	'<div id="its-app"></div>',
	'itil-inventory',
	'assets/inventory.js',
	['state' => $fnState(), 'orgs' => Db::Options("SELECT Organization WHERE status = 'active'"), 'teams' => Db::Options("SELECT Team WHERE status = 'active'"), 'report' => Ui::PageUrl('itil-inventory', 'report.php'), 'script' => Ui::PageUrl('itil-inventory', 'agent.php')]
);

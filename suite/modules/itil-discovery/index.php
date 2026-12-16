<?php

use ItilSuite\Discovery\Classifier;
use ItilSuite\Discovery\DiscoveryProcess;
use ItilSuite\Discovery\Net;
use ItilSuite\Discovery\Planner;
use ItilSuite\Discovery\Reconciler;
use ItilSuite\Discovery\Settings;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
Ui::RequireAdmin();
$fnRows = static function (string $sOql, array $aFields, array $aOrder, int $iLimit, array $aArgs = []): array {
	$oSet = new DBObjectSet(DBObjectSearch::FromOQL($sOql), $aOrder, $aArgs);
	$oSet->SetLimit($iLimit);
	$aOut = [];
	while ($o = $oSet->Fetch()) {
		$a = ['id' => (int) $o->GetKey()];
		foreach ($aFields as $sAtt) {
			$a[$sAtt] = $o->Get($sAtt);
		}
		$aOut[] = $a;
	}

	return $aOut;
};
$fnCategories = static function (): array {
	$a = [];
	foreach (Classifier::CLASSES as $sCategory => $sClass) {
		MetaModel::IsValidClass($sClass) && $a[$sCategory] = MetaModel::GetName($sClass);
	}

	return $a;
};
$fnState = static function () use ($fnRows): array {
	$aCounts = [];
	foreach (array_keys(Classifier::CLASSES) as $sCategory) {
		$i = Ui::Count("SELECT DiscoveredAsset WHERE status = 'integrated' AND category = :c", ['c' => $sCategory]);
		$i > 0 && $aCounts[$sCategory] = $i;
	}

	return [
		'settings' => Settings::All(), 'credentials' => Settings::CredentialsForUi(),
		'collectors' => array_map(static fn ($a) => $a + ['online' => $a['last_seen'] !== '' && $a['last_seen'] !== null && time() - strtotime((string) $a['last_seen']) < 300], $fnRows("SELECT DiscoveryCollector WHERE host != 'itil-inventory'", ['name', 'org_id', 'org_id_friendlyname', 'status', 'last_seen', 'version', 'host', 'networks'], ['name' => true], 100)),
		'subnets' => array_map(static fn ($a) => $a + ['url' => (int) $a['subnet_id'] > 0 ? Ui::ObjectUrl('Subnet', $a['subnet_id']) : null, 'size' => max(0, 2 ** (32 - Net::Prefix($a['cidr'])) - 2)], $fnRows('SELECT DiscoverySubnet', ['cidr', 'name', 'vlan_tag', 'state', 'reason', 'source', 'gateway', 'hosts', 'last_scan', 'subnet_id', 'collector_id_friendlyname'], ['vlan_tag' => true, 'cidr' => true], 1000)),
		'counts' => $aCounts, 'review' => Ui::Count("SELECT DiscoveredAsset WHERE status = 'review'"), 'missing' => Ui::Count("SELECT DiscoveredAsset WHERE status = 'missing'"), 'vlans' => Ui::Count('SELECT VLAN'),
		'running' => $fnRows("SELECT DiscoveryRun WHERE status IN ('planned', 'running')", ['type', 'cidr', 'status'], ['planned_at' => true], 50),
	];
};
Ui::HandleActions([
	'state' => $fnState,
	'save_settings' => static function (array $a) use ($fnState): array {
		Settings::Save((array) ($a['settings'] ?? []));

		return $fnState();
	},
	'save_credential' => static function (array $a) use ($fnState): array {
		Settings::SaveCredential((array) ($a['credential'] ?? []));

		return $fnState();
	},
	'delete_credential' => static function (array $a) use ($fnState): array {
		Settings::DeleteCredential((string) ($a['id'] ?? ''));

		return $fnState();
	},
	'create_collector' => static fn (array $a) => Settings::CreateCollector((string) ($a['name'] ?? ''), (int) ($a['org'] ?? 0)),
	'run' => static fn () => Planner::Now(),
	'subnet_state' => static function (array $a) use ($fnState): array {
		$o = MetaModel::GetObject('DiscoverySubnet', (int) ($a['id'] ?? 0), false) ?? throw new UserError(Ui::T('Sous-réseau introuvable.', 'Subnet not found.'));
		in_array($a['state'] ?? '', ['approved', 'ignored', 'pending'], true) || throw new UserError(Ui::T('État invalide.', 'Invalid state.'));
		if ($a['state'] === 'approved' && Net::Prefix($o->Get('cidr')) < 20) {
			throw new UserError(Ui::T('Plage trop grande pour un balayage : ajoutez à la main les sous-réseaux /20 ou plus petits qu\'elle contient.', 'Range too large to scan: add by hand the /20 or smaller subnets it contains.'));
		}
		$o->Set('state', $a['state']);
		$o->Set('reason', '');
		$o->DBWrite();
		$oCollector = MetaModel::GetObject('DiscoveryCollector', $o->Get('collector_id'));
		$a['state'] === 'approved' && Reconciler::PublishSubnet($o, (int) $oCollector->Get('org_id'));

		return $fnState();
	},
	'add_subnet' => static function (array $a) use ($fnState): array {
		$sCidr = Net::Normalize((string) ($a['cidr'] ?? '')) ?? throw new UserError(Ui::T('Plage attendue : 192.168.10.0/24.', 'Expected range: 192.168.10.0/24.'));
		Net::Prefix($sCidr) >= 20 && Net::Prefix($sCidr) <= 30 || throw new UserError(Ui::T('Choisissez une plage entre /20 et /30.', 'Choose a range between /20 and /30.'));
		$oCollector = MetaModel::GetObject('DiscoveryCollector', (int) ($a['collector'] ?? 0), false) ?? throw new UserError(Ui::T('Choisissez un collecteur.', 'Choose a collector.'));
		if (Ui::Count('SELECT DiscoverySubnet WHERE cidr = :c AND collector_id = :k', ['c' => $sCidr, 'k' => $oCollector->GetKey()]) > 0) {
			throw new UserError(Ui::T('Ce sous-réseau est déjà suivi.', 'This subnet is already tracked.'));
		}
		$o = MetaModel::NewObject('DiscoverySubnet', ['cidr' => $sCidr, 'collector_id' => $oCollector->GetKey(), 'name' => mb_substr(trim((string) ($a['name'] ?? '')), 0, 200), 'vlan_tag' => max(0, min(4094, (int) ($a['vlan'] ?? 0))), 'state' => 'approved', 'source' => UserRights::GetUserFriendlyName(), 'first_seen' => date('Y-m-d H:i:s')]);
		$o->DBInsert();
		Reconciler::PublishSubnet($o, (int) $oCollector->Get('org_id'));

		return $fnState();
	},
	'assets' => static function (array $a) use ($fnRows): array {
		$sStatus = in_array($a['status'] ?? '', ['integrated', 'review', 'ignored', 'missing'], true) ? $a['status'] : 'review';

		return array_map(static function (array $r): array {
			$r['url'] = (int) $r['ci_id'] > 0 ? Ui::ObjectUrl('FunctionalCI', $r['ci_id']) : null;
			$r['key_changed'] = !empty(json_decode((string) $r['data'], true)['hostkey_changed']);
			unset($r['data']);
			$r['evidence'] = array_values(array_filter(explode("\n", (string) $r['evidence'])));

			return $r;
		}, $fnRows('SELECT DiscoveredAsset WHERE status = :s', ['name', 'ip', 'mac', 'mac_vendor', 'serial', 'system', 'model', 'category', 'chosen', 'confidence', 'evidence', 'reason', 'ci_id', 'ci_id_friendlyname', 'network_id_friendlyname', 'last_seen', 'data'], ['last_seen' => false], 1000, ['s' => $sStatus]));
	},
	'resolve' => static function (array $a): bool {
		foreach (array_slice((array) ($a['ids'] ?? []), 0, 200) as $iId) {
			Reconciler::Resolve((int) $iId, (string) ($a['decision'] ?? ''), $a);
		}

		return true;
	},
	'find_ci' => static function (array $a): array {
		$oSearch = new DBObjectSearch('FunctionalCI');
		$oSearch->AddCondition('friendlyname', mb_substr(trim((string) ($a['text'] ?? '')), 0, 80), 'Contains');
		$oSet = new DBObjectSet($oSearch, ['friendlyname' => true]);
		$oSet->SetLimit(12);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'detail' => MetaModel::GetName(get_class($o))];
		}

		return $aOut;
	},
	'runs' => static fn () => $fnRows('SELECT DiscoveryRun', ['type', 'cidr', 'status', 'started_at', 'ended_at', 'found', 'created', 'updated', 'error', 'collector_id_friendlyname'], ['id' => false], 80),
	'map' => static function (): array {
		$aNodes = [];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT NetworkDevice AS n JOIN DiscoveredAsset AS a ON a.ci_id = n.id'));
		$oSet->SetLimit(150);
		while ($o = $oSet->Fetch()) {
			$aNodes[(int) $o->GetKey()] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'type' => $o->Get('networkdevicetype_name'), 'ip' => $o->Get('managementip'), 'url' => Ui::ObjectUrl('NetworkDevice', $o->GetKey()), 'devices' => 0];
		}
		$aLinks = [];
		$aLeaves = [];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT lnkConnectableCIToNetworkDevice'));
		while ($o = $oSet->Fetch()) {
			$a = (int) $o->Get('networkdevice_id');
			$b = (int) $o->Get('connectableci_id');
			if (isset($aNodes[$a], $aNodes[$b])) {
				// iTop enregistre le lien des deux côtés : un seul trait
				$aLinks[min($a, $b).'-'.max($a, $b)] ??= [$a, $b, (string) $o->Get('network_port'), (string) $o->Get('device_port')];
			} elseif (isset($aNodes[$a])) {
				$aNodes[$a]['devices']++;
				$aLeaves[] = ['id' => $b, 'on' => $a, 'port' => (string) $o->Get('network_port')];
			}
		}

		// Au-delà d'une quarantaine d'actifs, la carte ne montre que les équipements réseau
		$aLeaves = count($aLeaves) > 40 ? [] : $aLeaves;
		foreach ($aLeaves as $i => $a) {
			$o = MetaModel::GetObject('FunctionalCI', $a['id']);
			$aLeaves[$i] += ['name' => $o->GetRawName(), 'category' => (string) array_search(get_class($o), Classifier::CLASSES, true), 'url' => Ui::ObjectUrl(get_class($o), $a['id'])];
		}

		return ['nodes' => array_values($aNodes), 'links' => array_values($aLinks), 'leaves' => $aLeaves];
	},
	'directory' => static fn () => DiscoveryProcess::Directory(),
]);
$aOrgs = [];
$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE status = 'active'"), ['name' => true]);
while ($o = $oSet->Fetch()) {
	$aOrgs[$o->GetKey()] = $o->GetRawName();
}
Ui::Page(
	Ui::T('Découverte du réseau', 'Network discovery'),
	Ui::T('Sous-réseaux, VLAN et équipements sont trouvés, classés et tenus à jour dans la CMDB.', 'Subnets, VLANs and equipment are found, sorted and kept up to date in the CMDB.'),
	'<div id="its-app"></div>',
	'itil-discovery',
	'assets/discovery.js',
	['state' => $fnState(), 'categories' => $fnCategories(), 'orgs' => $aOrgs, 'collector_url' => Ui::PageUrl('itil-discovery', 'collector.php'), 'has_directory' => class_exists('ItilSuite\Directory\DirectoryStore')]
);

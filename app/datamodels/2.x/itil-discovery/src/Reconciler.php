<?php

namespace ItilSuite\Discovery;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use ItilBrand;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/**
 * Rapproche ce qui est vu de ce qui est connu, puis crée ou complète la CMDB.
 * Une valeur saisie par une personne n'est jamais remplacée : seules les valeurs vides ou posées par la découverte sont mises à jour.
 */
class Reconciler
{
	private array $aArp;
	public int $iCreated = 0;
	public int $iUpdated = 0;

	public function __construct(private readonly DBObject $oCollector)
	{
		$this->aArp = self::Topology($oCollector)['arp'] ?? [];
	}

	/** @return DBObject|null premier objet, sans restriction de droits */
	private static function One(string $sOql, array $aArgs = []): ?DBObject
	{
		$oSearch = DBObjectSearch::FromOQL($sOql);
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, ['id' => true], $aArgs);
		$oSet->SetLimit(1);

		return $oSet->Fetch();
	}

	/** @return DBObject|null l'objet s'il est seul à répondre */
	private static function Only(string $sOql, array $aArgs): ?DBObject
	{
		$oSearch = DBObjectSearch::FromOQL($sOql);
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, [], $aArgs);

		return $oSet->Count() === 1 ? $oSet->Fetch() : null;
	}

	// --- Réseaux ------------------------------------------------------------------------------------------------

	/** Enregistre un réseau trouvé et, s'il est validé, le reporte dans la CMDB */
	public function Subnet(array $n): ?DBObject
	{
		$sCidr = Net::Normalize((string) ($n['cidr'] ?? ''));
		if ($sCidr === null || Net::Prefix($sCidr) > 30) {
			return null;
		}
		$s = Settings::All();
		$o = self::One('SELECT DiscoverySubnet WHERE cidr = :c AND collector_id = :k', ['c' => $sCidr, 'k' => $this->oCollector->GetKey()]);
		if ($o === null) {
			$o = MetaModel::NewObject('DiscoverySubnet', ['cidr' => $sCidr, 'collector_id' => $this->oCollector->GetKey(), 'first_seen' => date('Y-m-d H:i:s')]);
			[$sState, $sReason] = match (true) {
				array_filter($s['exclude'], static fn ($x) => Net::Prefix($x) <= Net::Prefix($sCidr) && Net::Contains($x, explode('/', $sCidr)[0])) !== [] => ['ignored', Ui::T('plage exclue', 'excluded range')],
				!Net::IsPrivate($sCidr) => ['pending', Ui::T('adresses publiques : à valider vous-même', 'public addresses: validate yourself')],
				Net::Prefix($sCidr) < $s['max_prefix'] => ['pending', Ui::T('plage étendue : à valider ou à découper', 'large range: validate or split it')],
				!$s['auto_approve'] => ['pending', ''],
				default => ['approved', ''],
			};
			$o->Set('state', $sState);
			$o->Set('reason', $sReason);
			$this->iCreated++;
		}
		foreach (['vlan' => 'vlan_tag', 'gateway' => 'gateway', 'name' => 'name', 'source' => 'source'] as $sFrom => $sTo) {
			$value = $sFrom === 'vlan' ? max(0, min(4094, (int) ($n[$sFrom] ?? 0))) : mb_substr(trim((string) ($n[$sFrom] ?? '')), 0, 200);
			if (!empty($value) && empty($o->Get($sTo))) {
				$o->Set($sTo, $value);
			}
		}
		$o->DBWrite();
		$o->Get('state') === 'approved' && self::PublishSubnet($o, (int) $this->oCollector->Get('org_id'));

		return $o;
	}

	public static function PublishSubnet(DBObject $o, int $iOrg): void
	{
		[$sIp, $sPrefix] = explode('/', $o->Get('cidr'));
		$oSubnet = (int) $o->Get('subnet_id') > 0 ? MetaModel::GetObject('Subnet', $o->Get('subnet_id'), false, true) : null;
		$oSubnet ??= self::One('SELECT Subnet WHERE ip = :ip AND ip_mask = :m AND org_id = :o', ['ip' => $sIp, 'm' => long2ip(Net::Mask((int) $sPrefix)), 'o' => $iOrg]);
		if ($oSubnet === null) {
			$oSubnet = MetaModel::NewObject('Subnet', ['ip' => $sIp, 'ip_mask' => long2ip(Net::Mask((int) $sPrefix)), 'org_id' => $iOrg, 'subnet_name' => $o->Get('name') ?: $o->Get('cidr'), 'description' => Ui::T('Trouvé par la découverte', 'Found by discovery').($o->Get('source') !== '' ? ' : '.$o->Get('source') : '')]);
			$oSubnet->DBInsert();
		}
		if ((int) $o->Get('subnet_id') !== (int) $oSubnet->GetKey()) {
			$o->Set('subnet_id', $oSubnet->GetKey());
			$o->DBWrite();
		}
		if ((int) $o->Get('vlan_tag') > 0) {
			$oVlan = self::Vlan((int) $o->Get('vlan_tag'), '', $iOrg);
			if (self::One('SELECT lnkSubnetToVLAN WHERE subnet_id = :s AND vlan_id = :v', ['s' => $oSubnet->GetKey(), 'v' => $oVlan->GetKey()]) === null) {
				MetaModel::NewObject('lnkSubnetToVLAN', ['subnet_id' => $oSubnet->GetKey(), 'vlan_id' => $oVlan->GetKey()])->DBInsert();
			}
		}
	}

	public static function Vlan(int $iTag, string $sName, int $iOrg): DBObject
	{
		$o = self::One('SELECT VLAN WHERE vlan_tag = :t AND org_id = :o', ['t' => (string) $iTag, 'o' => $iOrg]);
		if ($o === null) {
			$o = MetaModel::NewObject('VLAN', ['vlan_tag' => (string) $iTag, 'org_id' => $iOrg, 'description' => $sName]);
			$o->DBInsert();
		} elseif ($sName !== '' && trim((string) $o->Get('description')) === '') {
			$o->Set('description', $sName);
			$o->DBWrite();
		}

		return $o;
	}

	// --- Topologie : tables ARP et de commutation, gardées entre deux explorations ----------------------------------

	private static function TopologyFile(DBObject $oCollector): string
	{
		return ItilBrand::Dir().'/discovery-'.$oCollector->GetKey().'.json';
	}

	public static function Topology(DBObject $oCollector): array
	{
		return (array) json_decode((string) @file_get_contents(self::TopologyFile($oCollector)), true);
	}

	public function SaveTopology(array $aDevices): void
	{
		$aArp = [];
		$aSwitches = [];
		foreach ($aDevices as $d) {
			foreach ((array) ($d['arp'] ?? []) as [$sIp, $sMac]) {
				$aArp[(string) $sIp] = (string) $sMac;
			}
			if (!empty($d['fdb']) || !empty($d['neighbors'])) {
				$aSwitches[(string) $d['ip']] = ['name' => (string) ($d['system']['name'] ?? ''), 'fdb' => array_slice((array) $d['fdb'], 0, 20000), 'neighbors' => (array) $d['neighbors']];
			}
		}
		is_dir(ItilBrand::Dir()) || mkdir(ItilBrand::Dir(), 0750, true);
		file_put_contents(self::TopologyFile($this->oCollector), json_encode(['at' => date('Y-m-d H:i:s'), 'arp' => $aArp, 'switches' => $aSwitches], JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
		$this->aArp = $aArp;
	}

	// --- Machines -----------------------------------------------------------------------------------------------

	public function Host(array $h, ?DBObject $oNetwork): ?DBObject
	{
		if (filter_var($h['ip'] ?? '', FILTER_VALIDATE_IP) === false) {
			return null;
		}
		if (empty($h['mac']) && isset($this->aArp[$h['ip']])) {
			$h['mac'] = $this->aArp[$h['ip']];
		}
		$f = Classifier::Facts($h);
		$oAsset = $this->FindAsset($f);
		$bNew = $oAsset === null;
		$oAsset ??= MetaModel::NewObject('DiscoveredAsset', ['collector_id' => $this->oCollector->GetKey(), 'first_seen' => date('Y-m-d H:i:s'), 'status' => 'review']);
		$aOld = (array) json_decode((string) $oAsset->Get('data'), true);
		$bKeyChanged = $f['hostkey_changed'];
		// Une machine muette aujourd'hui garde ce qu'on savait d'elle hier
		if (!$bNew && $f['confidence'] < (int) $oAsset->Get('confidence') && ($aOld['category'] ?? '') !== '' && !isset($h['snmp']) && !isset($h['ssh'])) {
			$f = array_merge($aOld, array_filter(['ip' => $f['ip'], 'mac' => $f['mac'], 'name' => $aOld['name'] ?: $f['name']]));
		}
		// Un routeur a une adresse par réseau : on garde celle déjà retenue tant qu'elle est encore à lui
		$sKnown = (string) $oAsset->Get('ip');
		if ($sKnown !== '' && $sKnown !== $f['ip'] && in_array($sKnown, array_map(static fn ($s) => explode('/', $s)[0], array_merge(...array_column($f['interfaces'], 'ips'))), true)) {
			$f['ip'] = $sKnown;
		} elseif ($oNetwork !== null) {
			$oAsset->Set('network_id', $oNetwork->GetKey());
		}
		$sName = $f['name'] !== '' ? $f['name'] : trim(self::CleanVendor($f['vendor'] ?: $f['mac_vendor']).' '.$f['ip']);
		foreach (['name' => $sName, 'ip' => $f['ip'], 'mac' => $f['mac'], 'mac_vendor' => $f['mac_vendor'], 'serial' => $f['serial'], 'system' => trim($f['os'].' '.$f['os_version']), 'model' => trim($f['vendor'].' '.$f['model'])] as $sAtt => $sValue) {
			$sValue !== '' && $oAsset->Set($sAtt, mb_substr($sValue, 0, 250));
		}
		$oAsset->Set('category', $f['category']);
		$oAsset->Set('confidence', $f['confidence']);
		$oAsset->Set('evidence', implode("\n", $f['evidence']));
		$oAsset->Set('data', json_encode($f, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
		$oAsset->Set('last_seen', date('Y-m-d H:i:s'));
		if (!empty($aOld['hostkey'])) {
			// La première clé vue fait foi jusqu'à ce qu'une personne accepte la nouvelle
			$f['hostkey'] = $aOld['hostkey'];
			$f['hostkey_changed'] = $bKeyChanged;
			$oAsset->Set('data', json_encode($f, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
		}
		if ($oAsset->Get('status') === 'missing') {
			$this->Revive($oAsset);
			$oAsset->Set('status', (int) $oAsset->Get('ci_id') > 0 ? 'integrated' : 'review');
		}
		$oAsset->DBWrite();
		if ($oAsset->Get('status') !== 'ignored') {
			$this->Decide($oAsset, $f);
		}

		return $oAsset;
	}

	/** Du plus sûr au moins sûr : série, adresse matérielle, nom, puis adresse IP d'une machine sans autre identité */
	private function FindAsset(array $f): ?DBObject
	{
		$k = ['k' => $this->oCollector->GetKey()];
		if ($f['serial'] !== '' && ($o = self::One('SELECT DiscoveredAsset WHERE serial = :s AND collector_id = :k', $k + ['s' => $f['serial']])) !== null) {
			// Un numéro de série se recopie : s'il arrive avec une autre carte réseau et un autre nom, c'est une autre machine
			$aKnown = (array) (json_decode((string) $o->Get('data'), true)['macs'] ?? []);
			if ($aKnown === [] || $f['macs'] === [] || array_intersect($aKnown, $f['macs']) !== [] || strcasecmp((string) $o->Get('name'), $f['name']) === 0) {
				return $o;
			}
		}
		if ($f['macs'] !== [] && ($o = self::One("SELECT DiscoveredAsset WHERE mac IN ('".implode("','", array_filter($f['macs'], static fn ($s) => preg_match('/^[0-9a-f:]{17}$/', $s)) ?: ['-'])."') AND collector_id = :k", $k)) !== null) {
			return $o->Get('serial') === '' || $f['serial'] === '' ? $o : null;
		}
		if ($f['name'] !== '' && ($o = self::Only('SELECT DiscoveredAsset WHERE name = :n AND collector_id = :k', $k + ['n' => $f['name']])) !== null && ($o->Get('mac') === '' || $f['mac'] === '' || $f['mac'] === $o->Get('mac'))) {
			return $o;
		}
		$o = self::One('SELECT DiscoveredAsset WHERE ip = :i AND collector_id = :k', $k + ['i' => $f['ip']]);

		return $o !== null && ($o->Get('mac') === '' || $f['mac'] === '') && ($f['name'] === '' || str_contains((string) $o->Get('name'), $f['ip']) || strcasecmp($o->Get('name'), $f['name']) === 0) ? $o : null;
	}

	private function Decide(DBObject $oAsset, array $f): void
	{
		$s = Settings::All();
		$sChosen = (string) $oAsset->Get('chosen');
		$oCi = (int) $oAsset->Get('ci_id') > 0 ? MetaModel::GetObject('FunctionalCI', $oAsset->Get('ci_id'), false, true) : null;
		if ($oCi === null) {
			[$oCi, $sProblem] = $this->FindCi($f);
			if ($oCi !== null && $sProblem === '') {
				$sProblem = $this->Doubt($oCi, $oAsset, $f);
			}
			if ($sProblem !== '') {
				$this->Review($oAsset, $sProblem);

				return;
			}
		}
		if ($oCi === null) {
			$sCategory = $sChosen !== '' ? $sChosen : $f['category'];
			$sProblem = match (true) {
				$sChosen !== '' => '',
				$f['ephemeral'] => Ui::T('adresse matérielle aléatoire, sans nom : sans doute un téléphone de passage', 'random hardware address, no name: probably a passing phone'),
				$sCategory === '' => Ui::T('catégorie inconnue', 'unknown category'),
				$f['confidence'] < $s['threshold'] => Ui::T('confiance insuffisante', 'confidence too low'),
				!$s['auto_integrate'] => Ui::T('intégration manuelle', 'manual integration'),
				default => '',
			};
			if ($sProblem !== '') {
				$this->Review($oAsset, $sProblem);

				return;
			}
			$oCi = $this->CreateCi(Classifier::CLASSES[$sCategory], $oAsset, $f);
			// Relié tout de suite : une erreur plus loin ne doit pas faire créer un second élément au passage suivant
			$oAsset->Set('ci_id', $oCi->GetKey());
			$oAsset->DBWrite();
			$this->iCreated++;
		}
		$this->Complete($oAsset, $oCi, $f);
	}

	private function Review(DBObject $oAsset, string $sReason): void
	{
		if ($oAsset->Get('status') !== 'integrated') {
			$oAsset->Set('status', 'review');
			$oAsset->Set('reason', mb_substr($sReason, 0, 250));
			$oAsset->DBWrite();
		}
	}

	/** Ce qui empêche de croire qu'un élément de la CMDB est bien cette machine */
	private function Doubt(DBObject $oCi, DBObject $oAsset, array $f): string
	{
		if (self::One('SELECT DiscoveredAsset WHERE ci_id = :c AND id != :i AND collector_id = :k', ['c' => $oCi->GetKey(), 'i' => max(0, (int) $oAsset->GetKey()), 'k' => $this->oCollector->GetKey()]) !== null) {
			return Ui::T('un autre actif découvert correspond déjà à cet élément', 'another discovered asset already matches this item');
		}
		if ($oCi instanceof \ConnectableCI && $f['macs'] !== [] && strcasecmp((string) $oCi->Get('name'), $f['name']) !== 0) {
			$oSearch = DBObjectSearch::FromOQL('SELECT PhysicalInterface WHERE connectableci_id = :c');
			$oSearch->AllowAllData();
			$aKnown = array_filter(array_map(static fn ($s) => strtolower(str_replace('-', ':', (string) $s)), (new DBObjectSet($oSearch, [], ['c' => $oCi->GetKey()]))->GetColumnAsArray('macaddress', false)));
			if ($aKnown !== [] && array_intersect($aKnown, $f['macs']) === []) {
				return Ui::T('même numéro de série que « '.$oCi->GetRawName().' », mais ni le nom ni la carte réseau ne correspondent', 'same serial number as "'.$oCi->GetRawName().'", but neither the name nor the network card match');
			}
		}

		return '';
	}

	/** Une machine revenue retrouve l'état que la découverte lui avait ôté */
	private function Revive(DBObject $oAsset): void
	{
		$aApplied = (array) json_decode((string) $oAsset->Get('applied'), true);
		if (empty($aApplied['@obsolete'])) {
			return;
		}
		$oCi = MetaModel::GetObject('FunctionalCI', $oAsset->Get('ci_id'), false, true);
		if ($oCi !== null && $oCi->Get('status') === 'obsolete') {
			$oCi->Set('status', 'production');
			$oCi->DBWrite();
		}
		unset($aApplied['@obsolete']);
		$oAsset->Set('applied', json_encode($aApplied, JSON_UNESCAPED_UNICODE));
	}

	/** @return array{0: ?DBObject, 1: string} élément déjà présent dans la CMDB, ou motif de doute */
	private function FindCi(array $f): array
	{
		$iOrg = (int) $this->oCollector->Get('org_id');
		if ($f['serial'] !== '' && ($o = self::One('SELECT PhysicalDevice WHERE serialnumber = :s AND org_id = :o', ['s' => $f['serial'], 'o' => $iOrg])) !== null) {
			return [$o, ''];
		}
		foreach ($f['macs'] as $sMac) {
			foreach (['PhysicalInterface' => 'connectableci_id', 'LogicalInterface' => 'virtualmachine_id'] as $sClass => $sKey) {
				// La CMDB peut contenir des adresses saisies à la main, en majuscules ou avec des tirets
				if (MetaModel::IsValidClass($sClass) && ($o = self::One("SELECT $sClass WHERE macaddress IN (:a, :b, :c)", ['a' => $sMac, 'b' => strtoupper($sMac), 'c' => strtoupper(str_replace(':', '-', $sMac))])) !== null) {
					$oCi = MetaModel::GetObject('FunctionalCI', $o->Get($sKey), false, true);
					if ($oCi !== null && (int) $oCi->Get('org_id') === $iOrg && ($f['serial'] === '' || !MetaModel::IsValidAttCode(get_class($oCi), 'serialnumber') || $oCi->Get('serialnumber') === '')) {
						return [$oCi, ''];
					}
				}
			}
		}
		if ($f['name'] !== '') {
			$aFound = [];
			foreach (array_filter(['ConnectableCI', 'VirtualDevice', 'Peripheral', 'TelephonyCI'], MetaModel::IsValidClass(...)) as $sClass) {
				$oSearch = DBObjectSearch::FromOQL("SELECT $sClass WHERE (name = :n OR name = :f) AND org_id = :o AND status != 'obsolete'");
				$oSearch->AllowAllData();
				$aFound += (new DBObjectSet($oSearch, [], ['n' => $f['name'], 'f' => $f['fqdn'] ?: $f['name'], 'o' => $iOrg]))->ToArray();
			}
			if (count($aFound) > 1) {
				return [null, Ui::T('plusieurs éléments de la CMDB portent ce nom', 'several CMDB items have this name')];
			}
			$oCi = reset($aFound) ?: null;
			if ($oCi !== null) {
				$sKnown = MetaModel::IsValidAttCode(get_class($oCi), 'serialnumber') ? (string) $oCi->Get('serialnumber') : '';
				if ($sKnown !== '' && $f['serial'] !== '' && strcasecmp($sKnown, $f['serial']) !== 0) {
					return [null, Ui::T("même nom qu'un élément dont le numéro de série diffère ($sKnown)", "same name as an item with another serial number ($sKnown)")];
				}

				return [$oCi, ''];
			}
		}

		return [null, ''];
	}

	/** Typologie (marque, modèle, système…), créée au besoin */
	private static function Typology(string $sClass, string $sName, array $aKeys = []): int
	{
		$sName = mb_substr(trim($sName), 0, 200);
		$sWhere = implode('', array_map(static fn ($k) => " AND $k = :$k", array_keys($aKeys)));
		$o = self::One("SELECT $sClass WHERE name = :n$sWhere", ['n' => $sName] + $aKeys);
		if ($o === null && $sClass === 'Model' && self::One('SELECT Model WHERE name = :n AND brand_id = :b', ['n' => $sName, 'b' => $aKeys['brand_id']]) !== null) {
			// iTop n'admet qu'un modèle de ce nom par marque : « Virtual Machine » existe comme poste et comme serveur
			return self::Typology($sClass, mb_substr($sName, 0, 150).' ('.MetaModel::GetName($aKeys['type']).')', $aKeys);
		}

		return (int) ($o !== null ? $o->GetKey() : MetaModel::NewObject($sClass, ['name' => $sName] + $aKeys)->DBInsert());
	}

	private function CreateCi(string $sClass, DBObject $oAsset, array $f): DBObject
	{
		$iOrg = (int) $this->oCollector->Get('org_id');
		$o = MetaModel::NewObject($sClass, ['name' => $oAsset->Get('name'), 'org_id' => $iOrg]);
		MetaModel::IsValidAttCode($sClass, 'status') && $o->Set('status', 'production');
		if ($sClass === 'NetworkDevice') {
			$o->Set('networkdevicetype_id', self::Typology('NetworkDeviceType', $f['network_type']));
		}
		if ($sClass === 'VirtualMachine') {
			$o->Set('virtualhost_id', $this->HostOf($f, $iOrg));
		}
		$o->DBInsert();

		return $o;
	}

	/** Hyperviseur qui a annoncé cette machine, sinon un hôte d'attente */
	private function HostOf(array $f, int $iOrg): int
	{
		if ($f['name'] !== '') {
			$oSearch = DBObjectSearch::FromOQL("SELECT DiscoveredAsset WHERE category = 'hypervisor' AND ci_id != 0 AND collector_id = :k");
			$oSearch->AllowAllData();
			$oSet = new DBObjectSet($oSearch, [], ['k' => $this->oCollector->GetKey()]);
			while ($oHost = $oSet->Fetch()) {
				$a = (array) json_decode((string) $oHost->Get('data'), true);
				if (in_array(strtolower($f['name']), array_map(static fn ($v) => strtolower(explode('.', (string) $v['name'])[0]), $a['vms'] ?? []), true) && MetaModel::GetObject('VirtualHost', $oHost->Get('ci_id'), false, true) !== null) {
					return (int) $oHost->Get('ci_id');
				}
			}
		}
		$sName = Ui::T('Hôtes de virtualisation à identifier', 'Virtualization hosts to identify');
		$o = self::One('SELECT Farm WHERE name = :n AND org_id = :o', ['n' => $sName, 'o' => $iOrg]) ?? MetaModel::NewObject('Farm', ['name' => $sName, 'org_id' => $iOrg]);
		$o->IsNew() && $o->DBInsert();

		return (int) $o->GetKey();
	}

	/** Complète l'élément et le relie à l'actif découvert */
	private function Complete(DBObject $oAsset, DBObject $oCi, array $f): void
	{
		$sClass = get_class($oCi);
		$aWanted = ['serialnumber' => $f['serial'], 'managementip' => $f['ip'], 'cpu' => mb_substr($f['cpu'], 0, 250), 'ram' => $f['ram_mb'] > 0 ? $f['ram_mb'].' '.Ui::T('Mo', 'MB') : '', 'type' => $sClass === 'PC' ? $f['type'] : ''];
		if (MetaModel::IsValidAttCode($sClass, 'brand_id') && $f['vendor'] !== '') {
			$aWanted['brand_id'] = self::Typology('Brand', self::CleanVendor($f['vendor']));
			$aTypes = MetaModel::GetAllowedValues_att('Model', 'type') ?? [];
			if ($f['model'] !== '' && isset($aTypes[$sClass])) {
				$aWanted['model_id'] = self::Typology('Model', $f['model'], ['brand_id' => $aWanted['brand_id'], 'type' => $sClass]);
			}
		}
		if (MetaModel::IsValidAttCode($sClass, 'osfamily_id') && $f['os'] !== '') {
			$aWanted['osfamily_id'] = self::Typology('OSFamily', $f['os']);
			$f['os_version'] !== '' && $aWanted['osversion_id'] = self::Typology('OSVersion', $f['os'].' '.$f['os_version'], ['osfamily_id' => $aWanted['osfamily_id']]);
		}
		if ($sClass === 'VirtualMachine' && ($iHost = $this->HostOf($f, (int) $oCi->Get('org_id'))) > 0 && get_class(MetaModel::GetObject('VirtualHost', $iHost, true, true)) === 'Hypervisor') {
			$aWanted['virtualhost_id'] = $iHost;
		}
		$aApplied = (array) json_decode((string) $oAsset->Get('applied'), true);
		if ($sClass === 'VirtualMachine' && !isset($aApplied['virtualhost_id'])) {
			$aApplied['virtualhost_id'] = (string) $oCi->Get('virtualhost_id');
		}
		$bChanged = false;
		foreach ($aWanted as $sAtt => $value) {
			if ((string) $value === '' || !MetaModel::IsValidAttCode($sClass, $sAtt)) {
				continue;
			}
			// Un modèle n'a de sens qu'avec sa marque, une version qu'avec son système : si la personne en a choisi un autre, on s'abstient
			$sParent = ['model_id' => 'brand_id', 'osversion_id' => 'osfamily_id'][$sAtt] ?? '';
			if ($sParent !== '' && (string) $oCi->Get($sParent) !== (string) $aWanted[$sParent]) {
				continue;
			}
			$sNow = (string) $oCi->Get($sAtt);
			if ($sNow !== (string) $value && ($sNow === '0' || self::MayWrite($sNow, $aApplied[$sAtt] ?? null))) {
				$oCi->Set($sAtt, $value);
				$aApplied[$sAtt] = (string) $value;
				$bChanged = true;
			}
		}
		if ($bChanged) {
			$oCi->DBWrite();
			$this->iUpdated++;
		}
		$aApplied['@if'] = $this->Interfaces($oCi, $f, (array) ($aApplied['@if'] ?? []));
		$sClass === 'Hypervisor' && $this->Virtualization($oCi, $f);
		foreach ($f['vlans'] as $v) {
			self::Vlan((int) $v['tag'], mb_substr((string) $v['name'], 0, 200), (int) $this->oCollector->Get('org_id'));
		}
		$oAsset->Set('ci_id', $oCi->GetKey());
		$oAsset->Set('status', 'integrated');
		$oAsset->Set('reason', '');
		$oAsset->Set('applied', json_encode($aApplied, JSON_UNESCAPED_UNICODE));
		$oAsset->DBWrite();
	}

	/** Un hyperviseur, c'est aussi un serveur physique et les machines qu'il héberge, éteintes comprises */
	private function Virtualization(DBObject $oHost, array $f): void
	{
		$iOrg = (int) $oHost->Get('org_id');
		if ((int) $oHost->Get('server_id') === 0 && $f['serial'] !== '') {
			$oServer = self::One('SELECT Server WHERE serialnumber = :s AND org_id = :o', ['s' => $f['serial'], 'o' => $iOrg]);
			if ($oServer === null) {
				$iBrand = $f['vendor'] !== '' ? self::Typology('Brand', self::CleanVendor($f['vendor'])) : 0;
				$oServer = MetaModel::NewObject('Server', ['name' => $oHost->Get('name'), 'org_id' => $iOrg, 'status' => 'production', 'serialnumber' => $f['serial'], 'managementip' => $f['ip'], 'brand_id' => $iBrand, 'model_id' => $iBrand > 0 && $f['model'] !== '' ? self::Typology('Model', $f['model'], ['brand_id' => $iBrand, 'type' => 'Server']) : 0]);
				$oServer->DBInsert();
				$this->iCreated++;
			}
			$oHost->Set('server_id', $oServer->GetKey());
			$oHost->DBWrite();
		}
		foreach ($f['vms'] as $v) {
			$sName = mb_substr(explode('.', trim((string) ($v['name'] ?? '')))[0], 0, 120);
			if ($sName !== '' && self::One('SELECT VirtualMachine WHERE name = :n AND org_id = :o', ['n' => $sName, 'o' => $iOrg]) === null) {
				$iRam = (int) ($v['ram_mb'] ?? 0);
				MetaModel::NewObject('VirtualMachine', ['name' => $sName, 'org_id' => $iOrg, 'virtualhost_id' => $oHost->GetKey(), 'status' => empty($v['on']) ? 'stock' : 'production', 'cpu' => (int) ($v['cpu'] ?? 0) > 0 ? (string) $v['cpu'] : '', 'ram' => $iRam > 0 ? $iRam.' '.Ui::T('Mo', 'MB') : ''])->DBInsert();
				$this->iCreated++;
			}
		}
	}

	private static function CleanVendor(string $s): string
	{
		$s = preg_replace(['/\(.*?\)/', '/\s+(network|technology|technologies|electronics|industries|incorporated|systems?|computer)\b.*$/i'], '', $s);
		$s = trim(preg_replace('/,?\s*\b(inc|corp|corporation|ltd|limited|co|gmbh|company|llc)\b\.?.*$/i', '', $s));

		return ['Hewlett-Packard' => 'HP', 'HP Inc' => 'HP', 'Dell Computer' => 'Dell', 'LENOVO' => 'Lenovo'][$s] ?? (strlen($s) > 4 && strtoupper($s) === $s ? ucwords(strtolower($s)) : $s);
	}

	/** Seules une valeur vide, ou posée par la découverte et inchangée depuis, peuvent être remplacées */
	private static function MayWrite(string $sNow, ?string $sLast): bool
	{
		return $sNow === '' || ($sLast !== null && $sNow === $sLast);
	}

	/** @return array valeurs posées, par interface */
	private function Interfaces(DBObject $oCi, array $f, array $aApplied): array
	{
		[$sClass, $sKey] = match (true) {
			$oCi instanceof \ConnectableCI => ['PhysicalInterface', 'connectableci_id'],
			class_exists('VirtualMachine') && $oCi instanceof \VirtualMachine => ['LogicalInterface', 'virtualmachine_id'],
			default => ['', ''],
		};
		if ($sClass === '') {
			return $aApplied;
		}
		$aInterfaces = array_filter($f['interfaces'], static fn ($i) => ($i['mac'] !== '' || $i['ips'] !== []) && in_array($i['type'], [6, 53, 71, 117, 135, 136, 161, 0], true) && !preg_match('/^(lo\d*|null|docker|veth|br-)/i', $i['name']));
		if ($aInterfaces === [] && $f['mac'] !== '') {
			$aInterfaces = [['name' => 'eth0', 'mac' => $f['mac'], 'ips' => [$f['ip']], 'mbps' => 0, 'vlan' => 0, 'comment' => Ui::T('relevé sur le réseau', 'seen on the network'), 'type' => 6]];
		}
		$oSearch = DBObjectSearch::FromOQL("SELECT $sClass WHERE $sKey = :c");
		$oSearch->AllowAllData();
		$aByName = [];
		$aByMac = [];
		foreach ((new DBObjectSet($oSearch, [], ['c' => $oCi->GetKey()]))->ToArray() as $o) {
			$aByName[strtolower($o->Get('name'))] = $o;
			$o->Get('macaddress') !== '' && $aByMac[strtolower(str_replace('-', ':', $o->Get('macaddress')))] ??= $o;
		}
		foreach ($aInterfaces as $i) {
			// Les interfaces d'un commutateur partagent souvent une même adresse : le nom passe d'abord
			$o = $aByName[strtolower($i['name'])] ?? (count($aInterfaces) === 1 ? $aByMac[$i['mac']] ?? null : null) ?? MetaModel::NewObject($sClass, ['name' => mb_substr($i['name'], 0, 200), $sKey => $oCi->GetKey()]);
			[$sIp, $sMask] = array_pad(explode('/', (string) ($i['ips'][0] ?? ''), 2), 2, '');
			$sMask = ctype_digit($sMask) ? long2ip(Net::Mask((int) $sMask)) : $sMask;
			foreach (['macaddress' => $i['mac'], 'ipaddress' => $sIp, 'ipmask' => $sMask, 'speed' => $i['mbps'] > 0 ? (string) $i['mbps'] : '', 'comment' => $i['comment']] as $sAtt => $sValue) {
				$sNow = (string) $o->Get($sAtt);
				if ($sValue !== '' && $sNow !== $sValue && self::MayWrite($sNow, $aApplied[$i['name']][$sAtt] ?? null)) {
					$o->Set($sAtt, $sValue);
					$aApplied[$i['name']][$sAtt] = $sValue;
				}
			}
			($o->IsNew() || $o->IsModified()) && $o->DBWrite();
			if ($i['vlan'] > 1 && $sClass === 'PhysicalInterface') {
				$oVlan = self::Vlan($i['vlan'], '', (int) $this->oCollector->Get('org_id'));
				if (self::One('SELECT lnkPhysicalInterfaceToVLAN WHERE physicalinterface_id = :p AND vlan_id = :v', ['p' => $o->GetKey(), 'v' => $oVlan->GetKey()]) === null) {
					MetaModel::NewObject('lnkPhysicalInterfaceToVLAN', ['physicalinterface_id' => $o->GetKey(), 'vlan_id' => $oVlan->GetKey()])->DBInsert();
				}
			}
		}

		return $aApplied;
	}

	/** Relie chaque machine à son port de commutateur : seuls les ports qui ne voient qu'une machine physique sont concluants */
	public function Links(): int
	{
		$aTopology = self::Topology($this->oCollector);
		$i = 0;
		foreach ($aTopology['switches'] ?? [] as $sIp => $aSwitch) {
			$oSwitch = $this->CiByIp((string) $sIp, $aSwitch['name']);
			if (!$oSwitch instanceof \NetworkDevice) {
				continue;
			}
			$aUplinks = [];
			foreach ($aSwitch['neighbors'] as $n) {
				$aUplinks[(string) $n['port']] = true;
				$oPeer = $this->CiByIp((string) $n['ip'], explode('.', (string) $n['name'])[0], (string) $n['mac']);
				$oPeer instanceof \ConnectableCI && $oPeer->GetKey() !== $oSwitch->GetKey() && $i += self::Link($oSwitch, $oPeer, (string) $n['port'], (string) $n['remote_port'], $oPeer instanceof \NetworkDevice ? 'uplink' : 'downlink');
			}
			$aPorts = [];
			foreach ($aSwitch['fdb'] as [$sMac, $sPort]) {
				$aPorts[(string) $sPort][$sMac] = true;
			}
			foreach ($aPorts as $sPort => $aMacs) {
				if (isset($aUplinks[$sPort]) || count($aMacs) > 60) {
					continue;
				}
				// Un hyperviseur partage son port avec ses machines virtuelles : elles ne comptent pas
				$aPeers = array_map(fn ($sMac) => $this->CiByIp('', '', (string) $sMac), array_keys($aMacs));
				$aPeers = array_values(array_filter($aPeers, static fn ($o) => !$o instanceof \VirtualDevice || $o instanceof \Hypervisor));
				if (count($aPeers) === 1) {
					$oPeer = $aPeers[0] instanceof \Hypervisor ? MetaModel::GetObject('Server', $aPeers[0]->Get('server_id'), false, true) : $aPeers[0];
					$oPeer instanceof \ConnectableCI && $oPeer->GetKey() !== $oSwitch->GetKey() && $i += self::Link($oSwitch, $oPeer, (string) $sPort, '', 'downlink');
				}
			}
		}

		return $i;
	}

	private function CiByIp(string $sIp, string $sName, string $sMac = ''): ?DBObject
	{
		foreach (array_filter(['mac' => $sMac, 'ip' => $sIp, 'name' => $sName]) as $sAtt => $sValue) {
			$o = self::One("SELECT DiscoveredAsset WHERE $sAtt = :v AND ci_id != 0 AND collector_id = :k", ['v' => $sValue, 'k' => $this->oCollector->GetKey()]);
			if ($o !== null) {
				return MetaModel::GetObject('FunctionalCI', $o->Get('ci_id'), false, true);
			}
		}

		return null;
	}

	private static function Link(DBObject $oSwitch, DBObject $oPeer, string $sPort, string $sRemote, string $sType): int
	{
		$o = self::One('SELECT lnkConnectableCIToNetworkDevice WHERE networkdevice_id = :n AND connectableci_id = :c', ['n' => $oSwitch->GetKey(), 'c' => $oPeer->GetKey()]);
		// Deux commutateurs se voient l'un l'autre : un seul lien suffit
		if ($o === null && $oPeer instanceof \NetworkDevice && self::One('SELECT lnkConnectableCIToNetworkDevice WHERE networkdevice_id = :n AND connectableci_id = :c', ['n' => $oPeer->GetKey(), 'c' => $oSwitch->GetKey()]) !== null) {
			return 0;
		}
		$oAsset = self::One('SELECT DiscoveredAsset WHERE ci_id = :c', ['c' => $oPeer->GetKey()]);
		$aApplied = $oAsset === null ? [] : (array) json_decode((string) $oAsset->Get('applied'), true);
		$sMark = '@link'.$oSwitch->GetKey();
		if ($o !== null && ($o->Get('network_port') === $sPort || !self::MayWrite((string) $o->Get('network_port'), $aApplied[$sMark] ?? null))) {
			return 0;
		}
		$o ??= MetaModel::NewObject('lnkConnectableCIToNetworkDevice', ['networkdevice_id' => $oSwitch->GetKey(), 'connectableci_id' => $oPeer->GetKey(), 'connection_type' => $sType]);
		$o->Set('network_port', $sPort);
		$sRemote !== '' && $o->Get('device_port') === '' && $o->Set('device_port', $sRemote);
		$o->DBWrite();
		if ($oAsset !== null) {
			$aApplied[$sMark] = $sPort;
			$oAsset->Set('applied', json_encode($aApplied, JSON_UNESCAPED_UNICODE));
			$oAsset->DBWrite();
		}

		return 1;
	}

	// --- Décisions d'une personne ---------------------------------------------------------------------------------

	public static function Resolve(int $iAsset, string $sDecision, array $aIn): void
	{
		$oAsset = MetaModel::GetObject('DiscoveredAsset', $iAsset, false) ?? throw new UserError(Ui::T('Actif introuvable.', 'Asset not found.'));
		$oSelf = new self(MetaModel::GetObject('DiscoveryCollector', $oAsset->Get('collector_id'), true, true));
		$f = (array) json_decode((string) $oAsset->Get('data'), true);
		switch ($sDecision) {
			case 'ignore':
				$oAsset->Set('status', 'ignored');
				$oAsset->DBWrite();
				break;
			case 'restore':
				$oAsset->Set('status', 'review');
				$oAsset->DBWrite();
				$oSelf->Decide($oAsset, $f);
				break;
			case 'integrate':
				$sCategory = (string) ($aIn['category'] ?? '');
				isset(Classifier::CLASSES[$sCategory]) && MetaModel::IsValidClass(Classifier::CLASSES[$sCategory]) || throw new UserError(Ui::T('Choisissez une catégorie.', 'Choose a category.'));
				$oAsset->Set('chosen', $sCategory);
				trim((string) ($aIn['name'] ?? '')) !== '' && $oAsset->Set('name', mb_substr(trim((string) $aIn['name']), 0, 120));
				$oAsset->DBWrite();
				$oSelf->Complete($oAsset, $oSelf->CreateCi(Classifier::CLASSES[$sCategory], $oAsset, $f), $f);
				$oSelf->Links();
				break;
			case 'trust':
				// Serveur réinstallé : la prochaine clé vue fera foi
				$f['hostkey'] = '';
				$f['hostkey_changed'] = false;
				$oAsset->Set('data', json_encode($f, JSON_UNESCAPED_UNICODE));
				$oAsset->DBWrite();
				break;
			case 'merge':
				$oCi = MetaModel::GetObject('FunctionalCI', (int) ($aIn['ci'] ?? 0), false) ?? throw new UserError(Ui::T('Élément introuvable.', 'Item not found.'));
				$oSelf->Complete($oAsset, $oCi, $f);
				break;
			default:
				throw new UserError(Ui::T('Décision inconnue.', 'Unknown decision.'));
		}
	}
}

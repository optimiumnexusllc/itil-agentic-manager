<?php

namespace ItilSuite\Inventory;

use DBObject;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\Discovery\Reconciler;
use ItilSuite\Endpoint;
use ItilSuite\ListStore;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Réception des relevés : la machine entre dans la CMDB par le même chemin que la découverte, ses logiciels dans le parc */
class Inventory
{
	public const MODULE = 'itil-inventory';
	/** Distributions dont les correctifs sont publiés par paquet source : identifiant => nom dans la base OSV */
	private const ECOSYSTEMS = ['ubuntu' => 'Ubuntu', 'debian' => 'Debian', 'rocky' => 'Rocky Linux', 'almalinux' => 'AlmaLinux', 'alpine' => 'Alpine'];
	private const MAX_SOFTWARE = 8000;

	public static function Keys(): ListStore
	{
		return new ListStore(self::MODULE, 'keys', ['token_hash']);
	}

	/** @return array{id: string, token: string} */
	public static function CreateKey(string $sLabel, int $iOrg): array
	{
		$sLabel = mb_substr(trim($sLabel), 0, 100);
		$sLabel !== '' || throw new UserError(Ui::T('Donnez un nom à cette clé, par exemple « Postes du siège ».', 'Name this key, for example "Headquarters machines".'));
		MetaModel::GetObject('Organization', $iOrg, false, true) !== null || throw new UserError(Ui::T('Choisissez une organisation.', 'Choose an organization.'));
		$sToken = Endpoint::NewToken();

		return ['id' => self::Keys()->Save(['label' => $sLabel, 'org_id' => $iOrg, 'token_hash' => hash('sha256', $sToken), 'created_at' => date('Y-m-d')]), 'token' => $sToken];
	}

	/** Clé d'installation ou jeton d'un agent déjà inscrit */
	public static function Authenticate(string $sToken): array|DBObject|null
	{
		$sHash = hash('sha256', $sToken);
		foreach (self::Keys()->All() as $a) {
			if (hash_equals((string) $a['token_hash'], $sHash)) {
				return $a;
			}
		}

		return Db::One('SELECT InventoryAgent WHERE token_hash = :h', ['h' => $sHash]);
	}

	public static function Handle(array|DBObject $caller, array $a): array
	{
		return match (true) {
			is_array($caller) && ($a['action'] ?? '') === 'enroll' => self::Enroll($caller, $a),
			$caller instanceof DBObject && ($a['action'] ?? '') === 'report' => self::Report($caller, $a),
			default => throw new UserError('action refusée pour ce jeton'),
		};
	}

	private static function Text(mixed $value, int $iMax = 250): string
	{
		return is_scalar($value) ? mb_substr(trim(preg_replace('/[\x00-\x1f]+/u', ' ', (string) $value) ?? ''), 0, $iMax) : '';
	}

	private static function Enroll(array $aKey, array $a): array
	{
		$sMachine = self::Text($a['machine_id'] ?? '', 100);
		$sPlatform = in_array($a['platform'] ?? '', ['linux', 'windows', 'macos'], true) ? $a['platform'] : throw new UserError('système inconnu');
		strlen($sMachine) >= 8 || throw new UserError('identifiant de machine absent');
		// Réinstallation : la même machine garde sa fiche, l'ancien jeton cesse de valoir
		$o = Db::One('SELECT InventoryAgent WHERE machine_id = :m AND org_id = :o', ['m' => $sMachine, 'o' => $aKey['org_id']]) ?? MetaModel::NewObject('InventoryAgent', ['machine_id' => $sMachine, 'org_id' => $aKey['org_id']]);
		$sToken = Endpoint::NewToken();
		$o->Set('name', self::Text($a['name'] ?? '', 200) ?: $sMachine);
		$o->Set('platform', $sPlatform);
		$o->Set('token_hash', hash('sha256', $sToken));
		$o->Set('enrolled_at', date('Y-m-d H:i:s'));
		$o->DBWrite();

		return ['token' => $sToken];
	}

	private static function Report(DBObject $oAgent, array $a): array
	{
		set_time_limit(600);
		$h = is_array($a['hardware'] ?? null) ? $a['hardware'] : [];
		$sOs = self::Text($a['os']['name'] ?? '');
		$sOsVersion = self::Text($a['os']['version'] ?? '', 50);
		$sOsId = strtolower(self::Text($a['os']['id'] ?? '', 30));
		$oAgent->Set('name', explode('.', self::Text($h['name'] ?? '', 200))[0] ?: $oAgent->Get('name'));
		$oAgent->Set('os', trim("$sOs $sOsVersion"));
		$oAgent->Set('version', self::Text($a['agent'] ?? '', 20));
		$oAgent->Set('user', self::Text($a['user'] ?? ''));
		$oAgent->Set('last_seen', date('Y-m-d H:i:s'));
		$oAsset = self::Asset($oAgent, $a, $h, $sOs, $sOsVersion);
		if ($oAsset !== null) {
			$oAgent->Set('asset_id', $oAsset->GetKey());
			(int) $oAsset->Get('ci_id') > 0 && $oAgent->Set('ci_id', $oAsset->Get('ci_id'));
		}
		$oAgent->DBWrite();
		$sEcosystem = '';
		if (isset(self::ECOSYSTEMS[$sOsId]) && preg_match('/^(\d+)(?:\.(\d+))?/', $sOsVersion, $m)) {
			$sEcosystem = self::ECOSYSTEMS[$sOsId].':'.match ($sOsId) {
				'ubuntu' => $m[0].((int) $m[1] % 2 === 0 && ($m[2] ?? '') === '04' ? ':LTS' : ''),
				'alpine' => 'v'.$m[0],
				default => $m[1],
			};
		}

		return ['software' => self::Software($oAgent, array_slice((array) ($a['software'] ?? []), 0, self::MAX_SOFTWARE), $sEcosystem), 'ci' => (int) $oAgent->Get('ci_id')];
	}

	/** Passe la machine au moteur de la découverte, qui la reconnaît, la complète ou demande l'avis d'une personne */
	private static function Asset(DBObject $oAgent, array $a, array $h, string $sOs, string $sOsVersion): ?DBObject
	{
		$iOrg = (int) $oAgent->Get('org_id');
		$oCollector = Db::One("SELECT DiscoveryCollector WHERE host = 'itil-inventory' AND org_id = :o", ['o' => $iOrg]);
		if ($oCollector === null) {
			$oCollector = MetaModel::NewObject('DiscoveryCollector', ['name' => Ui::T('Agents d\'inventaire', 'Inventory agents'), 'org_id' => $iOrg, 'host' => 'itil-inventory', 'status' => 'inactive', 'token_hash' => hash('sha256', random_bytes(32))]);
			$oCollector->DBInsert();
		}
		$sPlatform = $oAgent->Get('platform');
		$aInterfaces = [];
		foreach (array_slice((array) ($h['interfaces'] ?? []), 0, 40) as $i) {
			$sMac = strtolower(self::Text($i['mac'] ?? '', 17));
			if (preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $sMac)) {
				$aInterfaces[] = ['name' => self::Text($i['name'] ?? '', 100), 'mac' => $sMac, 'ips' => array_values(array_filter(array_map(static fn ($s) => self::Text($s, 40), array_slice((array) ($i['ips'] ?? []), 0, 10)), static fn ($s) => preg_match('#^\d+(\.\d+){3}(/[\d.]+)?$#', $s)))];
			}
		}
		// Une connexion par VPN ou un conteneur ne disent rien de la machine : leur « virtualisation » n'en est pas une
		$sVirt = strtolower(self::Text($h['virt'] ?? '', 40));
		$sVirt = in_array($sVirt, ['docker', 'podman', 'lxc', 'wsl', 'container-other'], true) ? 'none' : ($sVirt ?: 'none');
		$aHost = ['ip' => filter_var($a['ip'] ?? '', FILTER_VALIDATE_IP) ?: '0.0.0.0', 'dns' => '', 'ports' => [], 'ssh' => ['name' => self::Text($h['name'] ?? '', 200), 'serial' => self::Text($h['serial'] ?? '', 100), 'vendor' => self::Text($h['vendor'] ?? '', 100), 'model' => self::Text($h['model'] ?? '', 100), 'chassis' => (int) ($h['chassis'] ?? 0), 'virt' => $sVirt,
			'cpu' => self::Text($h['cpu'] ?? '', 200), 'cpu_count' => (int) ($h['cpu_count'] ?? 0), 'ram_mb' => (int) ($h['ram_mb'] ?? 0), 'interfaces' => $aInterfaces, 'os' => $sOs, 'os_version' => $sOsVersion, 'os_pretty' => trim("$sOs $sOsVersion")]];
		if ($sPlatform !== 'linux') {
			$aHost['directory'] = ['os' => preg_replace('/^Microsoft\s+/i', '', $sOs), 'version' => $sOsVersion];
		}

		return (new Reconciler($oCollector))->Host($aHost, null);
	}

	/** @return int nombre de logiciels retenus */
	private static function Software(DBObject $oAgent, array $aRows, string $sEcosystem): int
	{
		$aSeen = [];
		foreach ($aRows as $r) {
			$r = is_array($r) ? array_values($r) : [];
			$sName = self::Text($r[0] ?? '');
			if ($sName === '') {
				continue;
			}
			$sVersion = self::Text($r[1] ?? '', 100);
			// « Mozilla Firefox 128.0 (x64 fr) » et « … 129.0 … » sont le même logiciel
			$sTitle = $sEcosystem !== '' || $oAgent->Get('platform') === 'linux' ? $sName : self::Title($sName, $sVersion);
			$aSeen[mb_strtolower($sTitle)."\t$sVersion"] = [$sTitle, $sVersion, self::Text($r[2] ?? '')];
		}
		$aKnown = [];
		foreach (Db::Set('SELECT InstalledSoftware WHERE agent_id = :a', ['a' => $oAgent->GetKey()])->ToArray() as $o) {
			$aKnown[$o->Get('title_id')."\t".$o->Get('version')] = $o;
		}
		$aTitles = [];
		foreach (Db::Set('SELECT SoftwareTitle WHERE ecosystem = :e', ['e' => $sEcosystem])->ToArray() as $o) {
			$aTitles[mb_strtolower($o->Get('name'))] = (int) $o->GetKey();
		}
		$aTouched = [];
		$sNow = date('Y-m-d H:i:s');
		foreach ($aSeen as [$sTitle, $sVersion, $sPublisher]) {
			$iTitle = $aTitles[mb_strtolower($sTitle)] ??= (int) MetaModel::NewObject('SoftwareTitle', ['name' => $sTitle, 'publisher' => $sPublisher, 'ecosystem' => $sEcosystem, 'cpe' => $sEcosystem === '' ? Vulnerabilities::Cpe($sTitle) : ''])->DBInsert();
			$sKey = "$iTitle\t$sVersion";
			if (isset($aKnown[$sKey])) {
				unset($aKnown[$sKey]);
				continue;
			}
			MetaModel::NewObject('InstalledSoftware', ['title_id' => $iTitle, 'agent_id' => $oAgent->GetKey(), 'version' => $sVersion, 'first_seen' => $sNow])->DBInsert();
			$aTouched[$iTitle] = true;
		}
		foreach ($aKnown as $o) {
			$aTouched[(int) $o->Get('title_id')] = true;
			$o->DBDelete();
		}
		foreach (array_keys($aTouched) as $iTitle) {
			$oTitle = MetaModel::GetObject('SoftwareTitle', $iTitle, false, true);
			$aMachines = array_unique(Db::Set('SELECT InstalledSoftware WHERE title_id = :t', ['t' => $iTitle])->GetColumnAsArray('agent_id', false));
			$oTitle->Set('machines', count($aMachines));
			$oTitle->DBWrite();
			// Version disparue de cette machine : ses failles sont closes, la nouvelle version sera vérifiée à son tour
			Vulnerabilities::Close((int) $oAgent->GetKey(), $iTitle);
		}

		return count($aSeen);
	}

	private static function Title(string $sName, string $sVersion): string
	{
		$s = preg_replace('/\s*\((x64|x86|64[- ]?bit|32[- ]?bit)[^)]*\)/i', '', $sName);
		if ($sVersion !== '') {
			$s = str_ireplace($sVersion, '', $s);
		}
		$s = trim(preg_replace(['/\s+(version|release|v)?\s*\d+(\.\d+){1,}\S*$/i', '/\s{2,}/', '/\s+-\s*$/'], ['', ' ', ''], $s));

		return mb_strlen($s) >= 2 ? $s : $sName;
	}

	// --- Réglages -----------------------------------------------------------------------------------------------

	public const DEFAULTS = ['flaws' => false, 'osv' => true, 'nvd' => true, 'nvd_key' => '', 'threshold' => 'high', 'tickets' => true, 'team_id' => 0, 'org_id' => 0, 'osv_url' => 'https://api.osv.dev', 'nvd_url' => 'https://services.nvd.nist.gov', 'kev_url' => 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json'];

	public static function Settings(): array
	{
		$a = [];
		foreach (self::DEFAULTS as $sKey => $value) {
			$a[$sKey] = Config::Get(self::MODULE, $sKey, $value);
		}

		return $a;
	}

	public static function SaveSettings(array $a): void
	{
		$aOld = self::Settings();
		$b = ['team_id' => (int) ($a['team_id'] ?? 0), 'org_id' => (int) ($a['org_id'] ?? 0), 'threshold' => isset(Vulnerabilities::LEVELS[$a['threshold'] ?? '']) ? $a['threshold'] : 'high'];
		foreach (['flaws', 'osv', 'nvd', 'tickets'] as $sKey) {
			$b[$sKey] = (bool) ($a[$sKey] ?? false);
		}
		foreach (['osv_url', 'nvd_url', 'kev_url'] as $sKey) {
			$b[$sKey] = rtrim(trim((string) ($a[$sKey] ?? '')), '/') ?: self::DEFAULTS[$sKey];
			preg_match('#^https?://[^\s]+$#', $b[$sKey]) || throw new UserError(Ui::T('Adresse invalide : ', 'Invalid address: ').$b[$sKey]);
		}
		$b['nvd_key'] = trim((string) ($a['nvd_key'] ?? ''));
		if ($b['nvd_key'] === '' && $aOld['nvd_key'] !== '') {
			$b['nvd_url'] === $aOld['nvd_url'] || throw new UserError(Ui::T('L\'adresse a changé : saisissez de nouveau la clé.', 'The address changed: enter the key again.'));
			$b['nvd_key'] = $aOld['nvd_key'];
		}
		!$b['flaws'] || !$b['tickets'] || MetaModel::GetObject('Organization', $b['org_id'], false, true) !== null || throw new UserError(Ui::T('Choisissez l\'organisation des tickets de correction.', 'Choose the organization of fix tickets.'));
		Config::Save([self::MODULE => $b]);
	}
}

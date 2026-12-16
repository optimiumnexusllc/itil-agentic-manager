<?php

namespace ItilSuite\Discovery;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Config;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Réglages, identifiants et collecteurs */
class Settings
{
	public const MODULE = 'itil-discovery';
	public const DEFAULTS = [
		'enabled' => false, 'auto_approve' => true, 'auto_integrate' => true, 'threshold' => 70, 'scan_hours' => 24, 'survey_hours' => 12, 'missing_days' => 30, 'obsolete' => false,
		'max_prefix' => 22, 'rate' => 120, 'depth' => 4, 'seeds' => [], 'exclude' => [], 'directory' => false,
	];
	private const TYPES = ['snmp2', 'snmp3', 'ssh'];
	private const SECRETS = ['community', 'auth_password', 'priv_password', 'password', 'key'];

	public static function All(): array
	{
		$a = self::DEFAULTS;
		foreach ($a as $sKey => $value) {
			$a[$sKey] = Config::Get(self::MODULE, $sKey, $value);
		}

		return $a;
	}

	public static function Save(array $aIn): void
	{
		$a = [];
		foreach (['enabled', 'auto_approve', 'auto_integrate', 'obsolete', 'directory'] as $sKey) {
			$a[$sKey] = (bool) ($aIn[$sKey] ?? false);
		}
		foreach (['threshold' => [40, 100], 'scan_hours' => [1, 720], 'survey_hours' => [1, 720], 'missing_days' => [1, 730], 'max_prefix' => [20, 28], 'rate' => [16, 400], 'depth' => [0, 10]] as $sKey => [$iMin, $iMax]) {
			$a[$sKey] = max($iMin, min($iMax, (int) ($aIn[$sKey] ?? self::DEFAULTS[$sKey])));
		}
		$a['seeds'] = array_map(static fn ($s) => filter_var($s, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $s : throw new UserError(Ui::T("Adresse IPv4 invalide : $s", "Invalid IPv4 address: $s")), self::Lines($aIn['seeds'] ?? []));
		$a['exclude'] = array_map(static fn ($s) => Net::Normalize(str_contains($s, '/') ? $s : "$s/32") ?? throw new UserError(Ui::T("Plage invalide : $s", "Invalid range: $s")), self::Lines($aIn['exclude'] ?? []));
		Config::Save([self::MODULE => $a]);
	}

	private static function Lines(mixed $value): array
	{
		return array_slice(array_values(array_unique(array_filter(array_map(static fn ($s) => trim((string) $s), (array) $value)))), 0, 200);
	}

	// --- Identifiants -------------------------------------------------------------------------------------------

	public static function Credentials(): array
	{
		return array_values((array) Config::Get(self::MODULE, 'credentials', []));
	}

	/** Pour l'interface : aucun secret n'est renvoyé */
	public static function CredentialsForUi(): array
	{
		return array_map(static function (array $a): array {
			foreach (self::SECRETS as $sKey) {
				$a["has_$sKey"] = ($a[$sKey] ?? '') !== '';
				$a[$sKey] = '';
			}

			return $a;
		}, self::Credentials());
	}

	/**
	 * Ce qu'un collecteur reçoit : ses seuls identifiants, et pour un balayage ceux qui peuvent servir dans la plage.
	 * Sans collecteur désigné, un identifiant est réservé au premier créé, celui de ce serveur : le jeton d'un site distant n'ouvre rien d'autre.
	 */
	public static function CredentialsFor(DBObject $oCollector, string $sCidr = '', string $sGateway = ''): array
	{
		$oSearch = DBObjectSearch::FromOQL("SELECT DiscoveryCollector WHERE status = 'active'");
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, ['id' => true]);
		$oSet->SetLimit(1);
		$iFirst = (int) $oSet->Fetch()?->GetKey();
		$iMe = (int) $oCollector->GetKey();

		return array_values(array_filter(self::Credentials(), static function (array $a) use ($iMe, $iFirst, $sCidr, $sGateway): bool {
			if (!in_array($iMe, ($a['collectors'] ?? []) ?: [$iFirst], true)) {
				return false;
			}
			if ($sCidr === '' || $a['scope'] === []) {
				return true;
			}
			foreach ($a['scope'] as $sRange) {
				if (Net::Contains($sRange, explode('/', $sCidr)[0]) || Net::Contains($sCidr, explode('/', $sRange)[0]) || ($sGateway !== '' && Net::Contains($sRange, $sGateway))) {
					return true;
				}
			}

			return false;
		}));
	}

	public static function SaveCredential(array $aIn): void
	{
		$aAll = self::Credentials();
		$sId = (string) ($aIn['id'] ?? '');
		$iPos = array_search($sId, array_column($aAll, 'id'), true);
		$aOld = $iPos === false ? null : $aAll[$iPos];
		$a = ['id' => $aOld['id'] ?? bin2hex(random_bytes(5)), 'type' => (string) ($aIn['type'] ?? ''), 'label' => mb_substr(trim((string) ($aIn['label'] ?? '')), 0, 100)];
		in_array($a['type'], self::TYPES, true) || throw new UserError(Ui::T('Type d\'identifiant invalide.', 'Invalid credential type.'));
		$a['label'] !== '' || throw new UserError(Ui::T('Donnez un nom à cet identifiant.', 'Name this credential.'));
		$a['scope'] = array_map(static fn ($s) => Net::Normalize(str_contains($s, '/') ? $s : "$s/32") ?? throw new UserError(Ui::T("Plage invalide : $s", "Invalid range: $s")), self::Lines($aIn['scope'] ?? []));
		$a['collectors'] = array_values(array_unique(array_filter(array_map('intval', (array) ($aIn['collectors'] ?? [])))));
		$aFields = ['snmp2' => ['community'], 'snmp3' => ['username', 'auth_protocol', 'auth_password', 'priv_protocol', 'priv_password'], 'ssh' => ['username', 'password', 'key']][$a['type']];
		foreach ($aFields as $sKey) {
			$s = (string) ($aIn[$sKey] ?? '');
			$sKey === 'key' || !preg_match('/[\x00-\x1f"]/', $s) || throw new UserError(Ui::T('Guillemets et caractères de contrôle interdits.', 'Quotes and control characters are forbidden.'));
			if ($s === '' && in_array($sKey, self::SECRETS, true) && ($aOld[$sKey] ?? '') !== '') {
				// Élargir la plage d'un secret déjà enregistré l'enverrait à d'autres machines : il faut le ressaisir
				$a['scope'] === ($aOld['scope'] ?? []) && $a['collectors'] === ($aOld['collectors'] ?? []) || throw new UserError(Ui::T('Les plages ou les collecteurs ont changé : saisissez de nouveau le secret.', 'The ranges or collectors changed: enter the secret again.'));
				$s = $aOld[$sKey];
			}
			$a[$sKey] = $s;
		}
		$bOk = match ($a['type']) {
			'snmp2' => $a['community'] !== '', 'snmp3' => $a['username'] !== '', 'ssh' => $a['username'] !== '' && ($a['password'] !== '' || $a['key'] !== ''),
		};
		$bOk || throw new UserError(Ui::T('Identifiant incomplet.', 'Incomplete credential.'));
		if ($a['type'] === 'snmp3') {
			in_array($a['auth_protocol'] = $a['auth_protocol'] ?: 'SHA', ['MD5', 'SHA', 'SHA-256', 'SHA-512'], true) && in_array($a['priv_protocol'] = $a['priv_protocol'] ?: 'AES', ['DES', 'AES'], true) || throw new UserError(Ui::T('Protocole SNMP invalide.', 'Invalid SNMP protocol.'));
		}
		$a['type'] !== 'ssh' || $a['scope'] !== [] || throw new UserError(Ui::T('SSH : indiquez les plages où ce compte est valable. Sans cela, son mot de passe serait proposé à n\'importe quelle machine.', 'SSH: give the ranges where this account is valid. Otherwise its password would be offered to any machine.'));
		if ($aOld === null) {
			$aAll[] = $a;
		} else {
			$aAll[$iPos] = $a;
		}
		Config::Save([self::MODULE => ['credentials' => $aAll]]);
	}

	public static function DeleteCredential(string $sId): void
	{
		Config::Save([self::MODULE => ['credentials' => array_values(array_filter(self::Credentials(), static fn ($a) => $a['id'] !== $sId))]]);
	}

	// --- Collecteurs --------------------------------------------------------------------------------------------

	/** @return array{id: int, token: string} le jeton n'est montré qu'une fois */
	public static function CreateCollector(string $sName, int $iOrg): array
	{
		$sName = mb_substr(trim($sName), 0, 100);
		$sName !== '' || throw new UserError(Ui::T('Donnez un nom au collecteur.', 'Name the collector.'));
		MetaModel::GetObject('Organization', $iOrg, false, true) !== null || throw new UserError(Ui::T('Choisissez l\'organisation propriétaire des actifs.', 'Choose the organization that owns the assets.'));
		$sToken = bin2hex(random_bytes(24));
		$o = MetaModel::NewObject('DiscoveryCollector', ['name' => $sName, 'org_id' => $iOrg, 'token_hash' => hash('sha256', $sToken)]);

		return ['id' => (int) $o->DBInsert(), 'token' => $sToken];
	}

	public static function CollectorByToken(string $sToken): ?DBObject
	{
		if (strlen($sToken) < 32) {
			return null;
		}
		$oSearch = DBObjectSearch::FromOQL("SELECT DiscoveryCollector WHERE token_hash = :h AND status = 'active'");
		$oSearch->AllowAllData();

		return (new DBObjectSet($oSearch, [], ['h' => hash('sha256', $sToken)]))->Fetch();
	}
}

/** Calculs sur les plages IPv4 */
class Net
{
	public static function Normalize(string $sCidr): ?string
	{
		if (!preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', trim($sCidr), $m) || ip2long($m[1]) === false || (int) $m[2] > 32 || (int) $m[2] < 8) {
			return null;
		}

		return long2ip(ip2long($m[1]) & self::Mask((int) $m[2])).'/'.$m[2];
	}

	public static function Mask(int $iPrefix): int
	{
		return $iPrefix === 0 ? 0 : (0xFFFFFFFF << (32 - $iPrefix)) & 0xFFFFFFFF;
	}

	public static function Prefix(string $sCidr): int
	{
		return (int) explode('/', $sCidr)[1];
	}

	public static function Contains(string $sCidr, string $sIp): bool
	{
		[$sNet, $sPrefix] = explode('/', $sCidr);

		return ip2long($sIp) !== false && (ip2long($sIp) & self::Mask((int) $sPrefix)) === ip2long($sNet);
	}

	public static function IsPrivate(string $sCidr): bool
	{
		[$sNet] = explode('/', $sCidr);
		foreach (['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'] as $sRange) {
			if (self::Contains($sRange, $sNet) && self::Prefix($sCidr) >= self::Prefix($sRange)) {
				return true;
			}
		}

		return false;
	}
}

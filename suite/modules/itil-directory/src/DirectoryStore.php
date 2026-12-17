<?php

namespace ItilSuite\Directory;

use ItilBrand;
use ItilSuite\Config;
use ItilSuite\Ui;
use ItilSuite\UserError;

/** Réglages des annuaires, tenus à jour pour l'authentification native (UserLDAP) */
class DirectoryStore
{
	private const MODULE = 'itil-directory';
	public const DEFAULTS = [
		'label' => '', 'type' => 'ad', 'host' => '', 'port' => 636, 'security' => 'ldaps', 'verify' => true, 'ca_file' => '',
		'bind_dn' => '', 'bind_pwd' => '', 'base_dn' => '', 'login_attr' => 'sAMAccountName',
		'user_filter' => '(&(objectCategory=person)(objectClass=user))',
		'map' => ['first_name' => 'givenName', 'name' => 'sn', 'email' => 'mail', 'phone' => 'telephoneNumber', 'mobile_phone' => 'mobile', 'function' => 'title', 'employee_number' => 'employeeID', 'organization' => '', 'other_emails' => 'proxyAddresses'],
		'groups' => [], 'default_profiles' => [], 'org_id' => 0, 'language' => 'FR FR',
		'jit' => true, 'sync' => false, 'interval' => 6, 'manage_profiles' => true, 'deactivate' => true, 'guard' => 20,
	];

	public static function All(): array
	{
		$aServers = Config::Get(self::MODULE, 'servers', []);

		return array_map(static fn ($a) => ['map' => (array) ($a['map'] ?? []) + self::DEFAULTS['map']] + array_merge(self::DEFAULTS, $a), is_array($aServers) ? $aServers : []);
	}

	public static function Get(string $sId): array
	{
		return self::All()[$sId] ?? throw new UserError(Ui::T('Annuaire inconnu.', 'Unknown directory.'));
	}

	/** Pour l'interface : le mot de passe n'est jamais renvoyé */
	public static function ForUi(): array
	{
		return array_map(static fn ($a) => ['bind_pwd' => '', 'has_pwd' => $a['bind_pwd'] !== '', 'ca_pem' => '', 'has_ca' => $a['ca_file'] !== ''] + $a, self::All());
	}

	/** Contrôle une saisie et la complète avec les secrets déjà enregistrés */
	public static function Validate(array $aIn, ?string $sId): array
	{
		$a = array_merge(self::DEFAULTS, array_intersect_key($aIn, self::DEFAULTS));
		$aOld = $sId !== null && $sId !== '' ? (self::All()[$sId] ?? null) : null;
		$a['ca_file'] = $aOld['ca_file'] ?? '';
		foreach (['label', 'host', 'bind_dn', 'base_dn', 'login_attr', 'user_filter', 'language'] as $sKey) {
			$a[$sKey] = trim((string) $a[$sKey]);
		}
		$fnFail = static fn (string $sFr, string $sEn) => throw new UserError(Ui::T($sFr, $sEn));
		preg_match('/^([A-Za-z0-9]([A-Za-z0-9.-]{0,252})|\[[0-9a-fA-F:]+\])$/', $a['host']) || $fnFail('Serveur : indiquez un nom d\'hôte ou une adresse IP, sans ldap://.', 'Server: give a host name or IP address, without ldap://.');
		$a['port'] = (int) $a['port'];
		($a['port'] > 0 && $a['port'] < 65536) || $fnFail('Port invalide.', 'Invalid port.');
		in_array($a['security'], ['ldaps', 'starttls', 'none'], true) && in_array($a['type'], ['ad', 'openldap', 'custom'], true) || $fnFail('Type d\'annuaire invalide.', 'Invalid directory type.');
		$a['base_dn'] !== '' && @ldap_explode_dn($a['base_dn'], 0) !== false || $fnFail('Base de recherche invalide, par exemple : DC=exemple,DC=fr', 'Invalid search base, for example: DC=example,DC=com');
		preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $a['login_attr']) || $fnFail('Attribut d\'identifiant invalide.', 'Invalid login attribute.');
		$a['user_filter'] !== '' && str_starts_with($a['user_filter'], '(') && substr_count($a['user_filter'], '(') === substr_count($a['user_filter'], ')') || $fnFail('Filtre invalide : il doit être entre parenthèses équilibrées.', 'Invalid filter: it needs balanced parentheses.');
		foreach (['verify', 'jit', 'sync', 'manage_profiles', 'deactivate'] as $sKey) {
			$a[$sKey] = (bool) $a[$sKey];
		}
		$a['interval'] = max(1, min(168, (int) $a['interval']));
		$a['guard'] = max(0, min(100, (int) $a['guard']));
		$a['org_id'] = (int) $a['org_id'];
		$aMap = [];
		foreach (self::DEFAULTS['map'] as $sField => $sDefault) {
			$sAtt = trim((string) ($a['map'][$sField] ?? $sDefault));
			$sAtt === '' || preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $sAtt) || $fnFail("Attribut invalide : $sAtt", "Invalid attribute: $sAtt");
			$aMap[$sField] = $sAtt;
		}
		$a['map'] = $aMap;
		$aKnown = self::Profiles();
		$fnProfiles = static function ($aList) use ($aKnown, $fnFail): array {
			$aList = array_values(array_unique(array_map('strval', (array) $aList)));
			array_diff($aList, $aKnown) === [] || $fnFail('Profil inconnu : '.implode(', ', array_diff($aList, $aKnown)), 'Unknown profile: '.implode(', ', array_diff($aList, $aKnown)));

			return $aList;
		};
		$a['default_profiles'] = $fnProfiles($a['default_profiles']);
		$aGroups = [];
		foreach ((array) $a['groups'] as $aGroup) {
			$sDn = trim((string) ($aGroup['dn'] ?? ''));
			if ($sDn === '') {
				continue;
			}
			@ldap_explode_dn($sDn, 0) !== false && str_contains($sDn, '=') || $fnFail("Groupe invalide : $sDn", "Invalid group: $sDn");
			$aGroups[] = ['dn' => $sDn, 'profiles' => $fnProfiles($aGroup['profiles'] ?? [])];
		}
		$a['groups'] = $aGroups;
		if ((string) $a['bind_pwd'] === '' && $aOld !== null) {
			// Le secret enregistré ne suit pas un changement de serveur : il pourrait être envoyé à un tiers
			$aOld['host'] === $a['host'] && $aOld['bind_dn'] === $a['bind_dn'] || $aOld['bind_pwd'] === ''
				|| $fnFail('Le serveur ou le compte a changé : saisissez de nouveau le mot de passe.', 'The server or account changed: enter the password again.');
			$a['bind_pwd'] = $aOld['bind_pwd'];
		}
		$sPem = trim((string) ($aIn['ca_pem'] ?? ''));
		if (!empty($aIn['ca_clear'])) {
			$a['ca_file'] = '';
		} elseif ($sPem !== '') {
			@openssl_x509_read($sPem) !== false || $fnFail('Certificat d\'autorité illisible : format PEM attendu.', 'Unreadable authority certificate: PEM format expected.');
			$sDir = ItilBrand::Dir().'/ca';
			is_dir($sDir) || mkdir($sDir, 0750, true);
			$a['ca_file'] = realpath($sDir).'/'.substr(hash('sha256', $sPem), 0, 16).'.pem';
			file_put_contents($a['ca_file'], $sPem."\n");
		}

		return $a;
	}

	/** @return string[] */
	public static function Profiles(): array
	{
		return (new \DBObjectSet(\DBObjectSearch::FromOQL('SELECT URP_Profiles'), ['name' => true]))->GetColumnAsArray('name', false);
	}

	public static function Save(array $aIn, ?string $sId): string
	{
		$a = self::Validate($aIn, $sId);
		$aServers = self::All();
		if ($sId === null || $sId === '') {
			$sId = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($a['label'] !== '' ? (string) iconv('UTF-8', 'ASCII//TRANSLIT', $a['label']) : $a['host'])), '-') ?: 'annuaire';
			for ($sBase = $sId, $i = 2; isset($aServers[$sId]); $i++) {
				$sId = "$sBase-$i";
			}
		} elseif (!isset($aServers[$sId])) {
			throw new UserError(Ui::T('Annuaire inconnu.', 'Unknown directory.'));
		}
		if ($a['label'] === '') {
			$a['label'] = $a['host'];
		}
		$aServers[$sId] = $a;
		self::Write($aServers);

		return $sId;
	}

	public static function Delete(string $sId): void
	{
		self::Get($sId);
		$iUsers = Ui::Count('SELECT UserLDAP WHERE ldap_server = :s AND status = "enabled"', ['s' => $sId]);
		if ($iUsers > 0) {
			throw new UserError(Ui::T("$iUsers compte(s) actif(s) utilisent cet annuaire : désactivez-les d'abord.", "$iUsers active account(s) use this directory: disable them first."));
		}
		$aServers = self::All();
		unset($aServers[$sId]);
		self::Write($aServers);
	}

	private static function Write(array $aServers): void
	{
		$aNative = (array) Config::Get('authent-ldap', 'servers', []);
		foreach (array_keys(self::All()) as $sId) {
			unset($aNative[$sId]);
		}
		foreach ($aServers as $sId => $a) {
			$aNative[$sId] = [
				'uri' => LdapClient::Uri($a), 'default_user' => $a['bind_dn'], 'default_pwd' => $a['bind_pwd'], 'base_dn' => $a['base_dn'],
				'user_query' => '(&'.str_replace('%', '%%', $a['user_filter'])."({$a['login_attr']}=%1\$s))",
				'options' => LdapClient::Options($a), 'start_tls' => $a['security'] === 'starttls', 'debug' => false,
			];
		}
		Config::Save([self::MODULE => ['servers' => $aServers], 'authent-ldap' => ['servers' => $aNative]]);
	}
}

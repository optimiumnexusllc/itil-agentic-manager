<?php

namespace ItilSuite\Directory;

use ItilSuite\Ui;
use ItilSuite\UserError;

/** Connexion à un annuaire : LDAP, StartTLS ou LDAPS, avec vérification du certificat */
class LdapClient
{
	private const PAGE = 500;
	private static ?string $sTlsMark = null;
	private \LDAP\Connection $oLink;

	public function __construct(private readonly array $aServer)
	{
		if ($aServer['security'] !== 'none' && !self::PrepareTls(self::Options($aServer))) {
			throw new UserError(Ui::T('Connexion sécurisée occupée par un autre annuaire, réessayez.', 'Secure connection busy with another directory, try again.'));
		}
		$oLink = @ldap_connect(self::Uri($aServer));
		if ($oLink === false) {
			throw new UserError(Ui::T('Adresse de serveur invalide.', 'Invalid server address.'));
		}
		$this->oLink = $oLink;
		foreach (self::Options($aServer) as $iOption => $value) {
			ldap_set_option($oLink, $iOption, $value);
		}
		if ($aServer['security'] === 'starttls' && !@ldap_start_tls($oLink)) {
			throw new UserError(Ui::T('StartTLS refusé : ', 'StartTLS failed: ').$this->Error());
		}
	}

	/**
	 * Pose les options TLS avant une connexion. libldap fige la vérification des certificats à la première connexion TLS
	 * du processus, et PHP ne permet pas de la réinitialiser : un processus ne sert donc qu'une seule politique, et celui
	 * d'Apache est remplacé en fin de requête. Sans cela, un annuaire réglé « sans vérification » affaiblirait les autres.
	 *
	 * @return bool false si ce processus a déjà servi avec d'autres options : ne pas se connecter
	 */
	public static function PrepareTls(array $aOptions): bool
	{
		$bApache = PHP_SAPI === 'apache2handler';
		static $bRegistered = false;
		if ($bApache && !$bRegistered) {
			$bRegistered = true;
			headers_sent() || header('Connection: close');
			posix_kill(getmypid(), 10); // SIGUSR1, constante absente sous Apache ; arrêt en douceur : Apache termine cette réponse, puis remplace le processus
		}
		if (!self::TlsAvailable($aOptions)) {
			return false;
		}
		foreach (self::TlsOptions($aOptions) as $iOption => $value) {
			ldap_set_option(null, $iOption, $value);
		}
		self::$sTlsMark = self::TlsMark($aOptions);
		$bApache && function_exists('apcu_store') && apcu_store(self::ProcessKey(), self::$sTlsMark, 86400);

		return true;
	}

	public static function TlsAvailable(array $aOptions): bool
	{
		// Une variable PHP ne survit pas à la requête, la mémoire partagée si : elle couvre un processus pas encore remplacé
		$sMark = self::$sTlsMark ?? (PHP_SAPI === 'apache2handler' && function_exists('apcu_fetch') ? (apcu_fetch(self::ProcessKey()) ?: null) : null);

		return $sMark === null || $sMark === self::TlsMark($aOptions);
	}

	private static function TlsOptions(array $aOptions): array
	{
		return array_intersect_key($aOptions, array_flip([LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_CACERTFILE, LDAP_OPT_X_TLS_CACERTDIR, LDAP_OPT_X_TLS_CERTFILE, LDAP_OPT_X_TLS_KEYFILE, LDAP_OPT_X_TLS_PROTOCOL_MIN, LDAP_OPT_X_TLS_CIPHER_SUITE]));
	}

	/** Le numéro d'un processus peut resservir : l'heure de démarrage lève le doute */
	private static function ProcessKey(): string
	{
		return 'itil-ldap-tls-'.getmypid().'-'.(explode(' ', substr(strrchr((string) @file_get_contents('/proc/self/stat'), ')'), 2))[19] ?? '');
	}

	private static function TlsMark(array $aOptions): string
	{
		$a = self::TlsOptions($aOptions);
		ksort($a);

		return md5(serialize($a));
	}

	public static function Uri(array $aServer): string
	{
		return ($aServer['security'] === 'ldaps' ? 'ldaps' : 'ldap').'://'.$aServer['host'].':'.$aServer['port'];
	}

	/** Options partagées avec le module d'authentification natif */
	public static function Options(array $aServer): array
	{
		$a = [LDAP_OPT_PROTOCOL_VERSION => 3, LDAP_OPT_REFERRALS => 0, LDAP_OPT_NETWORK_TIMEOUT => 8, LDAP_OPT_TIMELIMIT => 60];
		if ($aServer['security'] !== 'none') {
			$a[LDAP_OPT_X_TLS_REQUIRE_CERT] = $aServer['verify'] ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER;
			$a[LDAP_OPT_X_TLS_CACERTFILE] = ($aServer['ca_file'] ?? '') !== '' ? $aServer['ca_file'] : '/etc/ssl/certs/ca-certificates.crt';
		}

		return $a;
	}

	public function Error(): string
	{
		ldap_get_option($this->oLink, LDAP_OPT_DIAGNOSTIC_MESSAGE, $sDetail);

		return ldap_error($this->oLink).($sDetail ? " ($sDetail)" : '');
	}

	public function Bind(string $sDn, string $sPassword): void
	{
		// Un mot de passe vide ferait réussir une connexion anonyme
		if ($sDn !== '' && $sPassword === '') {
			throw new UserError(Ui::T('Mot de passe vide refusé.', 'Empty password rejected.'));
		}
		if (!@ldap_bind($this->oLink, $sDn === '' ? null : $sDn, $sDn === '' ? null : $sPassword)) {
			throw new UserError(Ui::T('Connexion refusée par l\'annuaire : ', 'Bind rejected by the directory: ').$this->Error());
		}
	}

	public function BindService(): void
	{
		$this->Bind($this->aServer['bind_dn'], $this->aServer['bind_pwd']);
	}

	/**
	 * Recherche paginée (Active Directory limite une réponse à 1000 entrées).
	 *
	 * @return array<int, array<string, mixed>> entrées à clés en minuscules, « dn » compris
	 */
	public function Search(string $sBase, string $sFilter, array $aAttributes, int $iMax = 0, bool $bBaseOnly = false): array
	{
		$aOut = [];
		$sCookie = '';
		$iPage = $iMax > 0 ? min(self::PAGE, $iMax) : self::PAGE;
		do {
			$aControls = $bBaseOnly ? [] : [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => $iPage, 'cookie' => $sCookie]]];
			$oResult = $bBaseOnly
				? @ldap_read($this->oLink, $sBase, $sFilter, $aAttributes)
				: @ldap_search($this->oLink, $sBase, $sFilter, $aAttributes, 0, 0, 60, LDAP_DEREF_NEVER, $aControls);
			if ($oResult === false) {
				throw new UserError(Ui::T('Recherche impossible : ', 'Search failed: ').$this->Error());
			}
			$aReturned = [];
			$bParsed = ldap_parse_result($this->oLink, $oResult, $iError, $sMatched, $sMessage, $aReferrals, $aReturned);
			if ($bParsed && in_array($iError, [4, 11], true) && $aOut === [] && $iPage > 20) {
				// Le serveur refuse des pages de cette taille : on recommence avec de plus petites
				$iPage = max(20, intdiv($iPage, 5));
				$bRetry = true;
				continue;
			}
			$bRetry = false;
			if (!$bParsed || $iError !== 0) {
				throw new UserError(Ui::T('Recherche incomplète : ', 'Incomplete search: ').ldap_err2str((int) $iError));
			}
			for ($oEntry = ldap_first_entry($this->oLink, $oResult); $oEntry !== false; $oEntry = ldap_next_entry($this->oLink, $oEntry)) {
				$a = ['dn' => ldap_get_dn($this->oLink, $oEntry)];
				foreach (ldap_get_attributes($this->oLink, $oEntry) as $sName => $aValues) {
					if (is_array($aValues)) {
						unset($aValues['count']);
						$a[strtolower((string) $sName)] = array_values($aValues);
					}
				}
				$aOut[] = $a;
				if ($iMax > 0 && count($aOut) >= $iMax) {
					return $aOut;
				}
			}
			$sCookie = $aReturned[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
		} while ($bRetry || $sCookie !== '');

		return $aOut;
	}

	/** @param array<string, string[]> $aValues attribut => nouvelles valeurs */
	public function Replace(string $sDn, array $aValues): void
	{
		@ldap_mod_replace($this->oLink, $sDn, $aValues) || throw new UserError(Ui::T('Modification refusée par l\'annuaire : ', 'Change rejected by the directory: ').$this->Error());
	}

	/** Nouveau mot de passe, à changer à la première ouverture de session */
	public function SetPassword(string $sDn, string $sPassword): void
	{
		$this->aServer['security'] !== 'none' || throw new UserError(Ui::T('Un mot de passe ne se change que sur une connexion chiffrée.', 'A password can only be changed over an encrypted connection.'));
		if ($this->aServer['type'] === 'ad') {
			// Active Directory attend le mot de passe entre guillemets, en UTF-16
			$this->Replace($sDn, ['unicodePwd' => [iconv('UTF-8', 'UTF-16LE', '"'.$sPassword.'"')], 'pwdLastSet' => ['0'], 'lockoutTime' => ['0']]);
		} else {
			@ldap_exop_passwd($this->oLink, $sDn, '', $sPassword) !== false || throw new UserError(Ui::T('Mot de passe refusé par l\'annuaire : ', 'Password rejected by the directory: ').$this->Error());
		}
	}

	/**
	 * Membres d'un groupe : DN et identifiants en minuscules. Groupes imbriqués compris avec Active Directory.
	 *
	 * @return array<string, true>
	 */
	public function GroupMembers(string $sGroupDn): array
	{
		$aOut = [];
		if ($this->aServer['type'] === 'ad') {
			$sFilter = '(&'.$this->aServer['user_filter'].'(memberOf:1.2.840.113556.1.4.1941:='.ldap_escape($sGroupDn, '', LDAP_ESCAPE_FILTER).'))';
			foreach ($this->Search($this->aServer['base_dn'], $sFilter, ['dn']) as $aEntry) {
				$aOut[mb_strtolower($aEntry['dn'])] = true;
			}

			return $aOut;
		}
		$aGroup = $this->Search($sGroupDn, '(objectClass=*)', ['member', 'uniqueMember', 'memberUid'], 1, true)[0] ?? null;
		if ($aGroup === null) {
			throw new UserError(Ui::T("Groupe introuvable : $sGroupDn", "Group not found: $sGroupDn"));
		}
		foreach (['member', 'uniquemember', 'memberuid'] as $sAtt) {
			foreach ($aGroup[$sAtt] ?? [] as $sMember) {
				$aOut[mb_strtolower($sMember)] = true;
			}
		}

		return $aOut;
	}

	/** Certificat présenté par le serveur, lu sans jugement pour aider au diagnostic (LDAPS uniquement) */
	public static function Certificate(array $aServer): ?array
	{
		if ($aServer['security'] !== 'ldaps') {
			return null;
		}
		$rContext = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
		$rSocket = @stream_socket_client("ssl://{$aServer['host']}:{$aServer['port']}", $iError, $sError, 8, STREAM_CLIENT_CONNECT, $rContext);
		if ($rSocket === false) {
			return null;
		}
		$a = openssl_x509_parse(stream_context_get_params($rSocket)['options']['ssl']['peer_certificate']);
		fclose($rSocket);

		return ['subject' => $a['subject']['CN'] ?? $a['name'], 'issuer' => $a['issuer']['CN'] ?? $a['issuer']['O'] ?? '', 'end' => date('Y-m-d', $a['validTo_time_t']), 'names' => $a['extensions']['subjectAltName'] ?? ''];
	}
}

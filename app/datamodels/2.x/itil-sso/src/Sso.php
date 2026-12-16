<?php

namespace ItilSuite\Sso;

use Combodo\iTop\Application\Helper\Session;
use DBObject;
use DBObjectSet;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use ItilSuite\Db;
use ItilSuite\ListStore;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use utils;

/**
 * Connexion par OpenID Connect : code d'autorisation avec PKCE, état et nonce à usage unique,
 * jeton d'identité vérifié (signature, émetteur, destinataire, durée).
 */
class Sso
{
	public const MODULE = 'itil-sso';
	private const ALGS = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384'];
	private const TTL = 600;

	public static function Store(): ListStore
	{
		return new ListStore(self::MODULE, 'providers', ['client_secret'], ['issuer', 'client_id']);
	}

	public static function RedirectUri(): string
	{
		return utils::GetAbsoluteUrlModulePage(self::MODULE, 'callback.php');
	}

	public static function Check(array $a): array
	{
		$b = ['id' => (string) ($a['id'] ?? '')];
		foreach (['label', 'issuer', 'client_id', 'client_secret', 'login_claim', 'group_claim'] as $sKey) {
			$b[$sKey] = mb_substr(trim((string) ($a[$sKey] ?? '')), 0, 500);
		}
		$b['issuer'] = rtrim($b['issuer'], '/');
		$b += ['enabled' => (bool) ($a['enabled'] ?? false), 'preset' => in_array($a['preset'] ?? '', ['entra', 'google', 'keycloak', 'other'], true) ? $a['preset'] : 'other', 'create' => (bool) ($a['create'] ?? false), 'link_local' => (bool) ($a['link_local'] ?? false), 'org_id' => (int) ($a['org_id'] ?? 0), 'language' => ($a['language'] ?? '') === 'EN US' ? 'EN US' : 'FR FR'];
		$b['domains'] = array_values(array_unique(array_filter(array_map(static fn ($s) => strtolower(trim((string) $s, " @\t")), (array) ($a['domains'] ?? [])))));
		$b['label'] !== '' && $b['client_id'] !== '' || throw new UserError(Ui::T('Indiquez un nom et l\'identifiant client.', 'Give a name and the client ID.'));
		preg_match('#^https://[^\s?\#]+$#', $b['issuer']) || preg_match('#^http://(localhost|127\.0\.0\.1|host\.docker\.internal)(:\d+)?(/[^\s?\#]*)?$#', $b['issuer']) || throw new UserError(Ui::T('L\'émetteur doit être une adresse https.', 'The issuer must be an https address.'));
		$b['login_claim'] = preg_match('/^[A-Za-z0-9_:.\/\-]+$/', $b['login_claim']) ? $b['login_claim'] : 'email';
		// Dans un annuaire Entra qu'il contrôle, chacun écrit l'adresse e-mail qu'il veut : seul le vôtre peut être cru
		!preg_match('#/(common|organizations|consumers)/#', $b['issuer'].'/') || throw new UserError(Ui::T('Indiquez l\'identifiant de votre annuaire Entra à la place de « common » ou « organizations ».', 'Give your Entra tenant ID instead of "common" or "organizations".'));
		$b['domains'] !== [] || !preg_match('#accounts\.google\.com#', $b['issuer']) || throw new UserError(Ui::T('Cet émetteur accepte des comptes du monde entier : indiquez les domaines de votre entreprise.', 'This issuer accepts accounts from anywhere: give your company domains.'));
		$aKnown = array_column(Db::Rows('SELECT URP_Profiles', ['name'], [], 100), 'name');
		$fnProfiles = static fn ($l) => array_values(array_intersect($aKnown, array_map('strval', (array) $l)));
		$b['profiles'] = $fnProfiles($a['profiles'] ?? []);
		$b['groups'] = [];
		foreach (array_slice((array) ($a['groups'] ?? []), 0, 50) as $g) {
			$sName = mb_substr(trim((string) ($g['name'] ?? '')), 0, 250);
			$sName !== '' && ($aProfiles = $fnProfiles($g['profiles'] ?? [])) !== [] && $b['groups'][] = ['name' => $sName, 'profiles' => $aProfiles];
		}
		if ($b['create']) {
			MetaModel::GetObject('Organization', $b['org_id'], false, true) !== null || throw new UserError(Ui::T('Choisissez l\'organisation des comptes créés.', 'Choose the organization of created accounts.'));
			$b['profiles'] !== [] || $b['groups'] !== [] || throw new UserError(Ui::T('Choisissez au moins un profil pour les comptes créés.', 'Choose at least one profile for created accounts.'));
		}

		return $b;
	}

	private static function Http(string $sUrl, ?array $aPost = null): array
	{
		$r = curl_init($sUrl);
		curl_setopt_array($r, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS_STR => 'https,http', CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_MAXFILESIZE => 1048576]);
		$aPost !== null && curl_setopt($r, CURLOPT_POSTFIELDS, http_build_query($aPost));
		$s = curl_exec($r);
		$iCode = (int) curl_getinfo($r, CURLINFO_RESPONSE_CODE);
		$s !== false || throw new UserError(Ui::T('Fournisseur injoignable : ', 'Provider unreachable: ').curl_error($r));
		$a = json_decode((string) $s, true);
		if ($iCode !== 200 || !is_array($a)) {
			throw new UserError(Ui::T("Le fournisseur a répondu $iCode : ", "The provider answered $iCode: ").mb_substr((string) ($a['error_description'] ?? $a['error'] ?? 'réponse illisible'), 0, 250));
		}

		return $a;
	}

	/** Adresses et clés du fournisseur, gardées une heure */
	public static function Discover(string $sIssuer, bool $bFresh = false): array
	{
		$sFile = \ItilBrand::Dir().'/sso-'.hash('sha256', $sIssuer).'.json';
		$a = $bFresh || @filemtime($sFile) < time() - 3600 ? null : json_decode((string) @file_get_contents($sFile), true);
		if (!is_array($a)) {
			$m = self::Http($sIssuer.'/.well-known/openid-configuration');
			foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $sKey) {
				is_string($m[$sKey] ?? null) || throw new UserError(Ui::T("Cette adresse n'est pas celle d'un fournisseur OpenID Connect ($sKey manque).", "This address is not an OpenID Connect provider ($sKey missing)."));
			}
			$a = ['issuer' => $m['issuer'], 'authorize' => $m['authorization_endpoint'], 'token' => $m['token_endpoint'], 'keys' => self::Http($m['jwks_uri'])];
			is_dir(\ItilBrand::Dir()) || mkdir(\ItilBrand::Dir(), 0750, true);
			file_put_contents($sFile, json_encode($a), LOCK_EX);
		}

		return $a;
	}

	private static function B64(string $s): string
	{
		return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
	}

	/** Seul un chemin de cette application est accepté comme retour */
	public static function Local(string $sTo): string
	{
		return preg_match('#^/(?![/\\\\])[^\x00-\x1f\\\\]{0,1500}$#', $sTo) ? $sTo : '';
	}

	public static function Start(string $sId, string $sTo): string
	{
		$a = self::Store()->Get($sId);
		$a['enabled'] || throw new UserError(Ui::T('Cette connexion est désactivée.', 'This sign-in is disabled.'));
		$m = self::Discover($a['issuer']);
		$aFlow = ['id' => $sId, 'state' => self::B64(random_bytes(24)), 'nonce' => self::B64(random_bytes(24)), 'verifier' => self::B64(random_bytes(48)), 'to' => self::Local($sTo), 'at' => time()];
		// Plusieurs onglets peuvent attendre leur réponse en même temps
		$aFlows = array_slice(array_filter((array) Session::Get('itil_sso_flows', []), static fn ($f) => $f['at'] > time() - self::TTL), -4);
		$aFlows[] = $aFlow;
		Session::Set('itil_sso_flows', $aFlows);

		return $m['authorize'].(str_contains($m['authorize'], '?') ? '&' : '?').http_build_query(['response_type' => 'code', 'client_id' => $a['client_id'], 'redirect_uri' => self::RedirectUri(), 'scope' => 'openid email profile', 'state' => $aFlow['state'], 'nonce' => $aFlow['nonce'], 'code_challenge' => self::B64(hash('sha256', $aFlow['verifier'], true)), 'code_challenge_method' => 'S256']);
	}

	/** @return array{0: string, 1: string} identifiant de connexion et page de retour */
	public static function Finish(array $aQuery): array
	{
		$aFlows = (array) Session::Get('itil_sso_flows', []);
		$aFlow = null;
		foreach ($aFlows as $i => $f) {
			if ($f['at'] > time() - self::TTL && hash_equals($f['state'], (string) ($aQuery['state'] ?? ''))) {
				$aFlow = $f;
				unset($aFlows[$i]);
			}
		}
		Session::Set('itil_sso_flows', array_values($aFlows));
		$aFlow !== null || throw new UserError(Ui::T('Cette connexion a expiré. Recommencez depuis la page de connexion.', 'This sign-in has expired. Start again from the login page.'));
		isset($aQuery['code']) || throw new UserError(Ui::T('Le fournisseur a refusé la connexion : ', 'The provider refused the sign-in: ').mb_substr((string) ($aQuery['error_description'] ?? $aQuery['error'] ?? ''), 0, 250));
		$a = self::Store()->Get($aFlow['id']);
		$m = self::Discover($a['issuer']);
		$r = self::Http($m['token'], array_filter(['grant_type' => 'authorization_code', 'code' => (string) $aQuery['code'], 'redirect_uri' => self::RedirectUri(), 'client_id' => $a['client_id'], 'client_secret' => $a['client_secret'], 'code_verifier' => $aFlow['verifier']], static fn ($s) => $s !== ''));
		$c = self::Verify($a, $m, (string) ($r['id_token'] ?? ''), $aFlow['nonce']);

		return [self::Login($a, $c), $aFlow['to']];
	}

	private static function Verify(array $a, array $m, string $sToken, string $sNonce): array
	{
		$aHead = json_decode((string) base64_decode(strtr(explode('.', $sToken)[0], '-_', '+/')), true);
		in_array($aHead['alg'] ?? '', self::ALGS, true) || throw new UserError(Ui::T('Jeton d\'identité non signé ou signé d\'une façon refusée.', 'Identity token unsigned or signed in a refused way.'));
		if (!in_array($aHead['kid'] ?? null, array_column($m['keys']['keys'] ?? [], 'kid'), true)) {
			$m = self::Discover($a['issuer'], true); // clés renouvelées chez le fournisseur
		}
		JWT::$leeway = 90;
		try {
			$aKeys = JWK::parseKeySet(['keys' => array_values(array_filter($m['keys']['keys'] ?? [], static fn ($k) => ($k['use'] ?? 'sig') === 'sig' && in_array($k['kty'] ?? '', ['RSA', 'EC'], true)))], $aHead['alg']);
			$c = json_decode(json_encode(JWT::decode($sToken, $aKeys)), true);
		} catch (\Throwable $e) {
			\IssueLog::Warning('Connexion unique, jeton refusé : '.$e->getMessage());
			throw new UserError(Ui::T('Jeton d\'identité refusé.', 'Identity token refused.'));
		}
		$aAudience = (array) ($c['aud'] ?? []);
		$bOk = ($c['iss'] ?? '') === $m['issuer'] && in_array($a['client_id'], $aAudience, true) && (count($aAudience) === 1 || ($c['azp'] ?? '') === $a['client_id']) && isset($c['exp'], $c['sub']) && hash_equals($sNonce, (string) ($c['nonce'] ?? ''));
		$bOk || throw new UserError(Ui::T('Jeton d\'identité destiné à une autre application.', 'Identity token meant for another application.'));

		return $c;
	}

	/** Compte correspondant, créé au besoin */
	private static function Login(array $a, array $c): string
	{
		$sLogin = trim((string) ($c[$a['login_claim']] ?? ''));
		$sEmail = strtolower(trim((string) ($c['email'] ?? '')));
		$sLogin !== '' && mb_strlen($sLogin) <= 250 || throw new UserError(Ui::T("Le fournisseur ne transmet pas « {$a['login_claim']} ».", "The provider does not send \"{$a['login_claim']}\"."));
		// Une adresse que le fournisseur n'a pas vérifiée ne prouve rien
		if (array_key_exists('email_verified', $c) && filter_var($c['email_verified'], FILTER_VALIDATE_BOOL) === false && ($a['login_claim'] === 'email' || $a['domains'] !== [])) {
			throw new UserError(Ui::T('Adresse e-mail non vérifiée par le fournisseur.', 'Email address not verified by the provider.'));
		}
		if ($a['domains'] !== []) {
			$sDomain = strtolower(substr((string) strrchr($sEmail !== '' ? $sEmail : $sLogin, '@'), 1));
			in_array($sDomain, $a['domains'], true) || throw new UserError(Ui::T('Ce compte n\'appartient pas à un domaine accepté.', 'This account is not from an accepted domain.'));
		}
		$aGroups = array_map('strval', (array) ($c[$a['group_claim']] ?? []));
		$aProfiles = [];
		foreach ($a['groups'] as $g) {
			in_array($g['name'], $aGroups, true) && $aProfiles = array_merge($aProfiles, $g['profiles']);
		}
		$aProfiles = array_values(array_unique($aProfiles ?: $a['profiles']));
		$oMutex = new \iTopMutex('itil-sso-'.hash('sha256', mb_strtolower($sLogin)));
		$oMutex->Lock();
		try {
			$oUser = Db::One('SELECT User WHERE login = :l', ['l' => $sLogin]);
			if ($oUser === null) {
				$a['create'] && $aProfiles !== [] || throw new UserError(Ui::T("Aucun compte « $sLogin » ici. Demandez-le à votre administrateur.", "No \"$sLogin\" account here. Ask your administrator."));
				\CMDBObject::SetTrackInfo(Ui::T('Première connexion avec ', 'First sign-in with ').$a['label']);
				$oUser = MetaModel::NewObject('UserExternal', ['login' => $sLogin, 'language' => $a['language'], 'contactid' => self::Person($a, $c, $sLogin, $sEmail)->GetKey(), 'status' => 'enabled']);
				self::SetProfiles($oUser, $aProfiles, $a['label']);
				$oUser->DBInsert();

				return $sLogin;
			}
			// La base ignore les accents : « admìn » ne doit pas ouvrir le compte « admin »
			mb_strtolower((string) $oUser->Get('login')) === mb_strtolower($sLogin) || throw new UserError(Ui::T('Ce compte n\'existe pas ici.', 'This account does not exist here.'));
			$oUser->Get('status') === 'enabled' || throw new UserError(Ui::T('Ce compte est désactivé.', 'This account is disabled.'));
			// Le fournisseur ne prend la main sur un compte à mot de passe local que si l'administrateur l'a voulu
			!$oUser instanceof \UserLocal || $a['link_local'] || throw new UserError(Ui::T('Ce compte se connecte avec son mot de passe local.', 'This account signs in with its local password.'));
			if ($oUser instanceof \UserExternal && $a['groups'] !== []) {
				// Sorti de tous les groupes : ses anciens droits ne doivent pas lui rester
				$aProfiles !== [] || throw new UserError(Ui::T('Aucun de vos groupes n\'ouvre cette application.', 'None of your groups opens this application.'));
				$aNow = [];
				$oLinks = $oUser->Get('profile_list');
				while ($o = $oLinks->Fetch()) {
					$aNow[] = $o->Get('profile');
				}
				if (array_diff($aNow, $aProfiles) !== [] || array_diff($aProfiles, $aNow) !== []) {
					\CMDBObject::SetTrackInfo(Ui::T('Groupes transmis par ', 'Groups sent by ').$a['label']);
					self::SetProfiles($oUser, $aProfiles, $a['label']);
					$oUser->DBUpdate();
				}
			}

			return $oUser->Get('login');
		} finally {
			$oMutex->Unlock();
		}
	}

	private static function SetProfiles(DBObject $oUser, array $aProfiles, string $sWhy): void
	{
		$oLinks = new \ormLinkSet('UserExternal', 'profile_list', DBObjectSet::FromScratch('URP_UserProfile'));
		foreach ($aProfiles as $sName) {
			$oLinks->AddItem(MetaModel::NewObject('URP_UserProfile', ['profileid' => Db::One('SELECT URP_Profiles WHERE name = :n', ['n' => $sName])->GetKey(), 'reason' => $sWhy]));
		}
		$oUser->Set('profile_list', $oLinks);
	}

	private static function Person(array $a, array $c, string $sLogin, string $sEmail): DBObject
	{
		if ($sEmail !== '') {
			$aFound = Db::Set('SELECT Person WHERE email = :e', ['e' => $sEmail])->ToArray();
			$o = count($aFound) === 1 ? reset($aFound) : null;
			// Une personne déjà reliée à un compte n'est pas partagée : le second verrait les tickets du premier
			if ($o !== null && Db::One('SELECT User WHERE contactid = :p', ['p' => $o->GetKey()]) === null) {
				return $o;
			}
		}
		$o = MetaModel::NewObject('Person', ['name' => mb_substr(trim((string) ($c['family_name'] ?? '')) ?: (trim((string) ($c['name'] ?? '')) ?: $sLogin), 0, 100), 'first_name' => mb_substr(trim((string) ($c['given_name'] ?? '')) ?: '-', 0, 100), 'email' => $sEmail, 'org_id' => $a['org_id']]);
		$o->DBInsert();

		return $o;
	}
}

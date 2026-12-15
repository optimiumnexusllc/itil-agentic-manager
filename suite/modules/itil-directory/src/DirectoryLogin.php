<?php

namespace ItilSuite\Directory;

use AbstractLoginFSMExtension;
use Combodo\iTop\Application\Helper\Session;
use DBObjectSearch;
use DBObjectSet;
use LoginWebPage;
use utils;

/** Première connexion d'une personne de l'annuaire : son compte est créé juste avant le contrôle habituel du mot de passe */
class DirectoryLogin extends AbstractLoginFSMExtension
{
	public function ListSupportedLoginModes()
	{
		return ['before'];
	}

	/**
	 * Avant authentification, n'importe qui peut provoquer un appel à l'annuaire : on le limite,
	 * pour ne pas occuper le serveur ni faire verrouiller des comptes par des essais répétés.
	 */
	private static function Allowed(string $sLogin): bool
	{
		if (!function_exists('apcu_inc') || !apcu_enabled()) {
			return true;
		}
		foreach ([['login-'.hash('sha256', mb_strtolower($sLogin)), 4, 900], ['ip-'.($_SERVER['REMOTE_ADDR'] ?? ''), 60, 60]] as [$sKey, $iMax, $iSeconds]) {
			apcu_add("itil-jit-$sKey", 0, $iSeconds);
			if (apcu_inc("itil-jit-$sKey") > $iMax) {
				return false;
			}
		}

		return true;
	}

	protected function OnCheckCredentials(&$iErrorCode)
	{
		if (Session::Get('login_mode') === 'form') {
			$sLogin = trim((string) utils::ReadPostedParam('auth_user', '', 'raw_data'));
			$sPassword = (string) utils::ReadPostedParam('auth_pwd', '', 'raw_data');
			if ($sLogin !== '' && strlen($sLogin) <= 250 && $sPassword !== '' && DirectoryStore::All() !== []) {
				$oSearch = DBObjectSearch::FromOQL('SELECT User WHERE login = :login');
				$oSearch->AllowAllData();
				if ((new DBObjectSet($oSearch, [], ['login' => $sLogin]))->Count() === 0 && self::Allowed($sLogin)) {
					// Deux connexions simultanées de la même personne ne créent qu'un compte
					$oMutex = new \iTopMutex('itil-jit-'.hash('sha256', mb_strtolower($sLogin)));
					if ($oMutex->TryLock()) {
						try {
							if ((new DBObjectSet($oSearch, [], ['login' => $sLogin]))->Count() === 0) {
								DirectorySynchronizer::Provision($sLogin, $sPassword);
							}
						} finally {
							$oMutex->Unlock();
						}
					}
				}
			}
		}

		return LoginWebPage::LOGIN_FSM_CONTINUE;
	}
}

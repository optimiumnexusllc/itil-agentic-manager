<?php

namespace ItilSuite\Sso;

use AbstractLoginFSMExtension;
use Combodo\iTop\Application\Helper\Session;
use iLoginUIExtension;
use ItilSuite\Ui;
use LoginBlockExtension;
use LoginTwigContext;
use LoginWebPage;
use utils;

/**
 * Ouvre la session préparée par callback.php et ajoute les boutons à la page de connexion.
 * Le mode « before » évite d'avoir à modifier allowed_login_types : l'activation se fait dans la page de réglages.
 */
class SsoLogin extends AbstractLoginFSMExtension implements iLoginUIExtension
{
	public const MODE = 'itil-sso';

	public function ListSupportedLoginModes()
	{
		return ['before'];
	}

	protected function OnModeDetection(&$iErrorCode)
	{
		// Le démarrage de la connexion efface le mode : on le repose d'après le drapeau laissé par callback.php
		if (Session::Get('itil_sso_login', '') !== '') {
			Session::Set('login_mode', self::MODE);
		}

		return LoginWebPage::LOGIN_FSM_CONTINUE;
	}

	protected function OnCheckCredentials(&$iErrorCode)
	{
		// Seul callback.php pose ce drapeau, après vérification du jeton ; il ne sert qu'une fois
		if (Session::Get('login_mode') === self::MODE && Session::Get('itil_sso_login', '') === '') {
			$iErrorCode = LoginWebPage::EXIT_CODE_WRONGCREDENTIALS;

			return LoginWebPage::LOGIN_FSM_ERROR;
		}

		return LoginWebPage::LOGIN_FSM_CONTINUE;
	}

	protected function OnCredentialsOK(&$iErrorCode)
	{
		if (Session::Get('login_mode') === self::MODE) {
			$sLogin = (string) Session::Get('itil_sso_login', '');
			Session::Unset('itil_sso_login');
			LoginWebPage::OnLoginSuccess($sLogin, 'any', self::MODE);
		}

		return LoginWebPage::LOGIN_FSM_CONTINUE;
	}

	protected function OnError(&$iErrorCode)
	{
		if (Session::Get('login_mode') === self::MODE) {
			Session::Unset('login_mode');
			Session::Unset('itil_sso_login');
		}

		return LoginWebPage::LOGIN_FSM_CONTINUE;
	}

	protected function OnConnected(&$iErrorCode)
	{
		if (Session::Get('login_mode') === self::MODE) {
			Session::Set('can_logoff', true);

			return LoginWebPage::CheckLoggedUser($iErrorCode);
		}

		return LoginWebPage::LOGIN_FSM_CONTINUE;
	}

	public function GetTwigContext()
	{
		$aButtons = [];
		foreach (Sso::Store()->All() as $a) {
			if ($a['enabled']) {
				$aButtons[] = ['label' => Ui::T('Continuer avec ', 'Continue with ').$a['label'], 'url' => utils::GetAbsoluteUrlModulePage(Sso::MODULE, 'start.php', ['provider' => $a['id'], 'to' => Sso::Local((string) ($_SERVER['REQUEST_URI'] ?? ''))])];
			}
		}
		if ($aButtons === []) {
			return null;
		}
		$oContext = new LoginTwigContext();
		$oContext->SetLoaderPath(APPROOT.'env-'.utils::GetCurrentEnvironment().'/itil-sso/view');
		$oContext->AddBlockExtension('login_sso_buttons', new LoginBlockExtension('buttons.html.twig', ['aButtons' => $aButtons]));

		return $oContext;
	}
}

<?php

/** Retour du fournisseur : le jeton vérifié, la session est ouverte au nom de la personne */

use Combodo\iTop\Application\Helper\Session;
use ItilSuite\Sso\Sso;
use ItilSuite\Sso\SsoLogin;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
try {
	UserRights::Login('svc-scheduler'); // pour créer le compte ; cette identité ne va pas dans la session
	[$sLogin, $sTo] = Sso::Finish($_GET);
	LoginWebPage::ResetSession();
	Session::RegenerateId();
	Session::Set('login_mode', SsoLogin::MODE);
	Session::Set('itil_sso_login', $sLogin);
	header('Location: '.($sTo !== '' ? $sTo : utils::GetAbsoluteUrlAppRoot().'pages/UI.php'), true, 302);
} catch (UserError $e) {
	require __DIR__.'/refused.php';
} catch (Throwable $e) {
	IssueLog::Error('Connexion unique : '.$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
	$e = new UserError(\ItilSuite\Ui::T('Erreur interne, voir le journal de l\'application.', 'Internal error, see the application log.'));
	require __DIR__.'/refused.php';
}

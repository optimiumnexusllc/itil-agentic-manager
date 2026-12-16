<?php

/** Page d'état. Ouverte sans compte seulement si l'administrateur l'a décidé, et alors limitée aux annonces faites à tous */

use ItilSuite\Services\Notices;
use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
$bPublic = Notices::Settings()['public'];
$iOrg = 0;
$bLogged = false;
if (!$bPublic) {
	LoginWebPage::DoLoginEx();
	$oMe = UserRights::GetContactObject();
	$iOrg = $oMe !== null ? (int) $oMe->Get('org_id') : 0;
	$bLogged = true;
}
$a = Notices::Page($iOrg);
if (($_GET['format'] ?? '') === 'json') {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: max-age=30');
	die(json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
Ui::Standalone(Ui::T('État des services', 'Service status'), 'itil-services', 'assets/status.js', ['status' => $a], [], '<div id="its-app"></div>', $bLogged);

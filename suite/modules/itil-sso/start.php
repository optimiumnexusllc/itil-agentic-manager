<?php

/** Départ vers le fournisseur d'identité */

use ItilSuite\Sso\Sso;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
header('Cache-Control: no-store');
try {
	header('Location: '.Sso::Start((string) ($_GET['provider'] ?? ''), (string) ($_GET['to'] ?? '')), true, 302);
} catch (UserError $e) {
	require __DIR__.'/refused.php';
}

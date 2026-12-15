<?php

/** Réinitialise le mot de passe d'un compte local ; le nouveau mot de passe est lu sur l'entrée standard. */

declare(strict_types=1);

$sPassword = rtrim((string) stream_get_contents(STDIN), "\r\n");
require_once __DIR__.'/account.php';

$oUser = FindLocalUser($argv[1] ?? '');
if ($oUser === null) {
	fwrite(STDERR, "Compte local introuvable : {$argv[1]}\n");
	exit(1);
}
if ($sPassword === '') {
	fwrite(STDERR, "Mot de passe vide refusé\n");
	exit(1);
}
$oUser->Set('password', $sPassword);
$oUser->Set('status', 'enabled');
try {
	SaveUser($oUser, 'Réinitialisation par itilctl');
} catch (Exception $e) {
	fwrite(STDERR, $e->getMessage()."\n");
	exit(1);
}
echo "Mot de passe modifié pour {$argv[1]}\n";

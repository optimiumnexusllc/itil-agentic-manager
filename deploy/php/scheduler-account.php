<?php

/**
 * Compte de service des tâches planifiées. cron.php exige un compte administrateur : un compte dédié
 * évite que l'ordonnanceur s'arrête quand l'administrateur change son propre mot de passe.
 * Le mot de passe est renouvelé à chaque démarrage et n'est lisible que par www-data et root.
 */

declare(strict_types=1);

require_once __DIR__.'/account.php';

const SERVICE_LOGIN = 'svc-scheduler';
$sPassword = 'Aa1-'.bin2hex(random_bytes(24));

$oUser = FindLocalUser(SERVICE_LOGIN);
if ($oUser === null) {
	$oUser = MetaModel::NewObject('UserLocal', ['login' => SERVICE_LOGIN, 'language' => getenv('APP_LANGUAGE') ?: 'EN US']);
	$oProfile = MetaModel::GetObjectFromOQL('SELECT URP_Profiles WHERE name = :name', ['name' => ADMIN_PROFILE_NAME], true);
	$oLinks = new ormLinkSet(UserLocal::class, 'profile_list', DBObjectSet::FromScratch(URP_UserProfile::class));
	$oLinks->AddItem(MetaModel::NewObject('URP_UserProfile', ['profileid' => $oProfile->GetKey(), 'reason' => 'Tâches planifiées']));
	$oUser->Set('profile_list', $oLinks);
}
$oUser->Set('password', $sPassword);
$oUser->Set('expiration', UserLocal::EXPIRE_NEVER);
$oUser->Set('status', 'enabled');
SaveUser($oUser, 'Compte de service des tâches planifiées');

$sFile = '/var/lib/itil/scheduler.params'; // hors de la racine web, exigé par utils::UseParamFile
$iMask = umask(0077);
file_put_contents("$sFile.new", 'auth_user='.SERVICE_LOGIN."\nauth_pwd=$sPassword\n");
rename("$sFile.new", $sFile);
umask($iMask);

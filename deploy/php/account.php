<?php

/** Fonctions communes aux outils qui gèrent des comptes locaux. */

declare(strict_types=1);

require_once '/var/www/itil/approot.inc.php';
require_once APPROOT.'application/application.inc.php';
require_once APPROOT.'application/startup.inc.php';

function FindLocalUser(string $sLogin): ?UserLocal
{
	$oSearch = DBObjectSearch::FromOQL('SELECT UserLocal WHERE login = :login');
	$oSearch->AllowAllData();

	return (new DBObjectSet($oSearch, [], ['login' => $sLogin]))->Fetch();
}

function SaveUser(UserLocal $oUser, string $sReason): void
{
	CMDBObject::SetTrackInfo($sReason);
	$oUser->AllowWrite(true);
	$oUser->DBWrite();
}

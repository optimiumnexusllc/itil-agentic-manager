<?php

/** Découverte du réseau depuis la ligne de commande. Usage : discovery.php on|off|collector <nom> */

declare(strict_types=1);

require_once '/opt/itil/deploy/php/account.php';

use ItilSuite\Config;
use ItilSuite\Discovery\Settings;

UserRights::Login('svc-scheduler');
CMDBObject::SetTrackInfo('itilctl discovery');
switch ($argv[1] ?? '') {
	case 'on':
	case 'off':
		Config::Save([Settings::MODULE => ['enabled' => $argv[1] === 'on']]);
		echo $argv[1] === 'on' ? "Découverte activée.\n" : "Découverte arrêtée.\n";
		break;
	case 'collector':
		// Les actifs reviennent à l'organisation la plus ancienne, modifiable ensuite sur la fiche du collecteur
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE status = 'active'"), ['id' => true]);
		$oOrg = $oSet->Fetch();
		if ($oOrg === null) {
			fwrite(STDERR, "Aucune organisation active.\n");
			exit(1);
		}
		echo Settings::CreateCollector((string) ($argv[2] ?? 'local'), (int) $oOrg->GetKey())['token'], "\n";
		break;
	default:
		fwrite(STDERR, "Usage : discovery.php on|off|collector <nom>\n");
		exit(2);
}

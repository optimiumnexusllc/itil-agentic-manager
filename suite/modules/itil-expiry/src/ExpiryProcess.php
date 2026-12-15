<?php

namespace ItilSuite\Expiry;

use CMDBObject;
use iBackgroundProcess;
use ItilSuite\Config;

/** Tâche planifiée : contrôle des certificats puis envoi des rappels, une fois l'heure d'envoi atteinte */
class ExpiryProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 900;
	}

	public function Process($iUnixTimeLimit)
	{
		if (!Config::Get('itil-expiry', 'enabled', true)) {
			return 'désactivé';
		}
		CMDBObject::SetTrackInfo('Échéances');
		$iChecked = CertificateProbe::Refresh(min($iUnixTimeLimit, time() + 120));
		if ((int) date('G') < (int) Config::Get('itil-expiry', 'send_hour', 7)) {
			return "$iChecked certificat(s) contrôlé(s)";
		}
		$a = (new ExpiryEngine())->Run($iUnixTimeLimit);

		return "$iChecked certificat(s) contrôlé(s), {$a['sent']} rappel(s) envoyé(s), {$a['failed']} échec(s)";
	}
}

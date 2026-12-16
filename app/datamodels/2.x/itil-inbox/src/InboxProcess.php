<?php

namespace ItilSuite\Inbox;

use iBackgroundProcess;
use ItilSuite\Config;

/** Relève toutes les boîtes actives, chaque minute */
class InboxProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 60;
	}

	public function Process($iUnixTimeLimit)
	{
		$aOut = [];
		foreach (Inbox::Store()->All() as $aBox) {
			if (!$aBox['enabled'] || time() > $iUnixTimeLimit) {
				continue;
			}
			$sFile = \ItilBrand::Dir().'/inbox-'.$aBox['id'].'.json';
			try {
				$i = Inbox::Collect($aBox);
				$aOut[] = "{$aBox['label']} : $i";
				$aState = ['at' => time(), 'error' => ''];
			} catch (\Throwable $e) {
				$aOut[] = "{$aBox['label']} : ".$e->getMessage();
				$aState = ['at' => time(), 'error' => $e->getMessage()];
			}
			is_dir(\ItilBrand::Dir()) || mkdir(\ItilBrand::Dir(), 0750, true);
			file_put_contents($sFile, json_encode($aState), LOCK_EX);
		}

		return implode(' | ', $aOut) ?: 'aucune boîte active';
	}
}

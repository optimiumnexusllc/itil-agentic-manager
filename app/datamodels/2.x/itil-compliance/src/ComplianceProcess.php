<?php

namespace ItilSuite\Compliance;

use iBackgroundProcess;
use ItilSuite\Db;
use ItilSuite\Mail;
use ItilSuite\Ui;
use MetaModel;

/** Rappelle les échéances de signalement et conserve un relevé daté chaque mois */
class ComplianceProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 600;
	}

	public function Process($iUnixTimeLimit)
	{
		$i = 0;
		$aLabels = ['early_at' => Ui::T('alerte précoce', 'early warning'), 'notified_at' => Ui::T('notification', 'notification'), 'final_at' => Ui::T('rapport final', 'final report')];
		$aBefore = ['early_at' => 6 * 3600, 'notified_at' => 12 * 3600, 'final_at' => 5 * 86400];
		$aTo = preg_split('/[\s,;]+/', Compliance::Settings()['emails'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
		foreach (Db::Set('SELECT SignificantIncident WHERE ISNULL(final_at)')->ToArray() as $o) {
			$aDone = array_filter(explode(',', (string) $o->Get('reminded')));
			foreach (Compliance::Clock($o) as $sStep => $a) {
				if ($a['done'] !== null || $a['due'] === null) {
					continue;
				}
				$iLeft = strtotime($a['due']) - time();
				$sMark = $sStep.($iLeft < 0 ? '-late' : '');
				if ($aTo === [] || $iLeft > $aBefore[$sStep] || in_array($sMark, $aDone, true)) {
					continue;
				}
				$oTicket = MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true);
				$sDue = date(Ui::T('d/m/Y à H:i', 'Y-m-d H:i'), strtotime($a['due']));
				$sTitle = $oTicket?->Get('ref').' : '.$aLabels[$sStep].' '.($iLeft < 0 ? Ui::T('en retard', 'overdue') : Ui::T('à envoyer', 'to send'));
				if (Mail::Send($aTo, $sTitle, Mail::Layout($sTitle, '<p>'.Ui::E((string) $oTicket?->Get('title')).'</p><p>'.Ui::E(Ui::T("Échéance : $sDue. Notez ensuite l'envoi dans la page Conformité et risques.", "Deadline: $sDue. Then record the sending in the Compliance and risks page.")).'</p>', Ui::T('Ouvrir', 'Open'), Ui::PageUrl(Compliance::MODULE, 'index.php'))) === null) {
					$aDone[] = $sMark;
					$o->Set('reminded', implode(',', $aDone));
					$o->DBWrite();
					$i++;
				}
			}
		}
		if (Ui::Count('SELECT ComplianceControl') > 0 && Ui::Count("SELECT ComplianceEvidence WHERE kind = 'measure' AND collected_at > :d", ['d' => date('Y-m-01 00:00:00')]) === 0) {
			Compliance::Snapshot(Ui::T('relevé mensuel', 'monthly reading'));
		}

		return "$i rappel(s)";
	}
}

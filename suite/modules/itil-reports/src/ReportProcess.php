<?php

namespace ItilSuite\Reports;

use iBackgroundProcess;
use ItilSuite\Db;
use ItilSuite\Mail;
use ItilSuite\Ui;
use MetaModel;

/** Envoie le bilan du mois écoulé au jour choisi, une seule fois par destinataire et par mois */
class ReportProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 1800;
	}

	public function Process($iUnixTimeLimit)
	{
		$i = 0;
		$sMonth = date('Y-m', strtotime('first day of last month'));
		foreach (Report::Store()->All() as $a) {
			if (!$a['enabled'] || $sMonth < $a['since'] || (int) date('j') < $a['day'] || (int) date('G') < 6 || time() > $iUnixTimeLimit) {
				continue;
			}
			$o = Db::One('SELECT ReportDelivery WHERE report_id = :r AND period = :p', ['r' => $a['id'], 'p' => $sMonth]);
			// Un échec est retenté pendant trois jours, au rythme d'un essai par heure
			if ($o !== null && ((string) $o->Get('error') === '' || strtotime((string) $o->Get('sent_at')) > time() - 3600 || (int) date('j') > $a['day'] + 3)) {
				continue;
			}
			self::Send($a, $sMonth, $o);
			$i++;
		}

		return "$i rapport(s)";
	}

	public static function Send(array $a, string $sMonth, ?\DBObject $o = null): ?string
	{
		try {
			$aData = Report::Build($sMonth, $a['org_id']);
			$sTitle = $a['label'].', '.Report::MonthName($sMonth);
			$sError = Mail::Send($a['emails'], $sTitle, Mail::Layout($sTitle, '<p>'.Ui::E(Ui::T("{$aData['opened']} tickets ouverts, {$aData['resolved']} résolus. Le rapport complet est joint.", "{$aData['opened']} tickets opened, {$aData['resolved']} resolved. The full report is attached.")).'</p>'), null, [[self::FileName($sMonth), 'application/pdf', Report::Pdf($aData)]]);
		} catch (\Throwable $e) {
			\IssueLog::Error('Rapport : '.$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
			$sError = $e->getMessage();
		}
		$o ??= MetaModel::NewObject('ReportDelivery', ['report_id' => $a['id'], 'report_label' => $a['label'], 'period' => $sMonth]);
		$o->Set('sent_at', date('Y-m-d H:i:s'));
		$o->Set('recipients', implode(', ', $a['emails']));
		$o->Set('error', (string) $sError);
		$o->DBWrite();

		return $sError;
	}

	public static function FileName(string $sMonth): string
	{
		return Ui::T('rapport', 'report')."-$sMonth.pdf";
	}
}

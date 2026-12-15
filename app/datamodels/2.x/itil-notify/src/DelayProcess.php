<?php

namespace ItilSuite\Notify;

use DBObjectSearch;
use DBObjectSet;
use iBackgroundProcess;
use MetaModel;

/** Alertes différées : ce qui n'a pas bougé depuis un délai donné, avec rappels */
class DelayProcess implements iBackgroundProcess
{
	private const PER_PASS = 200;

	public function GetPeriodicity()
	{
		return 60;
	}

	public function Process($iUnixTimeLimit)
	{
		$i = 0;
		$oTriggers = new DBObjectSet(DBObjectSearch::FromOQL('SELECT TriggerOnDelay'));
		while (time() < $iUnixTimeLimit && ($oTrigger = $oTriggers->Fetch())) {
			try {
				if (self::IsOpen((string) $oTrigger->Get('hours'), time())) {
					$i += self::Run($oTrigger, $iUnixTimeLimit);
				}
			} catch (\Throwable $e) {
				\IssueLog::Error('Alerte différée « '.$oTrigger->Get('description').' » : '.$e->getMessage());
			}
		}

		return "$i rappel(s)";
	}

	/** Plage « jours heures », par exemple « 1-5 08:00-18:00 » ; vide : toujours */
	public static function IsOpen(string $sHours, int $iNow): bool
	{
		if (trim($sHours) === '') {
			return true;
		}
		if (!preg_match('/^([1-7])-([1-7]) (\d\d:\d\d)-(\d\d:\d\d)$/', trim($sHours), $m)) {
			return true;
		}
		$iDay = (int) date('N', $iNow);
		$sTime = date('H:i', $iNow);

		return $iDay >= (int) $m[1] && $iDay <= (int) $m[2] && $sTime >= $m[3] && $sTime < $m[4];
	}

	private static function Run(\DBObject $oTrigger, int $iLimit): int
	{
		$sClass = $oTrigger->Get('target_class');
		$sAtt = $oTrigger->Get('date_attcode');
		if (!MetaModel::IsValidClass($sClass) || !\ItilSuite\Ui::IsDateAttribute($sClass, $sAtt)) {
			throw new \RuntimeException("$sClass.$sAtt n'est pas une date");
		}
		$iDelay = max(1, (int) $oTrigger->Get('delay_minutes')) * 60;
		$oSearch = DBObjectSearch::FromOQL(trim((string) $oTrigger->Get('filter')) ?: "SELECT $sClass");
		$oSearch->AllowAllData();
		$oField = new \FieldExpression($sAtt, $oSearch->GetClassAlias());
		$oSearch->AddConditionExpression(new \BinaryExpression($oField, '<=', new \ScalarExpression(date('Y-m-d H:i:s', time() - $iDelay))));
		if ((string) $oTrigger->Get('since') !== '') {
			// Une alerte créée aujourd'hui ne doit pas déferler sur des années d'historique
			$oSearch->AddConditionExpression(new \BinaryExpression($oField, '>', new \ScalarExpression(date('Y-m-d H:i:s', strtotime((string) $oTrigger->Get('since')) - $iDelay))));
		}
		$iRepeat = max(0, (int) $oTrigger->Get('repeat_minutes')) * 60;
		$iMax = $iRepeat === 0 ? 1 : max(1, (int) $oTrigger->Get('max_times'));
		$i = 0;
		$oSet = new DBObjectSet($oSearch, [$sAtt => true]);
		while ($i < self::PER_PASS && time() < $iLimit && ($oObj = $oSet->Fetch())) {
			$sReference = (string) $oObj->Get($sAtt);
			$oFirings = new DBObjectSet(DBObjectSearch::FromOQL('SELECT NotifyFiring WHERE trigger_id = :t AND object_class = :c AND object_key = :k'), [], ['t' => $oTrigger->GetKey(), 'c' => get_class($oObj), 'k' => $oObj->GetKey()]);
			$oFiring = $oFirings->Fetch() ?? MetaModel::NewObject('NotifyFiring', ['trigger_id' => $oTrigger->GetKey(), 'object_class' => get_class($oObj), 'object_key' => $oObj->GetKey()]);
			$bSame = $oFiring->Get('reference') === $sReference; // l'objet a bougé : on repart de zéro
			$iTimes = $bSame ? (int) $oFiring->Get('times') : 0;
			if ($iTimes >= $iMax || ($iTimes > 0 && time() - strtotime((string) $oFiring->Get('last_at')) < $iRepeat)) {
				continue;
			}
			// Inscrit avant l'envoi : une erreur ne doit pas provoquer un envoi par minute
			$oFiring->Set('object_name', mb_substr($oObj->GetRawName(), 0, 250));
			$oFiring->Set('reference', $sReference);
			$oFiring->Set('times', $iTimes + 1);
			$oFiring->Set('last_at', date('Y-m-d H:i:s'));
			$oFiring->DBWrite();
			$oTrigger->DoActivate($oObj->ToArgs('this'));
			$i++;
		}

		return $i;
	}
}

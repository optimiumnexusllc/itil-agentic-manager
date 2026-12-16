<?php

namespace ItilSuite\Reports;

use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Ui;

/** Prévisions simples et vérifiables : elles ne reposent que sur l'historique des tickets, sans modèle d'IA */
class Forecast
{
	private const MIN_HISTORY = 10;

	/**
	 * Tickets ouverts dont le délai de résolution est menacé. Parmi les tickets comparables déjà résolus et qui
	 * étaient encore ouverts à cet âge, combien ont duré plus longtemps que le délai accordé ?
	 */
	public static function Deadlines(): array
	{
		$aHistory = [];
		$aOpen = [];
		foreach (['Incident', 'UserRequest'] as $sClass) {
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE resolution_date > DATE_SUB(NOW(), INTERVAL 365 DAY)"), ['resolution_date' => false]);
			$oSet->SetLimit(20000);
			$oSet->OptimizeColumnLoad([$oSet->GetClassAlias() => ['start_date', 'resolution_date', 'priority', 'service_id']]);
			while ($o = $oSet->Fetch()) {
				$i = strtotime((string) $o->Get('resolution_date')) - strtotime((string) $o->Get('start_date'));
				foreach (self::Groups($sClass, $o) as $sGroup) {
					$aHistory[$sGroup][] = $i;
				}
			}
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE status NOT IN ('resolved', 'closed', 'rejected', 'pending', 'waiting_for_approval') AND ttr_escalation_deadline > '1990-01-01'"), ['ttr_escalation_deadline' => true]);
			$oSet->SetLimit(2000);
			$aOpen[$sClass] = $oSet->ToArray();
		}
		array_walk($aHistory, static fn (&$a) => sort($a));
		$aOut = [];
		foreach ($aOpen as $sClass => $aTickets) {
			foreach ($aTickets as $o) {
				$iStart = strtotime((string) $o->Get('start_date'));
				$iDeadline = Ui::Timestamp($o->Get('ttr_escalation_deadline'));
				$a = ['ref' => $o->Get('ref'), 'title' => $o->Get('title'), 'url' => Ui::ObjectUrl($sClass, $o->GetKey()), 'deadline' => date('Y-m-d H:i:s', $iDeadline), 'agent' => $o->Get('agent_id_friendlyname'), 'team' => $o->Get('team_id_friendlyname')];
				if ($iDeadline <= time()) {
					$aOut[] = $a + ['late' => true, 'risk' => 100, 'sample' => 0];
					continue;
				}
				foreach (self::Groups($sClass, $o) as $sGroup) {
					$aStill = array_filter($aHistory[$sGroup] ?? [], static fn ($i) => $i > time() - $iStart);
					if (count($aStill) >= self::MIN_HISTORY) {
						$iOver = count(array_filter($aStill, static fn ($i) => $i > $iDeadline - $iStart));
						$aOut[] = $a + ['late' => false, 'risk' => (int) round(100 * ($iOver + 1) / (count($aStill) + 2)), 'sample' => count($aStill)];
						continue 2;
					}
				}
				$aOut[] = $a + ['late' => false, 'risk' => null, 'sample' => 0];
			}
		}
		usort($aOut, static fn ($x, $y) => [$y['late'], $y['risk'] ?? -1, $x['deadline']] <=> [$x['late'], $x['risk'] ?? -1, $y['deadline']]);

		return $aOut;
	}

	/** Du plus précis au plus large : on élargit seulement quand l'historique manque */
	private static function Groups(string $sClass, \DBObject $o): array
	{
		return ["$sClass/{$o->Get('priority')}/{$o->Get('service_id')}", "$sClass/{$o->Get('priority')}", $sClass];
	}

	/** Tickets par semaine sur six mois, et les quatre semaines à venir d'après la tendance des douze dernières */
	public static function Volume(): array
	{
		$iMonday = strtotime('monday this week');
		$aWeeks = array_fill(0, 26, 0);
		foreach (['Incident', 'UserRequest'] as $sClass) {
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE start_date >= :a AND start_date < :b"), [], ['a' => date('Y-m-d', strtotime('-26 weeks', $iMonday)), 'b' => date('Y-m-d', $iMonday)]);
			$oSet->OptimizeColumnLoad([$oSet->GetClassAlias() => ['start_date']]);
			while ($o = $oSet->Fetch()) {
				$i = 25 - (int) floor(($iMonday - 1 - strtotime((string) $o->Get('start_date'))) / 604800);
				isset($aWeeks[$i]) && $aWeeks[$i]++;
			}
		}
		$aLabels = array_map(static fn ($i) => date('Y-m-d', strtotime(($i - 26).' weeks', $iMonday)), range(0, 29));
		$aKnown = array_slice($aWeeks, -12);
		if (count(array_filter($aKnown)) < 8) {
			return ['labels' => $aLabels, 'weeks' => $aWeeks, 'next' => [], 'margin' => 0];
		}
		$n = count($aKnown);
		$fX = ($n - 1) / 2;
		$fY = array_sum($aKnown) / $n;
		$fSlope = array_sum(array_map(static fn ($i, $y) => ($i - $fX) * ($y - $fY), array_keys($aKnown), $aKnown)) / array_sum(array_map(static fn ($i) => ($i - $fX) ** 2, array_keys($aKnown)));
		$fError = sqrt(array_sum(array_map(static fn ($i, $y) => ($y - $fY - $fSlope * ($i - $fX)) ** 2, array_keys($aKnown), $aKnown)) / ($n - 2));

		return ['labels' => $aLabels, 'weeks' => $aWeeks, 'next' => array_map(static fn ($i) => max(0, (int) round($fY + $fSlope * ($n + $i - $fX))), range(0, 3)), 'margin' => (int) ceil(2 * $fError)];
	}
}

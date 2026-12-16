<?php

namespace ItilSuite\Reports;

use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\ListStore;
use ItilSuite\Pdf;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Bilan d'un mois. Toutes les requêtes suivent les droits de la personne connectée */
class Report
{
	public const MODULE = 'itil-reports';
	private const MAX = 50000;

	public static function Store(): ListStore
	{
		return new ListStore(self::MODULE, 'schedules');
	}

	public static function Costs(): array
	{
		return ['hourly_rate' => (float) Config::Get(self::MODULE, 'hourly_rate', 0), 'minutes_request' => (int) Config::Get(self::MODULE, 'minutes_request', 30), 'minutes_incident' => (int) Config::Get(self::MODULE, 'minutes_incident', 60), 'currency' => (string) Config::Get(self::MODULE, 'currency', '€')];
	}

	public static function SaveCosts(array $a): void
	{
		$fnIn = static fn (string $k, float $fMax) => max(0, min($fMax, (float) str_replace(',', '.', (string) ($a[$k] ?? 0))));
		Config::Save([self::MODULE => ['hourly_rate' => $fnIn('hourly_rate', 10000), 'minutes_request' => (int) $fnIn('minutes_request', 6000), 'minutes_incident' => (int) $fnIn('minutes_incident', 6000), 'currency' => mb_substr(trim((string) ($a['currency'] ?? '€')), 0, 5) ?: '€']]);
	}

	public static function Check(array $a): array
	{
		$b = ['id' => (string) ($a['id'] ?? ''), 'label' => mb_substr(trim((string) ($a['label'] ?? '')), 0, 120), 'org_id' => (int) ($a['org_id'] ?? 0), 'day' => max(1, min(28, (int) ($a['day'] ?? 2))), 'enabled' => (bool) ($a['enabled'] ?? true), 'emails' => array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', is_array($a['emails'] ?? '') ? implode(' ', $a['emails']) : (string) ($a['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []), static fn ($s) => filter_var($s, FILTER_VALIDATE_EMAIL) !== false)))];
		$b['label'] !== '' || throw new UserError(Ui::T('Nommez ce rapport.', 'Name this report.'));
		$b['emails'] !== [] || throw new UserError(Ui::T('Indiquez au moins une adresse e-mail valide.', 'Give at least one valid email address.'));
		// Un rapport programmé ne part pas pour le mois écoulé s'il vient d'être créé après le jour d'envoi
		$b['since'] = (string) (self::Store()->All()[$b['id']]['since'] ?? ((int) date('j') > $b['day'] ? date('Y-m') : date('Y-m', strtotime('first day of last month'))));

		return $b;
	}

	private static function Set(string $sOql, array $aArgs, array $aLoad = []): array
	{
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL($sOql), [], $aArgs);
		$oSet->SetLimit(self::MAX);
		$aLoad === [] || $oSet->OptimizeColumnLoad([$oSet->GetClassAlias() => $aLoad]);

		return $oSet->ToArray();
	}

	/** @return array{string, string} bornes du mois, fin exclue */
	public static function Bounds(string $sMonth): array
	{
		preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $sMonth) || throw new UserError(Ui::T('Mois invalide.', 'Invalid month.'));

		return ["$sMonth-01 00:00:00", date('Y-m-d 00:00:00', strtotime("$sMonth-01 +1 month"))];
	}

	public static function Build(string $sMonth, int $iOrg): array
	{
		[$sFrom, $sTo] = self::Bounds($sMonth);
		$sPrevious = date('Y-m-d H:i:s', strtotime("$sFrom -1 month"));
		$sOrg = $iOrg > 0 ? ' AND org_id = :o' : '';
		// Un mois entamé se compare aux mêmes jours du mois précédent
		$sSame = $sMonth === date('Y-m') ? min($sFrom, date('Y-m-d H:i:s', strtotime($sPrevious) + time() - strtotime($sFrom))) : $sFrom;
		$aArgs = ['a' => $sFrom, 'b' => $sTo, 'p' => $sPrevious, 'q' => $sSame, 'o' => $iOrg];
		$out = ['month' => $sMonth, 'org' => $iOrg > 0 ? (MetaModel::GetObject('Organization', $iOrg, false) ?? throw new UserError(Ui::T('Organisation introuvable.', 'Organization not found.')))->GetRawName() : '', 'opened' => [], 'resolved' => 0, 'previous' => 0, 'backlog' => 0, 'incidents' => 0, 'hours' => null, 'ttr' => [0, 0], 'tto' => [0, 0], 'days' => [], 'services' => [], 'teams' => []];
		$iDays = (int) date('t', strtotime($sFrom));
		$aOpened = $aClosed = array_fill(0, $iDays, 0);
		$aHours = [];
		$sNone = Ui::T('Non précisé', 'Not given');
		foreach (['UserRequest', 'Incident'] as $sClass) {
			$aCols = ['start_date', 'resolution_date', 'status', 'service_id', 'team_id', 'agent_id'];
			$out['previous'] += Ui::Count("SELECT $sClass WHERE start_date >= :p AND start_date < :q$sOrg", $aArgs);
			$out['backlog'] += Ui::Count("SELECT $sClass WHERE start_date < :b AND (ISNULL(resolution_date) OR resolution_date >= :b) AND (status NOT IN ('resolved', 'closed') OR resolution_date >= :b)$sOrg", $aArgs);
			foreach (self::Set("SELECT $sClass WHERE start_date >= :a AND start_date < :b$sOrg", $aArgs, $aCols) as $o) {
				$aOpened[(int) substr((string) $o->Get('start_date'), 8, 2) - 1]++;
				$out['incidents'] += $sClass === 'Incident' ? 1 : 0;
				$s = $o->Get('service_id_friendlyname') ?: $sNone;
				$out['services'][$s] ??= ['name' => $s, 'id' => (int) $o->Get('service_id'), 'requests' => 0, 'incidents' => 0];
				$out['services'][$s][$sClass === 'Incident' ? 'incidents' : 'requests']++;
			}
			foreach (self::Set("SELECT $sClass WHERE resolution_date >= :a AND resolution_date < :b$sOrg", $aArgs) as $o) {
				$aClosed[(int) substr((string) $o->Get('resolution_date'), 8, 2) - 1]++;
				$out['resolved']++;
				$f = max(0, strtotime((string) $o->Get('resolution_date')) - strtotime((string) $o->Get('start_date'))) / 3600;
				$aHours[] = $f;
				$s = $o->Get('team_id_friendlyname') ?: $sNone;
				$out['teams'][$s] ??= ['name' => $s, 'resolved' => 0, 'hours' => [], 'met' => 0, 'sla' => 0];
				$out['teams'][$s]['resolved']++;
				$out['teams'][$s]['hours'][] = $f;
				// Sans engagement, un ticket n'a ni tenu ni manqué un délai : il n'entre pas dans le taux
				foreach (['ttr', 'tto'] as $sClock) {
					$oClock = $o->Get($sClock);
					if ($oClock->GetThresholdDate(100) !== null || $oClock->IsThresholdPassed(100) || self::Committed($o, $sClock)) {
						$bMet = !$oClock->IsThresholdPassed(100);
						$out[$sClock][1]++;
						$out[$sClock][0] += $bMet ? 1 : 0;
						if ($sClock === 'ttr') {
							$out['teams'][$s]['sla']++;
							$out['teams'][$s]['met'] += $bMet ? 1 : 0;
						}
					}
				}
			}
		}
		$out['opened'] = array_sum($aOpened);
		$out['hours'] = self::Median($aHours);
		// Mois en cours : les jours à venir ne sont pas des jours sans ticket
		$iShown = $sMonth === date('Y-m') ? max(2, (int) date('j')) : $iDays;
		$out['days'] = ['opened' => array_slice($aOpened, 0, $iShown), 'resolved' => array_slice($aClosed, 0, $iShown)];
		$out['teams'] = array_values(array_map(static fn ($t) => ['hours' => self::Median($t['hours'])] + $t, $out['teams']));
		usort($out['teams'], static fn ($x, $y) => $y['resolved'] <=> $x['resolved']);
		$out['costs'] = self::ServiceCosts($out['services'], $iOrg);
		$out['services'] = array_values($out['services']);
		usort($out['services'], static fn ($x, $y) => $y['requests'] + $y['incidents'] <=> $x['requests'] + $x['incidents']);
		$aScores = array_map(static fn ($o) => (int) $o->Get('score'), Db::Set('SELECT SatisfactionAnswer WHERE score > 0 AND answered_at >= :a AND answered_at < :b'.($iOrg > 0 ? ' AND org_id = :o' : (($aOrgs = Db::AllowedOrgs()) === null ? '' : ' AND org_id IN ('.implode(',', $aOrgs).')')), $aArgs)->ToArray());
		$out['satisfaction'] = $aScores === [] ? null : ['average' => round(array_sum($aScores) / count($aScores), 2), 'answers' => count($aScores)];
		$out['changes'] = Ui::Count("SELECT Change WHERE end_date >= :a AND end_date < :b AND status IN ('implemented', 'monitored', 'closed')$sOrg", $aArgs);
		$sHorizon = date('Y-m-d', strtotime("$sTo +60 days"));
		$out['contracts'] = array_map(static fn ($o) => ['name' => $o->GetRawName(), 'end' => $o->Get('end_date')], array_values(self::Set("SELECT Contract WHERE end_date >= :b AND end_date <= :h$sOrg", $aArgs + ['h' => $sHorizon])));
		usort($out['contracts'], static fn ($x, $y) => $x['end'] <=> $y['end']);

		return $out;
	}

	/** Au repos, le chronomètre oublie l'échéance qu'il a tenue : on redemande à iTop si un engagement couvrait ce ticket */
	private static function Committed(\DBObject $o, string $sClock): bool
	{
		static $aKnown = [];
		$sKey = implode('/', [get_class($o), $sClock, $o->Get('org_id'), $o->Get('service_id'), $o->Get('servicesubcategory_id'), $o->Get('priority'), MetaModel::IsValidAttCode(get_class($o), 'request_type') ? $o->Get('request_type') : '']);

		return $aKnown[$sKey] ??= (static function () use ($o, $sClock): bool {
			$sComputer = MetaModel::GetAttributeDef(get_class($o), $sClock)->Get('goal_computing');

			return (new $sComputer())->ComputeMetric($o) !== null;
		})();
	}

	public static function Median(array $a): ?float
	{
		if ($a === []) {
			return null;
		}
		sort($a);
		$i = intdiv(count($a), 2);

		return round(count($a) % 2 === 1 ? $a[$i] : ($a[$i - 1] + $a[$i]) / 2, 1);
	}

	/** Coût mensuel d'un contrat, d'après le montant et la périodicité écrits en texte libre ; null si illisible */
	public static function Monthly(string $sCost, string $sFrequency): ?float
	{
		$s = preg_replace('/[^\d.,]/u', '', $sCost) ?? '';
		// 1 200,50 comme 1,200.50 : le dernier séparateur suivi d'un ou deux chiffres est la décimale
		$s = preg_match('/^(.*)[.,](\d{1,2})$/', $s, $m) ? preg_replace('/[.,]/', '', $m[1]).'.'.$m[2] : preg_replace('/[.,]/', '', $s);
		if ($s === '' || !is_numeric($s)) {
			return null;
		}
		$sFrequency = mb_strtolower($sFrequency);
		$iMonths = match (true) {
			preg_match('/trim|quart/', $sFrequency) === 1 => 3, preg_match('/semes|half|biann/', $sFrequency) === 1 => 6, preg_match('/mens|mois|month/', $sFrequency) === 1 => 1, default => 12,
		};

		return (float) $s / $iMonths;
	}

	private static function ServiceCosts(array $aServices, int $iOrg): array
	{
		$s = self::Costs();
		$aOut = [];
		foreach ($aServices as $a) {
			$aOut[$a['id']] = ['name' => $a['name'], 'labour' => round(($a['requests'] * $s['minutes_request'] + $a['incidents'] * $s['minutes_incident']) / 60 * $s['hourly_rate']), 'contracts' => 0.0, 'tickets' => $a['requests'] + $a['incidents']];
		}
		$aUnread = [];
		// Les contrats des fournisseurs ne se répartissent pas entre clients : ils ne figurent que dans la vue d'ensemble
		foreach ($iOrg > 0 ? [] : self::Set("SELECT ProviderContract WHERE (ISNULL(start_date) OR start_date <= NOW()) AND (ISNULL(end_date) OR end_date >= NOW())", []) as $o) {
			if ((string) $o->Get('cost') === '') {
				continue;
			}
			$f = self::Monthly((string) $o->Get('cost'), (string) $o->Get('billing_frequency'));
			$aLinked = self::Set('SELECT lnkProviderContractToService WHERE providercontract_id = :c', ['c' => $o->GetKey()]);
			if ($f === null || $aLinked === []) {
				$aUnread[] = $o->GetRawName().' : '.($f === null ? Ui::T('montant illisible', 'unreadable amount') : Ui::T('relié à aucun service', 'linked to no service'));
				continue;
			}
			foreach ($aLinked as $l) {
				$iService = (int) $l->Get('service_id');
				$aOut[$iService] ??= ['name' => $l->Get('service_id_friendlyname'), 'labour' => 0, 'contracts' => 0.0, 'tickets' => 0];
				$aOut[$iService]['contracts'] += $f / count($aLinked);
			}
		}
		$aOut = array_values(array_filter(array_map(static fn ($a) => ['contracts' => round($a['contracts'])] + $a + ['total' => round($a['labour'] + $a['contracts'])], $aOut), static fn ($a) => $a['total'] > 0));
		usort($aOut, static fn ($x, $y) => $y['total'] <=> $x['total']);

		return ['rows' => $aOut, 'ignored' => $aUnread, 'currency' => $s['currency'], 'set' => $s['hourly_rate'] > 0];
	}

	public static function MonthName(string $sMonth): string
	{
		$oFormat = new \IntlDateFormatter(Ui::T('fr_FR', 'en_GB'), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, 'LLLL yyyy');

		return mb_convert_case(mb_substr($s = (string) $oFormat->format(strtotime("$sMonth-15")), 0, 1), MB_CASE_UPPER).mb_substr($s, 1);
	}

	public static function Duration(?float $f): string
	{
		return $f === null ? '-' : ($f >= 48 ? str_replace('.', Ui::T(',', '.'), (string) round($f / 24, 1)).Ui::T(' j', ' d') : str_replace('.', Ui::T(',', '.'), (string) round($f, 1)).' h');
	}

	public static function Pdf(array $a): string
	{
		$fnPercent = static fn (array $l) => $l[1] === 0 ? '-' : round(100 * $l[0] / $l[1]).' %';
		$o = new Pdf(Ui::T('Rapport de service', 'Service report'), self::MonthName($a['month']).($a['org'] !== '' ? ', '.$a['org'] : ''));
		$iDelta = $a['opened'] - $a['previous'];
		$o->Figures([
			[Ui::T('tickets ouverts', 'tickets opened'), (string) $a['opened'], ($iDelta > 0 ? '+' : '').$iDelta.Ui::T(' par rapport au mois précédent', ' from the previous month')], [Ui::T('tickets résolus', 'tickets resolved'), (string) $a['resolved']],
			[Ui::T('encore ouverts en fin de mois', 'still open at month end'), (string) $a['backlog']], [Ui::T('durée médiane de résolution', 'median resolution time'), self::Duration($a['hours'])],
			[Ui::T('délais de résolution tenus', 'resolution deadlines met'), $fnPercent($a['ttr']), Ui::T("{$a['ttr'][1]} tickets avec engagement", "{$a['ttr'][1]} tickets with a commitment")], [Ui::T('délais de prise en charge tenus', 'response deadlines met'), $fnPercent($a['tto'])],
			[Ui::T('satisfaction', 'satisfaction'), $a['satisfaction'] === null ? '-' : str_replace('.', Ui::T(',', '.'), (string) $a['satisfaction']['average']).' / 5', $a['satisfaction'] === null ? '' : $a['satisfaction']['answers'].Ui::T(' réponses', ' answers')], [Ui::T('changements réalisés', 'changes carried out'), (string) $a['changes']],
		]);
		$o->Heading(Ui::T('Tickets jour par jour', 'Tickets day by day'));
		$o->Lines(array_map('strval', range(1, count($a['days']['opened']))), [Ui::T('Ouverts', 'Opened') => $a['days']['opened'], Ui::T('Résolus', 'Resolved') => $a['days']['resolved']]);
		if ($a['services'] !== []) {
			$o->Heading(Ui::T('Par service', 'By service'));
			$o->Table([[Ui::T('Service', 'Service'), 4], [Ui::T('Demandes', 'Requests'), 1, 'R'], [Ui::T('Incidents', 'Incidents'), 1, 'R']], array_map(static fn ($s) => [$s['name'], $s['requests'], $s['incidents']], array_slice($a['services'], 0, 25)));
		}
		if ($a['teams'] !== []) {
			$o->Heading(Ui::T('Par équipe', 'By team'));
			$o->Table([[Ui::T('Équipe', 'Team'), 3], [Ui::T('Résolus', 'Resolved'), 1, 'R'], [Ui::T('Durée médiane', 'Median time'), 1.3, 'R'], [Ui::T('Délais tenus', 'Deadlines met'), 1.3, 'R']], array_map(static fn ($t) => [$t['name'], $t['resolved'], self::Duration($t['hours']), $fnPercent([$t['met'], $t['sla']])], $a['teams']));
		}
		if ($a['costs']['rows'] !== []) {
			$sCurrency = ' '.$a['costs']['currency'];
			$fnMoney = static fn ($f) => number_format((float) $f, 0, Ui::T(',', '.'), Ui::T(' ', ',')).$sCurrency;
			$o->Heading(Ui::T('Coût par service', 'Cost per service'));
			$o->Paragraph(Ui::T('Estimation : temps moyen par ticket multiplié par le taux horaire, plus la part mensuelle des contrats de fournisseurs reliés au service.', 'Estimate: average time per ticket multiplied by the hourly rate, plus the monthly share of supplier contracts linked to the service.'));
			$o->Table([[Ui::T('Service', 'Service'), 3], [Ui::T('Support', 'Support'), 1.2, 'R'], [Ui::T('Contrats', 'Contracts'), 1.2, 'R'], [Ui::T('Total', 'Total'), 1.2, 'R']], array_map(static fn ($c) => [$c['name'], $fnMoney($c['labour']), $fnMoney($c['contracts']), $fnMoney($c['total'])], $a['costs']['rows']));
		}
		if ($a['contracts'] !== []) {
			$o->Heading(Ui::T('Contrats arrivant à échéance', 'Contracts about to expire'));
			$o->Table([[Ui::T('Contrat', 'Contract'), 4], [Ui::T('Fin', 'End'), 1, 'R']], array_map(static fn ($c) => [$c['name'], date(Ui::T('d/m/Y', 'Y-m-d'), strtotime($c['end']))], array_slice($a['contracts'], 0, 30)));
		}

		return $o->Bytes();
	}
}

<?php

namespace ItilSuite\Discovery;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Ui;
use MetaModel;

/** Décide quoi donner à faire à un collecteur, et reçoit ses résultats */
class Planner
{
	private const PER_POLL = 2;
	private const STALE = 7200;

	private static function Set(string $sOql, array $aArgs = [], array $aOrder = []): DBObjectSet
	{
		$oSearch = DBObjectSearch::FromOQL($sOql);
		$oSearch->AllowAllData();

		return new DBObjectSet($oSearch, $aOrder, $aArgs);
	}

	/** @return array{wait: int, jobs: array} */
	public static function Poll(DBObject $oCollector, array $aIn): array
	{
		$oCollector->Set('last_seen', date('Y-m-d H:i:s'));
		$oCollector->Set('version', mb_substr((string) ($aIn['version'] ?? ''), 0, 50));
		$oCollector->Set('host', mb_substr((string) ($aIn['host'] ?? ''), 0, 200));
		$oCollector->Set('networks', implode("\n", array_slice(array_map('strval', (array) ($aIn['networks'] ?? [])), 0, 100)));
		$oCollector->DBWrite();
		$s = Settings::All();
		if (!$s['enabled']) {
			return ['wait' => 60, 'jobs' => []];
		}
		$k = ['k' => $oCollector->GetKey()];
		// Un collecteur arrêté en plein travail ne doit pas bloquer la suite
		$oStale = self::Set("SELECT DiscoveryRun WHERE collector_id = :k AND status = 'running' AND started_at < :d", $k + ['d' => date('Y-m-d H:i:s', time() - self::STALE)]);
		while ($o = $oStale->Fetch()) {
			self::Fail($o, Ui::T('sans nouvelles du collecteur', 'no news from the collector'));
		}
		self::Plan($oCollector, $s);
		$aJobs = [];
		$oSet = self::Set("SELECT DiscoveryRun WHERE collector_id = :k AND status = 'planned'", $k, ['type' => false, 'planned_at' => true]);
		$oSet->SetLimit(self::PER_POLL);
		while ($o = $oSet->Fetch()) {
			$o->Set('status', 'running');
			$o->Set('started_at', date('Y-m-d H:i:s'));
			$o->DBWrite();
			$sGateway = $o->Get('network_id') > 0 ? (string) MetaModel::GetObject('DiscoverySubnet', $o->Get('network_id'), true, true)->Get('gateway') : '';
			$aJobs[] = ['id' => (int) $o->GetKey(), 'type' => $o->Get('type'), 'cidr' => $o->Get('cidr'), 'gateway' => $sGateway, 'hostkeys' => self::HostKeys($oCollector), 'credentials' => Settings::CredentialsFor($oCollector, $o->Get('cidr'), $sGateway), 'exclude' => $s['exclude'], 'rate' => $s['rate'], 'depth' => $s['depth'], 'seeds' => self::Seeds($oCollector, $s)];
		}

		return ['wait' => $aJobs === [] ? 30 : 5, 'jobs' => $aJobs];
	}

	/** Clés SSH déjà vues, par adresse : un serveur dont la clé change ne reçoit plus le compte d'inventaire */
	private static function HostKeys(DBObject $oCollector): object
	{
		$a = [];
		$oSet = self::Set("SELECT DiscoveredAsset WHERE collector_id = :k AND data LIKE '%SHA256:%'", ['k' => $oCollector->GetKey()]);
		while ($o = $oSet->Fetch()) {
			$f = (array) json_decode((string) $o->Get('data'), true);
			($f['hostkey'] ?? '') !== '' && $a[$o->Get('ip')] = $f['hostkey'];
		}

		return (object) $a;
	}

	/** Points de départ : ceux de l'administrateur, et les équipements réseau déjà trouvés */
	private static function Seeds(DBObject $oCollector, array $s): array
	{
		$oSet = self::Set("SELECT DiscoveredAsset WHERE collector_id = :k AND category = 'network' AND status != 'ignored'", ['k' => $oCollector->GetKey()]);

		return array_values(array_unique(array_merge($s['seeds'], array_filter($oSet->GetColumnAsArray('ip', false)))));
	}

	private static function Plan(DBObject $oCollector, array $s): void
	{
		$k = ['k' => $oCollector->GetKey()];
		$fnPending = static fn (string $sWhere, array $a) => self::Set("SELECT DiscoveryRun WHERE collector_id = :k AND $sWhere", $k + $a)->Count() > 0;
		if (!$fnPending("type = 'survey' AND (status IN ('planned', 'running') OR (status = 'done' AND planned_at > :d) OR (status = 'failed' AND ended_at > :r))", ['d' => date('Y-m-d H:i:s', time() - $s['survey_hours'] * 3600), 'r' => date('Y-m-d H:i:s', time() - 1800)])) {
			self::Add($oCollector, 'survey', null);
		}
		$oSet = self::Set("SELECT DiscoverySubnet WHERE collector_id = :k AND state = 'approved' AND (ISNULL(last_scan) OR last_scan < :d)", $k + ['d' => date('Y-m-d H:i:s', time() - $s['scan_hours'] * 3600)], ['last_scan' => true]);
		$oSet->SetLimit(50);
		while ($o = $oSet->Fetch()) {
			if (!$fnPending("network_id = :n AND (status IN ('planned', 'running') OR (status = 'failed' AND ended_at > :r))", ['n' => $o->GetKey(), 'r' => date('Y-m-d H:i:s', time() - 1800)])) {
				self::Add($oCollector, 'scan', $o);
			}
		}
	}

	public static function Add(DBObject $oCollector, string $sType, ?DBObject $oNetwork): void
	{
		MetaModel::NewObject('DiscoveryRun', ['collector_id' => $oCollector->GetKey(), 'type' => $sType, 'cidr' => $oNetwork === null ? '' : $oNetwork->Get('cidr'), 'network_id' => $oNetwork === null ? 0 : $oNetwork->GetKey(), 'planned_at' => date('Y-m-d H:i:s')])->DBInsert();
	}

	/** Passage demandé par une personne : tout de suite, sans attendre l'échéance */
	public static function Now(): int
	{
		$i = 0;
		$oCollectors = self::Set("SELECT DiscoveryCollector WHERE status = 'active'");
		while ($oCollector = $oCollectors->Fetch()) {
			if (self::Set("SELECT DiscoveryRun WHERE collector_id = :k AND type = 'survey' AND status IN ('planned', 'running')", ['k' => $oCollector->GetKey()])->Count() === 0) {
				self::Add($oCollector, 'survey', null);
				$i++;
			}
			$oNetworks = self::Set("SELECT DiscoverySubnet WHERE collector_id = :k AND state = 'approved'", ['k' => $oCollector->GetKey()]);
			while ($oNetwork = $oNetworks->Fetch()) {
				if (self::Set("SELECT DiscoveryRun WHERE network_id = :n AND status IN ('planned', 'running')", ['n' => $oNetwork->GetKey()])->Count() === 0) {
					self::Add($oCollector, 'scan', $oNetwork);
					$i++;
				}
			}
		}

		return $i;
	}

	public static function Run(DBObject $oCollector, int $iRun): DBObject
	{
		return self::Set("SELECT DiscoveryRun WHERE id = :i AND collector_id = :k AND status = 'running'", ['i' => $iRun, 'k' => $oCollector->GetKey()])->Fetch() ?? throw new \ItilSuite\UserError('tâche inconnue ou déjà close');
	}

	public static function Fail(DBObject $oRun, string $sError): void
	{
		$oRun->Set('status', 'failed');
		$oRun->Set('ended_at', date('Y-m-d H:i:s'));
		$oRun->Set('error', mb_substr($sError, 0, 1000));
		$oRun->DBWrite();
	}

	public static function Hosts(DBObject $oCollector, DBObject $oRun, array $aHosts): void
	{
		$oNetwork = MetaModel::GetObject('DiscoverySubnet', $oRun->Get('network_id'), false, true);
		$oReconciler = new Reconciler($oCollector);
		foreach (array_slice($aHosts, 0, 50) as $h) {
			// Un collecteur ne parle que du réseau qu'on lui a confié
			if (!is_array($h) || $oNetwork === null || !is_string($h['ip'] ?? null) || !Net::Contains($oNetwork->Get('cidr'), $h['ip'])) {
				continue;
			}
			self::Guard(static fn () => $oReconciler->Host($h, $oNetwork), (string) $h['ip']);
			$oRun->Set('found', (int) $oRun->Get('found') + 1);
		}
		$oRun->Set('created', (int) $oRun->Get('created') + $oReconciler->iCreated);
		$oRun->Set('updated', (int) $oRun->Get('updated') + $oReconciler->iUpdated);
		$oRun->DBWrite();
	}

	public static function Done(DBObject $oCollector, DBObject $oRun, array $aResult): void
	{
		$oReconciler = new Reconciler($oCollector);
		if ($oRun->Get('type') === 'survey') {
			$aDevices = array_slice(array_filter((array) ($aResult['devices'] ?? []), 'is_array'), 0, 2000);
			$oReconciler->SaveTopology($aDevices);
			$aSubnets = array_slice(array_filter((array) ($aResult['subnets'] ?? []), 'is_array'), 0, 2000);
			// Les réseaux décrits par un équipement (VLAN, passerelle) sont plus riches que ceux du collecteur
			usort($aSubnets, static fn ($a, $b) => ((int) ($b['vlan'] ?? 0) > 0) <=> ((int) ($a['vlan'] ?? 0) > 0));
			foreach ($aSubnets as $n) {
				self::Guard(static fn () => $oReconciler->Subnet($n), (string) ($n['cidr'] ?? ''));
			}
			foreach ($aDevices as $d) {
				self::Guard(function () use ($oReconciler, $oCollector, $d) {
					$oReconciler->Host(['ip' => $d['ip'], 'ports' => [161], 'snmp' => $d], self::NetworkOf($oCollector, (string) $d['ip']));
					foreach ((array) $d['vlans'] as $v) {
						Reconciler::Vlan((int) $v['tag'], mb_substr((string) $v['name'], 0, 200), (int) $oCollector->Get('org_id'));
					}
				}, (string) ($d['ip'] ?? ''));
			}
			$oRun->Set('found', count($aDevices));
			$oRun->Set('created', $oReconciler->iCreated);
			$oRun->Set('updated', $oReconciler->iUpdated);
		} elseif (($oNetwork = MetaModel::GetObject('DiscoverySubnet', $oRun->Get('network_id'), false, true)) !== null) {
			$oNetwork->Set('hosts', (int) $oRun->Get('found'));
			$oNetwork->Set('last_scan', date('Y-m-d H:i:s'));
			$oNetwork->DBWrite();
		}
		self::Guard(static fn () => $oReconciler->Links(), 'liens');
		$oRun->Set('status', 'done');
		$oRun->Set('ended_at', date('Y-m-d H:i:s'));
		$oRun->DBWrite();
	}

	private static function NetworkOf(DBObject $oCollector, string $sIp): ?DBObject
	{
		$oSet = self::Set('SELECT DiscoverySubnet WHERE collector_id = :k', ['k' => $oCollector->GetKey()]);
		$oBest = null;
		while ($o = $oSet->Fetch()) {
			if (Net::Contains($o->Get('cidr'), $sIp) && ($oBest === null || Net::Prefix($o->Get('cidr')) > Net::Prefix($oBest->Get('cidr')))) {
				$oBest = $o;
			}
		}

		return $oBest;
	}

	/** Une machine au relevé étrange n'empêche pas d'enregistrer les autres */
	private static function Guard(callable $fn, string $sWhat): void
	{
		try {
			$fn();
		} catch (\Throwable $e) {
			\IssueLog::Error("Découverte, $sWhat : ".$e->getMessage());
		}
	}
}

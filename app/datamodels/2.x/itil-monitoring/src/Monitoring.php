<?php

namespace ItilSuite\Monitoring;

use DBObject;
use iBackgroundProcess;
use ItilSuite\Db;
use ItilSuite\Endpoint;
use ItilSuite\ListStore;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Alertes de supervision : regroupement, rattachement à la CMDB, ouverture et résolution des incidents */
class Monitoring
{
	public const MODULE = 'itil-monitoring';
	private const LEVELS = ['info' => 0, 'warning' => 1, 'major' => 2, 'critical' => 3];
	/** Au-delà, une panne générale ne doit pas noyer le support sous un incident par machine */
	private const STORM = 15;

	public static function Store(): ListStore
	{
		return new ListStore(self::MODULE, 'sources', ['token_hash']);
	}

	/** @return array{id: string, token: ?string} le jeton n'est montré qu'à la création */
	public static function SaveSource(array $a): array
	{
		$sId = (string) ($a['id'] ?? '');
		$aOld = self::Store()->All()[$sId] ?? null;
		$b = ['id' => $sId, 'label' => mb_substr(trim((string) ($a['label'] ?? '')), 0, 100), 'tool' => in_array($a['tool'] ?? '', ['zabbix', 'centreon', 'prometheus', 'other'], true) ? $a['tool'] : 'other', 'enabled' => (bool) ($a['enabled'] ?? true), 'threshold' => isset(self::LEVELS[$a['threshold'] ?? '']) ? $a['threshold'] : 'major',
			'wait' => max(0, min(120, (int) ($a['wait'] ?? 2))), 'reopen' => max(0, min(1440, (int) ($a['reopen'] ?? 60))), 'resolve' => (bool) ($a['resolve'] ?? true), 'unplaced' => (bool) ($a['unplaced'] ?? true), 'org_id' => (int) ($a['org_id'] ?? 0), 'team_id' => (int) ($a['team_id'] ?? 0)];
		$b['label'] !== '' || throw new UserError(Ui::T('Donnez un nom à cette source.', 'Name this source.'));
		MetaModel::GetObject('Organization', $b['org_id'], false, true) !== null || throw new UserError(Ui::T('Choisissez une organisation.', 'Choose an organization.'));
		$sToken = null;
		if ($aOld === null || !empty($a['renew'])) {
			$sToken = Endpoint::NewToken();
			$b['token_hash'] = hash('sha256', $sToken);
		}

		return ['id' => self::Store()->Save($b), 'token' => $sToken];
	}

	public static function Authenticate(string $sToken): ?array
	{
		foreach (self::Store()->All() as $a) {
			if ($a['enabled'] && hash_equals((string) $a['token_hash'], hash('sha256', $sToken))) {
				return $a;
			}
		}

		return null;
	}

	/** @return array{received: int} */
	public static function Receive(array $aSource, array $aPayload): array
	{
		$aAlerts = Payload::Read($aPayload);
		$oMutex = new \iTopMutex('itil-monitoring-'.$aSource['id']);
		$oMutex->Lock();
		try {
			foreach ($aAlerts as $a) {
				self::One($aSource, $a);
			}
			// Sans délai d'observation, l'incident part avec l'alerte
			$aSource['wait'] === 0 && self::Decide($aSource);
		} finally {
			$oMutex->Unlock();
		}

		return ['received' => count($aAlerts)];
	}

	private static function One(array $aSource, array $a): void
	{
		$sNow = date('Y-m-d H:i:s');
		$oAlert = Db::One("SELECT MonitoringAlert WHERE source_id = :s AND alert_key = :k AND state = 'open'", ['s' => $aSource['id'], 'k' => $a['key']]);
		if (!$a['open']) {
			$oAlert !== null && self::End($aSource, $oAlert);

			return;
		}
		if ($oAlert === null && $aSource['reopen'] > 0) {
			// Elle revient peu après s'être tue : c'est la même panne, pas une nouvelle
			$oAlert = Db::Set("SELECT MonitoringAlert WHERE source_id = :s AND alert_key = :k AND ended_at > :d", ['s' => $aSource['id'], 'k' => $a['key'], 'd' => date('Y-m-d H:i:s', time() - $aSource['reopen'] * 60)], ['id' => false], 1)->Fetch();
			if ($oAlert !== null) {
				$oAlert->Set('state', 'open');
				$oAlert->Set('ended_at', null);
				$oTicket = self::Ticket($oAlert);
				if ($oTicket !== null && $oTicket->Get('status') === 'resolved') {
					self::Log($oTicket, Ui::T('L\'alerte est revenue : ', 'The alert is back: ').$a['title']);
					$oTicket->ApplyStimulus('ev_reopen');
				} elseif ($oTicket === null || $oTicket->Get('status') === 'closed') {
					$oAlert->Set('ticket_id', 0);
					$oAlert->Set('handling', 'waiting');
					$oAlert->Set('first_seen', $sNow);
				}
			}
		}
		if ($oAlert === null) {
			$oAlert = MetaModel::NewObject('MonitoringAlert', ['source_id' => $aSource['id'], 'source_name' => $aSource['label'], 'alert_key' => $a['key'], 'first_seen' => $sNow, 'occurrences' => 0]);
			$oCi = self::FindCi($a);
			$oCi !== null && $oAlert->Set('ci_id', $oCi->GetKey());
		}
		$bWorse = self::LEVELS[$a['severity']] > (self::LEVELS[$oAlert->Get('severity')] ?? 0) && (int) $oAlert->Get('ticket_id') > 0;
		foreach (['title', 'host', 'ip', 'severity', 'message', 'link'] as $sKey) {
			$oAlert->Set($sKey, $a[$sKey]);
		}
		$oAlert->Set('occurrences', (int) $oAlert->Get('occurrences') + 1);
		$oAlert->Set('last_seen', $sNow);
		$oAlert->DBWrite();
		if ($bWorse && ($oTicket = self::Ticket($oAlert)) !== null && $oTicket->Get('status') !== 'closed') {
			self::Log($oTicket, Ui::T('Aggravation : ', 'Worse: ').$a['title'].' ('.Ui::EnumLabel($oAlert, 'severity').')');
		}
	}

	/** Alertes en cours sans incident : ouvrir, rattacher ou laisser de côté */
	public static function Decide(array $aSource): int
	{
		$i = 0;
		foreach (Db::Set("SELECT MonitoringAlert WHERE source_id = :s AND state = 'open' AND ticket_id = 0 AND first_seen <= :d", ['s' => $aSource['id'], 'd' => date('Y-m-d H:i:s', time() - $aSource['wait'] * 60)], ['id' => true], 500)->ToArray() as $oAlert) {
			$oCi = (int) $oAlert->Get('ci_id') > 0 ? MetaModel::GetObject('FunctionalCI', $oAlert->Get('ci_id'), false, true) : null;
			$sHandling = match (true) {
				self::LEVELS[$oAlert->Get('severity')] < self::LEVELS[$aSource['threshold']] => 'minor',
				$oCi !== null && self::InMaintenance((int) $oCi->GetKey()) => 'maintenance',
				$oCi === null && !$aSource['unplaced'] => 'unplaced',
				default => 'ticket',
			};
			if ($sHandling === 'ticket') {
				$oTicket = self::Group($aSource, $oAlert, $oCi) ?? self::Open($aSource, $oAlert, $oCi);
				$oAlert->Set('ticket_id', $oTicket->GetKey());
				$i++;
			}
			$oAlert->Set('handling', $sHandling);
			$oAlert->DBWrite();
		}

		return $i;
	}

	/** Incident déjà ouvert que cette alerte rejoint : même équipement, ou panne générale */
	private static function Group(array $aSource, DBObject $oAlert, ?DBObject $oCi): ?DBObject
	{
		$oOther = $oCi === null ? null : Db::One("SELECT MonitoringAlert WHERE ci_id = :c AND ticket_id > 0 AND state = 'open' AND id != :i", ['c' => $oCi->GetKey(), 'i' => $oAlert->GetKey()]);
		if ($oOther === null) {
			$aRecent = ['s' => $aSource['id'], 'd' => date('Y-m-d H:i:s', time() - 600)];
			if (Ui::Count("SELECT MonitoringAlert WHERE source_id = :s AND ticket_id > 0 AND state = 'open' AND first_seen > :d", $aRecent) >= self::STORM) {
				$oOther = Db::Set("SELECT MonitoringAlert WHERE source_id = :s AND ticket_id > 0 AND state = 'open' AND first_seen > :d", $aRecent, ['id' => false], 1)->Fetch();
			}
		}
		$oTicket = $oOther === null ? null : self::Ticket($oOther);
		if ($oTicket === null || in_array($oTicket->Get('status'), ['resolved', 'closed'], true)) {
			return null;
		}
		self::Log($oTicket, Ui::T('Autre alerte liée : ', 'Other related alert: ').$oAlert->Get('title').($oAlert->Get('host') !== '' ? ' ('.$oAlert->Get('host').')' : ''));
		self::Link($oTicket, $oCi);

		return $oTicket;
	}

	private static function Open(array $aSource, DBObject $oAlert, ?DBObject $oCi): DBObject
	{
		$iOrg = $oCi !== null ? (int) $oCi->Get('org_id') : $aSource['org_id'];
		$sSeverity = $oAlert->Get('severity');
		$sRows = '';
		foreach ([Ui::T('Machine', 'Host') => trim($oAlert->Get('host').' '.$oAlert->Get('ip')), Ui::T('Gravité', 'Severity') => Ui::EnumLabel($oAlert, 'severity'), Ui::T('Depuis', 'Since') => $oAlert->Get('first_seen'), 'Source' => $aSource['label']] as $sLabel => $sValue) {
			$sRows .= $sValue === '' ? '' : '<tr><td><strong>'.Ui::E($sLabel).'</strong></td><td>'.Ui::E($sValue).'</td></tr>';
		}
		$o = MetaModel::NewObject('Incident', ['org_id' => $iOrg, 'caller_id' => self::Caller($iOrg), 'title' => mb_substr(($oAlert->Get('host') !== '' && !str_contains($oAlert->Get('title'), $oAlert->Get('host')) ? $oAlert->Get('host').' : ' : '').$oAlert->Get('title'), 0, 200), 'origin' => 'monitoring',
			'description' => '<p>'.nl2br(Ui::E($oAlert->Get('message') ?: $oAlert->Get('title')))."</p><table><tbody>$sRows</tbody></table>".($oAlert->Get('link') !== '' ? '<p><a href="'.Ui::E($oAlert->Get('link')).'">'.Ui::T('Voir dans la supervision', 'See in monitoring').'</a></p>' : ''),
			'impact' => ['critical' => '1', 'major' => '2'][$sSeverity] ?? '3', 'urgency' => ['critical' => '1', 'major' => '2', 'warning' => '3'][$sSeverity] ?? '4']);
		$aSource['team_id'] > 0 && $o->Set('team_id', $aSource['team_id']);
		$o->DBInsert();
		self::Link($o, $oCi);

		return $o;
	}

	private static function Link(DBObject $oTicket, ?DBObject $oCi): void
	{
		if ($oCi !== null && Db::One('SELECT lnkFunctionalCIToTicket WHERE ticket_id = :t AND functionalci_id = :c', ['t' => $oTicket->GetKey(), 'c' => $oCi->GetKey()]) === null) {
			MetaModel::NewObject('lnkFunctionalCIToTicket', ['functionalci_id' => $oCi->GetKey(), 'ticket_id' => $oTicket->GetKey(), 'impact_code' => 'manual'])->DBInsert();
		}
	}

	private static function End(array $aSource, DBObject $oAlert): void
	{
		$oAlert->Set('state', 'resolved');
		$oAlert->Set('ended_at', date('Y-m-d H:i:s'));
		if ((int) $oAlert->Get('ticket_id') === 0 && $oAlert->Get('handling') === 'waiting') {
			$oAlert->Set('handling', 'short');
		}
		$oAlert->DBWrite();
		$oTicket = self::Ticket($oAlert);
		if ($oTicket === null || in_array($oTicket->Get('status'), ['resolved', 'closed'], true)) {
			return;
		}
		$iLeft = Ui::Count("SELECT MonitoringAlert WHERE ticket_id = :t AND state = 'open'", ['t' => $oTicket->GetKey()]);
		self::Log($oTicket, Ui::T('Retour à la normale : ', 'Back to normal: ').$oAlert->Get('title').($iLeft > 0 ? Ui::T(" ($iLeft alerte(s) encore en cours)", " ($iLeft alert(s) still open)") : ''));
		// Un agent y travaille peut-être : on ne résout que ce que personne n'a pris en main
		if ($iLeft === 0 && $aSource['resolve'] && (int) $oTicket->Get('agent_id') === 0) {
			$oTicket->Set('solution', Ui::T('Retour à la normale constaté par la supervision, sans intervention.', 'Back to normal as seen by monitoring, without intervention.'));
			$oTicket->DBWrite();
			$oTicket->ApplyStimulus('ev_autoresolve');
		}
	}

	private static function Ticket(DBObject $oAlert): ?DBObject
	{
		return (int) $oAlert->Get('ticket_id') > 0 ? MetaModel::GetObject('Ticket', $oAlert->Get('ticket_id'), false, true) : null;
	}

	private static function Log(DBObject $oTicket, string $sText): void
	{
		$oLog = $oTicket->Get('private_log');
		$oLog->AddLogEntry('<p>'.Ui::E($sText).'</p>', Ui::T('Supervision', 'Monitoring'));
		$oTicket->Set('private_log', $oLog);
		$oTicket->DBWrite();
	}

	/** Les incidents ont besoin d'un demandeur : une personne « Supervision » par organisation */
	private static function Caller(int $iOrg): int
	{
		$o = Db::One("SELECT Person WHERE name = 'Supervision' AND first_name = '-' AND org_id = :o", ['o' => $iOrg]) ?? MetaModel::NewObject('Person', ['name' => 'Supervision', 'first_name' => '-', 'org_id' => $iOrg]);
		$o->IsNew() && $o->DBInsert();

		return (int) $o->GetKey();
	}

	/** Un changement planifié en cours sur l'équipement explique l'alerte */
	private static function InMaintenance(int $iCi): bool
	{
		return MetaModel::IsValidClass('Change') && Db::Set("SELECT Change AS c JOIN lnkFunctionalCIToTicket AS l ON l.ticket_id = c.id WHERE l.functionalci_id = :c AND c.start_date <= :n AND c.end_date >= :n AND c.status NOT IN ('new', 'rejected', 'closed')", ['c' => $iCi, 'n' => date('Y-m-d H:i:s')])->Count() > 0;
	}

	/** L'adresse d'abord, puis le nom, sans choisir au hasard entre deux homonymes */
	private static function FindCi(array $a): ?DBObject
	{
		$fnOnly = static function (array $aFound): ?DBObject {
			return count($aFound) === 1 ? reset($aFound) : null;
		};
		if ($a['ip'] !== '') {
			$aFound = [];
			foreach (['DatacenterDevice', 'VirtualMachine'] as $sClass) {
				MetaModel::IsValidClass($sClass) && $aFound += Db::Set("SELECT $sClass WHERE managementip = :i", ['i' => $a['ip']])->ToArray();
			}
			foreach (['PhysicalInterface' => 'connectableci_id', 'LogicalInterface' => 'virtualmachine_id'] as $sClass => $sKey) {
				foreach (MetaModel::IsValidClass($sClass) ? Db::Set("SELECT $sClass WHERE ipaddress = :i", ['i' => $a['ip']])->ToArray() : [] as $o) {
					$oCi = MetaModel::GetObject('FunctionalCI', $o->Get($sKey), false, true);
					$oCi !== null && $aFound[$oCi->GetKey()] = $oCi;
				}
			}
			if (($o = $fnOnly($aFound)) !== null) {
				return $o;
			}
		}
		if ($a['host'] === '') {
			return null;
		}

		return $fnOnly(Db::Set('SELECT FunctionalCI WHERE name = :n OR name = :s', ['n' => $a['host'], 's' => filter_var($a['host'], FILTER_VALIDATE_IP) !== false ? $a['host'] : explode('.', $a['host'])[0]])->ToArray());
	}
}

/** Ouvre les incidents des alertes qui ont dépassé leur temps d'observation */
class MonitoringProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 60;
	}

	public function Process($iUnixTimeLimit)
	{
		$i = 0;
		\CMDBObject::SetTrackInfo(Ui::T('Supervision', 'Monitoring'));
		foreach (Monitoring::Store()->All() as $aSource) {
			if ($aSource['enabled'] && $aSource['wait'] > 0) {
				$oMutex = new \iTopMutex('itil-monitoring-'.$aSource['id']);
				$oMutex->Lock();
				try {
					$i += Monitoring::Decide($aSource);
				} finally {
					$oMutex->Unlock();
				}
			}
		}
		foreach (Db::Set("SELECT MonitoringAlert WHERE state = 'resolved' AND ended_at < :d", ['d' => date('Y-m-d H:i:s', time() - 180 * 86400)], [], 500)->ToArray() as $o) {
			$o->DBDelete();
		}

		return "$i incident(s)";
	}
}

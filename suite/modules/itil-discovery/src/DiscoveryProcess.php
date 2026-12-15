<?php

namespace ItilSuite\Discovery;

use CMDBObject;
use DBObjectSearch;
use DBObjectSet;
use iBackgroundProcess;
use ItilSuite\Ui;
use MetaModel;

/** Entretien : actifs disparus, ordinateurs de l'annuaire, vieux passages */
class DiscoveryProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 3600;
	}

	public function Process($iUnixTimeLimit)
	{
		$s = Settings::All();
		if (!$s['enabled']) {
			return 'désactivée';
		}
		CMDBObject::SetTrackInfo(Ui::T('Découverte du réseau', 'Network discovery'));
		$iMissing = 0;
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT DiscoveredAsset WHERE status IN ('integrated', 'review') AND last_seen < :d"), [], ['d' => date('Y-m-d H:i:s', time() - $s['missing_days'] * 86400)]);
		while (time() < $iUnixTimeLimit && ($o = $oSet->Fetch())) {
			$bIntegrated = $o->Get('status') === 'integrated';
			$o->Set('status', 'missing');
			$o->DBWrite();
			$iMissing++;
			if ($s['obsolete'] && $bIntegrated && ($oCi = MetaModel::GetObject('FunctionalCI', $o->Get('ci_id'), false, true)) !== null && MetaModel::IsValidAttCode(get_class($oCi), 'status') && $oCi->Get('status') === 'production') {
				$oCi->Set('status', 'obsolete');
				$oCi->DBWrite();
				$o->Set('applied', json_encode(['@obsolete' => true] + (array) json_decode((string) $o->Get('applied'), true), JSON_UNESCAPED_UNICODE));
				$o->DBWrite();
			}
		}
		$iDirectory = $s['directory'] ? self::Directory() : 0;
		$oOld = new DBObjectSet(DBObjectSearch::FromOQL("SELECT DiscoveryRun WHERE status IN ('done', 'failed') AND ended_at < :d"), [], ['d' => date('Y-m-d H:i:s', time() - 90 * 86400)]);
		while (time() < $iUnixTimeLimit && ($o = $oOld->Fetch())) {
			$o->DBDelete();
		}

		return "$iMissing disparu(s), $iDirectory ordinateur(s) de l'annuaire";
	}

	/** Ordinateurs et sous-réseaux déclarés dans Active Directory */
	public static function Directory(): int
	{
		if (!class_exists('ItilSuite\Directory\DirectoryStore')) {
			return 0;
		}
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT DiscoveryCollector WHERE status = 'active'"), ['id' => true]);
		$oCollector = $oSet->Fetch();
		if ($oCollector === null) {
			return 0;
		}
		$oReconciler = new Reconciler($oCollector);
		$i = 0;
		foreach (\ItilSuite\Directory\DirectoryStore::All() as $sId => $a) {
			if ($a['type'] !== 'ad' || ($a['security'] !== 'none' && !\ItilSuite\Directory\LdapClient::TlsAvailable(\ItilSuite\Directory\LdapClient::Options($a)))) {
				continue;
			}
			try {
				$oClient = new \ItilSuite\Directory\LdapClient($a);
				$oClient->BindService();
				foreach ($oClient->Search($a['base_dn'], '(&(objectCategory=computer)(!(userAccountControl:1.2.840.113556.1.4.803:=2)))', ['name', 'dNSHostName', 'operatingSystem', 'operatingSystemVersion', 'lastLogonTimestamp']) as $c) {
					$iLogon = (int) (((float) ($c['lastlogontimestamp'][0] ?? 0)) / 10000000 - 11644473600);
					if ($iLogon < time() - 90 * 86400) {
						continue; // compte d'ordinateur abandonné
					}
					$sHost = (string) ($c['dnshostname'][0] ?? '');
					$sIp = $sHost !== '' ? gethostbyname($sHost) : '';
					if (filter_var($sIp, FILTER_VALIDATE_IP) === false) {
						continue;
					}
					$sOs = (string) ($c['operatingsystem'][0] ?? '');
					preg_match('/\((\d+)\)/', (string) ($c['operatingsystemversion'][0] ?? ''), $m);
					$oReconciler->Host(['ip' => $sIp, 'dns' => $sHost, 'ports' => [], 'directory' => ['os' => $sOs, 'version' => $m[1] ?? '']], null);
					$i++;
				}
				$sRoot = preg_match('/(DC=.*)$/i', $a['base_dn'], $m) ? $m[1] : '';
				foreach ($oClient->Search("CN=Subnets,CN=Sites,CN=Configuration,$sRoot", '(objectClass=subnet)', ['cn', 'description', 'location']) as $n) {
					$oReconciler->Subnet(['cidr' => $n['cn'][0] ?? '', 'name' => $n['description'][0] ?? $n['location'][0] ?? '', 'source' => 'Active Directory']);
				}
			} catch (\Throwable $e) {
				\IssueLog::Warning("Découverte, annuaire $sId : ".$e->getMessage());
			}
		}

		return $i;
	}
}

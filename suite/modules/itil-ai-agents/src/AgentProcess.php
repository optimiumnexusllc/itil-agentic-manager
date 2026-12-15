<?php

namespace ItilSuite\AI;

use CMDBObject;
use DBObjectSearch;
use DBObjectSet;
use iBackgroundProcess;
use ItilSuite\Mail;
use ItilSuite\Ui;
use MetaModel;

/** Fait travailler les agents sur les tickets en attente */
class AgentProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 30;
	}

	public function Process($iUnixTimeLimit)
	{
		if (!AgentRunner::Enabled()) {
			return 'désactivé';
		}
		$iLimit = min($iUnixTimeLimit, time() + 240); // laisse la main aux autres tâches planifiées
		$aCount = [];
		try {
			Knowledge::Refresh(min($iLimit, time() + 60));
			foreach (Agent::All() as $sCode => $oAgent) {
				$sMode = Agent::Conf($sCode)['mode'];
				if ($sMode === 'off') {
					continue;
				}
				foreach ($oAgent->Candidates(20) as $oObj) {
					if (time() >= $iLimit || !AgentRunner::Enabled()) {
						break 2;
					}
					AgentRunner::Handle($oAgent, $oObj, $sMode);
					$aCount[$sCode] = ($aCount[$sCode] ?? 0) + 1;
				}
			}
			$this->Retry($iLimit);
		} catch (EngineDown $e) {
			return 'moteur indisponible : '.$e->getMessage();
		}

		return $aCount === [] ? 'rien à traiter' : json_encode($aCount);
	}

	private function Retry(int $iLimit): void
	{
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT AIAction WHERE status = 'failed'"));
		while (time() < $iLimit && AgentRunner::Enabled() && ($o = $oSet->Fetch())) {
			$oAgent = Agent::All()[$o->Get('agent')] ?? null;
			$oObj = MetaModel::GetObject($o->Get('object_class'), $o->Get('object_key'), false, true);
			$sMode = $oAgent === null ? 'off' : Agent::Conf($o->Get('agent'))['mode'];
			if ($sMode !== 'off' && $oObj !== null) {
				AgentRunner::Handle($oAgent, $oObj, $sMode);
			}
		}
	}
}

/** Surveille les délais de résolution et les vagues de tickets semblables, et prévient par e-mail */
class SentinelProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 300;
	}

	public function Process($iUnixTimeLimit)
	{
		if (!AgentRunner::Enabled() || !Llm::Setting('sentinel', true)) {
			return 'désactivé';
		}

		return $this->Deadlines().' délai(s), '.$this->Surges(min($iUnixTimeLimit, time() + 60)).' vague(s)';
	}

	private static function Alert(array $aTo, string $sTitle, string $sHtml, string $sUrl): ?string
	{
		return Mail::Send($aTo, $sTitle, Mail::Layout($sTitle, $sHtml, Ui::T('Ouvrir', 'Open'), $sUrl));
	}

	private static function Managers(): array
	{
		return preg_split('/[\s,;]+/', (string) Llm::Setting('alert_emails', ''), -1, PREG_SPLIT_NO_EMPTY);
	}

	private static function Record(string $sAgent, \DBObject $oObj, string $sReason, ?string $sError): void
	{
		MetaModel::NewObject('AIAction', ['agent' => $sAgent, 'object_class' => get_class($oObj), 'object_key' => $oObj->GetKey(), 'object_name' => mb_substr($oObj->GetRawName().' '.$oObj->Get('title'), 0, 250),
			'status' => 'applied', 'confidence' => 100, 'reason' => $sReason.($sError === null ? '' : ' ('.Ui::T('e-mail non envoyé : ', 'e-mail not sent: ').$sError.')'), 'created_at' => date('Y-m-d H:i:s')])->DBInsert();
	}

	private function Deadlines(): int
	{
		$iMinutes = (int) Llm::Setting('deadline_minutes', 60);
		$i = 0;
		foreach (array_filter(['UserRequest', 'Incident'], MetaModel::IsValidClass(...)) as $sClass) {
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE status NOT IN ('resolved', 'closed', 'pending') AND ttr_escalation_deadline > NOW() AND ttr_escalation_deadline < DATE_ADD(NOW(), INTERVAL $iMinutes MINUTE)"));
			while ($o = $oSet->Fetch()) {
				if (Ui::Count("SELECT AIAction WHERE agent = 'deadline' AND object_class = :c AND object_key = :k", ['c' => $sClass, 'k' => $o->GetKey()]) > 0) {
					continue;
				}
				$oAgent = (int) $o->Get('agent_id') > 0 ? MetaModel::GetObject('Person', $o->Get('agent_id'), false, true) : null;
				$aTo = array_filter([$oAgent?->Get('email'), $o->Get('team_email'), ...self::Managers()]);
				$iDeadline = Ui::Timestamp($o->Get('ttr_escalation_deadline'));
				$sText = Ui::T('Le délai de résolution expire le '.date('d/m/Y à H:i', $iDeadline).'.', 'The resolution deadline is '.date('Y-m-d H:i', $iDeadline).'.');
				self::Record('deadline', $o, $sText, self::Alert($aTo, $o->GetRawName().' : '.Ui::T('délai bientôt dépassé', 'deadline approaching'), '<p><strong>'.Ui::E($o->Get('title')).'</strong></p><p>'.Ui::E($sText).'</p>', Ui::ObjectUrl($sClass, $o->GetKey())));
				$i++;
			}
		}

		return $i;
	}

	/** Au moins n tickets semblables d'une même organisation en deux heures : panne probable */
	private function Surges(int $iLimit): int
	{
		$iMin = max(3, (int) Llm::Setting('surge_size', 4));
		$sSince = date('Y-m-d H:i:s', time() - 7200);
		$iFound = 0;
		foreach (array_filter(['UserRequest', 'Incident'], MetaModel::IsValidClass(...)) as $sClass) {
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE start_date > :since AND status NOT IN ('resolved', 'closed')"), ['start_date' => false], ['since' => $sSince], null, 300);
			if (count($oSet->ToArray()) < $iMin) {
				continue;
			}
			$aSeen = [];
			$oSet->Rewind();
			while (time() < $iLimit && ($o = $oSet->Fetch())) {
				if (isset($aSeen[$o->GetKey()])) {
					continue;
				}
				try {
					$aNear = array_filter(Knowledge::Nearest(Knowledge::VectorOf($o), ['ticket'], (int) $o->Get('org_id'), 50, 0.75, $sSince), static fn ($a) => $a['class'] === $sClass);
				} catch (EngineDown $e) {
					return $iFound;
				}
				foreach ($aNear as $a) {
					$aSeen[$a['key']] = true;
				}
				$aKeys = array_column($aNear, 'key');
				if (count($aKeys) < $iMin || Ui::Count("SELECT AIAction WHERE agent = 'surge' AND object_class = :c AND object_key IN (".implode(',', array_map('intval', $aKeys)).')', ['c' => $sClass]) > 0) {
					continue;
				}
				$sTitle = Ui::T(count($aKeys).' tickets semblables en deux heures', count($aKeys).' similar tickets within two hours');
				self::Record('surge', $o, $sTitle, self::Alert(self::Managers(), $sTitle.' : '.$o->Get('org_name'), '<p>'.Ui::E(Ui::T('Une panne commune est probable. Premier ticket : ', 'A common failure is likely. First ticket: ').$o->Get('title')).'</p>', Ui::ObjectUrl($sClass, $o->GetKey())));
				$iFound++;
			}
		}

		return $iFound;
	}
}

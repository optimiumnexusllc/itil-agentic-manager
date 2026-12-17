<?php

namespace ItilSuite\Notify;

use Combodo\iTop\Service\Events\EventData;
use Combodo\iTop\Service\Events\EventService;
use Combodo\iTop\Service\Events\iEventServiceSetup;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Le support a écrit au demandeur : seul iTop « modifié » existait, qui renverrait aussi au demandeur ses propres messages */
class AgentReply implements iEventServiceSetup
{
	public function RegisterEventsAndListeners()
	{
		foreach (['UserRequest', 'Incident'] as $sClass) {
			EventService::RegisterListener(EVENT_DB_AFTER_WRITE, [$this, 'OnWrite'], $sClass);
		}
	}

	public function OnWrite(EventData $oEvent): void
	{
		if ($oEvent->Get('is_new') || !array_key_exists('public_log', $oEvent->Get('changes'))) {
			return;
		}
		$oTicket = $oEvent->Get('object');
		$aLast = $oTicket->Get('public_log')->GetAsArray()[0] ?? null;
		$oUser = (int) ($aLast['user_id'] ?? 0) > 0 ? MetaModel::GetObject('User', (int) $aLast['user_id'], false, true) : null;
		if ($oUser === null || \UserRights::IsPortalUser($oUser) || ((int) $oUser->Get('contactid') > 0 && (int) $oUser->Get('contactid') === (int) $oTicket->Get('caller_id'))) {
			return;
		}
		$sClasses = implode("', '", MetaModel::EnumParentClasses(get_class($oTicket), ENUM_PARENT_CLASSES_ALL));
		$oSearch = DBObjectSearch::FromOQL("SELECT TriggerOnAgentReply WHERE target_class IN ('$sClasses')");
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch);
		while ($oTrigger = $oSet->Fetch()) {
			try {
				$oTrigger->DoActivate($oTicket->ToArgs('this'));
			} catch (\Throwable $e) {
				\IssueLog::Error('Réponse du support, alerte : '.$e->getMessage());
			}
		}
	}
}

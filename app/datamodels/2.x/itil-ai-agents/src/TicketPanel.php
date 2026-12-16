<?php

namespace ItilSuite\AI;

use AbstractApplicationUIExtension;
use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Ui;

/** Onglet « Assistant IA » sur la fiche des tickets */
class TicketPanel extends AbstractApplicationUIExtension
{
	public function OnDisplayRelations($oObject, $oPage, $bEditMode = false)
	{
		if ($bEditMode || !AgentRunner::Enabled() || !(in_array(get_class($oObject), ['UserRequest', 'Incident'], true) || is_a($oObject, 'Change')) || $oObject->IsNew()) {
			return;
		}
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT AIAction WHERE object_class = :c AND object_key = :k AND status IN ('suggested', 'applied', 'reverted', 'rejected')"), ['created_at' => false], ['c' => get_class($oObject), 'k' => $oObject->GetKey()]);
		$aActions = array_map(AgentRunner::ForUi(...), array_values($oSet->ToArray()));
		$iPending = count(array_filter($aActions, static fn ($a) => $a['status'] === 'suggested'));
		$aBoot = ['token' => Ui::Token(), 'fr' => str_starts_with(\Dict::GetUserLanguage(), 'FR'), 'root' => \utils::GetAbsoluteUrlAppRoot(), 'url' => Ui::PageUrl('itil-ai-agents', 'index.php'), 'ticketActions' => $aActions];
		$oPage->SetCurrentTab('ItilAI:Tab', Ui::T('Assistant IA', 'AI assistant').($iPending > 0 ? " ($iPending)" : ''));
		$oPage->add('<div class="its-page its-panel" id="its-ticket-ai"></div><script>window.ITS='.json_encode($aBoot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_INVALID_UTF8_SUBSTITUTE).';</script>');
		$oPage->LinkScriptFromURI(Ui::ModuleUrl('itil-suite-base', 'assets/suite.js'));
		$oPage->LinkScriptFromURI(Ui::ModuleUrl('itil-ai-agents', 'assets/ai.js'));
	}
}

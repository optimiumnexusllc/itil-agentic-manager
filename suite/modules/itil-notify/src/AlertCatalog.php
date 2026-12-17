<?php

namespace ItilSuite\Notify;

use ItilSuite\Ui;
use MetaModel;

/** Ce qu'une alerte peut surveiller, filtrer, dire et à qui */
class AlertCatalog
{
	public const CHANNELS = ['email', 'app', 'teams', 'slack', 'gchat', 'webhook'];

	public static function Events(): array
	{
		return [
			'create' => ['trigger' => 'TriggerOnObjectCreate', 'label' => Ui::T('est créé', 'is created')],
			'state' => ['trigger' => 'TriggerOnStateEnter', 'label' => Ui::T('passe à un état', 'reaches a state')],
			'leave' => ['trigger' => 'TriggerOnStateLeave', 'label' => Ui::T('quitte un état', 'leaves a state')],
			'update' => ['trigger' => 'TriggerOnObjectUpdate', 'label' => Ui::T('est modifié', 'is changed')],
			'portal' => ['trigger' => 'TriggerOnPortalUpdate', 'label' => Ui::T('reçoit un message du demandeur', 'gets a message from the caller')],
			'answer' => ['trigger' => 'TriggerOnAgentReply', 'label' => Ui::T('reçoit une réponse du support', 'gets an answer from support')],
			'threshold' => ['trigger' => 'TriggerOnThresholdReached', 'label' => Ui::T('atteint un seuil de délai (SLA)', 'reaches a deadline threshold (SLA)')],
			'delay' => ['trigger' => 'TriggerOnDelay', 'label' => Ui::T('ne bouge plus depuis un moment', 'has not moved for a while')],
			'delete' => ['trigger' => 'TriggerOnObjectDelete', 'label' => Ui::T('est supprimé', 'is deleted')],
		];
	}

	/** @return array<string, string> */
	public static function Classes(): array
	{
		$a = [];
		foreach (['UserRequest', 'Incident', 'Problem', 'Change', 'RoutineChange', 'NormalChange', 'EmergencyChange', 'WorkOrder', 'FunctionalCI', 'Server', 'NetworkDevice', 'PC', 'VirtualMachine', 'Licence', 'Contract', 'CustomerContract', 'ProviderContract', 'Person', 'User', 'FAQ', 'DiscoveredAsset'] as $sClass) {
			if (MetaModel::IsValidClass($sClass)) {
				$a[$sClass] = MetaModel::GetName($sClass);
			}
		}

		return $a;
	}

	/** Champs filtrables et états d'une classe */
	public static function Describe(string $sClass): array
	{
		$aFields = [];
		$aDates = [];
		$aWatches = [];
		foreach (MetaModel::ListAttributeDefs($sClass) as $sCode => $oAtt) {
			if ($oAtt instanceof \AttributeStopWatch) {
				$aWatches[$sCode] = ['label' => $oAtt->GetLabel(), 'thresholds' => array_map('strval', array_keys($oAtt->ListThresholds()))];
				continue;
			}
			if ($oAtt instanceof \AttributeDateTime) {
				$aDates[$sCode] = $oAtt->GetLabel();
			}
			if ($oAtt instanceof \AttributeExternalKey && $oAtt->IsDirectField()) {
				$sTarget = $oAtt->GetTargetClass();
				$aFields[$sCode] = ['label' => $oAtt->GetLabel(), 'type' => 'key', 'target' => $sTarget];
			} elseif ($oAtt instanceof \AttributeEnum && !$oAtt instanceof \AttributeMetaEnum && $oAtt->IsDirectField()) {
				$aFields[$sCode] = ['label' => $oAtt->GetLabel(), 'type' => 'enum', 'values' => $oAtt->GetAllowedValues() ?? []];
			} elseif ($oAtt instanceof \AttributeInteger && $oAtt->IsDirectField() && !in_array($sCode, ['id'], true)) {
				$aFields[$sCode] = ['label' => $oAtt->GetLabel(), 'type' => 'number'];
			} elseif (in_array(substr(strrchr('\\'.get_class($oAtt), '\\'), 1), ['AttributeString', 'AttributeText', 'AttributeHTML', 'AttributeLongText'], true) && $oAtt->IsDirectField()) {
				$aFields[$sCode] = ['label' => $oAtt->GetLabel(), 'type' => 'text'];
			}
		}
		$sState = MetaModel::GetStateAttributeCode($sClass);
		$aStates = [];
		if ($sState !== '') {
			foreach (array_keys(MetaModel::EnumStates($sClass)) as $sCode) {
				$aStates[$sCode] = MetaModel::GetStateLabel($sClass, $sCode);
			}
		}

		return ['fields' => $aFields, 'dates' => $aDates, 'watches' => $aWatches, 'states' => $aStates, 'recipients' => self::Recipients($sClass), 'variables' => self::Variables($sClass)];
	}

	/**
	 * Destinataires proposés : code => [libellé, OQL]. Toutes les requêtes portent sur Contact ou une de ses classes,
	 * seules à avoir une adresse.
	 */
	public static function Recipients(string $sClass): array
	{
		$a = [];
		$fnHas = static fn (string $s) => MetaModel::IsValidAttCode($sClass, $s);
		$fnHas('caller_id') && $a['caller'] = [Ui::T('Demandeur', 'Caller'), 'SELECT Person WHERE id = :this->caller_id'];
		$fnHas('agent_id') && $a['agent'] = [Ui::T('Agent en charge', 'Agent in charge'), 'SELECT Person WHERE id = :this->agent_id'];
		if ($fnHas('team_id')) {
			$a['team'] = [Ui::T('Adresse de l\'équipe', 'Team address'), 'SELECT Team WHERE id = :this->team_id'];
			$a['members'] = [Ui::T('Membres de l\'équipe', 'Team members'), "SELECT Person AS p JOIN lnkPersonToTeam AS l ON l.person_id = p.id WHERE l.team_id = :this->team_id AND p.status = 'active'"];
		}
		$fnHas('agent_id') && MetaModel::IsValidAttCode('Person', 'manager_id') && $a['agent_manager'] = [Ui::T('Responsable de l\'agent', 'Agent\'s manager'), 'SELECT Person AS m JOIN Person AS p ON p.manager_id = m.id WHERE p.id = :this->agent_id'];
		$fnHas('caller_id') && MetaModel::IsValidAttCode('Person', 'manager_id') && $a['caller_manager'] = [Ui::T('Responsable du demandeur', 'Caller\'s manager'), 'SELECT Person AS m JOIN Person AS p ON p.manager_id = m.id WHERE p.id = :this->caller_id'];
		if (MetaModel::IsSameFamilyBranch($sClass, 'Ticket')) {
			$a['linked'] = [Ui::T('Contacts liés au ticket', 'Contacts linked to the ticket'), 'SELECT Contact AS c JOIN lnkContactToTicket AS l ON l.contact_id = c.id WHERE l.ticket_id = :this->id'];
			// Sans les contacts calculés par l'analyse d'impact : ils ne suivent pas la conversation
			$a['copies'] = [Ui::T('Personnes en copie', 'People in copy'), "SELECT Contact AS c JOIN lnkContactToTicket AS l ON l.contact_id = c.id WHERE l.ticket_id = :this->id AND l.role_code = 'manual'"];
		}
		if (MetaModel::IsSameFamilyBranch($sClass, 'FunctionalCI')) {
			$a['linked'] = [Ui::T('Contacts liés à l\'équipement', 'Contacts linked to the equipment'), 'SELECT Contact AS c JOIN lnkContactToFunctionalCI AS l ON l.contact_id = c.id WHERE l.functionalci_id = :this->id'];
		}
		if (MetaModel::IsSameFamilyBranch($sClass, 'Contract')) {
			$a['linked'] = [Ui::T('Contacts liés au contrat', 'Contacts linked to the contract'), 'SELECT Contact AS c JOIN lnkContactToContract AS l ON l.contact_id = c.id WHERE l.contract_id = :this->id'];
		}

		return $a;
	}

	/** Variables insérables dans un message */
	public static function Variables(string $sClass): array
	{
		$a = ['$this->friendlyname$' => Ui::T('Nom ou référence', 'Name or reference')];
		foreach (['title', 'description', 'solution', 'org_name', 'caller_id_friendlyname', 'agent_id_friendlyname', 'team_name', 'service_name', 'servicesubcategory_name', 'priority', 'status', 'start_date', 'ttr_escalation_deadline', 'name', 'location_name', 'serialnumber', 'end_date'] as $sCode) {
			if (MetaModel::IsValidAttCode($sClass, $sCode)) {
				$oAtt = MetaModel::GetAttributeDef($sClass, $sCode);
				$sCast = $oAtt instanceof \AttributeEnum ? "label($sCode)" : $sCode;
				$a["\$this->$sCast\$"] = $oAtt->GetLabel();
			}
		}
		if (MetaModel::IsValidAttCode($sClass, 'public_log')) {
			$a['$this->head(public_log)$'] = Ui::T('Dernier message public', 'Last public message');
		}
		$a['$this->url()$'] = Ui::T('Lien console', 'Console link');
		$a['$this->url(itop-portal)$'] = Ui::T('Lien portail', 'Portal link');

		return $a;
	}

	/** Alertes prêtes à l'emploi */
	public static function Templates(): array
	{
		$fnTicket = static function (string $sCode, string $sFr, string $sEn, array $aMore) {
			return ['code' => $sCode, 'name' => Ui::T($sFr, $sEn)] + $aMore + ['conditions' => [], 'match' => 'all', 'channels' => ['email'], 'importance' => 'normal', 'link' => 'portal', 'contacts' => [], 'webhook_url' => '', 'states' => [], 'attributes' => [], 'watch' => '', 'threshold' => '', 'date' => '', 'delay' => 0, 'delay_unit' => 60, 'repeat' => 0, 'times' => 1, 'hours' => ''];
		};
		$a = [];
		foreach (array_filter(['UserRequest', 'Incident'], MetaModel::IsValidClass(...)) as $sClass) {
			$sKind = $sClass === 'Incident' ? Ui::T('incident', 'incident') : Ui::T('demande', 'request');
			$s = strtolower($sClass);
			$a[] = $fnTicket("$s-received", "Accusé de réception ($sKind)", "Acknowledgement ($sKind)", ['class' => $sClass, 'event' => 'create', 'essential' => true, 'recipients' => ['caller'],
				'subject' => Ui::T('Nous avons bien reçu $this->ref$ : $this->title$', 'We received $this->ref$: $this->title$'), 'body' => Ui::T("Bonjour,\n\nVotre message est enregistré sous la référence \$this->ref\$. Une personne de l'équipe s'en occupe.\n\nVous pouvez suivre l'avancement et ajouter des précisions à tout moment.", "Hello,\n\nYour message is registered as \$this->ref\$. Someone in the team is taking care of it.\n\nYou can follow progress and add details at any time.")]);
			$a[] = $fnTicket("$s-assigned", "Affectation à l'agent ($sKind)", "Assigned to the agent ($sKind)", ['class' => $sClass, 'event' => 'state', 'states' => ['assigned'], 'essential' => true, 'recipients' => ['agent'], 'channels' => ['email', 'app'], 'link' => 'console',
				'subject' => Ui::T('À traiter : $this->ref$, priorité $this->label(priority)$', 'To handle: $this->ref$, priority $this->label(priority)$'), 'body' => Ui::T("\$this->title\$\n\nDemandeur : \$this->caller_id_friendlyname\$ (\$this->org_name\$)", "\$this->title\$\n\nCaller: \$this->caller_id_friendlyname\$ (\$this->org_name\$)")]);
			$a[] = $fnTicket("$s-resolved", "Résolution annoncée au demandeur ($sKind)", "Resolution sent to the caller ($sKind)", ['class' => $sClass, 'event' => 'state', 'states' => ['resolved'], 'essential' => true, 'recipients' => ['caller'],
				'subject' => Ui::T('$this->ref$ est résolu : $this->title$', '$this->ref$ is resolved: $this->title$'), 'body' => Ui::T("Bonjour,\n\nVoici la solution apportée :\n\n\$this->solution\$\n\nSi le problème persiste, répondez depuis le portail et nous reprendrons le dossier.", "Hello,\n\nHere is the solution:\n\n\$this->solution\$\n\nIf the problem persists, answer from the portal and we will reopen it.")]);
			$a[] = $fnTicket("$s-sla75", "Délai bientôt dépassé ($sKind)", "Deadline approaching ($sKind)", ['class' => $sClass, 'event' => 'threshold', 'watch' => 'ttr', 'threshold' => '75', 'essential' => true, 'recipients' => ['agent', 'members'], 'channels' => ['email', 'app'], 'importance' => 'high', 'link' => 'console',
				'subject' => Ui::T('75 % du délai écoulé : $this->ref$', '75% of the time is gone: $this->ref$'), 'body' => Ui::T("\$this->title\$\n\nPriorité : \$this->label(priority)\$\nAgent : \$this->agent_id_friendlyname\$", "\$this->title\$\n\nPriority: \$this->label(priority)\$\nAgent: \$this->agent_id_friendlyname\$")]);
			$a[] = $fnTicket("$s-sla100", "Délai dépassé, avec escalade ($sKind)", "Deadline missed, with escalation ($sKind)", ['class' => $sClass, 'event' => 'threshold', 'watch' => 'ttr', 'threshold' => '100', 'recipients' => ['agent', 'members', 'agent_manager'], 'channels' => ['email', 'app'], 'importance' => 'high', 'link' => 'console',
				'subject' => Ui::T('Délai dépassé : $this->ref$', 'Deadline missed: $this->ref$'), 'body' => '$this->title$']);
			$a[] = $fnTicket("$s-reply", "Réponse du demandeur ($sKind)", "Caller's reply ($sKind)", ['class' => $sClass, 'event' => 'portal', 'essential' => true, 'recipients' => ['agent'], 'channels' => ['email', 'app'], 'link' => 'console',
				'subject' => Ui::T('$this->caller_id_friendlyname$ a répondu sur $this->ref$', '$this->caller_id_friendlyname$ replied on $this->ref$'), 'body' => '$this->head(public_log)$']);
			$a[] = $fnTicket("$s-answer", "Réponse de l'agent au demandeur ($sKind)", "Agent's answer to the caller ($sKind)", ['class' => $sClass, 'event' => 'answer', 'essential' => true, 'recipients' => ['caller', 'copies'],
				'subject' => Ui::T('$this->ref$ : $this->title$', '$this->ref$: $this->title$'), 'body' => '$this->head(public_log)$']);
			$a[] = $fnTicket("$s-stale", "Ticket oublié depuis deux jours ($sKind)", "Forgotten for two days ($sKind)", ['class' => $sClass, 'event' => 'delay', 'date' => 'last_update', 'delay' => 2, 'delay_unit' => 1440, 'repeat' => 1440, 'times' => 5, 'hours' => '1-5 08:00-18:00', 'recipients' => ['agent', 'team'], 'link' => 'console',
				'conditions' => [['field' => 'status', 'op' => 'notin', 'value' => ['resolved', 'closed', 'rejected', 'pending']]],
				'subject' => Ui::T('Sans nouvelles depuis deux jours : $this->ref$', 'No news for two days: $this->ref$'), 'body' => Ui::T("\$this->title\$\n\nDemandeur : \$this->caller_id_friendlyname\$", "\$this->title\$\n\nCaller: \$this->caller_id_friendlyname\$")]);
		}
		foreach (array_filter(['Incident', 'UserRequest'], MetaModel::IsValidClass(...)) as $sClass) {
			$a[] = $fnTicket('critical', 'Priorité critique signalée à l\'équipe', 'Critical priority reported to the team', ['class' => $sClass, 'event' => 'create', 'recipients' => [], 'channels' => ['teams'], 'importance' => 'high', 'link' => 'console',
				'conditions' => [['field' => 'urgency', 'op' => 'in', 'value' => ['1']]], 'subject' => Ui::T('Urgence critique : $this->ref$', 'Critical urgency: $this->ref$'), 'body' => '$this->title$ ($this->org_name$)']);
			break;
		}

		return array_values(array_filter($a, static fn ($t) => ($t['watch'] === '' || MetaModel::IsValidAttCode($t['class'], $t['watch']))));
	}
}

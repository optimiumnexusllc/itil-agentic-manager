<?php

namespace ItilSuite\Notify;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Mail;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/**
 * Traduit une alerte décrite dans l'interface en déclencheur et actions natifs d'iTop.
 * Les notifications natives restent donc la seule mécanique d'envoi : journal, file d'attente et abonnements compris.
 */
class AlertBuilder
{
	private const PRIORITY = ['low' => '4', 'normal' => '3', 'high' => '1'];

	private static function Fail(string $sFr, string $sEn): never
	{
		throw new UserError(Ui::T($sFr, $sEn));
	}

	/** Contrôle une définition et la ramène à ses seuls champs utiles */
	public static function Validate(array $aIn): array
	{
		$sClass = (string) ($aIn['class'] ?? '');
		isset(AlertCatalog::Classes()[$sClass]) || self::Fail('Choisissez l\'objet à surveiller.', 'Choose what to watch.');
		$sEvent = (string) ($aIn['event'] ?? '');
		isset(AlertCatalog::Events()[$sEvent]) || self::Fail('Choisissez l\'événement.', 'Choose the event.');
		$aModel = AlertCatalog::Describe($sClass);
		$sName = trim((string) ($aIn['name'] ?? ''));
		$sName !== '' && mb_strlen($sName) <= 200 || self::Fail('Donnez un nom à l\'alerte.', 'Name the alert.');
		$a = ['name' => $sName, 'class' => $sClass, 'event' => $sEvent, 'match' => ($aIn['match'] ?? 'all') === 'any' ? 'any' : 'all'];
		$a['states'] = array_values(array_intersect(array_map('strval', (array) ($aIn['states'] ?? [])), array_map('strval', array_keys($aModel['states']))));
		in_array($sEvent, ['state', 'leave'], true) && $a['states'] === [] && self::Fail('Choisissez au moins un état.', 'Choose at least one state.');
		$a['attributes'] = array_values(array_filter(array_map('strval', (array) ($aIn['attributes'] ?? [])), static fn ($s) => MetaModel::IsValidAttCode($sClass, $s)));
		if ($sEvent === 'threshold') {
			$a['watch'] = (string) ($aIn['watch'] ?? '');
			$a['threshold'] = (string) ($aIn['threshold'] ?? '');
			in_array($a['threshold'], $aModel['watches'][$a['watch']]['thresholds'] ?? [], true) || self::Fail('Choisissez le délai et le seuil.', 'Choose the deadline and the threshold.');
		}
		if ($sEvent === 'delay') {
			$a['date'] = (string) ($aIn['date'] ?? '');
			isset($aModel['dates'][$a['date']]) || self::Fail('Choisissez la date de référence.', 'Choose the reference date.');
			$a['delay'] = max(1, min(10000, (int) ($aIn['delay'] ?? 0)));
			$a['delay_unit'] = in_array((int) ($aIn['delay_unit'] ?? 60), [1, 60, 1440], true) ? (int) $aIn['delay_unit'] : 60;
			$a['repeat'] = max(0, min(525600, (int) ($aIn['repeat'] ?? 0)));
			$a['times'] = max(1, min(50, (int) ($aIn['times'] ?? 1)));
			$a['hours'] = trim((string) ($aIn['hours'] ?? ''));
			$a['hours'] === '' || preg_match('/^[1-7]-[1-7] \d\d:\d\d-\d\d:\d\d$/', $a['hours']) || self::Fail('Plage horaire attendue : 1-5 08:00-18:00.', 'Expected time range: 1-5 08:00-18:00.');
		}
		$a['conditions'] = [];
		foreach ((array) ($aIn['conditions'] ?? []) as $aCondition) {
			$a['conditions'][] = self::Condition((array) $aCondition, $aModel['fields']);
		}
		$a['channels'] = array_values(array_intersect(AlertCatalog::CHANNELS, (array) ($aIn['channels'] ?? [])));
		$a['channels'] !== [] || self::Fail('Choisissez au moins un canal.', 'Choose at least one channel.');
		$a['recipients'] = array_values(array_intersect(array_keys($aModel['recipients']), (array) ($aIn['recipients'] ?? [])));
		$a['contacts'] = array_values(array_unique(array_filter(array_map('intval', (array) ($aIn['contacts'] ?? [])))));
		array_intersect($a['channels'], ['email', 'app']) !== [] && $a['recipients'] === [] && $a['contacts'] === [] && self::Fail('Choisissez qui prévenir.', 'Choose whom to notify.');
		$a['webhook_url'] = trim((string) ($aIn['webhook_url'] ?? ''));
		if (array_diff($a['channels'], ['email', 'app']) !== []) {
			count(array_diff($a['channels'], ['email', 'app'])) === 1 || self::Fail('Une alerte n\'a qu\'une seule adresse de messagerie d\'équipe : créez une alerte par canal.', 'An alert has a single chat address: create one alert per chat channel.');
			filter_var($a['webhook_url'], FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $a['webhook_url']) || self::Fail('Adresse du webhook invalide.', 'Invalid webhook address.');
		}
		$a['subject'] = trim(preg_replace('/\s+/', ' ', (string) ($aIn['subject'] ?? '')));
		$a['subject'] !== '' && mb_strlen($a['subject']) <= 250 || self::Fail('Écrivez l\'objet du message.', 'Write the message subject.');
		$a['body'] = trim((string) ($aIn['body'] ?? ''));
		mb_strlen($a['body']) <= 10000 || self::Fail('Message trop long.', 'Message too long.');
		$a['link'] = in_array($aIn['link'] ?? '', ['portal', 'console', 'none'], true) ? $aIn['link'] : 'console';
		$a['importance'] = in_array($aIn['importance'] ?? '', ['low', 'normal', 'high'], true) ? $aIn['importance'] : 'normal';

		return $a;
	}

	private static function Condition(array $a, array $aFields): array
	{
		$sField = (string) ($a['field'] ?? '');
		$aField = $aFields[$sField] ?? self::Fail('Condition : champ inconnu.', 'Condition: unknown field.');
		$sOp = (string) ($a['op'] ?? '');
		$aOps = ['enum' => ['in', 'notin', 'empty'], 'key' => ['in', 'notin', 'empty', 'notempty'], 'text' => ['contains', 'notcontains', 'equals'], 'number' => ['>=', '<=', '=']][$aField['type']];
		in_array($sOp, $aOps, true) || self::Fail("Condition sur « {$aField['label']} » : choisissez un opérateur.", "Condition on \"{$aField['label']}\": choose an operator.");
		$value = $a['value'] ?? null;
		if (in_array($sOp, ['empty', 'notempty'], true)) {
			$value = null;
		} elseif (in_array($sOp, ['in', 'notin'], true)) {
			$value = array_values(array_map('strval', (array) $value));
			$value = $aField['type'] === 'key' ? array_values(array_filter(array_map('intval', $value))) : array_values(array_intersect($value, array_map('strval', array_keys($aField['values']))));
			$value !== [] || self::Fail("Condition sur « {$aField['label']} » : choisissez une valeur.", "Condition on \"{$aField['label']}\": choose a value.");
		} elseif ($aField['type'] === 'number') {
			is_numeric($value) || self::Fail("Condition sur « {$aField['label']} » : nombre attendu.", "Condition on \"{$aField['label']}\": number expected.");
			$value = (int) $value;
		} else {
			$value = trim((string) $value);
			$value !== '' && !preg_match('/["\'\\\\%]/', $value) || self::Fail("Condition sur « {$aField['label']} » : texte vide ou contenant \" ' \\ %.", "Condition on \"{$aField['label']}\": empty text or containing \" ' \\ %.");
		}

		return ['field' => $sField, 'op' => $sOp, 'value' => $value];
	}

	/** Filtre OQL correspondant aux conditions, vide s'il n'y en a pas */
	public static function Filter(array $a): string
	{
		if ($a['conditions'] === []) {
			return '';
		}
		$aParts = [];
		foreach ($a['conditions'] as $c) {
			$f = $c['field'];
			$fnList = static fn () => implode(', ', array_map(static fn ($v) => is_int($v) ? (string) $v : "'$v'", (array) $c['value']));
			$bKey = MetaModel::GetAttributeDef($a['class'], $f) instanceof \AttributeExternalKey;
			$aParts[] = match ($c['op']) {
				'in' => "$f IN (".$fnList().')',
				'notin' => $bKey ? "$f NOT IN (".$fnList().')' : "(ISNULL($f) OR $f NOT IN (".$fnList().'))',
				'empty' => $bKey ? "$f = 0" : "ISNULL($f)",
				'notempty' => "$f != 0",
				'contains' => "$f LIKE '%{$c['value']}%'",
				'notcontains' => "$f NOT LIKE '%{$c['value']}%'",
				'equals' => "$f = '{$c['value']}'",
				default => "$f {$c['op']} {$c['value']}",
			};
		}
		$sOql = "SELECT {$a['class']} WHERE ".implode($a['match'] === 'any' ? ' OR ' : ' AND ', $aParts);
		DBObjectSearch::FromOQL($sOql); // une requête refusée ne doit pas être enregistrée

		return $sOql;
	}

	public static function RecipientsOql(array $a): string
	{
		$aAll = AlertCatalog::Recipients($a['class']);
		$aOql = array_map(static fn ($s) => $aAll[$s][1], $a['recipients']);
		if ($a['contacts'] !== []) {
			$aOql[] = 'SELECT Contact WHERE id IN ('.implode(', ', $a['contacts']).')';
		}

		return implode(' UNION ', $aOql);
	}

	private static function Link(array $a): ?string
	{
		return match ($a['link']) {
			'portal' => '$this->url(itop-portal)$', 'console' => '$this->url()$', default => null,
		};
	}

	public static function Html(array $a): string
	{
		// Le texte est protégé ; les variables de texte enrichi (solution, journal) sont remplacées ensuite par iTop
		$sBody = '<p>'.str_replace("\n\n", '</p><p>', nl2br(str_replace("\r", '', Ui::E($a['body'])), false)).'</p>';
		$sBody = str_replace(["<br>\n<br>\n", '-&gt;'], ['</p><p>', '->'], $sBody);
		$sBody = preg_replace('/\$this->(description|solution)\$/', '$this->html($1)$', $sBody);

		$sHtml = str_replace('-&gt;', '->', Mail::Layout($a['subject'], $sBody, self::Link($a) === null ? null : Ui::T('Ouvrir', 'Open'), self::Link($a)));
		// Un titre ou un nom vient d'un utilisateur : dans un e-mail, il est toujours rendu comme du texte, jamais comme du HTML
		$sHtml = preg_replace('/\$this->head\((\w+)\)\$/', '$this->head_html($1)$', $sHtml);

		return preg_replace('/\$this->((?:\w+->)*)(?!id\$)(?:label\((\w+)\)|(\w+))\$/', '$this->$1html($2$3)$', $sHtml);
	}

	public static function Save(array $aIn, int $iId, bool $bActive): int
	{
		$a = self::Validate($aIn);
		$oAlert = $iId > 0 ? MetaModel::GetObject('NotifyAlert', $iId, false) : MetaModel::NewObject('NotifyAlert');
		$oAlert !== null || self::Fail('Alerte introuvable.', 'Alert not found.');
		$oTrigger = self::Compile($a, $oAlert, $bActive);
		$oAlert->Set('name', $a['name']);
		$oAlert->Set('status', $bActive ? 'active' : 'inactive');
		$oAlert->Set('event', $a['event']);
		$oAlert->Set('target_class', $a['class']);
		$oAlert->Set('definition', json_encode($a, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		$oAlert->Set('trigger_id', $oTrigger->GetKey());
		$oAlert->Set('updated_at', date('Y-m-d H:i:s'));
		$oAlert->Set('updated_by', \UserRights::GetUser());
		$oAlert->DBWrite();

		return (int) $oAlert->GetKey();
	}

	private static function Compile(array $a, DBObject $oAlert, bool $bActive): DBObject
	{
		$sTriggerClass = AlertCatalog::Events()[$a['event']]['trigger'];
		$oOld = (int) $oAlert->Get('trigger_id') > 0 ? MetaModel::GetObject('Trigger', $oAlert->Get('trigger_id'), false, true) : null;
		$aOldActions = self::Actions($oOld);
		// iTop n'accepte qu'un état par déclencheur : les états suivants passent par le filtre d'une même requête de modification
		$bSeveralStates = in_array($a['event'], ['state', 'leave'], true) && count($a['states']) > 1;
		if ($bSeveralStates && $a['event'] === 'leave') {
			self::Fail('Pour « quitte un état », choisissez un seul état.', 'For "leaves a state", choose a single state.');
		}
		if ($bSeveralStates) {
			$sTriggerClass = 'TriggerOnObjectUpdate';
		}
		$oTrigger = $oOld !== null && get_class($oOld) === $sTriggerClass ? $oOld : MetaModel::NewObject($sTriggerClass);
		$oTrigger->Set('description', mb_substr($a['name'], 0, 250));
		$oTrigger->Set('target_class', $a['class']);
		$sFilter = self::Filter($a);
		if ($bSeveralStates) {
			$sStates = MetaModel::GetStateAttributeCode($a['class'])." IN ('".implode("', '", $a['states'])."')";
			$sFilter = $sFilter === '' ? "SELECT {$a['class']} WHERE $sStates" : preg_replace('/ WHERE (.*)$/s', " WHERE ($1) AND $sStates", $sFilter);
			$oTrigger->Set('target_attcodes', MetaModel::GetStateAttributeCode($a['class']));
		} elseif (in_array($a['event'], ['state', 'leave'], true)) {
			$oTrigger->Set('state', $a['states'][0]);
		} elseif ($a['event'] === 'update') {
			$oTrigger->Set('target_attcodes', implode(' ', $a['attributes']));
		} elseif ($a['event'] === 'threshold') {
			$oTrigger->Set('stop_watch_code', $a['watch']);
			$oTrigger->Set('threshold_index', $a['threshold']);
		} elseif ($a['event'] === 'delay') {
			foreach (['date_attcode' => $a['date'], 'delay_minutes' => $a['delay'] * $a['delay_unit'], 'repeat_minutes' => $a['repeat'], 'max_times' => $a['times'], 'hours' => $a['hours']] as $sAtt => $value) {
				$oTrigger->Set($sAtt, $value);
			}
			if ($bActive && ($oAlert->IsNew() || $oAlert->Get('status') !== 'active' || (string) $oTrigger->Get('since') === '')) {
				$oTrigger->Set('since', date('Y-m-d H:i:s'));
			}
		}
		$oTrigger->Set('filter', $sFilter);
		$aActions = self::BuildActions($a, $bActive, $aOldActions);
		$oLinks = new \ormLinkSet($sTriggerClass, 'action_list', DBObjectSet::FromScratch('lnkTriggerAction'));
		foreach ($aActions as $i => $oAction) {
			$oLinks->AddItem(MetaModel::NewObject('lnkTriggerAction', ['action_id' => $oAction->GetKey(), 'order' => $i + 1]));
		}
		$oTrigger->Set('action_list', $oLinks);
		$oTrigger->DBWrite();
		$aKept = array_map(static fn ($o) => $o->GetKey(), $aActions);
		foreach ($aOldActions as $oAction) {
			in_array($oAction->GetKey(), $aKept, false) || $oAction->DBDelete();
		}
		if ($oOld !== null && $oOld->GetKey() !== $oTrigger->GetKey()) {
			$oOld->DBDelete();
		}

		return $oTrigger;
	}

	/** @return DBObject[] */
	private static function Actions(?DBObject $oTrigger): array
	{
		if ($oTrigger === null) {
			return [];
		}
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT Action AS a JOIN lnkTriggerAction AS l ON l.action_id = a.id WHERE l.trigger_id = :t'), [], ['t' => $oTrigger->GetKey()]);

		return array_values($oSet->ToArray());
	}

	/** @param DBObject[] $aOld @return DBObject[] */
	private static function BuildActions(array $a, bool $bActive, array $aOld): array
	{
		$aOut = [];
		$fnReuse = static function (string $sClass) use ($aOld): DBObject {
			foreach ($aOld as $o) {
				if (get_class($o) === $sClass) {
					return $o;
				}
			}

			return MetaModel::NewObject($sClass);
		};
		$sTo = self::RecipientsOql($a);
		$sLink = self::Link($a);
		foreach ($a['channels'] as $sChannel) {
			$sClass = ['email' => 'ActionEmail', 'app' => 'ActionNewsroom', 'teams' => 'ActionMicrosoftTeamsNotification', 'slack' => 'ActionSlackNotification', 'gchat' => 'ActionGoogleChatNotification', 'webhook' => 'ActionWebhook'][$sChannel];
			$sText = $a['body'].($sLink === null ? '' : "\n$sLink");
			$aValues = match ($sChannel) {
				'email' => ['from' => (string) MetaModel::GetConfig()->Get('email_default_sender_address') ?: 'itil@localhost.localdomain', 'from_label' => (string) MetaModel::GetConfig()->Get('email_default_sender_label') ?: \ItilBrand::Name(), 'to' => $sTo, 'subject' => $a['subject'], 'body' => self::Html($a), 'importance' => $a['importance'], 'ignore_notify' => 'no'],
				'app' => ['title' => mb_substr($a['subject'], 0, 250), 'message' => $a['body'] !== '' ? $a['body'] : $a['subject'], 'recipients' => $sTo, 'priority' => self::PRIORITY[$a['importance']], 'url' => $sLink ?? '$this->url()$'],
				'teams' => ['title' => $a['subject'], 'message' => $sText, 'json_format' => 'adaptive_card', 'theme_color' => ltrim(\ItilBrand::Values('default')['primary'], '#')],
				'slack', 'gchat' => ['message' => "*{$a['subject']}*\n$sText"],
				// « Content-type » : la casse exacte que cherche iTop, sans quoi il ne protège pas les guillemets
				default => ['method' => 'post', 'headers' => 'Content-type: application/json', 'payload' => json_encode(['event' => $a['event'], 'class' => $a['class'], 'id' => '$this->id$', 'name' => '$this->friendlyname$', 'subject' => $a['subject'], 'message' => $a['body'], 'url' => '$this->url()$'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
			};
			$oAction = $fnReuse($sClass);
			$oAction->Set('name', mb_substr($a['name'].' ('.$sChannel.')', 0, 250));
			$oAction->Set('status', $bActive ? 'enabled' : 'disabled');
			if (!in_array($sChannel, ['email', 'app'], true)) {
				$oAction->Set('remoteapplicationconnection_id', self::Connection($sChannel, $a['webhook_url']));
			}
			foreach ($aValues as $sAtt => $value) {
				$oAction->Set($sAtt, $value);
			}
			$oAction->DBWrite();
			$aOut[] = $oAction;
		}

		return $aOut;
	}

	/** Connexion native vers une adresse de webhook, partagée entre les alertes qui l'utilisent */
	private static function Connection(string $sChannel, string $sUrl): int
	{
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT RemoteApplicationConnection WHERE url = :u'), [], ['u' => $sUrl]);
		if ($o = $oSet->Fetch()) {
			return (int) $o->GetKey();
		}
		$sType = ['teams' => 'Microsoft Teams', 'slack' => 'Slack', 'gchat' => 'Google Chat', 'webhook' => 'Other / Generic'][$sChannel];
		$oTypes = new DBObjectSet(DBObjectSearch::FromOQL('SELECT RemoteApplicationType WHERE name = :n'), [], ['n' => $sType]);
		$oType = $oTypes->Fetch() ?? MetaModel::NewObject('RemoteApplicationType', ['name' => $sType]);
		$oType->IsNew() && $oType->DBInsert();
		$o = MetaModel::NewObject('RemoteApplicationConnection', ['name' => $sType.' '.substr(hash('sha256', $sUrl), 0, 8), 'remoteapplicationtype_id' => $oType->GetKey(), 'environment' => '3-production', 'url' => $sUrl]);

		return (int) $o->DBInsert();
	}

	public static function Delete(int $iId): void
	{
		$oAlert = MetaModel::GetObject('NotifyAlert', $iId, false) ?? self::Fail('Alerte introuvable.', 'Alert not found.');
		$oTrigger = MetaModel::GetObject('Trigger', $oAlert->Get('trigger_id'), false, true);
		foreach (self::Actions($oTrigger) as $oAction) {
			$oAction->DBDelete();
		}
		$oAlert->DBDelete();
		$oTrigger?->DBDelete();
	}

	/** Reprend la marque et l'expéditeur actuels dans toutes les alertes */
	public static function RebuildAll(): int
	{
		$i = 0;
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT NotifyAlert'));
		while ($o = $oSet->Fetch()) {
			$a = json_decode((string) $o->Get('definition'), true);
			if (is_array($a)) {
				self::Save($a, (int) $o->GetKey(), $o->Get('status') === 'active');
				$i++;
			}
		}

		return $i;
	}

	/** Le déclencheur en une phrase */
	private static function When(array $a): string
	{
		$sClass = (string) ($a['class'] ?? '');
		if (!MetaModel::IsValidClass($sClass)) {
			return Ui::T('objet disparu du modèle', 'object no longer in the model');
		}
		$aStates = array_map(static fn ($s) => '« '.MetaModel::GetStateLabel($sClass, $s).' »', $a['states'] ?? []);
		$sStates = implode(Ui::T(' ou ', ' or '), $aStates);
		$iDelay = (int) ($a['delay'] ?? 0);

		return match ($a['event']) {
			'state' => Ui::T("passe à $sStates", "reaches $sStates"),
			'leave' => Ui::T("quitte $sStates", "leaves $sStates"),
			'threshold' => Ui::T("atteint {$a['threshold']} % du délai « ".MetaModel::GetLabel($sClass, $a['watch']).' »', "reaches {$a['threshold']}% of \"".MetaModel::GetLabel($sClass, $a['watch']).'"'),
			'delay' => Ui::T('ne bouge plus depuis ', 'has not moved for ').$iDelay.' '.[1 => 'min', 60 => 'h', 1440 => Ui::T('jour(s)', 'day(s)')][$a['delay_unit']],
			default => AlertCatalog::Events()[$a['event']]['label'],
		}.($a['conditions'] === [] ? '' : Ui::T(', sous conditions', ', with conditions'));
	}

	public static function ForUi(): array
	{
		$aOut = [];
		$aManaged = [0];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT NotifyAlert'), ['name' => true]);
		while ($o = $oSet->Fetch()) {
			$aManaged[] = (int) $o->Get('trigger_id');
			$aOut[] = ['id' => (int) $o->GetKey(), 'active' => $o->Get('status') === 'active', 'definition' => json_decode((string) $o->Get('definition'), true), 'when' => self::When((array) json_decode((string) $o->Get('definition'), true)), 'class_label' => MetaModel::IsValidClass($o->Get('target_class')) ? MetaModel::GetName($o->Get('target_class')) : $o->Get('target_class'),
				'sent' => Ui::Count('SELECT EventNotification WHERE trigger_id = :t AND date > :d', ['t' => $o->Get('trigger_id'), 'd' => date('Y-m-d H:i:s', time() - 30 * 86400)])];
		}
		$aNative = [];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT Trigger WHERE id NOT IN ('.implode(', ', $aManaged).')'));
		while ($o = $oSet->Fetch()) {
			$aNative[] = ['name' => $o->Get('description'), 'type' => MetaModel::GetName(get_class($o)), 'url' => Ui::ObjectUrl(get_class($o), $o->GetKey()), 'actions' => $o->Get('action_list')->Count()];
		}

		return ['alerts' => $aOut, 'native' => $aNative];
	}

	/** Message et destinataires tels qu'ils seraient pour un objet réel, le plus récent qui remplit les conditions */
	public static function Preview(array $aIn): array
	{
		$a = self::Validate($aIn);
		$oSearch = DBObjectSearch::FromOQL(self::Filter($a) ?: "SELECT {$a['class']}");
		$oSet = new DBObjectSet($oSearch, ['id' => false]);
		$iCount = $oSet->Count();
		$oSet->SetLimit(1);
		$oObj = $oSet->Fetch();
		$bFallback = false;
		if ($oObj === null) {
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT {$a['class']}"), ['id' => false]);
			$oSet->SetLimit(1);
			$oObj = $oSet->Fetch();
			$bFallback = true;
		}
		if ($oObj === null) {
			return ['count' => 0, 'object' => null, 'subject' => $a['subject'], 'html' => self::Html($a), 'to' => []];
		}
		$aArgs = $oObj->ToArgs('this');
		$aTo = [];
		if (($sOql = self::RecipientsOql($a)) !== '') {
			$oContacts = DBObjectSearch::FromOQL($sOql);
			$oContacts->AllowAllData();
			$oSet = new DBObjectSet($oContacts, [], $aArgs);
			while (count($aTo) < 30 && ($o = $oSet->Fetch())) {
				$aTo[] = ['name' => $o->GetRawName(), 'email' => (string) $o->Get('email'), 'muted' => $o->Get('notify') === 'no'];
			}
		}

		return ['count' => $iCount, 'fallback' => $bFallback, 'object' => $oObj->GetRawName(), 'url' => Ui::ObjectUrl(get_class($oObj), $oObj->GetKey()), 'subject' => MetaModel::ApplyParams($a['subject'], $aArgs), 'html' => MetaModel::ApplyParams(self::Html($a), $aArgs), 'to' => $aTo, 'filter' => self::Filter($a)];
	}
}

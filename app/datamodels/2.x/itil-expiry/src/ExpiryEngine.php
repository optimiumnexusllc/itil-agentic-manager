<?php

namespace ItilSuite\Expiry;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Config;
use ItilSuite\Mail;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/**
 * Calcule les échéances à partir des règles et envoie les rappels.
 *
 * Chaque palier n'est notifié qu'une fois par objet et par date : changer la date (renouvellement) relance le cycle.
 */
class ExpiryEngine
{
	private const MAX_ATTEMPTS = 5;

	/** @return int[] paliers décroissants */
	public static function Milestones(string $sList): array
	{
		$a = array_map('intval', array_filter(array_map('trim', explode(',', $sList)), static fn ($s) => preg_match('/^\d{1,4}$/', $s)));
		rsort($a);

		return array_values(array_unique($a));
	}

	/**
	 * Palier atteint à $iDays jours de l'échéance ; négatif après expiration, null si rien n'est dû.
	 *
	 * @param int[] $aMilestones
	 */
	public static function Reached(int $iDays, array $aMilestones, int $iEvery, int $iLimit): ?int
	{
		if ($iDays < 0) {
			$iLate = -$iDays;
			if ($iEvery <= 0 || $iLate < $iEvery || $iLate > $iLimit) {
				// Expiré depuis peu : le palier 0 a pu être manqué (serveur arrêté, objet créé en retard)
				return $iLate <= max($iEvery, 1) && $iLate <= $iLimit && in_array(0, $aMilestones, true) ? 0 : null;
			}

			return -$iEvery * intdiv($iLate, $iEvery);
		}
		$iReached = null;
		foreach ($aMilestones as $m) {
			if ($m >= $iDays) {
				$iReached = $m;
			}
		}

		return $iReached;
	}

	public static function DaysLeft(string $sDate): int
	{
		return (int) round((strtotime(substr($sDate, 0, 10).' 12:00:00') - strtotime(date('Y-m-d').' 12:00:00')) / 86400);
	}

	/** Recherche des objets d'une règle dont la date est renseignée et antérieure à $iHorizon jours */
	public static function Search(DBObject $oRule, int $iHorizon): DBObjectSearch
	{
		$oSearch = DBObjectSearch::FromOQL($oRule->Get('scope_oql'));
		$sAtt = $oRule->Get('date_attcode');
		if (!Ui::IsDateAttribute($oSearch->GetClass(), $sAtt)) {
			throw new UserError(Ui::T("Règle « {$oRule->Get('name')} » : $sAtt n'est pas un champ de date de ".$oSearch->GetClass(), "Rule \"{$oRule->Get('name')}\": $sAtt is not a date field of ".$oSearch->GetClass()));
		}
		// AddCondition() donnerait le même paramètre aux deux bornes : elles s'annuleraient
		$oField = new \FieldExpression($sAtt, $oSearch->GetClassAlias());
		$oSearch->AddConditionExpression(new \BinaryExpression($oField, '<=', new \ScalarExpression(date('Y-m-d 23:59:59', time() + $iHorizon * 86400))));
		$oSearch->AddConditionExpression(new \BinaryExpression($oField, '>=', new \ScalarExpression(date('Y-m-d', time() - 3 * 365 * 86400))));

		return $oSearch;
	}

	/** @return DBObject[] */
	public static function Rules(bool $bActiveOnly = true): array
	{
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT ExpiryRule'.($bActiveOnly ? " WHERE status = 'active'" : '')), ['name' => true]);

		return $oSet->ToArray();
	}

	/** Échéances visibles par l'utilisateur courant, les plus proches d'abord */
	public static function Upcoming(int $iHorizon, int $iPast): array
	{
		$aItems = [];
		$aErrors = [];
		foreach (self::AllRules() as $oRule) {
			try {
				$oSearch = self::Search($oRule, $iHorizon);
				$sClass = $oSearch->GetClass();
				if (!\UserRights::IsAdministrator()) {
					// iTop ne filtre pas de lui-même les jetons par propriétaire
					if (MetaModel::IsValidAttCode($sClass, 'user_id')) {
						$oSearch->AddCondition('user_id', \UserRights::GetUserId(), '=');
					} elseif (\UserRights::IsActionAllowed($sClass, UR_ACTION_READ) === UR_ALLOWED_NO) {
						continue;
					}
				}
				$oSet = new DBObjectSet($oSearch);
			} catch (\Throwable $e) {
				$aErrors[] = $e instanceof UserError ? $e->getMessage() : Ui::T("Règle « {$oRule->Get('name')} » : requête invalide.", "Rule \"{$oRule->Get('name')}\": invalid query.");
				continue;
			}
			$sAtt = $oRule->Get('date_attcode');
			$aMilestones = self::Milestones($oRule->Get('milestones'));
			while ($oObj = $oSet->Fetch()) {
				$sDate = substr((string) $oObj->Get($sAtt), 0, 10);
				$iDays = self::DaysLeft($sDate);
				if ($iDays < -$iPast) {
					continue;
				}
				$sId = get_class($oObj).'::'.$oObj->GetKey().'::'.$sAtt;
				$aItems[$sId] = [
					'class' => get_class($oObj), 'key' => (int) $oObj->GetKey(), 'name' => $oObj->GetRawName(), 'type' => MetaModel::GetName(get_class($oObj)),
					'org' => self::OrgName($oObj), 'date' => $sDate, 'days' => $iDays, 'rule' => $oRule->GetRawName(), 'rule_id' => (int) $oRule->GetKey(),
					'next' => self::NextReminder($iDays, $aMilestones), 'url' => Ui::ObjectUrl(get_class($oObj), $oObj->GetKey()), 'ack' => null,
				];
			}
		}
		$oAck = new DBObjectSet(self::Unrestricted("SELECT ExpiryNotification WHERE status = 'acknowledged'"));
		$aAck = [];
		while ($o = $oAck->Fetch()) {
			$aAck[$o->Get('object_class').'::'.$o->Get('object_key').'::'.$o->Get('expiry_date')] = $o->Get('comment');
		}
		foreach ($aItems as &$a) {
			$a['ack'] = $aAck["{$a['class']}::{$a['key']}::{$a['date']}"] ?? null;
		}
		unset($a);
		usort($aItems, static fn ($x, $y) => $x['days'] <=> $y['days']);

		return ['items' => $aItems, 'errors' => $aErrors];
	}

	private static function AllRules(): array
	{
		return (new DBObjectSet(self::Unrestricted("SELECT ExpiryRule WHERE status = 'active'")))->ToArray();
	}

	private static function Unrestricted(string $sOql): DBObjectSearch
	{
		$oSearch = DBObjectSearch::FromOQL($sOql);
		$oSearch->AllowAllData();

		return $oSearch;
	}

	private static function NextReminder(int $iDays, array $aMilestones): ?int
	{
		foreach ($aMilestones as $m) {
			if ($m < $iDays) {
				return $iDays - $m;
			}
		}

		return null;
	}

	private static function OrgName(DBObject $oObj): string
	{
		foreach (['org_name', 'organization_name', 'org_id_friendlyname'] as $sAtt) {
			if (MetaModel::IsValidAttCode(get_class($oObj), $sAtt)) {
				return (string) $oObj->Get($sAtt);
			}
		}

		return '';
	}

	/** Objets pour lesquels un palier est atteint et pas encore notifié */
	private function Due(DBObject $oRule): array
	{
		$aMilestones = self::Milestones($oRule->Get('milestones'));
		if ($aMilestones === []) {
			return [];
		}
		$aDue = [];
		$sAtt = $oRule->Get('date_attcode');
		$oSet = new DBObjectSet(self::Search($oRule, max($aMilestones)));
		while ($oObj = $oSet->Fetch()) {
			$sDate = substr((string) $oObj->Get($sAtt), 0, 10);
			$iDays = self::DaysLeft($sDate);
			$iMilestone = self::Reached($iDays, $aMilestones, (int) $oRule->Get('overdue_every'), (int) $oRule->Get('overdue_limit'));
			if ($iMilestone === null) {
				continue;
			}
			$oDone = new DBObjectSet(DBObjectSearch::FromOQL(
				'SELECT ExpiryNotification WHERE object_class = :class AND object_key = :key AND expiry_date = :date AND (status = "acknowledged" OR (rule_id = :rule AND milestone <= :milestone))'
			), [], ['class' => get_class($oObj), 'key' => $oObj->GetKey(), 'date' => $sDate, 'rule' => $oRule->GetKey(), 'milestone' => $iMilestone]);
			$oRetry = null;
			$bSkip = false;
			while ($oNotif = $oDone->Fetch()) {
				if ($oNotif->Get('status') === 'failed' && (int) $oNotif->Get('milestone') === $iMilestone && (int) $oNotif->Get('attempts') < self::MAX_ATTEMPTS) {
					$oRetry = $oNotif;
				} else {
					$bSkip = true;
				}
			}
			if (!$bSkip) {
				$aTo = $this->Recipients($oRule, $oObj, $iDays);
				if ($oRetry !== null && $oRule->Get('mode') === 'digest') {
					// Les destinataires déjà servis ne reçoivent pas le rappel une seconde fois
					$aTo = array_values(array_intersect($aTo, preg_split('/\s+/', (string) $oRetry->Get('error')))) ?: $aTo;
				}
				$aDue[] = ['rule' => $oRule, 'object' => $oObj, 'date' => $sDate, 'days' => $iDays, 'milestone' => $iMilestone, 'retry' => $oRetry, 'to' => $aTo];
			}
		}

		return $aDue;
	}

	/** @return string[] */
	public function Recipients(DBObject $oRule, DBObject $oObj, int $iDays): array
	{
		$aTo = self::Emails($oRule->Get('emails'));
		if ($oRule->Get('notify_linked') === 'yes') {
			$aTo = array_merge($aTo, $this->LinkedEmails($oObj));
		}
		$sOql = trim((string) $oRule->Get('contacts_oql'));
		if ($sOql !== '') {
			$iOrg = MetaModel::IsValidAttCode(get_class($oObj), 'org_id') ? $oObj->Get('org_id') : 0;
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL($sOql), [], ['org_id' => $iOrg]);
			while ($oContact = $oSet->Fetch()) {
				$aTo = array_merge($aTo, $this->ContactEmails($oContact));
			}
		}
		if ($iDays <= (int) $oRule->Get('escalation_days')) {
			$aTo = array_merge($aTo, self::Emails($oRule->Get('escalation_emails')));
		}
		$aTo = array_values(array_unique(array_map('strtolower', array_filter($aTo))));

		// Une échéance sans contact ne doit pas passer inaperçue
		return $aTo !== [] ? $aTo : self::Emails((string) Config::Get('itil-expiry', 'fallback_emails', ''));
	}

	/** @return string[] */
	public static function Emails(string $sText): array
	{
		return array_values(array_filter(preg_split('/[\s,;]+/', $sText), static fn ($s) => filter_var($s, FILTER_VALIDATE_EMAIL) !== false));
	}

	private function LinkedEmails(DBObject $oObj): array
	{
		$sClass = get_class($oObj);
		$aTo = [];
		if (MetaModel::IsValidAttCode($sClass, 'contacts_list')) {
			$oLinks = $oObj->Get('contacts_list');
			while ($oLink = $oLinks->Fetch()) {
				$oContact = MetaModel::GetObject('Contact', $oLink->Get('contact_id'), false, true);
				if ($oContact !== null) {
					$aTo = array_merge($aTo, $this->ContactEmails($oContact));
				}
			}
		}
		foreach (['owner_id', 'user_id'] as $sAtt) {
			if (!MetaModel::IsValidAttCode($sClass, $sAtt) || (int) $oObj->Get($sAtt) === 0) {
				continue;
			}
			$oTarget = MetaModel::GetObject(MetaModel::GetAttributeDef($sClass, $sAtt)->GetTargetClass(), $oObj->Get($sAtt), false, true);
			if ($oTarget !== null && MetaModel::IsValidAttCode(get_class($oTarget), 'contactid')) {
				$oTarget = MetaModel::GetObject('Contact', $oTarget->Get('contactid'), false, true);
			}
			if ($oTarget !== null) {
				$aTo = array_merge($aTo, $this->ContactEmails($oTarget));
			}
		}

		return $aTo;
	}

	/** Une équipe sans adresse commune est remplacée par ses membres */
	private function ContactEmails(DBObject $oContact): array
	{
		if (!MetaModel::IsValidAttCode(get_class($oContact), 'email') || (MetaModel::IsValidAttCode(get_class($oContact), 'status') && $oContact->Get('status') === 'inactive')) {
			return [];
		}
		$sEmail = (string) $oContact->Get('email');
		if ($sEmail !== '' || !$oContact instanceof \Team) {
			return [$sEmail];
		}
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Person AS p JOIN lnkPersonToTeam AS l ON l.person_id = p.id WHERE l.team_id = :team AND p.status = 'active'"), [], ['team' => $oContact->GetKey()]);

		return array_filter($oSet->GetColumnAsArray('email', false));
	}

	public function Run(int $iTimeLimit): array
	{
		$aResult = ['sent' => 0, 'failed' => 0];
		$aDigests = [];
		foreach (self::Rules() as $oRule) {
			if (time() >= $iTimeLimit) {
				break;
			}
			try {
				$aDue = $this->Due($oRule);
			} catch (\Throwable $e) {
				\IssueLog::Error("Échéances, règle {$oRule->Get('name')} : ".$e->getMessage());
				$aResult['failed']++;
				continue;
			}
			foreach ($aDue as $aItem) {
				$aItem['errors'] = $aItem['to'] === [] ? [Ui::T('aucun destinataire', 'no recipient')] : [];
				if ($oRule->Get('mode') === 'digest') {
					$aDigests[] = $aItem;
					continue;
				}
				if ($aItem['to'] !== []) {
					[$sSubject, $sHtml] = $this->Message($aItem);
					$sError = Mail::Send($aItem['to'], $sSubject, $sHtml);
					$sError !== null && $aItem['errors'][] = $sError;
				}
				$this->Record($aItem, $aResult);
			}
		}
		$aPerRecipient = [];
		foreach ($aDigests as $i => $aItem) {
			foreach ($aItem['to'] as $sTo) {
				$aPerRecipient[$sTo][] = $i;
			}
		}
		foreach ($aPerRecipient as $sTo => $aIndexes) {
			[$sSubject, $sHtml] = $this->Digest(array_map(static fn ($i) => $aDigests[$i], $aIndexes));
			$sError = Mail::Send([$sTo], $sSubject, $sHtml);
			foreach ($sError === null ? [] : $aIndexes as $i) {
				$aDigests[$i]['errors'][] = "$sTo : $sError";
			}
		}
		foreach ($aDigests as $aItem) {
			$this->Record($aItem, $aResult);
		}

		return $aResult;
	}

	private function Record(array $aItem, array &$aResult): void
	{
		$oObj = $aItem['object'];
		$oNotif = $aItem['retry'] ?? MetaModel::NewObject('ExpiryNotification', [
			'rule_id' => $aItem['rule']->GetKey(), 'object_class' => get_class($oObj), 'object_key' => $oObj->GetKey(),
			'object_name' => mb_substr($oObj->GetRawName(), 0, 250), 'expiry_date' => $aItem['date'], 'milestone' => $aItem['milestone'], 'attempts' => 0,
		]);
		$bFailed = $aItem['errors'] !== [];
		$oNotif->Set('status', $bFailed ? 'failed' : 'sent');
		$oNotif->Set('attempts', (int) $oNotif->Get('attempts') + 1);
		$oNotif->Set('recipients', implode("\n", $aItem['to']));
		$oNotif->Set('error', implode("\n", $aItem['errors']));
		$oNotif->Set('sent_at', date('Y-m-d H:i:s'));
		$sTicketDays = (string) $aItem['rule']->Get('ticket_days');
		if ($sTicketDays !== '' && $aItem['days'] <= (int) $sTicketDays && (int) $aItem['rule']->Get('ticket_caller_id') > 0) {
			try {
				$oNotif->Set('ticket_ref', $this->Ticket($aItem));
			} catch (\Throwable $e) {
				$oNotif->Set('error', trim($oNotif->Get('error')."\n".Ui::T('Demande non créée : ', 'Request not created: ').$e->getMessage()));
			}
		}
		$oNotif->DBWrite();
		$aResult[$bFailed ? 'failed' : 'sent']++;
	}

	/** Une seule demande de renouvellement par objet et par échéance */
	private function Ticket(array $aItem): string
	{
		$oObj = $aItem['object'];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT ExpiryNotification WHERE object_class = :class AND object_key = :key AND expiry_date = :date AND ticket_ref != ''"), [], ['class' => get_class($oObj), 'key' => $oObj->GetKey(), 'date' => $aItem['date']]);
		if ($oPrevious = $oSet->Fetch()) {
			return $oPrevious->Get('ticket_ref');
		}
		$oCaller = MetaModel::GetObject('Person', $aItem['rule']->Get('ticket_caller_id'));
		$oTicket = MetaModel::NewObject('UserRequest', [
			'org_id' => $oCaller->Get('org_id'), 'caller_id' => $oCaller->GetKey(),
			'title' => mb_substr($this->Expand(Ui::T('À renouveler : $object$ (échéance $date$)', 'To renew: $object$ (expires $date$)'), $aItem), 0, 250),
			'description' => $this->Expand(Ui::T("\$class$ « \$object$ », organisation \$organization$, arrive à échéance le \$date$.\n\$url$", "\$class$ \"\$object$\", organization \$organization$, expires on \$date$.\n\$url$"), $aItem),
		]);
		$oTicket->DBInsert();

		return $oTicket->Get('ref');
	}

	private function Expand(string $sText, array $aItem): string
	{
		$oObj = $aItem['object'];
		$sOwner = MetaModel::IsValidAttCode(get_class($oObj), 'owner_id') ? (string) $oObj->GetAsHTML('owner_id') : '';

		return strtr($sText, [
			'$object$' => $oObj->GetRawName(), '$class$' => MetaModel::GetName(get_class($oObj)), '$organization$' => self::OrgName($oObj),
			'$date$' => date(Ui::T('d/m/Y', 'Y-m-d'), strtotime($aItem['date'])), '$days$' => (string) $aItem['days'], '$owner$' => trim(strip_tags($sOwner)),
			'$url$' => Ui::ObjectUrl(get_class($oObj), $oObj->GetKey()),
		]);
	}

	public static function Delay(int $iDays): string
	{
		return match (true) {
			$iDays === 0 => Ui::T('expire aujourd\'hui', 'expires today'),
			$iDays === 1 => Ui::T('expire demain', 'expires tomorrow'),
			$iDays > 1 => Ui::T("expire dans $iDays jours", "expires in $iDays days"),
			default => Ui::T('expiré depuis '.-$iDays.' jour'.($iDays < -1 ? 's' : ''), 'expired '.-$iDays.' day'.($iDays < -1 ? 's' : '').' ago'),
		};
	}

	/** @return array{0: string, 1: string} objet et corps HTML */
	public function Message(array $aItem): array
	{
		$sSubject = $this->Expand((string) $aItem['rule']->Get('subject') ?: '$class$ : $object$ expire le $date$', $aItem);
		$sBody = trim((string) $aItem['rule']->Get('body'));
		$sText = $sBody !== '' ? $this->Expand($sBody, $aItem)
			: $this->Expand(Ui::T('$class$ « $object$ » ', '$class$ "$object$" '), $aItem).self::Delay($aItem['days']).'.';

		return [$sSubject, Mail::Layout($sSubject, '<p>'.nl2br(Ui::E($sText)).'</p>'.self::ItemsTable([$aItem]), Ui::T('Ouvrir la fiche', 'Open the record'), Ui::ObjectUrl(get_class($aItem['object']), $aItem['object']->GetKey()))];
	}

	public function Digest(array $aItems): array
	{
		usort($aItems, static fn ($x, $y) => $x['days'] <=> $y['days']);
		$iLate = count(array_filter($aItems, static fn ($a) => $a['days'] < 0));
		$n = count($aItems);
		$sSubject = Ui::T("$n échéance".($n > 1 ? 's' : '').' à traiter', "$n expiration".($n > 1 ? 's' : '').' to handle').($iLate > 0 ? Ui::T(", dont $iLate dépassée".($iLate > 1 ? 's' : ''), ", $iLate overdue") : '');
		$sIntro = '<p>'.Ui::E(Ui::T('Vous recevez ce rappel parce que vous êtes contact ou responsable de ces éléments.', 'You receive this reminder because you are a contact or owner of these items.')).'</p>';

		return [$sSubject, Mail::Layout($sSubject, $sIntro.self::ItemsTable($aItems), Ui::T('Voir toutes les échéances', 'See all expirations'), Ui::PageUrl('itil-expiry', 'index.php'))];
	}

	private static function ItemsTable(array $aItems): string
	{
		$sRows = '';
		foreach ($aItems as $a) {
			$sColor = $a['days'] < 0 ? '#9C2F1C' : ($a['days'] <= 7 ? '#8A4B06' : '#0E686B');
			$sRows .= '<tr><td style="padding:11px 10px 11px 0;border-bottom:1px solid #DCE5E6"><a href="'.Ui::E(Ui::ObjectUrl(get_class($a['object']), $a['object']->GetKey())).'" style="color:#102A30;font-weight:600">'.Ui::E($a['object']->GetRawName()).'</a><br><span style="font-size:13px;color:#51666B">'.Ui::E(implode(', ', array_filter([MetaModel::GetName(get_class($a['object'])), self::OrgName($a['object'])]))).'</span></td>'
				.'<td style="padding:11px 0;border-bottom:1px solid #DCE5E6;text-align:right;white-space:nowrap"><strong style="color:'.$sColor.'">'.Ui::E(self::Delay($a['days'])).'</strong><br><span style="font-size:13px;color:#51666B">'.Ui::E(date(Ui::T('d/m/Y', 'Y-m-d'), strtotime($a['date']))).'</span></td></tr>';
		}

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:18px 0">'.$sRows.'</table>';
	}

	/** Marque une échéance comme prise en charge : plus aucun rappel pour cette date */
	public static function Acknowledge(string $sClass, int $iKey, string $sDate, string $sComment): void
	{
		if (!MetaModel::IsValidClass($sClass) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDate)) {
			throw new UserError(Ui::T('Échéance inconnue.', 'Unknown expiration.'));
		}
		$oObj = MetaModel::GetObject($sClass, $iKey, false);
		if ($oObj === null || \UserRights::IsActionAllowed($sClass, UR_ACTION_MODIFY, DBObjectSet::FromObject($oObj)) !== UR_ALLOWED_YES) {
			throw new UserError(Ui::T('Vous n\'avez pas le droit de modifier cet objet.', 'You are not allowed to modify this object.'));
		}
		$oNotif = MetaModel::NewObject('ExpiryNotification', [
			'object_class' => $sClass, 'object_key' => $iKey, 'object_name' => mb_substr($oObj->GetRawName(), 0, 250), 'expiry_date' => $sDate,
			'status' => 'acknowledged', 'recipients' => \UserRights::GetUser(), 'comment' => mb_substr($sComment, 0, 250), 'sent_at' => date('Y-m-d H:i:s'),
		]);
		$oNotif->AllowWrite();
		$oNotif->DBInsert();
	}
}

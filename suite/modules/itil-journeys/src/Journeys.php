<?php

namespace ItilSuite\Journeys;

use DBObject;
use iBackgroundProcess;
use ItilSuite\Automation\Automation;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use UserRights;

/** Une arrivée ou un départ : un ticket, et un ordre de travail par équipe concernée, à la bonne date */
class Journeys
{
	public const MODULE = 'itil-journeys';

	public static function Settings(): array
	{
		return ['team_id' => (int) Config::Get(self::MODULE, 'team_id', 0), 'default_team' => (int) Config::Get(self::MODULE, 'default_team', 0), 'close_access' => (bool) Config::Get(self::MODULE, 'close_access', true), 'arrival' => (array) Config::Get(self::MODULE, 'arrival', []), 'departure' => (array) Config::Get(self::MODULE, 'departure', [])];
	}

	/** Étapes proposées à la première ouverture */
	public static function Example(): array
	{
		$fn = static fn (string $sLabel, int $iDays, string $sNeed = '') => ['label' => $sLabel, 'days' => $iDays, 'need' => $sNeed, 'team_id' => 0, 'action' => ''];

		return ['arrival' => [$fn(Ui::T('Créer le compte et la messagerie', 'Create the account and mailbox'), -5), $fn(Ui::T('Préparer l\'ordinateur', 'Prepare the computer'), -3, Ui::T('Ordinateur', 'Computer')), $fn(Ui::T('Préparer le téléphone', 'Prepare the phone'), -3, Ui::T('Téléphone', 'Phone')), $fn(Ui::T('Ouvrir l\'accès à distance', 'Open remote access'), -1, Ui::T('Accès à distance', 'Remote access')), $fn(Ui::T('Préparer le badge', 'Prepare the badge'), -2, Ui::T('Badge', 'Badge')), $fn(Ui::T('Accueillir la personne et vérifier ses accès', 'Welcome the person and check their access'), 0)],
			'departure' => [$fn(Ui::T('Récupérer le badge et les clés', 'Collect badge and keys'), 0), $fn(Ui::T('Fermer les accès et la messagerie', 'Close access and mailbox'), 0), $fn(Ui::T('Transférer les fichiers au responsable', 'Transfer files to the manager'), 2)]];
	}

	/** Administrateurs, et membres de l'équipe choisie (les ressources humaines), portail compris */
	public static function MayUse(): bool
	{
		$oMe = UserRights::GetContactObject();

		return UserRights::IsAdministrator() || ($oMe instanceof \Person && self::Settings()['team_id'] > 0 && Db::One('SELECT lnkPersonToTeam WHERE team_id = :t AND person_id = :p', ['t' => self::Settings()['team_id'], 'p' => $oMe->GetKey()]) !== null);
	}

	public static function SaveSettings(array $a): void
	{
		$b = ['team_id' => (int) ($a['team_id'] ?? 0), 'default_team' => (int) ($a['default_team'] ?? 0), 'close_access' => (bool) ($a['close_access'] ?? true)];
		MetaModel::GetObject('Team', $b['default_team'], false, true) !== null || throw new UserError(Ui::T('Choisissez l\'équipe qui reçoit les étapes sans équipe.', 'Choose the team receiving steps without a team.'));
		$aActions = Automation::Store()->All();
		foreach (['arrival', 'departure'] as $sKind) {
			$b[$sKind] = [];
			foreach (array_slice((array) ($a[$sKind] ?? []), 0, 40) as $t) {
				$sLabel = mb_substr(trim((string) ($t['label'] ?? '')), 0, 200);
				if ($sLabel !== '') {
					$sAction = (string) ($t['action'] ?? '');
					$b[$sKind][] = ['label' => $sLabel, 'days' => max(-60, min(60, (int) ($t['days'] ?? 0))), 'need' => mb_substr(trim((string) ($t['need'] ?? '')), 0, 80), 'team_id' => (int) ($t['team_id'] ?? 0), 'action' => isset($aActions[$sAction]) && self::Fits($aActions[$sAction]) ? $sAction : ''];
				}
			}
			$b[$sKind] !== [] || throw new UserError(Ui::T('Gardez au moins une étape par parcours.', 'Keep at least one step per journey.'));
		}
		Config::Save([self::MODULE => $b]);
	}

	/** Un mot de passe réinitialisé par un parcours n'aurait personne pour le lire */
	public static function Fits(array $aAction): bool
	{
		return in_array($aAction['kind'], ['directory_unlock', 'directory_disable', 'directory_enable'], true);
	}

	/** Organisations où la personne connectée peut lancer un parcours ; null sans limite. Au portail : la sienne et ses filiales */
	public static function Orgs(): ?array
	{
		if (!UserRights::IsPortalUser()) {
			return Db::AllowedOrgs();
		}

		return array_map('intval', Db::Set('SELECT Organization AS o JOIN Organization AS root ON o.parent_id BELOW root.id WHERE root.id = :o', ['o' => (int) UserRights::GetContactObject()?->Get('org_id')])->GetColumnAsArray('id', false));
	}

	public static function Start(array $a): DBObject
	{
		self::MayUse() || throw new UserError(Ui::T('Ce parcours ne vous est pas ouvert.', 'This journey is not open to you.'));
		$s = self::Settings();
		$s['arrival'] !== [] || throw new UserError(Ui::T('Un administrateur doit d\'abord enregistrer les étapes, onglet Étapes.', 'An administrator must first save the steps, Steps tab.'));
		$sKind = ($a['kind'] ?? '') === 'departure' ? 'departure' : 'arrival';
		$sDay = (string) ($a['day'] ?? '');
		preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDay) && strtotime($sDay) !== false && $sDay >= date('Y-m-d') || throw new UserError(Ui::T('Indiquez une date, aujourd\'hui ou plus tard.', 'Give a date, today or later.'));
		$aOrgs = self::Orgs();
		\CMDBObject::SetTrackInfo(UserRights::GetUserFriendlyName());
		$aNeeds = array_values(array_intersect(array_unique(array_filter(array_column($s['arrival'], 'need'))), array_map('strval', (array) ($a['needs'] ?? []))));
		if ($sKind === 'arrival') {
			$aOrgs === null || in_array((int) ($a['org_id'] ?? 0), $aOrgs, true) && (int) $a['org_id'] > 0 || throw new UserError(Ui::T('Choisissez l\'organisation.', 'Choose the organization.'));
			$oPerson = self::NewPerson($a);
		} else {
			$oPerson = MetaModel::GetObject('Person', (int) ($a['person'] ?? 0), false, true) ?? throw new UserError(Ui::T('Choisissez la personne.', 'Choose the person.'));
			$aOrgs === null || in_array((int) $oPerson->Get('org_id'), $aOrgs, true) || throw new UserError(Ui::T('Choisissez la personne.', 'Choose the person.'));
			UserRights::IsAdministrator() || !Db::IsAdmin((int) $oPerson->GetKey()) || throw new UserError(Ui::T('Cette personne administre l\'application : seul un autre administrateur peut lancer son départ.', 'This person administers the application: only another administrator can start their departure.'));
			Db::One("SELECT Journey WHERE person_id = :p AND kind = 'departure' AND state = 'open'", ['p' => $oPerson->GetKey()]) === null || throw new UserError(Ui::T('Un départ est déjà en préparation pour cette personne.', 'A departure is already in progress for this person.'));
		}
		$sDate = date(Ui::T('d/m/Y', 'Y-m-d'), strtotime($sDay));
		$sName = $oPerson->GetRawName();
		$oMe = UserRights::GetContactObject();
		$iCaller = $oMe instanceof \Person && (int) $oMe->Get('org_id') === (int) $oPerson->Get('org_id') ? (int) $oMe->GetKey() : (int) $oPerson->GetKey();
		$aRows = [Ui::T('Personne', 'Person') => $sName, Ui::T('Fonction', 'Job title') => $oPerson->Get('function'), Ui::T('Responsable', 'Manager') => $oPerson->Get('manager_name'), Ui::T('Date', 'Date') => $sDate, Ui::T('Besoins', 'Needs') => implode(', ', $aNeeds), Ui::T('Précisions', 'Details') => mb_substr(trim((string) ($a['note'] ?? '')), 0, 3000)];
		$sRows = implode('', array_map(static fn ($k, $v) => $v === '' || $v === null ? '' : '<tr><td><strong>'.Ui::E($k).'</strong></td><td>'.nl2br(Ui::E($v)).'</td></tr>', array_keys($aRows), $aRows));
		$oTicket = self::Create('UserRequest', ['org_id' => $oPerson->Get('org_id'), 'caller_id' => $iCaller, 'request_type' => 'service_request', 'impact' => '3', 'urgency' => '3', 'title' => $sKind === 'arrival' ? Ui::T("Arrivée de $sName le $sDate", "Arrival of $sName on $sDate") : Ui::T("Départ de $sName le $sDate", "Departure of $sName on $sDate"), 'description' => "<table><tbody>$sRows</tbody></table>", 'team_id' => $s['default_team']]);
		$aAutomations = [];
		foreach ($s[$sKind] as $t) {
			if ($t['need'] !== '' && $sKind === 'arrival' && !in_array($t['need'], $aNeeds, true)) {
				continue;
			}
			$sDue = date('Y-m-d', strtotime("$sDay {$t['days']} days"));
			self::Task($oTicket, $t['label'], $sName, $t['team_id'] ?: $s['default_team'], $sDue);
			$t['action'] !== '' && $aAutomations[] = ['action' => $t['action'], 'due' => $sDue, 'done' => false];
		}
		if ($sKind === 'departure') {
			// Tout ce que la CMDB relie à la personne est à récupérer, sans compter sur la mémoire de quiconque
			foreach (Db::Set('SELECT lnkContactToFunctionalCI WHERE contact_id = :p', ['p' => $oPerson->GetKey()])->ToArray() as $l) {
				$oCi = MetaModel::GetObject('FunctionalCI', $l->Get('functionalci_id'), false, true);
				if ($oCi instanceof \PhysicalDevice) {
					self::Task($oTicket, Ui::T('Récupérer ', 'Collect ').$oCi->GetRawName().($oCi->Get('serialnumber') !== '' ? ' ('.$oCi->Get('serialnumber').')' : ''), $sName, $s['default_team'], $sDay);
					Db::One('SELECT lnkFunctionalCIToTicket WHERE ticket_id = :t AND functionalci_id = :c', ['t' => $oTicket->GetKey(), 'c' => $oCi->GetKey()]) ?? self::Create('lnkFunctionalCIToTicket', ['functionalci_id' => $oCi->GetKey(), 'ticket_id' => $oTicket->GetKey(), 'impact_code' => 'manual']);
				}
			}
		}
		$o = self::Create('Journey', ['person_id' => $oPerson->GetKey(), 'kind' => $sKind, 'day' => $sDay, 'ticket_id' => $oTicket->GetKey(), 'needs' => implode("\n", $aNeeds), 'automations' => json_encode($aAutomations), 'requested_by' => UserRights::GetUserFriendlyName(), 'requester_user' => (int) UserRights::GetUserId()]);

		return $o;
	}

	/** MayUse a tranché : les droits du portail, plus étroits, ne s'appliquent pas à ce que ce parcours crée */
	private static function Create(string $sClass, array $aValues): DBObject
	{
		$o = MetaModel::NewObject($sClass, $aValues);
		$o->AllowWrite(true);
		$o->DBInsert();

		return $o;
	}

	private static function Task(DBObject $oTicket, string $sLabel, string $sName, int $iTeam, string $sDue): void
	{
		self::Create('WorkOrder', ['name' => mb_substr("$sLabel : $sName", 0, 250), 'description' => $oTicket->Get('title'), 'ticket_id' => $oTicket->GetKey(), 'team_id' => $iTeam, 'status' => 'open', 'start_date' => min(date('Y-m-d H:i:s'), "$sDue 08:00:00"), 'end_date' => "$sDue 18:00:00"]);
	}

	private static function NewPerson(array $a): DBObject
	{
		$fn = static fn (string $sKey) => mb_substr(trim((string) ($a[$sKey] ?? '')), 0, 200);
		$fn('first_name') !== '' && $fn('name') !== '' || throw new UserError(Ui::T('Indiquez le prénom et le nom.', 'Give the first and last name.'));
		$sEmail = strtolower($fn('email'));
		if ($sEmail !== '') {
			filter_var($sEmail, FILTER_VALIDATE_EMAIL) !== false || throw new UserError(Ui::T('Adresse e-mail invalide.', 'Invalid email address.'));
			Db::One('SELECT Person WHERE email = :e', ['e' => $sEmail]) === null || throw new UserError(Ui::T('Une personne porte déjà cette adresse e-mail.', 'A person already has this email address.'));
		}
		MetaModel::GetObject('Organization', (int) ($a['org_id'] ?? 0), false, true) !== null || throw new UserError(Ui::T('Choisissez l\'organisation.', 'Choose the organization.'));
		$a = ['first_name' => $fn('first_name'), 'name' => $fn('name'), 'email' => $sEmail, 'function' => $fn('function'), 'org_id' => (int) $a['org_id'], 'manager_id' => (int) ($a['manager'] ?? 0), 'location_id' => (int) ($a['location_id'] ?? 0)];

		return self::Create('Person', $a);
	}

	public static function All(): array
	{
		$aOut = [];
		$bPortal = UserRights::IsPortalUser();
		$aTeams = Db::Options('SELECT Team'); // noms lus directement : le portail ne voit pas toutes les équipes
		$aOrgs = self::Orgs();
		foreach (Db::Set('SELECT Journey', [], ['day' => false], 300)->ToArray() as $o) {
			if ($aOrgs !== null && !in_array((int) MetaModel::GetObject('Person', $o->Get('person_id'), false, true)?->Get('org_id'), $aOrgs, true)) {
				continue;
			}
			$aTasks = [];
			foreach (Db::Set('SELECT WorkOrder WHERE ticket_id = :t', ['t' => $o->Get('ticket_id')], ['end_date' => true])->ToArray() as $t) {
				$aTasks[] = ['label' => explode(' : ', $t->Get('name'))[0], 'team' => $aTeams[$t->Get('team_id')] ?? '', 'due' => substr((string) $t->Get('end_date'), 0, 10), 'done' => $t->Get('status') === 'closed', 'url' => $bPortal ? null : Ui::ObjectUrl('WorkOrder', $t->GetKey())];
			}
			$oTicket = MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true);
			$aOut[] = ['id' => (int) $o->GetKey(), 'person' => $o->Get('person_id_friendlyname'), 'kind' => $o->Get('kind'), 'day' => $o->Get('day'), 'state' => $o->Get('state'), 'by' => $o->Get('requested_by'), 'tasks' => $aTasks, 'ref' => $oTicket?->Get('ref'), 'url' => $oTicket === null || $bPortal ? null : Ui::ObjectUrl('UserRequest', $oTicket->GetKey())];
		}

		return $aOut;
	}

	public static function Cancel(int $i): void
	{
		self::MayUse() || throw new UserError(Ui::T('Ce parcours ne vous est pas ouvert.', 'This journey is not open to you.'));
		$o = MetaModel::GetObject('Journey', $i, false, true);
		$o !== null && $o->Get('state') === 'open' || throw new UserError(Ui::T('Ce parcours est déjà clos.', 'This journey is already closed.'));
		$aOrgs = self::Orgs();
		$aOrgs === null || in_array((int) MetaModel::GetObject('Person', $o->Get('person_id'), false, true)?->Get('org_id'), $aOrgs, true) || throw new UserError(Ui::T('Ce parcours ne vous est pas ouvert.', 'This journey is not open to you.'));
		foreach (Db::Set("SELECT WorkOrder WHERE ticket_id = :t AND status = 'open'", ['t' => $o->Get('ticket_id')])->ToArray() as $t) {
			$t->AllowWrite(true);
			$t->Set('status', 'closed');
			$t->DBWrite();
		}
		$o->Set('state', 'cancelled');
		$o->DBWrite();
		self::Resolve($o, Ui::T('Parcours annulé.', 'Journey cancelled.'));
	}

	public static function Resolve(DBObject $o, string $sText): void
	{
		$oTicket = MetaModel::GetObject('UserRequest', $o->Get('ticket_id'), false, true);
		if ($oTicket !== null && !in_array($oTicket->Get('status'), ['resolved', 'closed'], true)) {
			$oTicket->AllowWrite(true);
			$oTicket->Set('solution', $sText);
			$oTicket->DBWrite();
			$oTicket->ApplyStimulus('ev_autoresolve');
		}
	}
}

/** Fait avancer les parcours : actions à leur date, accès fermés le lendemain du départ, ticket résolu quand tout est fait */
class JourneyProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 300;
	}

	public function Process($iUnixTimeLimit)
	{
		\CMDBObject::SetTrackInfo(Ui::T('Arrivées et départs', 'Joiners and leavers'));
		$i = 0;
		$bClose = Journeys::Settings()['close_access'];
		foreach (Db::Set("SELECT Journey WHERE state = 'open'")->ToArray() as $o) {
			$aAutomations = (array) json_decode((string) $o->Get('automations'), true);
			foreach ($aAutomations as $k => $x) {
				if ($x['done'] || $x['due'] > date('Y-m-d')) {
					continue;
				}
				$aAutomations[$k]['done'] = true;
				$i++;
				// Enregistré avant l'action : mieux vaut une étape à refaire qu'une action faite deux fois
				$o->Set('automations', json_encode($aAutomations));
				$o->DBWrite();
				$a = Automation::Store()->All()[$x['action']] ?? null;
				if ($a !== null && $a['enabled']) {
					$oPerson = MetaModel::GetObject('Person', $o->Get('person_id'), true, true);
					try {
						$oRun = Automation::NewRun($a, [], $oPerson, (int) $o->Get('ticket_id'), $o->Get('requested_by'), (int) $o->Get('requester_user'), $oPerson->GetRawName());
						$oRun->Get('state') === 'waiting' && Automation::Notify($oRun, $a);
					} catch (UserError $e) {
						\IssueLog::Warning('Parcours : '.$e->getMessage());
					}
				}
			}
			if ($bClose && $o->Get('kind') === 'departure' && $o->Get('closed_access') !== 'yes' && $o->Get('day') < date('Y-m-d')) {
				foreach (Db::Set("SELECT User WHERE contactid = :p AND status = 'enabled'", ['p' => $o->Get('person_id')])->ToArray() as $oUser) {
					$oUser->Set('status', 'disabled');
					$oUser->DBWrite();
				}
				$oPerson = MetaModel::GetObject('Person', $o->Get('person_id'), true, true);
				$oPerson->Set('status', 'inactive');
				$oPerson->DBWrite();
				$o->Set('closed_access', 'yes');
				$o->DBWrite();
				$i++;
			}
			$a = ['t' => $o->Get('ticket_id')];
			if (Ui::Count('SELECT WorkOrder WHERE ticket_id = :t', $a) > 0 && Ui::Count("SELECT WorkOrder WHERE ticket_id = :t AND status = 'open'", $a) === 0 && !in_array(false, array_column($aAutomations, 'done'), true) && ($o->Get('kind') !== 'departure' || !$bClose || $o->Get('closed_access') === 'yes')) {
				$o->Set('state', 'done');
				$o->DBWrite();
				Journeys::Resolve($o, Ui::T('Toutes les étapes sont faites.', 'All steps are done.'));
				$i++;
			}
		}

		return "$i étape(s)";
	}
}

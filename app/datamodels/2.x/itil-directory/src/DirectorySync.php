<?php

namespace ItilSuite\Directory;

use CMDBObject;
use DBObjectSearch;
use DBObjectSet;
use iBackgroundProcess;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Synchronise personnes et comptes depuis un annuaire. Sans écriture si $bDry. */
class DirectorySynchronizer
{
	/** @var array<string, true> */
	private array $aClosed = [];
	private array $aReport = ['found' => 0, 'created' => [], 'updated' => [], 'disabled' => [], 'skipped' => [], 'errors' => []];
	private array $aProfileIds = [];

	public function __construct(private readonly string $sId, private readonly bool $bDry)
	{
	}

	/** @return array{first: string, value: string}|string */
	private static function Value(array $aEntry, string $sAtt): string
	{
		return $sAtt === '' ? '' : trim((string) ($aEntry[strtolower($sAtt)][0] ?? ''));
	}

	public static function Person(array $aServer, array $aEntry): array
	{
		$a = [];
		foreach ($aServer['map'] as $sField => $sAtt) {
			$a[$sField] = mb_substr(self::Value($aEntry, $sAtt), 0, 250);
		}

		// Exchange note ses alias « smtp:adresse » ; les autres préfixes (SIP, X500…) ne sont pas des adresses e-mail
		$aMails = array_map(static fn ($s) => strtolower((string) preg_replace('/^smtp:/i', '', trim((string) $s))), (array) ($aEntry[strtolower($aServer['map']['other_emails'])] ?? []));
		$a['other_emails'] = implode("\n", array_unique(array_filter($aMails, static fn ($s) => $s !== strtolower($a['email']) && !str_ends_with($s, '.onmicrosoft.com') && filter_var($s, FILTER_VALIDATE_EMAIL) !== false)));

		return $a + ['login' => self::Value($aEntry, $aServer['login_attr'])];
	}

	public static function IsDisabled(array $aServer, array $aEntry): bool
	{
		return $aServer['type'] === 'ad' && ((int) self::Value($aEntry, 'userAccountControl') & 2) !== 0;
	}

	public static function Attributes(array $aServer): array
	{
		return array_values(array_unique(array_filter([...array_values($aServer['map']), $aServer['login_attr'], 'userAccountControl'])));
	}

	/** @return array<string, int> */
	private static function ProfileIds(): array
	{
		$oSearch = DBObjectSearch::FromOQL('SELECT URP_Profiles');
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[$o->Get('name')] = (int) $o->GetKey();
		}

		return $aOut;
	}

	public function Run(): array
	{
		$a = DirectoryStore::Get($this->sId);
		if (MetaModel::GetObject('Organization', $a['org_id'], false, true) === null) {
			throw new UserError(Ui::T('Choisissez l\'organisation par défaut des personnes importées.', 'Choose the default organization of imported people.'));
		}
		$this->aClosed = (array) json_decode((string) @file_get_contents($this->ClosedFile()), true);
		$oClient = new LdapClient($a);
		$oClient->BindService();
		$aGroups = [];
		foreach ($a['groups'] as $aGroup) {
			// Un groupe illisible arrête tout : le croire vide retirerait des droits à tort
			$aGroups[] = ['members' => $oClient->GroupMembers($aGroup['dn']), 'profiles' => $aGroup['profiles']];
		}
		$aEntries = $oClient->Search($a['base_dn'], $a['user_filter'], self::Attributes($a));
		$this->aReport['found'] = count($aEntries);
		if ($aEntries === []) {
			throw new UserError(Ui::T('L\'annuaire n\'a renvoyé aucun compte : rien n\'a été modifié.', 'The directory returned no account: nothing was changed.'));
		}
		$this->aProfileIds = self::ProfileIds();
		$this->bDry || CMDBObject::SetTrackInfo('Annuaire '.$a['label']);
		$aSeen = [];
		foreach ($aEntries as $aEntry) {
			$aPerson = self::Person($a, $aEntry);
			$sLogin = $aPerson['login'];
			if ($sLogin === '') {
				$this->aReport['skipped'][] = $aEntry['dn'].' : '.Ui::T('sans identifiant', 'no login');
				continue;
			}
			$aProfiles = [];
			foreach ($aGroups as $aGroup) {
				if (isset($aGroup['members'][mb_strtolower($aEntry['dn'])]) || isset($aGroup['members'][mb_strtolower($sLogin)])) {
					$aProfiles = array_merge($aProfiles, $aGroup['profiles']);
				}
			}
			// Pas de cumul : « Portal user » ajouté à un profil de technicien lui fermerait la console
			$aProfiles = $aProfiles ?: $a['default_profiles'];
			if ($aProfiles === []) {
				$this->aReport['skipped'][] = $sLogin.' : '.Ui::T('dans aucun groupe associé à un profil', 'in no group mapped to a profile');
				continue;
			}
			if (self::IsDisabled($a, $aEntry)) {
				continue; // traité avec les comptes disparus
			}
			$aSeen[mb_strtolower($sLogin)] = true;
			try {
				$this->Upsert($a, $aPerson, array_values(array_unique($aProfiles)));
			} catch (\Throwable $e) {
				$this->aReport['errors'][] = "$sLogin : ".$e->getMessage();
			}
		}
		if ($a['deactivate']) {
			$this->Deactivate($a, $aSeen);
		}

		return $this->aReport;
	}

	/**
	 * Crée à la volée le compte d'une personne de l'annuaire qui se connecte pour la première fois.
	 * Son mot de passe est vérifié avant toute écriture.
	 */
	public static function Provision(string $sLogin, string $sPassword): bool
	{
		foreach (DirectoryStore::All() as $sId => $a) {
			if (!$a['jit'] || ($a['security'] !== 'none' && !LdapClient::TlsAvailable(LdapClient::Options($a)))) {
				continue;
			}
			// Annuaire injoignable : on ne fait pas attendre chaque connexion
			$sDown = "itil-jit-down-$sId";
			if (function_exists('apcu_exists') && apcu_enabled() && apcu_exists($sDown)) {
				continue;
			}
			try {
				$oClient = new LdapClient($a);
				try {
					$oClient->BindService();
				} catch (UserError $e) {
					function_exists('apcu_store') && apcu_enabled() && apcu_store($sDown, 1, 60);
					throw $e;
				}
				$aFound = $oClient->Search($a['base_dn'], "(&{$a['user_filter']}({$a['login_attr']}=".ldap_escape($sLogin, '', LDAP_ESCAPE_FILTER).'))', self::Attributes($a), 2);
				if (count($aFound) !== 1 || self::IsDisabled($a, $aFound[0])) {
					continue;
				}
				(new LdapClient($a))->Bind($aFound[0]['dn'], $sPassword);
				$oSync = new self((string) $sId, false);
				$oSync->aProfileIds = self::ProfileIds();
				$aPerson = self::Person($a, $aFound[0]);
				$aProfiles = [];
				foreach ($a['groups'] as $aGroup) {
					$aMembers = $oClient->GroupMembers($aGroup['dn']);
					if (isset($aMembers[mb_strtolower($aFound[0]['dn'])]) || isset($aMembers[mb_strtolower($aPerson['login'])])) {
						$aProfiles = array_merge($aProfiles, $aGroup['profiles']);
					}
				}
				$aProfiles = array_values(array_unique($aProfiles ?: $a['default_profiles']));
				if ($aProfiles === []) {
					return false;
				}
				CMDBObject::SetTrackInfo(Ui::T('Première connexion par l\'annuaire ', 'First login through directory ').$a['label']);
				$oSync->Upsert($a, $aPerson, $aProfiles);

				return $oSync->aReport['created'] !== [];
			} catch (UserError $e) {
				\IssueLog::Info("Annuaire $sId, première connexion : ".$e->getMessage());
			} catch (\Throwable $e) {
				\IssueLog::Error("Annuaire $sId, première connexion : ".$e->getMessage());
			}
		}

		return false;
	}

	private function Upsert(array $a, array $aPerson, array $aProfiles): void
	{
		$sLogin = $aPerson['login'];
		$oSearch = DBObjectSearch::FromOQL('SELECT User WHERE login = :login');
		$oSearch->AllowAllData();
		$oUser = (new DBObjectSet($oSearch, [], ['login' => $sLogin]))->Fetch();
		if ($oUser !== null && (!$oUser instanceof \UserLDAP || $oUser->Get('ldap_server') !== $this->sId)) {
			$this->aReport['skipped'][] = "$sLogin : ".Ui::T("un compte du même nom existe déjà (local ou autre annuaire) ; pour reprendre un compte LDAP, indiquez « {$this->sId} » comme serveur dans sa fiche", "an account with this name already exists (local or other directory); to adopt an LDAP account, set its server to {$this->sId}");

			return;
		}
		$aChanges = [];
		$oContact = $this->Contact($a, $aPerson, $oUser, $aChanges);
		if ($oUser === null) {
			$this->aReport['created'][] = "$sLogin : ".implode(', ', $aProfiles);
			if ($this->bDry) {
				return;
			}
			$oUser = MetaModel::NewObject('UserLDAP', ['login' => $sLogin, 'language' => $a['language'], 'ldap_server' => $this->sId, 'contactid' => $oContact->GetKey(), 'status' => 'enabled']);
			$this->SetProfiles($oUser, $aProfiles);
			$oUser->DBInsert();

			return;
		}
		if ($oUser->Get('status') !== 'enabled') {
			if (!isset($this->aClosed[mb_strtolower($sLogin)])) {
				$this->aReport['skipped'][] = "$sLogin : ".Ui::T('compte désactivé par un administrateur, laissé tel quel', 'account disabled by an administrator, left as is');

				return;
			}
			$oUser->Set('status', 'enabled');
			$aChanges[] = Ui::T('réactivé', 'enabled again');
		}
		if ($oContact !== null && (int) $oUser->Get('contactid') !== (int) $oContact->GetKey()) {
			$oUser->Set('contactid', $oContact->GetKey());
			$aChanges[] = Ui::T('personne liée', 'linked person');
		}
		if ($a['manage_profiles']) {
			$aCurrent = [];
			$oLinks = $oUser->Get('profile_list');
			while ($oLink = $oLinks->Fetch()) {
				$aCurrent[] = $oLink->Get('profile');
			}
			if (array_diff($aCurrent, $aProfiles) !== [] || array_diff($aProfiles, $aCurrent) !== []) {
				$this->SetProfiles($oUser, $aProfiles);
				$aChanges[] = Ui::T('profils : ', 'profiles: ').implode(', ', $aProfiles);
			}
		}
		if ($aChanges !== []) {
			$this->aReport['updated'][] = "$sLogin : ".implode(' ; ', $aChanges);
			if (!$this->bDry) {
				$oUser->DBWrite();
				if (isset($this->aClosed[mb_strtolower($sLogin)])) {
					unset($this->aClosed[mb_strtolower($sLogin)]);
					$this->SaveClosed();
				}
			}
		}
	}

	private function SetProfiles(\DBObject $oUser, array $aProfiles): void
	{
		$oLinks = new \ormLinkSet(get_class($oUser), 'profile_list', DBObjectSet::FromScratch('URP_UserProfile'));
		foreach ($aProfiles as $sProfile) {
			$oLinks->AddItem(MetaModel::NewObject('URP_UserProfile', ['profileid' => $this->aProfileIds[$sProfile], 'reason' => 'Annuaire '.$this->sId]));
		}
		$oUser->Set('profile_list', $oLinks);
	}

	/** Retrouve la personne par le compte, le matricule puis l'e-mail ; la crée sinon */
	private function Contact(array $a, array $aPerson, ?\DBObject $oUser, array &$aChanges): ?\DBObject
	{
		$oPerson = $oUser !== null && (int) $oUser->Get('contactid') > 0 ? MetaModel::GetObject('Person', $oUser->Get('contactid'), false, true) : null;
		foreach (['employee_number', 'email'] as $sKey) {
			if ($oPerson === null && $aPerson[$sKey] !== '') {
				$oSearch = DBObjectSearch::FromOQL("SELECT Person WHERE $sKey = :value");
				$oSearch->AllowAllData();
				$oSet = new DBObjectSet($oSearch, [], ['value' => $aPerson[$sKey]]);
				$oPerson = $oSet->Count() === 1 ? $oSet->Fetch() : null;
				// Une personne déjà reliée à un compte n'est pas partagée : le second verrait les tickets du premier
				if ($oPerson !== null && self::HasOtherUser($oPerson, $oUser)) {
					$oPerson = null;
				}
			}
		}
		$iOrg = $a['org_id'];
		if ($aPerson['organization'] !== '') {
			$oSearch = DBObjectSearch::FromOQL('SELECT Organization WHERE name = :name OR code = :name');
			$oSearch->AllowAllData();
			$oOrg = (new DBObjectSet($oSearch, [], ['name' => $aPerson['organization']]))->Fetch();
			$iOrg = $oOrg !== null ? (int) $oOrg->GetKey() : $iOrg;
		}
		$aValues = array_filter(array_intersect_key($aPerson, array_flip(['first_name', 'name', 'email', 'phone', 'mobile_phone', 'function', 'employee_number', 'other_emails'])), static fn ($s) => $s !== '');
		if ($oPerson === null) {
			if ($this->bDry) {
				return null;
			}
			$oPerson = MetaModel::NewObject('Person', $aValues + ['name' => $aPerson['login'], 'first_name' => '-', 'org_id' => $iOrg]);
			$oPerson->DBInsert();

			return $oPerson;
		}
		if (isset($aValues['other_emails'])) { // les adresses ajoutées à la main restent
			$aValues['other_emails'] = implode("\n", array_unique([...array_filter(preg_split('/[\s,;]+/', (string) $oPerson->Get('other_emails'))), ...explode("\n", $aValues['other_emails'])]));
		}
		foreach ($aValues as $sKey => $sValue) {
			if ($oPerson->Get($sKey) !== $sValue) {
				$oPerson->Set($sKey, $sValue);
				$aChanges[] = MetaModel::GetLabel('Person', $sKey);
			}
		}
		if (!$this->bDry && $oPerson->IsModified()) {
			$oPerson->DBWrite();
		}

		return $oPerson;
	}

	private static function HasOtherUser(\DBObject $oPerson, ?\DBObject $oUser): bool
	{
		$oSearch = DBObjectSearch::FromOQL('SELECT User WHERE contactid = :person AND id != :user');
		$oSearch->AllowAllData();

		return (new DBObjectSet($oSearch, [], ['person' => $oPerson->GetKey(), 'user' => $oUser === null ? 0 : $oUser->GetKey()]))->Count() > 0;
	}

	/** Comptes fermés par la synchronisation : eux seuls sont rouverts par elle */
	private function ClosedFile(): string
	{
		return \ItilBrand::Dir().'/directory-closed-'.$this->sId.'.json';
	}

	private function SaveClosed(): void
	{
		is_dir(\ItilBrand::Dir()) || mkdir(\ItilBrand::Dir(), 0750, true);
		file_put_contents($this->ClosedFile(), json_encode($this->aClosed), LOCK_EX);
	}

	private function Deactivate(array $a, array $aSeen): void
	{
		$oSearch = DBObjectSearch::FromOQL("SELECT UserLDAP WHERE ldap_server = :server AND status = 'enabled'");
		$oSearch->AllowAllData();
		$aUsers = (new DBObjectSet($oSearch, [], ['server' => $this->sId]))->ToArray();
		$aGone = array_filter($aUsers, static fn ($o) => !isset($aSeen[mb_strtolower($o->Get('login'))]));
		// Garde-fou : un filtre ou une base mal réglés ne doivent pas fermer l'accès à tout le monde
		if (count($aGone) > 3 && count($aGone) > count($aUsers) * $a['guard'] / 100) {
			$this->aReport['errors'][] = Ui::T(count($aGone).' comptes sur '.count($aUsers)." seraient désactivés, au-delà du seuil de {$a['guard']} % : aucun ne l'a été.", count($aGone).' of '.count($aUsers)." accounts would be disabled, above the {$a['guard']}% threshold: none was.");

			return;
		}
		foreach ($aGone as $oUser) {
			$this->aReport['disabled'][] = $oUser->Get('login');
			if (!$this->bDry) {
				$oUser->Set('status', 'disabled');
				$oUser->DBWrite();
				$this->aClosed[mb_strtolower($oUser->Get('login'))] = true;
				$this->SaveClosed();
			}
		}
	}

	/** Exécute une synchronisation réelle et l'inscrit dans l'historique */
	public static function RunLogged(string $sId): array
	{
		$oMutex = new \iTopMutex('itil-directory-'.$sId);
		if (!$oMutex->TryLock()) {
			throw new UserError(Ui::T('Une synchronisation de cet annuaire est déjà en cours.', 'This directory is already being synchronized.'));
		}
		$oLog = MetaModel::NewObject('DirectorySync', ['server' => $sId, 'started_at' => date('Y-m-d H:i:s'), 'status' => 'running']);
		$oLog->DBInsert();
		try {
			set_time_limit(0);
			$a = (new self($sId, false))->Run();
			$oLog->Set('status', $a['errors'] === [] ? 'ok' : 'partial');
			foreach (['created', 'updated', 'disabled', 'skipped'] as $sKey) {
				$oLog->Set($sKey, count($a[$sKey]));
			}
			$oLog->Set('found', $a['found']);
			$oLog->Set('details', implode("\n", array_merge($a['errors'], ...array_map(static fn ($k) => array_map(static fn ($s) => "$k : $s", array_slice($a[$k], 0, 500)), ['created', 'updated', 'disabled', 'skipped']))));

			return $a;
		} catch (\Throwable $e) {
			$oLog->Set('status', 'failed');
			$oLog->Set('details', $e->getMessage());
			throw $e;
		} finally {
			$oLog->Set('ended_at', date('Y-m-d H:i:s'));
			$oLog->DBWrite();
			$oMutex->Unlock();
		}
	}
}

/** Lance les synchronisations arrivées à échéance */
class DirectorySyncProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 300;
	}

	public function Process($iUnixTimeLimit)
	{
		$aOut = [];
		foreach (DirectoryStore::All() as $sId => $a) {
			if (!$a['sync'] || Ui::Count('SELECT DirectorySync WHERE server = :s AND started_at > :limit', ['s' => $sId, 'limit' => date('Y-m-d H:i:s', time() - $a['interval'] * 3600)]) > 0) {
				continue;
			}
			if ($a['security'] !== 'none' && !LdapClient::TlsAvailable(LdapClient::Options($a))) {
				$aOut[] = "$sId : reporté au prochain lancement du planificateur";
				continue;
			}
			try {
				$r = DirectorySynchronizer::RunLogged((string) $sId);
				$aOut[] = "$sId : {$r['found']} comptes, ".count($r['created']).' créés, '.count($r['errors']).' erreurs';
			} catch (\Throwable $e) {
				$aOut[] = "$sId : ".$e->getMessage();
			}
		}

		return implode(' | ', $aOut) ?: 'rien à synchroniser';
	}
}
